<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TARGET_KEYS = [
        'condition_issues' => 'condition_issues_missing_recovery_target',
        'custody_receipts' => 'custody_receipts_missing_recovery_target',
    ];

    public function up(): void
    {
        $db = Schema::getConnection();
        $driver = $db->getDriverName();
        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Equipment missing recovery storage requires MySQL or SQLite.');
        }

        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreign = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $exact = $mysql ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : 'COLLATE BINARY';
        $length = $mysql ? 'CHAR_LENGTH' : 'LENGTH';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $loanIndex = $mysql ? ', INDEX (loan_id)' : '';
        $table = fn (string $name): string => $db->getQueryGrammar()->wrapTable($name);
        $recoveries = $table('equipment_missing_recoveries');
        $issues = $table('condition_issues');
        $receipts = $table('custody_receipts');
        $sql = <<<SQL
            CREATE TABLE {$recoveries} (
                id {$id},
                issue_id {$foreign} NOT NULL,
                loan_id {$foreign} NOT NULL,
                receipt_id {$foreign} NOT NULL UNIQUE,
                issue_kind VARCHAR(16) {$exact} NOT NULL DEFAULT 'missing',
                receipt_kind VARCHAR(16) {$exact} NOT NULL DEFAULT 'receipt',
                evidence_ref VARCHAR(255) NOT NULL,
                CHECK (issue_kind = 'missing' AND receipt_kind = 'receipt'),
                CHECK ({$length}(TRIM(evidence_ref)) > 0 AND {$length}(evidence_ref) <= 255),
                FOREIGN KEY (issue_id, loan_id, issue_kind) REFERENCES {$issues}(id, loan_id, kind) ON DELETE RESTRICT ON UPDATE RESTRICT,
                FOREIGN KEY (receipt_id, loan_id, receipt_kind) REFERENCES {$receipts}(id, loan_id, kind) ON DELETE RESTRICT ON UPDATE RESTRICT{$loanIndex}
            ){$engine}
            SQL;

        $create = function () use ($db, $sql, $mysql, $recoveries, $table): void {
            // Both targets include the same loan and an exact kind. The linked physical
            // receipt supplies the quantities, actor and time for this recovery.
            foreach (self::TARGET_KEYS as $target => $key) {
                if (! Schema::hasIndex($target, $key, 'unique')) {
                    Schema::table($target, fn (Blueprint $t) => $t->unique(['id', 'loan_id', 'kind'], $key));
                }
            }

            $db->statement($sql);
            if (! $mysql) {
                // InnoDB already indexes the child columns of the issue foreign key.
                $db->statement('CREATE INDEX '.$table('missing_recoveries_issue_index').' ON '.$recoveries.' (issue_id)');
                $db->statement('CREATE INDEX '.$table('missing_recoveries_loan_index').' ON '.$recoveries.' (loan_id)');
            }
        };
        if ($mysql) {
            $create();
        } else {
            $db->transaction($create);
        }
    }

    public function down(): void
    {
        $db = Schema::getConnection();
        if ($db->getDriverName() === 'sqlite') {
            $db->transaction(fn () => $this->dropStorage());
        } else {
            $this->dropStorage();
        }
    }

    private function dropStorage(): void
    {
        $db = Schema::getConnection();
        if (Schema::hasTable('equipment_missing_recoveries')) {
            if ($db->table('equipment_missing_recoveries')->exists()) {
                throw new RuntimeException('Rollback would discard recorded missing recovery evidence. Preserve the ledger and use a reviewed recovery plan.');
            }
            if ($db->table('condition_issues')->where('kind', 'missing')->exists()) {
                throw new RuntimeException('Rollback would leave missing observations without their recovery workflow. Preserve the ledger and use a reviewed recovery plan.');
            }
            Schema::drop('equipment_missing_recoveries');
        }

        foreach (self::TARGET_KEYS as $target => $key) {
            if (Schema::hasIndex($target, $key, 'unique')) {
                Schema::table($target, fn (Blueprint $t) => $t->dropUnique($key));
            }
        }
    }
};
