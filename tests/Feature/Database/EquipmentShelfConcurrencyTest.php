<?php

namespace Tests\Feature\Database;

use App\Services\EquipmentShelfReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentShelfConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('This race needs independent InnoDB repeatable-read snapshots.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    public function test_shelf_confirmation_reads_a_committed_return_despite_an_older_snapshot(): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
        $f = Equipment::releasedForReturn();
        $pool = $f['pool'];
        $actor = $f['reviewer'];
        Assignments::assign($actor, $pool, ['equipment.reconcile-assigned']);
        $input = ['counted_qty' => '1', 'reason' => 'Only one usable camera was counted.', 'evidence_ref' => 'SHELF-MYSQL-18'];
        $service = app(EquipmentShelfReconciliation::class);
        $preview = $service->preview($actor, $pool, $input);
        $this->assertSame(2, $preview['expected_qty']);
        $command = Equipment::reviewedCustodyCommand($preview);

        $original = DB::getDefaultConnection();
        $primary = DB::connection();
        $competitor = DB::build([...config('database.connections.mysql'), 'name' => 'shelf_count_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $competitor->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table('custody_receipts')->count());
            DB::setDefaultConnection($competitor->getName());
            Equipment::recordReturn($f, 1, 0);
            $this->assertSame(1, $competitor->table('custody_receipts')->count());
            $this->assertEquals($preview['versions']['expected_resource_version'], $competitor->table('resources')->where('id', $pool)->value('version'));

            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table('custody_receipts')->count());
            try {
                $service->confirm($actor, $pool, $command);
                $this->fail('A stale count was applied after an independently committed return.');
            } catch (HttpExceptionInterface $error) {
                $this->assertSame(409, $error->getStatusCode());
            }
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($competitor->getName());
        }

        $this->assertDatabaseCount('equipment_shelf_counts', 0);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.shelf-reconciled']);
        $fresh = $service->preview($actor, $pool, $input);
        $this->assertSame(3, $fresh['expected_qty']);
        $result = $service->confirm($actor, $pool, Equipment::reviewedCustodyCommand($fresh));
        $this->assertSame(2, $result['shortage_after']);
    }
}
