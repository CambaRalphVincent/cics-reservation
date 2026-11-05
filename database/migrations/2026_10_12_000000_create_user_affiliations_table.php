<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('D03 membership storage supports only MySQL and SQLite.');
        }

        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable('user_affiliations');
        $users = $grammar->wrapTable('users');
        $affiliations = $grammar->wrapTable('affiliations');
        $mysql = $driver === 'mysql';
        $id = $mysql ? 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $foreignId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $dateTime = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $marker = $mysql ? 'TINYINT' : 'INTEGER';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $indexes = $mysql ? ',
            INDEX user_affiliations_affiliation_id_index (affiliation_id),
            INDEX user_affiliations_confirmed_by_index (confirmed_by)' : '';

        // Blueprint has no CHECK API; SQLite needs these checks in CREATE TABLE.
        // Keep one definition so both profiles enforce the same row invariants.
        $sql = <<<SQL
            CREATE TABLE {$table} (
                id {$id},
                user_id {$foreignId} NOT NULL,
                affiliation_id {$foreignId} NOT NULL,
                confirmed_by {$foreignId} NULL,
                confirmed_at {$dateTime} NULL,
                withdrawn_at {$dateTime} NULL,
                open_marker {$marker} GENERATED ALWAYS AS (
                    CASE WHEN withdrawn_at IS NULL THEN 1 ELSE NULL END
                ) STORED,
                CONSTRAINT user_affiliations_user_id_foreign
                    FOREIGN KEY (user_id) REFERENCES {$users} (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT user_affiliations_affiliation_id_foreign
                    FOREIGN KEY (affiliation_id) REFERENCES {$affiliations} (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT user_affiliations_confirmed_by_foreign
                    FOREIGN KEY (confirmed_by) REFERENCES {$users} (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT user_affiliations_user_id_affiliation_id_open_marker_unique
                    UNIQUE (user_id, affiliation_id, open_marker),
                CONSTRAINT user_affiliations_confirmation_pair_check CHECK (
                    (confirmed_by IS NULL AND confirmed_at IS NULL)
                    OR (confirmed_by IS NOT NULL AND confirmed_at IS NOT NULL)
                ),
                CONSTRAINT user_affiliations_time_order_check CHECK (
                    withdrawn_at IS NULL OR confirmed_at IS NULL OR withdrawn_at >= confirmed_at
                ){$indexes}
            ){$engine}
            SQL;

        if ($mysql) {
            $connection->statement($sql);
        } else {
            // Laravel does not automatically transact SQLite migrations. Keep the
            // table and separate indexes atomic; the unique key covers user_id.
            $connection->transaction(function () use ($connection, $sql): void {
                $connection->statement($sql);
                $connection->getSchemaBuilder()->table('user_affiliations', function (Blueprint $table) {
                    $table->index('affiliation_id');
                    $table->index('confirmed_by');
                });
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('user_affiliations');
    }
};
