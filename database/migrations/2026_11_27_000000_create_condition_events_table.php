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
            throw new RuntimeException('Equipment condition events support only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $exact = $mysql ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : 'COLLATE BINARY';
        $integer = $mysql ? '' : "AND typeof(resolved_delta) = 'integer'";
        $length = $mysql ? 'CHAR_LENGTH' : 'LENGTH';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $index = $mysql ? ', INDEX (issue_id, recorded_at)' : '';
        $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
        $events = $table('condition_events');
        $issues = $table('condition_issues');
        $users = $table('users');

        $sql = <<<SQL
            CREATE TABLE {$events} (
                id {$id},
                issue_id {$foreign} NOT NULL,
                action VARCHAR(16) {$exact} NOT NULL,
                resolved_delta INT NOT NULL,
                actor_id {$foreign} NOT NULL,
                observed_at {$date} NOT NULL,
                recorded_at {$date} NOT NULL,
                evidence_ref VARCHAR(255) NOT NULL,
                reason TEXT NOT NULL,
                CHECK (action IN ('inspection', 'repair')),
                CHECK (resolved_delta BETWEEN 1 AND 2147483647 {$integer}),
                CHECK (observed_at <= recorded_at),
                CHECK ({$length}(TRIM(evidence_ref)) > 0 AND {$length}(evidence_ref) <= 255),
                CHECK ({$length}(TRIM(reason)) > 0 AND {$length}(reason) <= 1000),
                FOREIGN KEY (issue_id) REFERENCES {$issues}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (actor_id) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
                {$index}
            ){$engine}
            SQL;

        if ($mysql) {
            $db->statement($sql);

            return;
        }

        $db->transaction(function () use ($db, $sql, $table, $events) {
            $db->statement($sql);
            $db->statement('CREATE INDEX '.$table('condition_events_issue_time').' ON '.$events.' (issue_id, recorded_at)');
        });
    }

    public function down(): void
    {
        if (Schema::getConnection()->table('condition_events')->exists()) {
            throw new RuntimeException('Rollback would discard recorded inspection or repair evidence. Preserve the ledger and use a reviewed recovery plan.');
        }

        Schema::drop('condition_events');
    }
};
