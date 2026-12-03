<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentLoanResolutionConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('The stale transaction snapshot requires InnoDB.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    public function test_a_second_inspection_cannot_credit_the_same_issue_from_an_older_repeatable_read_snapshot(): void
    {
        // Two connections commit outside Laravel's usual test transaction.
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
        $f = Equipment::damagedForInspection(0, 1);
        Equipment::recordReturn($f, 0, 2);
        $winner = User::factory()->create();
        Assignments::assign($winner, $f['pool'], ['reservation.view-assigned', 'equipment.condition-assigned', 'equipment.reconcile-assigned']);
        $service = app(EquipmentReservationService::class);
        $input = ['issue_id' => $f['issue'], 'quantity' => '1', 'action' => 'inspection',
            'reason' => 'Camera passed the desk inspection.', 'evidence_ref' => 'Synthetic inspection 16'];
        $first = $service->previewRepair($winner, $f['occurrence'], $input);
        $second = $service->previewRepair($f['receiver'], $f['occurrence'], $input);
        $winningCommand = [...$first['input'], ...$first['versions'], 'idempotency_key' => (string) Str::uuid()];
        $losingCommand = [...$second['input'], ...$second['versions'], 'idempotency_key' => (string) Str::uuid()];
        $primary = DB::connection();
        $original = DB::getDefaultConnection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_repair_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $other->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table('condition_events')->count());
            DB::setDefaultConnection($other->getName());
            $service->repair($winner, $f['occurrence'], $winningCommand);
            $currentLoan = (string) $other->table('equipment_loans')->where('id', $f['loan'])->soleValue('version');
            $currentPool = (string) $other->table('resources')->where('id', $f['pool'])->soleValue('version');
            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table('condition_events')->count());
            // Even with current review versions and other damaged units on hand,
            // only current reads can show this particular issue has already been fully resolved.
            $this->assertConflict(fn () => $service->repair($f['receiver'], $f['occurrence'], $losingCommand));
            $this->assertConflict(fn () => $service->repair($f['receiver'], $f['occurrence'],
                [...$losingCommand, 'expected_loan_version' => $currentLoan, 'expected_resource_version' => $currentPool]));
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($other->getName());
        }
        $this->assertDatabaseCount('condition_events', 1);
        $this->assertDatabaseCount('inventory_events', 3);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 2]);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $losingCommand['idempotency_key']]);
        $this->assertConflict(fn () => $service->previewClosure($f['receiver'], $f['occurrence'], []));
    }

    private function assertConflict(callable $action): void
    {
        try {
            $action();
            $this->fail('A resolved issue was credited twice or a damaged loan was closed.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }
}
