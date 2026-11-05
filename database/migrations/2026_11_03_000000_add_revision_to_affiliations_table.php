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
            throw new RuntimeException('Affiliation revisions support only MySQL and SQLite.');
        }

        if ($driver === 'mysql') {
            Schema::table('affiliations', function (Blueprint $table): void {
                $table->unsignedBigInteger('revision')->default(0);
            });

            return;
        }

        $table = $connection->getQueryGrammar()->wrapTable('affiliations');
        // SQLite affinity alone permits REAL, TEXT and BLOB values in an INTEGER column.
        $connection->statement(<<<SQL
            ALTER TABLE {$table} ADD COLUMN revision INTEGER NOT NULL DEFAULT 0
                CONSTRAINT affiliations_revision_check CHECK (revision >= 0 AND typeof(revision) = 'integer')
            SQL);
    }

    public function down(): void
    {
        // Catalog rows and memberships remain; reapplying starts revision lineage at zero.
        Schema::table('affiliations', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
