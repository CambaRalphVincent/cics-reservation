<?php

namespace Tests\Feature\Database;

use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentReceiptCorrectionTransactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_repeated_corrections_use_the_net_good_count_and_preserve_the_original_and_damage_records(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        $actor = $f['receiver'];
        Assignments::assign($actor, $f['pool'], ['equipment.correct-assigned']);
        $service = app(EquipmentReservationService::class);
        $occurrence = $f['occurrence'];
        $original = (array) DB::table('custody_receipts')->where('loan_id', $f['loan'])->sole();
        $damage = (array) DB::table('condition_issues')->where('id', $f['issue'])->sole();
        $inventory = (array) DB::table('inventory_events')->where('receipt_id', $original['id'])->sole();
        $input = $this->input($original['id'], 1);
        $preview = $service->previewReceiptCorrection($actor, $occurrence, $input);
        $first = Equipment::reviewedCustodyCommand($preview);
        $stale = Equipment::reviewedCustodyCommand($service->previewReceiptCorrection($actor, $occurrence, [...$input, 'corrected_good_qty' => '0']));
        $result = $service->correctReceipt($actor, $occurrence, $first);
        $this->assertFalse($result['replayed']);
        $this->assertFalse($result['reopened']);
        $this->assertSame(2, $result['good_before']);
        $this->assertSame(1, $result['corrected_good_qty']);
        $this->assertSame(0, $result['outstanding_before']);
        $this->assertSame(1, $result['outstanding_after']);

        $replay = $service->correctReceipt($actor, $occurrence, $first);
        $this->assertEquals([...$result, 'replayed' => true], $replay);
        $this->assertRejected(fn () => $service->correctReceipt($actor, $occurrence, [...$first, 'reason' => 'A different recount.']), 409);
        $this->assertRejected(fn () => $service->correctReceipt($actor, $occurrence, $stale), 409);
        $this->assertDatabaseCount('custody_receipts', 2);
        foreach (['1', '2', '3'] as $tooMany) {
            $this->assertRejected(fn () => $service->previewReceiptCorrection($actor, $occurrence, [...$input, 'corrected_good_qty' => $tooMany]), 409);
        }

        $command = DB::table('command_receipts')->where('actor_id', $actor->id)->where('operation', 'custody.correct')
            ->where('idempotency_key', $first['idempotency_key'])->sole();
        $this->assertSame($input['evidence_ref'], json_decode($command->result, true, 512, JSON_THROW_ON_ERROR)['evidence_ref']);
        $correction = DB::table('custody_receipts')->where('command_id', $command->id)->sole();
        $this->assertDatabaseHas('custody_receipts', ['id' => $correction->id, 'loan_id' => $f['loan'], 'actor_id' => $actor->id,
            'kind' => 'correction', 'corrects_id' => $original['id'], 'good_delta' => -1, 'damaged_delta' => 0, 'reason' => $input['reason']]);
        $audit = DB::table('audit_events')->where('subject_id', $f['group'])->where('event_type', 'equipment.receipt-corrected')->sole();
        $this->assertEquals($actor->id, $audit->actor_id);
        $this->assertSame($input['reason'], $audit->reason);
        $after = json_decode($audit->after, true, 512, JSON_THROW_ON_ERROR);
        $this->assertEquals($original['id'], $after['receipt_id']);
        $this->assertEquals($correction->id, $after['correction_receipt_id']);
        $this->assertStringNotContainsString($input['evidence_ref'], $audit->after);
        $this->assertArrayNotHasKey('evidence_ref', $replay);

        $preview = $service->previewReceiptCorrection($actor, $occurrence, [...$input, 'corrected_good_qty' => '0']);
        $second = $service->correctReceipt($actor, $occurrence, Equipment::reviewedCustodyCommand($preview));
        $this->assertSame(1, $second['good_before']);
        $this->assertSame(0, $second['corrected_good_qty']);
        $this->assertSame(-1, $second['good_delta']);
        $this->assertSame(2, $second['outstanding_after']);
        $this->assertSame(2, DB::table('custody_receipts')->where('corrects_id', $original['id'])->where('good_delta', -1)->count());
        $this->assertDatabaseHas('custody_receipts', $original);
        $this->assertDatabaseHas('condition_issues', $damage);
        $this->assertDatabaseHas('inventory_events', $inventory);
        $this->assertDatabaseCount('inventory_events', 1);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 1]);
    }

    public function test_recovery_receipts_adjustment_rows_and_receipts_from_another_loan_are_ineligible(): void
    {
        $f = Equipment::releasedForMissingReview();
        $actor = $f['receiver'];
        Assignments::assign($actor, $f['pool'], ['equipment.correct-assigned']);
        $service = app(EquipmentReservationService::class);
        $occurrence = $f['occurrence'];
        $flag = $service->previewMissing($actor, $occurrence, Equipment::missingInput());
        $service->observeMissing($actor, $occurrence, Equipment::reviewedCustodyCommand($flag));
        $issue = (string) DB::table('condition_issues')->where('loan_id', $f['loan'])->soleValue('id');
        $recovery = $service->previewRecovery($actor, $occurrence, Equipment::recoveryInput($issue));
        $service->recoverMissing($actor, $occurrence, Equipment::reviewedCustodyCommand($recovery));
        $recovered = DB::table('equipment_missing_recoveries')->where('issue_id', $issue)->soleValue('receipt_id');
        $this->assertRejected(fn () => $service->previewReceiptCorrection($actor, $occurrence, $this->input($recovered, 0)), 404);

        Equipment::recordReturn($f, 2, 0);
        $original = DB::table('custody_receipts')->where('loan_id', $f['loan'])->where('id', '<>', $recovered)->soleValue('id');
        $input = $this->input($original, 1);
        [, $otherOccurrence] = Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'decision_state' => 'approved'], ['state' => 'approved']);
        DB::table('equipment_loans')->insert(['occurrence_id' => $otherOccurrence, 'released_qty' => 1,
            'released_by' => $f['custodian']->id, 'released_at' => '2026-11-20 01:00:00', 'due_at' => '2026-11-20 02:00:00']);
        $this->assertRejected(fn () => $service->previewReceiptCorrection($actor, $otherOccurrence, $input), 404);
        $preview = $service->previewReceiptCorrection($actor, $occurrence, $input);
        $cmd = Equipment::reviewedCustodyCommand($preview);
        $otherVersion = (string) DB::table('equipment_loans')->where('occurrence_id', $otherOccurrence)->soleValue('version');
        $this->assertRejected(fn () => $service->correctReceipt($actor, $otherOccurrence, [...$cmd, 'expected_loan_version' => $otherVersion]), 404);
        $service->correctReceipt($actor, $occurrence, $cmd);
        $adjustment = DB::table('custody_receipts')->where('corrects_id', $original)->soleValue('id');
        $this->assertRejected(fn () => $service->previewReceiptCorrection($actor, $occurrence, $this->input($adjustment, 0)), 404);
        $this->assertDatabaseCount('equipment_missing_recoveries', 1);
        $this->assertDatabaseCount('custody_receipts', 3);
    }

    public function test_late_failure_rolls_back_the_reopening_ledger_and_command_and_allows_retry(): void
    {
        $f = Equipment::releasedForReturn();
        $actor = $f['receiver'];
        Assignments::assign($actor, $f['pool'], ['equipment.correct-assigned', 'equipment.close-assigned']);
        Equipment::recordReturn($f, 3, 0);
        $occurrence = $f['occurrence'];
        $service = app(EquipmentReservationService::class);
        $close = $service->previewClosure($actor, $occurrence, []);
        $service->closeLoan($actor, $occurrence, Equipment::reviewedCustodyCommand($close));
        $closed = (array) DB::table('equipment_loans')->where('id', $f['loan'])->sole();
        $original = (array) DB::table('custody_receipts')->where('loan_id', $f['loan'])->sole();
        $closure = (array) DB::table('audit_events')->where('event_type', 'equipment.loan-closed')->sole();
        $cmd = Equipment::reviewedCustodyCommand($service->previewReceiptCorrection($actor, $occurrence, $this->input($original['id'], 2)));
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $armed = false;
                throw new RuntimeException('Injected receipt correction audit failure.');
            }
        });
        try {
            $service->correctReceipt($actor, $occurrence, $cmd);
            $this->fail('A correction survived an audit failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected receipt correction audit failure.', $error->getMessage());
        }
        $this->assertFalse($armed);
        $this->assertDatabaseHas('equipment_loans', $closed);
        $this->assertDatabaseHas('custody_receipts', $original);
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $cmd['idempotency_key']]);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.receipt-corrected']);
        $result = $service->correctReceipt($actor, $occurrence, $cmd);
        $this->assertTrue($result['reopened']);
        $this->assertFalse($result['replayed']);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null, 'closed_by' => null]);
        $this->assertEquals($closure, (array) DB::table('audit_events')->where('id', $closure['id'])->sole());
        $this->assertDatabaseCount('custody_receipts', 2);
    }

    private function input(int|string $receipt, int $newGood): array
    {
        return ['receipt_id' => (string) $receipt, 'corrected_good_qty' => (string) $newGood,
            'reason' => 'The physical recount found fewer good units.', 'evidence_ref' => 'STAFF-RECOUNT-42'];
    }

    private function assertRejected(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('The service accepted an ineligible correction.');
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
