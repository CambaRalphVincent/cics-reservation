<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\TestCase;

class EquipmentShelfStorageTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_12_04_000000_create_equipment_shelf_counts_table.php';

    public function test_empty_shelf_ledger_can_be_removed_and_recreated_with_existing_stock(): void
    {
        $f = Equipment::make();
        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $this->assertFalse(Schema::hasTable('equipment_shelf_counts'));
        $migration->up();

        $this->assertTrue(Schema::hasIndex('equipment_shelf_counts', ['resource_id', 'id']));
        $this->assertDatabaseCount('equipment_shelf_counts', 0);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 0]);
    }

    public function test_storage_rejects_invalid_count_evidence_and_protects_recorded_history(): void
    {
        DB::beginTransaction();
        try {
            $f = Equipment::make();
            $time = '2026-12-04 03:00:00.000000';
            $actor = $f['reviewer']->getKey();
            $command = DB::table('command_receipts')->insertGetId([
                'actor_id' => $actor, 'operation' => 'equipment.shelf-reconcile', 'idempotency_key' => (string) Str::uuid(),
                'payload_hash' => hash('sha256', 'synthetic shelf count'), 'result' => '{}', 'committed_at' => $time,
            ]);
            $row = [
                'resource_id' => $f['pool'], 'command_id' => $command, 'actor_id' => $actor, 'expected_qty' => 5,
                'counted_qty' => 3, 'shortage_before' => 0, 'shortage_after' => 2, 'verified_recovery' => 0,
                'reason' => 'Two cameras absent at shelf count.', 'evidence_ref' => 'COUNT-18', 'recorded_at' => $time,
            ];
            foreach ([
                ['shortage_after' => 1], ['counted_qty' => -1, 'shortage_after' => 6],
                ['counted_qty' => 5, 'shortage_after' => 0], ['verified_recovery' => 1],
                ['expected_qty' => 3, 'counted_qty' => 4, 'shortage_before' => 2, 'shortage_after' => 1],
                ['reason' => ' '], ['evidence_ref' => ' '],
            ] as $invalid) {
                $this->assertInsertRejected([...$row, ...$invalid]);
            }

            DB::table('equipment_shelf_counts')->insert($row);
            $this->assertInsertRejected($row);
            $migration = require base_path(self::MIGRATION);
            try {
                $migration->down();
                $this->fail('Rollback accepted a pool with a recorded shelf count.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Rollback would discard recorded shelf counts', $error->getMessage());
            }
            $this->assertDatabaseHas('equipment_shelf_counts', $row);
        } finally {
            DB::rollBack();
        }
    }

    private function assertInsertRejected(array $row): void
    {
        try {
            DB::table('equipment_shelf_counts')->insert($row);
            $this->fail('Storage accepted invalid or repeated shelf count evidence.');
        } catch (QueryException $error) {
            $expected = DB::getDriverName() === 'mysql' ? [3819, 1062] : [19];
            $this->assertContains((int) $error->errorInfo[1], $expected, $error->getMessage());
        }
    }
}
