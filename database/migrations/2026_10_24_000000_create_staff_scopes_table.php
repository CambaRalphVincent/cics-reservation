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
            throw new RuntimeException('D05 staff scope storage supports only MySQL and SQLite.');
        }

        $grammar = $connection->getQueryGrammar();
        $table = $grammar->wrapTable('staff_scopes');
        $users = $grammar->wrapTable('users');
        $resources = $grammar->wrapTable('resources');
        $mysql = $driver === 'mysql';
        $foreignId = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $capability = $mysql ? 'VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_bin' : 'VARCHAR(32) COLLATE BINARY';
        $active = $mysql ? 'TINYINT(1)' : 'INTEGER';
        $dateTime = $mysql ? 'DATETIME(6)' : 'DATETIME';
        $revision = $mysql ? 'BIGINT UNSIGNED' : 'INTEGER';
        $engine = $mysql ? ' ENGINE=InnoDB' : '';
        $capabilityType = $mysql ? '' : "typeof(capability) = 'text' AND ";
        $activeType = $mysql ? '' : "AND typeof(active) = 'integer'";
        $revisionType = $mysql ? '' : "AND typeof(revision) = 'integer'";
        $indexes = $mysql ? ',
            INDEX staff_scopes_resource_id_index (resource_id)' : '';

        // Blueprint has no CHECK API; SQLite needs these checks in CREATE TABLE.
        // Capability/resource-kind compatibility and current authority remain service rules.
        $sql = <<<SQL
            CREATE TABLE {$table} (
                user_id {$foreignId} NOT NULL,
                resource_id {$foreignId} NOT NULL,
                capability {$capability} NOT NULL,
                active {$active} NOT NULL DEFAULT 0,
                assigned_at {$dateTime} NOT NULL,
                revision {$revision} NOT NULL DEFAULT 0,
                PRIMARY KEY (user_id, resource_id, capability),
                CONSTRAINT staff_scopes_user_id_foreign
                    FOREIGN KEY (user_id) REFERENCES {$users} (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT staff_scopes_resource_id_foreign
                    FOREIGN KEY (resource_id) REFERENCES {$resources} (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
                CONSTRAINT staff_scopes_capability_check CHECK (
                    {$capabilityType}capability IN (
                        'reservation.decide-assigned',
                        'reservation.view-assigned',
                        'utilization.view-assigned',
                        'utilization.export-assigned',
                        'audit.view-assigned',
                        'room.observe-assigned',
                        'equipment.release-assigned',
                        'equipment.no-show-assigned',
                        'equipment.receive-assigned',
                        'equipment.condition-assigned',
                        'equipment.correct-assigned',
                        'equipment.close-assigned',
                        'equipment.reconcile-assigned',
                        'overdue.view-assigned'
                    )
                ),
                CONSTRAINT staff_scopes_active_check CHECK (
                    active IN (0, 1) {$activeType}
                ),
                CONSTRAINT staff_scopes_revision_check CHECK (
                    revision >= 0 {$revisionType}
                ){$indexes}
            ){$engine}
            SQL;

        if ($mysql) {
            $connection->statement($sql);
        } else {
            // Keep SQLite table/index creation atomic. The primary key covers user_id.
            $connection->transaction(function () use ($connection, $sql): void {
                $connection->statement($sql);
                $connection->getSchemaBuilder()->table('staff_scopes', function (Blueprint $table) {
                    $table->index('resource_id');
                });
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_scopes');
    }
};
