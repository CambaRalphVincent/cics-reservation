<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use App\Services\EquipmentShelfReconciliation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentShelfTransactionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_shelf_recovery_only_restores_verified_withheld_units_and_preserves_damage_and_missing_loan_records(): void
    {
        $f = Equipment::releasedForMissingReview();
        $pool = $f['pool'];
        $receiver = $f['receiver'];
        $loans = app(EquipmentReservationService::class);
        $missing = $loans->previewMissing($receiver, $f['occurrence'], Equipment::missingInput());
        $loans->observeMissing($receiver, $f['occurrence'], Equipment::reviewedCustodyCommand($missing));
        Equipment::recordReturn($f, 0, 1);
        // The assigned staff member also has an outstanding loan here. A shelf count must preserve that obligation.
        $actor = $f['requester'];
        Assignments::assign($actor, $pool, ['reservation.view-assigned', 'equipment.reconcile-assigned']);
        $loan = (array) DB::table('equipment_loans')->where('id', $f['loan'])->sole();
        $receipt = (array) DB::table('custody_receipts')->where('loan_id', $f['loan'])->sole();
        $issues = DB::table('condition_issues')->where('loan_id', $f['loan'])->orderBy('id')->get();
        $this->assertEqualsCanonicalizing(['damaged', 'missing'], $issues->pluck('kind')->all());

        $service = app(EquipmentShelfReconciliation::class);
        $stock = $service->detail($actor, $pool)['stock'];
        $this->assertSame(2, $stock['outstanding_qty']);
        $this->assertSame(2, $stock['expected_qty']);
        $this->assertRejected(fn () => $service->preview($actor, $pool, [...$this->input(0), 'verified_recovery' => '1']), 422);
        $count = $this->input(0);
        $record = Equipment::reviewedCustodyCommand($service->preview($actor, $pool, $count));
        $result = $service->confirm($actor, $pool, $record);
        $this->assertSame(2, $result['shortage_after']);
        $this->assertFalse($result['replayed']);
        $this->assertTrue($service->confirm($actor, $pool, $record)['replayed']);
        $this->assertRejected(fn () => $service->confirm($actor, $pool, [...$record, 'evidence_ref' => 'Different count sheet']), 409);
        $this->assertRejected(fn () => $service->preview($actor, $pool, $this->input(0)), 409);
        $this->assertRejected(fn () => $service->preview($actor, $pool, $this->input(1)), 422);
        $recovery = ['verified_recovery' => '1', 'reason' => 'Located and inspected one usable camera.'];
        $this->assertRejected(fn () => $service->preview($actor, $pool, [...$this->input(3), ...$recovery]), 409);

        $restore = Equipment::reviewedCustodyCommand($service->preview($actor, $pool, [...$this->input(1), ...$recovery]));
        $service->confirm($actor, $pool, $restore);
        $this->assertDatabaseHas('equipment_shelf_counts', [
            'resource_id' => $pool, 'actor_id' => $actor->id, 'expected_qty' => 0, 'counted_qty' => 1,
            'verified_recovery' => 1, 'shortage_before' => 2, 'shortage_after' => 1,
        ]);
        $restored = $service->detail($actor, $pool)['stock'];
        $this->assertSame(1, $restored['expected_qty']);
        $this->assertSame(1, $restored['shortage_qty']);
        $this->assertSame(2, $restored['outstanding_qty']);
        $repeat = Equipment::reviewedCustodyCommand($service->preview($actor, $pool, [...$this->input(2), ...$recovery]));
        $service->confirm($actor, $pool, $repeat);
        $this->assertSame(0, $service->detail($actor, $pool)['stock']['shortage_qty']);
        $this->assertDatabaseHas('resources', ['id' => $pool, 'total_qty' => 5, 'unavailable_on_hand' => 1]);
        $this->assertDatabaseHas('equipment_loans', $loan);
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseHas('custody_receipts', $receipt);
        $this->assertEquals($issues, DB::table('condition_issues')->where('loan_id', $f['loan'])->orderBy('id')->get());
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseCount('equipment_shelf_counts', 3);

        DB::table('staff_scopes')->where('user_id', $actor->id)->where('resource_id', $pool)
            ->where('capability', 'equipment.reconcile-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->assertRejected(fn () => $service->confirm($actor, $pool, $record), 404);
    }

    public function test_stale_counts_require_a_new_preview_after_a_good_return_or_another_count(): void
    {
        $f = Equipment::releasedForReturn();
        $actor = $f['receiver'];
        $pool = $f['pool'];
        Assignments::assign($actor, $pool, ['equipment.reconcile-assigned']);
        $other = User::factory()->create();
        Assignments::assign($other, $pool, ['reservation.view-assigned', 'equipment.reconcile-assigned']);
        $service = app(EquipmentShelfReconciliation::class);
        $input = $this->input(1);
        $preview = $service->preview($actor, $pool, $input);
        $version = DB::table('resources')->where('id', $pool)->value('version');
        $this->assertSame(2, $preview['expected_qty']);
        Equipment::recordReturn($f, 1, 0);
        $this->assertSame($version, DB::table('resources')->where('id', $pool)->value('version'));
        $stale = Equipment::reviewedCustodyCommand($preview);
        $this->assertRejected(fn () => $service->confirm($actor, $pool, $stale), 409);
        $this->assertDatabaseCount('equipment_shelf_counts', 0);

        $fresh = $service->preview($actor, $pool, $input);
        $this->assertSame(3, $fresh['expected_qty']);
        $competing = Equipment::reviewedCustodyCommand($service->preview($other, $pool, $input));
        $service->confirm($actor, $pool, Equipment::reviewedCustodyCommand($fresh));
        $this->assertRejected(fn () => $service->confirm($other, $pool, $competing), 409);
        $this->assertDatabaseCount('equipment_shelf_counts', 1);
        $this->assertSame(2, $service->detail($other, $pool)['stock']['shortage_qty']);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $stale['idempotency_key']]);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $competing['idempotency_key']]);
    }

    public function test_an_audit_failure_rolls_back_all_count_writes_and_the_original_confirmation_can_be_retried(): void
    {
        $f = Equipment::make();
        $pool = $f['pool'];
        $actor = $f['reviewer'];
        Assignments::assign($actor, $pool, ['reservation.view-assigned', 'equipment.reconcile-assigned']);
        $service = app(EquipmentShelfReconciliation::class);
        $cmd = Equipment::reviewedCustodyCommand($service->preview($actor, $pool, $this->input(3)));
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $armed = false;
                throw new RuntimeException('Injected shelf audit failure.');
            }
        });
        try {
            $service->confirm($actor, $pool, $cmd);
            $this->fail('The shelf count survived an audit failure.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected shelf audit failure.', $error->getMessage());
        }
        $this->assertDatabaseCount('equipment_shelf_counts', 0);
        $this->assertDatabaseHas('resources', ['id' => $pool, 'total_qty' => 5, 'unavailable_on_hand' => 0, 'version' => 0]);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $cmd['idempotency_key']]);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.shelf-reconciled']);
        $this->assertSame(5, $service->detail($actor, $pool)['stock']['expected_qty']);
        $this->assertFalse($service->confirm($actor, $pool, $cmd)['replayed']);
        $this->assertDatabaseHas('resources', ['id' => $pool, 'total_qty' => 5, 'version' => 1]);
        $this->assertDatabaseCount('equipment_shelf_counts', 1);
        $this->assertSame(3, $service->detail($actor, $pool)['stock']['expected_qty']);
    }

    private function input(int $quantity): array
    {
        return ['counted_qty' => (string) $quantity, 'reason' => 'Desk staff counted usable cameras.', 'evidence_ref' => 'SHELF-COUNT-41'];
    }

    private function assertRejected(callable $attempt, int $status): void
    {
        try {
            $attempt();
            $this->fail('An invalid shelf reconciliation succeeded.');
        } catch (ValidationException $error) {
            $this->assertSame($status, $error->status);
        } catch (HttpExceptionInterface $error) {
            $this->assertSame($status, $error->getStatusCode());
        }
    }
}
