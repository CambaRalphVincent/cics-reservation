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
            throw new RuntimeException('Equipment custody storage supports only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $exact = $mysql ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : 'COLLATE BINARY';
        $loanTypes = $mysql ? '' : "AND typeof(released_qty) = 'integer' AND typeof(version) = 'integer'";
        $deltaTypes = $mysql ? '' : "AND typeof(good_delta) = 'integer' AND typeof(damaged_delta) = 'integer'";
        $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
        $users = $table('users');
        $occurrences = $table('reservation_occurrences');
        $commands = $table('command_receipts');
        $loans = $table('equipment_loans');
        $receipts = $table('custody_receipts');

        $db->statement(<<<SQL
            CREATE TABLE {$loans} (
                id {$id},
                occurrence_id {$foreign} NOT NULL UNIQUE,
                released_qty INT NOT NULL,
                released_by {$foreign} NOT NULL,
                released_at {$date} NOT NULL,
                due_at {$date} NOT NULL,
                closed_at {$date} NULL,
                closed_by {$foreign} NULL,
                version INT NOT NULL DEFAULT 0,
                CHECK (released_qty BETWEEN 1 AND 2147483647 AND version BETWEEN 0 AND 2147483647 {$loanTypes}),
                CHECK (released_at < due_at),
                CHECK ((closed_at IS NULL AND closed_by IS NULL) OR
                    (closed_at IS NOT NULL AND closed_by IS NOT NULL AND closed_at >= released_at)),
                FOREIGN KEY (occurrence_id) REFERENCES {$occurrences}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (released_by) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (closed_by) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$engine}
            SQL);
        // The immediate NO ACTION self-reference checks at statement end on SQLite.
        // It protects a corrected receipt while allowing rollback to drop the whole table.
        $db->statement(<<<SQL
            CREATE TABLE {$receipts} (
                id {$id},
                loan_id {$foreign} NOT NULL,
                kind VARCHAR(16) {$exact} NOT NULL,
                good_delta INT NOT NULL,
                damaged_delta INT NOT NULL,
                corrects_id {$foreign} NULL,
                actor_id {$foreign} NOT NULL,
                observed_at {$date} NOT NULL,
                recorded_at {$date} NOT NULL,
                reason TEXT NULL,
                command_id {$foreign} NOT NULL UNIQUE,
                UNIQUE (id, loan_id),
                CHECK (good_delta BETWEEN -2147483647 AND 2147483647 AND damaged_delta BETWEEN -2147483647 AND 2147483647 {$deltaTypes}),
                CHECK ((good_delta <> 0 OR damaged_delta <> 0) AND (
                    (kind = 'receipt' AND corrects_id IS NULL AND good_delta >= 0 AND damaged_delta >= 0)
                    OR (kind = 'correction' AND corrects_id IS NOT NULL AND reason IS NOT NULL AND LENGTH(TRIM(reason)) > 0)
                )),
                FOREIGN KEY (loan_id) REFERENCES {$loans}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (actor_id) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (command_id) REFERENCES {$commands}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (corrects_id, loan_id) REFERENCES {$receipts}(id, loan_id) ON DELETE NO ACTION ON UPDATE RESTRICT
            ){$engine}
            SQL);
        $db->statement("CREATE INDEX custody_receipts_loan_time_index ON {$receipts} (loan_id, recorded_at)");
    }

    public function down(): void
    {
        Schema::dropIfExists('custody_receipts');
        Schema::dropIfExists('equipment_loans');
    }
};
