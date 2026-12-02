<?php

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->changeLedger(true);
    }

    public function down(): void
    {
        if (Schema::getConnection()->table('inventory_events')->whereNotNull('condition_event_id')->exists()) {
            throw new RuntimeException('Rollback would discard recorded inventory restorations. Preserve the ledger and use a reviewed recovery plan.');
        }

        $this->changeLedger(false);
    }

    private function changeLedger(bool $allowResolution): void
    {
        $db = Schema::getConnection();
        $grammar = $db->getQueryGrammar();
        $ledger = $grammar->wrapTable('inventory_events');
        $events = $grammar->wrapTable('condition_events');

        $receiptOnly = 'total_delta = 0 AND unavailable_delta BETWEEN 1 AND 2147483647';
        $receiptOrResolution = <<<'SQL'
            total_delta = 0 AND (
                (receipt_id IS NOT NULL AND condition_event_id IS NULL AND unavailable_delta BETWEEN 1 AND 2147483647)
                OR (receipt_id IS NULL AND condition_event_id IS NOT NULL AND unavailable_delta BETWEEN -2147483647 AND -1)
            )
            SQL;

        if ($db->getDriverName() === 'sqlite') {
            $this->rebuildSqlite($db, $allowResolution, $receiptOrResolution);

            return;
        }
        if ($db->getDriverName() !== 'mysql') {
            throw new RuntimeException('Equipment inventory resolution supports only MySQL and SQLite.');
        }

        // MySQL named the original ledger's first, unnamed CHECK <table>_chk_1.
        $prefix = $db->getTablePrefix().'inventory_events_';
        $original = $grammar->wrap($prefix.'chk_1');
        $sources = $grammar->wrap($prefix.'source_delta');
        $conditionForeign = $grammar->wrap($prefix.'condition_fk');
        if ($allowResolution) {
            $db->statement(<<<SQL
                ALTER TABLE {$ledger}
                    DROP CHECK {$original},
                    MODIFY COLUMN receipt_id BIGINT UNSIGNED NULL,
                    ADD COLUMN condition_event_id BIGINT UNSIGNED NULL UNIQUE,
                    ADD CONSTRAINT {$conditionForeign} FOREIGN KEY (condition_event_id)
                        REFERENCES {$events}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                    ADD CONSTRAINT {$sources} CHECK ({$receiptOrResolution})
                SQL);
        } else {
            // Adding an enforced CHECK uses a table copy. Tighten the existing foreign key
            // column in place first, while the source CHECK still protects every ledger row.
            $db->statement("ALTER TABLE {$ledger} MODIFY COLUMN receipt_id BIGINT UNSIGNED NOT NULL, ALGORITHM=INPLACE");
            $db->statement(<<<SQL
                ALTER TABLE {$ledger}
                    DROP CHECK {$sources},
                    DROP FOREIGN KEY {$conditionForeign},
                    DROP COLUMN condition_event_id,
                    ADD CONSTRAINT {$original} CHECK ({$receiptOnly})
                SQL);
        }
    }

    private function rebuildSqlite(Connection $db, bool $allowResolution, string $receiptOrResolution): void
    {
        // No table references D19. Rebuild it under one transaction with foreign keys enabled.
        $db->transaction(function () use ($db, $allowResolution, $receiptOrResolution) {
            $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
            $ledger = $table('inventory_events');
            $prior = $table('inventory_events_before_rebuild');
            $name = $db->getTablePrefix().'inventory_events';
            $sequence = $db->selectOne('SELECT seq FROM sqlite_sequence WHERE name = ?', [$name]);
            $indexes = $db->select("SELECT sql FROM sqlite_master WHERE type = 'index' AND tbl_name = ? AND sql IS NOT NULL", [$name]);
            $db->statement("ALTER TABLE {$ledger} RENAME TO {$prior}");

            if ($allowResolution) {
                $resources = $table('resources');
                $receipts = $table('custody_receipts');
                $events = $table('condition_events');
                $commands = $table('command_receipts');
                $users = $table('users');
                $db->statement(<<<SQL
                    CREATE TABLE {$ledger} (
                        id INTEGER PRIMARY KEY AUTOINCREMENT,
                        resource_id INTEGER NOT NULL,
                        receipt_id INTEGER NULL UNIQUE,
                        condition_event_id INTEGER NULL UNIQUE,
                        command_id INTEGER NOT NULL UNIQUE,
                        actor_id INTEGER NOT NULL,
                        total_delta INT NOT NULL,
                        unavailable_delta INT NOT NULL,
                        reason TEXT NOT NULL,
                        recorded_at DATETIME NOT NULL,
                        CHECK (({$receiptOrResolution}) AND typeof(total_delta) = 'integer' AND typeof(unavailable_delta) = 'integer'),
                        CHECK (LENGTH(TRIM(reason)) BETWEEN 1 AND 1000),
                        FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                        FOREIGN KEY (receipt_id) REFERENCES {$receipts}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                        FOREIGN KEY (condition_event_id) REFERENCES {$events}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                        FOREIGN KEY (command_id) REFERENCES {$commands}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                        FOREIGN KEY (actor_id) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                    )
                    SQL);
            } else {
                $original = require __DIR__.'/2026_11_26_000100_create_inventory_events_table.php';
                $original->up();
            }

            $columns = 'id, resource_id, receipt_id, command_id, actor_id, total_delta, unavailable_delta, reason, recorded_at';
            $db->statement("INSERT INTO {$ledger} ({$columns}) SELECT {$columns} FROM {$prior}");
            $db->statement("DROP TABLE {$prior}");
            foreach ($indexes as $index) {
                $db->statement($index->sql);
            }

            // A previously deleted high ID must never be reused after a rebuild.
            if ($sequence !== null) {
                $db->delete('DELETE FROM sqlite_sequence WHERE name = ?', [$name]);
                $db->insert('INSERT INTO sqlite_sequence (name, seq) VALUES (?, ?)', [$name, $sequence->seq]);
            }
        });
    }
};
