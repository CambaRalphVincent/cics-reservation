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
            throw new RuntimeException('Equipment condition storage supports only MySQL and SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $date = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $exact = $mysql ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : 'COLLATE BINARY';
        $integer = $mysql ? '' : "AND typeof(opened_qty) = 'integer'";
        $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
        $issues = $table('condition_issues');
        $resources = $table('resources');
        $loans = $table('equipment_loans');
        $receipts = $table('custody_receipts');
        $users = $table('users');

        $db->statement(<<<SQL
            CREATE TABLE {$issues} (
                id {$id},
                resource_id {$foreign} NOT NULL,
                loan_id {$foreign} NULL,
                receipt_id {$foreign} NULL UNIQUE,
                kind VARCHAR(16) {$exact} NOT NULL,
                opened_qty INT NOT NULL,
                opened_by {$foreign} NOT NULL,
                opened_at {$date} NOT NULL,
                evidence_ref VARCHAR(255) NULL,
                CHECK (opened_qty BETWEEN 1 AND 2147483647 {$integer}),
                CHECK (kind IN ('damaged', 'missing') AND (kind <> 'missing' OR loan_id IS NOT NULL)),
                CHECK (receipt_id IS NULL OR (kind = 'damaged' AND loan_id IS NOT NULL)),
                FOREIGN KEY (resource_id) REFERENCES {$resources}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (loan_id) REFERENCES {$loans}(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (receipt_id, loan_id) REFERENCES {$receipts}(id, loan_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (opened_by) REFERENCES {$users}(id) ON DELETE RESTRICT ON UPDATE RESTRICT
            ){$engine}
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('condition_issues');
    }
};
