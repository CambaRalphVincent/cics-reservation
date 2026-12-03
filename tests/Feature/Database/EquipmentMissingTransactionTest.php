<?php

namespace Tests\Feature\Database;

use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentMissingTransactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_missing_units_stay_outstanding_until_linked_physical_recovery_and_explicit_closure(): void
    {
        $f = Equipment::releasedForMissingReview();
        $service = app(EquipmentReservationService::class);
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        Assignments::assign($actor, $f['pool'], ['equipment.reconcile-assigned', 'equipment.close-assigned']);
        $availability = fn () => $service->availability($f['requester'],
            [...$f['window'], 'pickup_time' => '14:00', 'due_time' => '15:00'])['available_qty'];

        // The observation is valid before the scheduled due time.
        $this->assertEquals(2, $availability());
        $flag = Equipment::reviewedCustodyCommand($service->previewMissing($actor, $occurrence, Equipment::missingInput(2)));
        $service->observeMissing($actor, $occurrence, $flag);
        $this->assertTrue($service->observeMissing($actor, $occurrence, $flag)['replayed']);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseCount('inventory_events', 0);
        $this->assertDatabaseCount('condition_issues', 1);
        $this->assertEquals(2, $availability());
        $issue = DB::table('condition_issues')->sole();
        $this->assertDatabaseHas('condition_issues', ['id' => $issue->id, 'loan_id' => $f['loan'],
            'kind' => 'missing', 'opened_qty' => 2, 'opened_by' => $actor->id, 'receipt_id' => null,
            'evidence_ref' => $flag['evidence_ref']]);
        $this->assertRejected(fn () => $service->observeMissing($actor, $occurrence, [...$flag, 'quantity' => '1']), 409);
        $this->assertRejected(fn () => $service->previewMissing($actor, $occurrence, Equipment::missingInput(2)), 409);
        $this->assertRejected(fn () => Equipment::recordReturn($f, 2, 0), 409);
        Equipment::recordReturn($f, 1, 0);
        $this->assertEquals(3, $availability());
        $this->assertRejected(fn () => $service->previewClosure($actor, $occurrence, []), 409);

        $input = Equipment::recoveryInput((string) $issue->id);
        $good = Equipment::reviewedCustodyCommand($service->previewRecovery($actor, $occurrence, $input));
        $service->recoverMissing($actor, $occurrence, $good);
        $this->assertTrue($service->recoverMissing($actor, $occurrence, $good)['replayed']);
        $this->assertEquals(4, $availability());
        $this->assertRejected(fn () => $service->previewRecovery($actor, $occurrence, [...$input, 'good_qty' => '2']), 409);
        $this->assertRejected(fn () => Equipment::recordReturn($f, 1, 0), 409);

        $damaged = Equipment::reviewedCustodyCommand($service->previewRecovery($actor, $occurrence,
            Equipment::recoveryInput((string) $issue->id, 0, 1)));
        $service->recoverMissing($actor, $occurrence, $damaged);
        $this->assertDatabaseCount('custody_receipts', 3);
        $this->assertDatabaseCount('equipment_missing_recoveries', 2);
        $this->assertDatabaseCount('inventory_events', 1);
        $damagedReceipt = DB::table('custody_receipts')->where('loan_id', $f['loan'])->where('damaged_delta', 1)->sole();
        $this->assertDatabaseHas('equipment_missing_recoveries', ['receipt_id' => $damagedReceipt->id, 'issue_id' => $issue->id,
            'loan_id' => $f['loan'], 'evidence_ref' => $damaged['evidence_ref']]);
        $damage = DB::table('condition_issues')->where('receipt_id', $damagedReceipt->id)->sole();
        $this->assertSame('damaged', $damage->kind);
        $this->assertEquals(4, $availability());
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 1]);
        $this->assertRejected(fn () => $service->previewClosure($actor, $occurrence, []), 409);
        $repair = $service->previewRepair($actor, $occurrence, ['issue_id' => (string) $damage->id, 'quantity' => '1',
            'action' => 'repair', 'reason' => 'Repaired and tested the camera.', 'evidence_ref' => 'Workshop 118']);
        $service->repair($actor, $occurrence, Equipment::reviewedCustodyCommand($repair));
        $this->assertEquals(5, $availability());
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $close = Equipment::reviewedCustodyCommand($service->previewClosure($actor, $occurrence, []));
        $closed = $service->closeLoan($actor, $occurrence, $close);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => $closed['closed_at']]);
        $this->assertRejected(fn () => $service->previewMissing($actor, $occurrence, Equipment::missingInput()), 409);
        $this->assertRejected(fn () => $service->previewRecovery($actor, $occurrence, $input), 409);
    }

    public function test_recovery_only_consumes_its_selected_issue_and_checks_current_review_versions(): void
    {
        $f = Equipment::releasedForMissingReview();
        $service = app(EquipmentReservationService::class);
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $first = Equipment::reviewedCustodyCommand($service->previewMissing($actor, $occurrence, Equipment::missingInput()));
        $second = Equipment::reviewedCustodyCommand($service->previewMissing($actor, $occurrence, Equipment::missingInput(2)));
        $service->observeMissing($actor, $occurrence, $first);
        $this->assertRejected(fn () => $service->observeMissing($actor, $occurrence, $second), 409);
        $firstId = (string) DB::table('condition_issues')->soleValue('id');
        $service->observeMissing($actor, $occurrence,
            Equipment::reviewedCustodyCommand($service->previewMissing($actor, $occurrence, Equipment::missingInput(2))));
        $secondId = (string) DB::table('condition_issues')->where('id', '<>', $firstId)->soleValue('id');
        $this->assertRejected(fn () => $service->previewRecovery($actor, $occurrence, Equipment::recoveryInput($firstId, 2)), 409);

        $recovery = Equipment::reviewedCustodyCommand($service->previewRecovery($actor, $occurrence, Equipment::recoveryInput($firstId)));
        foreach (['expected_scope_revision', 'expected_condition_revision', 'expected_loan_version', 'expected_resource_version'] as $field) {
            $this->assertRejected(fn () => $service->recoverMissing($actor, $occurrence, [...$recovery, $field => '99']), 409);
        }
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);
        $service->recoverMissing($actor, $occurrence, $recovery);
        $this->assertRejected(fn () => $service->previewRecovery($actor, $occurrence, Equipment::recoveryInput($firstId)), 409);
        $service->recoverMissing($actor, $occurrence,
            Equipment::reviewedCustodyCommand($service->previewRecovery($actor, $occurrence, Equipment::recoveryInput($secondId, 2))));
        $secondReceipt = DB::table('equipment_missing_recoveries')->where('issue_id', $secondId)->soleValue('receipt_id');
        $this->assertDatabaseHas('custody_receipts', ['id' => $secondReceipt, 'loan_id' => $f['loan'], 'good_delta' => 2, 'damaged_delta' => 0]);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
    }

    public function test_recovery_is_bound_to_its_own_loan_issue_and_cannot_predate_its_observation(): void
    {
        $f = Equipment::releasedForMissingReview();
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $service = app(EquipmentReservationService::class);
        $laterOccurrence = (string) DB::table('reservation_occurrences')->insertGetId([
            'group_id' => $f['group'], 'sequence' => 2, 'starts_at' => '2026-12-04 02:15:00',
            'ends_at' => '2026-12-04 03:15:00', 'state' => 'approved',
        ]);
        DB::table('equipment_loans')->insert([
            'occurrence_id' => $laterOccurrence, 'released_by' => $f['custodian']->id, 'released_qty' => 3,
            'released_at' => '2026-12-04 02:15:00', 'due_at' => '2026-12-04 03:15:00',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:30', 'Asia/Manila'));
        $flag = Equipment::reviewedCustodyCommand($service->previewMissing($actor, $occurrence, Equipment::missingInput()));
        $service->observeMissing($actor, $occurrence, $flag);
        $issue = (string) DB::table('condition_issues')->soleValue('id');
        $input = Equipment::recoveryInput($issue);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:25', 'Asia/Manila'));
        $this->assertRejected(fn () => $service->previewRecovery($actor, $occurrence, $input), 409);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:25', 'Asia/Manila'));
        $this->assertRejected(fn () => $service->previewRecovery($actor, $laterOccurrence, $input), 404);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);

        $cmd = Equipment::reviewedCustodyCommand($service->previewRecovery($actor, $occurrence, $input));
        $service->recoverMissing($actor, $occurrence, $cmd);
        $actor->revokePermissionTo('equipment.condition-assigned');
        $this->assertRejected(fn () => $service->recoverMissing($actor, $occurrence, $cmd), 404);
        $this->assertRejected(fn () => $service->observeMissing($actor, $occurrence, $flag), 404);
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseCount('equipment_missing_recoveries', 1);
    }

    public function test_late_audit_failure_rolls_back_the_missing_link_receipt_and_damage_and_the_command_can_retry(): void
    {
        $f = Equipment::releasedForMissingReview();
        $service = app(EquipmentReservationService::class);
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $flag = Equipment::reviewedCustodyCommand($service->previewMissing($actor, $occurrence, Equipment::missingInput()));
        $this->failAudit(fn () => $service->observeMissing($actor, $occurrence, $flag));
        $this->assertDatabaseCount('condition_issues', 0);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $flag['idempotency_key']]);
        $service->observeMissing($actor, $occurrence, $flag);
        $issue = (string) DB::table('condition_issues')->soleValue('id');
        $recovery = Equipment::reviewedCustodyCommand($service->previewRecovery($actor, $occurrence, Equipment::recoveryInput($issue, 0, 1)));
        $before = (array) DB::table('equipment_loans')->where('id', $f['loan'])->sole();
        $this->failAudit(fn () => $service->recoverMissing($actor, $occurrence, $recovery));
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);
        $this->assertDatabaseCount('condition_issues', 1);
        $this->assertDatabaseCount('inventory_events', 0);
        $this->assertDatabaseHas('equipment_loans', $before);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'unavailable_on_hand' => 0]);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $recovery['idempotency_key']]);
        $this->assertFalse($service->recoverMissing($actor, $occurrence, $recovery)['replayed']);
        $this->assertTrue($service->recoverMissing($actor, $occurrence, $recovery)['replayed']);
        $this->assertDatabaseCount('equipment_missing_recoveries', 1);
        $this->assertDatabaseCount('inventory_events', 1);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.missing-recovered')->count());
    }

    private function failAudit(callable $command): void
    {
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $armed = false;
                throw new RuntimeException('Injected missing-unit audit failure.');
            }
        });
        try {
            $command();
            $this->fail('The command survived an audit failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Injected missing-unit audit failure.', $exception->getMessage());
        }
        $this->assertFalse($armed);
    }

    private function assertRejected(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('The operation succeeded with inconsistent custody data.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
