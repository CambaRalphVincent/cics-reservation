<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $db = Schema::getConnection();
        $driver = $db->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Equipment shelf counts support MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $dateTime = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $length = $mysql ? 'CHAR_LENGTH' : 'LENGTH';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
        $counts = $table('equipment_shelf_counts');
        $resources = $table('resources');
        $users = $table('users');
        $commands = $table('command_receipts');
        $poolIndex = $mysql ? ', INDEX shelf_counts_pool_latest (resource_id, id)' : '';
        $sqliteTypes = $mysql ? '' : <<<'SQL'
            CHECK (typeof(expected_qty) = 'integer' AND typeof(counted_qty) = 'integer'
                AND typeof(shortage_before) = 'integer' AND typeof(shortage_after) = 'integer'
                AND typeof(reason) = 'text' AND typeof(evidence_ref) = 'text'),
            SQL;

        // Each row is a stock count. Its closing balance applies until the next count for the pool.
        $sql = <<<SQL
            CREATE TABLE {$counts} (
                id {$id},
                resource_id {$foreign} NOT NULL,
                command_id {$foreign} NOT NULL UNIQUE,
                actor_id {$foreign} NOT NULL,
                expected_qty INT NOT NULL,
                counted_qty INT NOT NULL,
                shortage_before INT NOT NULL,
                shortage_after INT NOT NULL,
                verified_recovery INT NOT NULL,
                reason VARCHAR(1000) NOT NULL,
                evidence_ref VARCHAR(255) NOT NULL,
                recorded_at {$dateTime} NOT NULL,
                {$sqliteTypes}
                CHECK (expected_qty BETWEEN 0 AND 2147483647 AND counted_qty BETWEEN 0 AND 2147483647
                    AND shortage_before BETWEEN 0 AND 2147483647 AND shortage_after BETWEEN 0 AND 2147483647),
                CHECK (expected_qty + shortage_before = counted_qty + shortage_after
                    AND expected_qty + shortage_before <= 2147483647),
                CHECK ((counted_qty < expected_qty AND verified_recovery = 0)
                    OR (counted_qty > expected_qty AND verified_recovery = 1)),
                CHECK ({$length}(TRIM(reason)) > 0 AND {$length}(reason) <= 1000),
                CHECK ({$length}(TRIM(evidence_ref)) > 0 AND {$length}(evidence_ref) <= 255),
                FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT,
                FOREIGN KEY (command_id) REFERENCES {$commands}(id) ON DELETE RESTRICT,
                FOREIGN KEY (actor_id) REFERENCES {$users}(id) ON DELETE RESTRICT{$poolIndex}
            ){$engine}
            SQL;
        if ($mysql) {
            $db->statement($sql);
        } else {
            $db->transaction(function () use ($db, $sql, $counts, $table): void {
                $db->statement($sql);
                $db->statement('CREATE INDEX '.$table('shelf_counts_pool_latest').' ON '.$counts.' (resource_id, id)');
            });
        }
    }

    public function down(): void
    {
        if (Schema::getConnection()->table('equipment_shelf_counts')->exists()) {
            throw new RuntimeException('Rollback would discard recorded shelf counts. Preserve the inventory history and use a reviewed recovery plan.');
        }
        Schema::drop('equipment_shelf_counts');
    }
};
