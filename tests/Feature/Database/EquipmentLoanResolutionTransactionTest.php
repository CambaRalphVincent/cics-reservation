<?php

namespace Tests\Feature\Database;

use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentLoanResolutionTransactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_partial_verified_restoration_credits_only_the_inspected_units_then_closes_exactly_once(): void
    {
        $f = Equipment::damagedForInspection();
        $service = app(EquipmentReservationService::class);
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $availability = fn () => $service->availability($f['requester'], [...$f['window'], 'pickup_time' => '14:00', 'due_time' => '15:00'])['available_qty'];
        $this->assertEquals(3, $availability());
        $this->assertConflict(fn () => $service->previewClosure($actor, $occurrence, []));

        $first = $this->repairCommand($f, 'inspection');
        $result = $service->repair($actor, $occurrence, $first);
        $this->assertSame(1, $result['restored_qty']);
        $this->assertSame(1, $result['remaining_issue_qty']);
        $this->assertSame(1, $result['unavailable_after']);
        $this->assertEquals(4, $availability());
        $event = DB::table('condition_events')->sole();
        $this->assertDatabaseHas('condition_events', ['id' => $event->id, 'issue_id' => $f['issue'], 'action' => 'inspection',
            'actor_id' => $actor->id, 'resolved_delta' => 1, 'recorded_at' => $result['recorded_at'],
            'reason' => $first['reason'], 'evidence_ref' => $first['evidence_ref']]);
        $commandId = DB::table('command_receipts')->where('idempotency_key', $first['idempotency_key'])
            ->where('operation', 'custody.resolve-damage')->soleValue('id');
        $this->assertDatabaseHas('inventory_events', ['condition_event_id' => $event->id, 'command_id' => $commandId, 'receipt_id' => null,
            'resource_id' => $f['pool'], 'unavailable_delta' => -1, 'total_delta' => 0, 'actor_id' => $actor->id]);
        $this->assertConflict(fn () => $service->previewClosure($actor, $occurrence, []));
        $this->assertConflict(fn () => $service->repair($actor, $occurrence, [...$first, 'reason' => 'Different evidence.']));

        $second = $this->repairCommand($f, 'repair');
        $service->repair($actor, $occurrence, $second);
        $this->assertEquals(5, $availability());
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 0]);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $closure = $this->command($service->previewClosure($actor, $occurrence, []));
        $closed = $service->closeLoan($actor, $occurrence, $closure);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_by' => $actor->id, 'closed_at' => $closed['closed_at']]);
        $this->assertTrue($service->closeLoan($actor, $occurrence, $closure)['replayed']);
        $replay = $service->repair($actor, $occurrence, $first);
        $this->assertEquals([...$result, 'replayed' => true], $replay);
        $this->assertConflict(fn () => $service->closeLoan($actor, $occurrence, [...$closure, 'idempotency_key' => (string) Str::uuid()]));
        $this->assertDatabaseCount('condition_events', 2);
        $this->assertDatabaseCount('inventory_events', 3);
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseHas('custody_receipts', ['loan_id' => $f['loan'], 'good_delta' => 1, 'damaged_delta' => 2]);
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved']);
        $this->assertSame(2, DB::table('audit_events')->where('event_type', 'equipment.damage-resolved')->count());
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.loan-closed')->count());
    }

    public function test_stock_can_only_be_restored_for_a_linked_issue_with_sufficient_unavailable_units(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        $service = app(EquipmentReservationService::class);
        $command = $this->repairCommand($f);
        $unrelated = DB::table('condition_issues')->insertGetId([
            'resource_id' => $f['pool'], 'kind' => 'damaged', 'opened_qty' => 1,
            'opened_by' => $f['receiver']->id, 'opened_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);
        $this->assertRejected(fn () => $service->repair($f['receiver'], $f['occurrence'],
            [...$command, 'issue_id' => (string) $unrelated]), 404);
        // An inconsistent legacy stock balance must not be made negative.
        DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 0]);
        $this->assertConflict(fn () => $service->repair($f['receiver'], $f['occurrence'], $command));
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseCount('inventory_events', 1);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
    }

    public function test_outstanding_units_and_an_unresolved_missing_issue_independently_block_closure(): void
    {
        $f = Equipment::releasedForReturn();
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.close-assigned']);
        $service = app(EquipmentReservationService::class);
        Equipment::recordReturn($f, 2, 0);
        $this->assertConflict(fn () => $service->previewClosure($f['receiver'], $f['occurrence'], []));
        Equipment::recordReturn($f, 1, 0);
        $ready = $this->command($service->previewClosure($f['receiver'], $f['occurrence'], []));
        DB::table('condition_issues')->insert(['resource_id' => $f['pool'], 'loan_id' => $f['loan'], 'kind' => 'missing',
            'opened_qty' => 1, 'opened_by' => $f['receiver']->id, 'opened_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
        $this->assertConflict(fn () => $service->closeLoan($f['receiver'], $f['occurrence'], $ready));
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $ready['idempotency_key']]);
    }

    public function test_an_older_damaged_receipt_without_a_matching_issue_prevents_explicit_closure(): void
    {
        $f = Equipment::releasedForReturn();
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.close-assigned']);
        Equipment::recordReturn($f, 2, 0);
        // Reproduce an earlier partial receipt from before damage tracking.
        DB::table('custody_receipts')->where('loan_id', $f['loan'])->update(['good_delta' => 1, 'damaged_delta' => 1]);
        Equipment::recordReturn($f, 1, 0);
        $this->assertDatabaseHas('notification_outbox', ['occurrence_id' => $f['occurrence'], 'kind' => 'equipment.final-receipt-review-needed']);
        $this->assertConflict(fn () => app(EquipmentReservationService::class)->previewClosure($f['receiver'], $f['occurrence'], []));
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
    }

    public function test_a_borrower_with_every_capability_cannot_repair_or_close_their_own_loan(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        Assignments::assign($f['requester'], $f['pool'], [
            'reservation.view-assigned', 'equipment.condition-assigned', 'equipment.reconcile-assigned', 'equipment.close-assigned',
        ]);
        $service = app(EquipmentReservationService::class);
        $repair = $this->repairCommand($f);
        $this->assertRejected(fn () => $service->repair($f['requester'], $f['occurrence'], $repair), 403);
        $this->assertDatabaseCount('condition_events', 0);
        $service->repair($f['receiver'], $f['occurrence'], $repair);
        $close = $this->command($service->previewClosure($f['receiver'], $f['occurrence'], []));
        $this->assertRejected(fn () => $service->closeLoan($f['requester'], $f['occurrence'], $close), 403);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_by' => null, 'closed_at' => null]);
    }

    public function test_both_reviewed_assignments_and_pool_and_loan_revisions_are_checked_before_writing(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        $service = app(EquipmentReservationService::class);
        $repair = $this->repairCommand($f);
        foreach (['expected_scope_revision', 'expected_reconcile_revision', 'expected_resource_version', 'expected_loan_version'] as $field) {
            $this->assertConflict(fn () => $service->repair($f['receiver'], $f['occurrence'], [...$repair, $field => '90']));
        }
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $repair['idempotency_key']]);
        $service->repair($f['receiver'], $f['occurrence'], $repair);
        $closure = $this->command($service->previewClosure($f['receiver'], $f['occurrence'], []));
        foreach (['expected_scope_revision', 'expected_resource_version', 'expected_loan_version'] as $field) {
            $this->assertConflict(fn () => $service->closeLoan($f['receiver'], $f['occurrence'], [...$closure, $field => '90']));
        }
        $f['receiver']->revokePermissionTo('equipment.close-assigned');
        $this->assertRejected(fn () => $service->closeLoan($f['receiver'], $f['occurrence'], $closure), 404);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_by' => null]);
    }

    public function test_a_late_failure_rolls_back_repair_and_closure_and_the_same_confirmation_can_retry(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $service = app(EquipmentReservationService::class);
        $repair = $this->repairCommand($f);
        $this->assertAuditWriteRollsBack($f, fn () => $service->repair($actor, $occurrence, $repair));
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseCount('inventory_events', 1);
        $this->assertFalse($service->repair($actor, $occurrence, $repair)['replayed']);
        $closure = $this->command($service->previewClosure($actor, $occurrence, []));
        $this->assertAuditWriteRollsBack($f, fn () => $service->closeLoan($actor, $occurrence, $closure));
        $this->assertFalse($service->closeLoan($actor, $occurrence, $closure)['replayed']);
    }

    private function assertAuditWriteRollsBack(array $f, callable $action): void
    {
        $before = Bookings::state();
        $loan = (array) DB::table('equipment_loans')->where('id', $f['loan'])->sole();
        $pool = (array) DB::table('resources')->where('id', $f['pool'])->sole();
        $inject = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$inject): void {
            if ($inject && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $inject = false;
                throw new RuntimeException('Synthetic resolution audit failure.');
            }
        });
        try {
            $action();
            $this->fail('The custody operation survived an injected audit failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic resolution audit failure.', $exception->getMessage());
        }
        $this->assertFalse($inject);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseHas('equipment_loans', $loan);
        $this->assertDatabaseHas('resources', $pool);
    }

    private function repairCommand(array $f, string $action = 'repair'): array
    {
        $preview = app(EquipmentReservationService::class)->previewRepair($f['receiver'], $f['occurrence'], [
            'issue_id' => $f['issue'], 'quantity' => '1', 'action' => $action,
            'reason' => 'The camera passed the functional inspection.', 'evidence_ref' => 'Synthetic service ticket 35',
        ]);

        return $this->command($preview);
    }

    private function command(array $preview): array
    {
        return [...$preview['input'], ...$preview['versions'], 'idempotency_key' => (string) Str::uuid()];
    }

    private function assertConflict(callable $action): void
    {
        $this->assertRejected($action, 409);
    }

    private function assertRejected(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('An invalid custody operation succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
