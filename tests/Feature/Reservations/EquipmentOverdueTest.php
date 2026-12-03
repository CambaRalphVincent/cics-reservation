<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Rooms;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentOverdueTest extends TestCase
{
    use RefreshDatabase;

    private const ABILITY = 'overdue.view-assigned';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_a_released_unit_is_overdue_only_after_its_exact_due_instant(): void
    {
        $f = Equipment::releasedForReturn();
        $this->actingAs($this->overdueViewer($f['pool']));
        $list = route('staff.equipment-overdue.index');
        $this->get(route('dashboard'))->assertOk()->assertSee($list);
        $this->get($list.'?cursor[]=invalid')->assertStatus(422);
        $this->get($list)->assertOk()->assertDontSee($f['reference']);

        // SQLite can retain whole seconds on older loans and fractional seconds on newer ones.
        foreach (['2026-11-27 03:15:00', '2026-11-27 03:15:00.123456'] as $storedDue) {
            DB::table('equipment_loans')->where('id', $f['loan'])->update(['due_at' => $storedDue]);
            $due = CarbonImmutable::parse($storedDue, 'UTC');
            $this->travelTo($due);
            $this->get($list)->assertOk()->assertDontSee($f['reference']);
            $this->travelTo($due->addMicrosecond());
            $this->get($list)->assertOk()->assertSee($f['reference'])->assertSeeText('Synthetic camera pool')
                ->assertSeeText('27 Nov 2026 11:15')->assertSeeText('Outstanding quantity · 3');
        }

        $this->post($list)->assertStatus(405);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
    }

    public function test_missing_observations_partial_returns_and_damaged_recovery_follow_the_physical_balance(): void
    {
        $f = Equipment::releasedForMissingReview();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:16', 'Asia/Manila'));
        $this->actingAs($this->overdueViewer($f['pool']));
        $list = route('staff.equipment-overdue.index');
        $service = app(EquipmentReservationService::class);
        $missing = Equipment::missingInput();
        $preview = $service->previewMissing($f['receiver'], $f['occurrence'], $missing);
        $service->observeMissing($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($preview));

        $this->get($list)->assertOk()->assertSee($f['reference'])->assertSeeText('Outstanding quantity · 3')
            ->assertSeeText('Reported missing (included in outstanding) · 1')
            ->assertDontSee($missing['evidence_ref'])->assertDontSee($f['requester']->name)->assertDontSee($f['requester']->email)
            ->assertDontSee($f['equipment_input']['purpose']);
        Equipment::recordReturn($f, 2, 0);
        $this->get($list)->assertOk()->assertSee($f['reference'])->assertSeeText('Outstanding quantity · 1');

        $issue = (string) DB::table('condition_issues')->where('loan_id', $f['loan'])->soleValue('id');
        $preview = $service->previewRecovery($f['receiver'], $f['occurrence'], Equipment::recoveryInput($issue, 0, 1));
        $service->recoverMissing($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($preview));

        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $this->assertDatabaseHas('condition_issues', ['loan_id' => $f['loan'], 'kind' => 'damaged']);
        $this->get($list)->assertOk()->assertDontSee($f['reference']);
    }

    public function test_a_linked_receipt_correction_adjusts_the_overdue_balance_once(): void
    {
        $f = Equipment::releasedForReturn();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:16', 'Asia/Manila'));
        $this->actingAs($this->overdueViewer($f['pool']));
        $list = route('staff.equipment-overdue.index');
        Equipment::recordReturn($f, 3, 0);
        $this->get($list)->assertOk()->assertDontSee($f['reference']);

        $time = now()->utc()->format('Y-m-d H:i:s.u');
        $receipt = DB::table('custody_receipts')->where('loan_id', $f['loan'])->sole();
        $command = DB::table('command_receipts')->insertGetId([
            'actor_id' => $f['receiver']->id, 'operation' => 'custody.correct', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'synthetic overcount'), 'result' => '{}', 'committed_at' => $time,
        ]);
        DB::table('custody_receipts')->insert([
            'loan_id' => $f['loan'], 'kind' => 'correction', 'corrects_id' => $receipt->id, 'good_delta' => -1,
            'damaged_delta' => 0, 'actor_id' => $f['receiver']->id, 'command_id' => $command,
            'observed_at' => $time, 'recorded_at' => $time, 'reason' => 'Private receipt overcount',
        ]);
        $this->get($list)->assertOk()->assertSee($f['reference'])->assertSeeText('Outstanding quantity · 1')
            ->assertDontSee('Private receipt overcount');
    }

    public function test_only_current_overdue_grants_for_the_specific_pool_expose_its_loans(): void
    {
        $f = Equipment::releasedForReturn();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:16', 'Asia/Manila'));
        $list = route('staff.equipment-overdue.index');
        $this->get($list)->assertRedirect(route('login'));
        $unverified = User::factory()->unverified()->create();
        Assignments::assign($unverified, $f['pool'], [self::ABILITY]);
        $this->actingAs($unverified)->get($list)->assertRedirect(route('verification.notice'));

        $this->actingAs($f['requester'])->get($list)->assertForbidden();
        $this->actingAs($f['receiver'])->get(route('dashboard'))->assertOk()->assertDontSee($list);
        $this->get($list)->assertForbidden();

        $otherPool = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Other camera pool', 'total_qty' => 1, 'unavailable_on_hand' => 0,
        ]);
        $viewer = $this->overdueViewer($otherPool);
        $this->actingAs($viewer)->get($list.'?resource_id='.$f['pool'])->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.equipment-returns.show', $f['occurrence']))->assertNotFound();

        Assignments::assign($viewer, $f['pool'], [self::ABILITY]);
        $this->get($list)->assertOk()->assertSee($f['reference']);
        DB::table('staff_scopes')->where('user_id', $viewer->id)->where('capability', self::ABILITY)
            ->where('resource_id', $f['pool'])->update(['active' => 0, 'revision' => 1]);
        $this->get($list)->assertOk()->assertDontSee($f['reference']);
        DB::table('staff_scopes')->where('user_id', $viewer->id)->where('capability', self::ABILITY)
            ->where('resource_id', $otherPool)->update(['active' => 0, 'revision' => 1]);
        $this->get($list)->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertDontSee($list);

        Assignments::assign($f['requester'], $f['pool'], [self::ABILITY]);
        $this->actingAs($f['requester'])->get($list)->assertOk()->assertSee($f['reference']);
        $f['requester']->revokePermissionTo(self::ABILITY);
        $this->get($list)->assertForbidden();
    }

    public function test_oldest_due_loans_come_first_and_equal_due_times_page_without_lost_or_repeated_loans(): void
    {
        $f = Equipment::make();
        $this->actingAs($this->overdueViewer($f['pool']));
        $start = '2026-11-27 02:15:00.000000';
        $due = '2026-11-27 03:15:00.000000';
        $earlierDue = '2026-11-27 02:45:00.000000';
        $references = [];
        for ($i = 0; $i < 21; $i++) {
            $end = $i === 20 ? $earlierDue : $due;
            $reference = (string) Str::uuid();
            [, $occurrence] = Rooms::storedGroup($f, [
                'public_reference' => $reference, 'resource_id' => $f['pool'], 'decision_state' => 'approved',
            ], ['starts_at' => $start, 'ends_at' => $end, 'state' => 'approved']);
            DB::table('equipment_loans')->insert([
                'occurrence_id' => $occurrence, 'released_qty' => 1, 'released_by' => $f['reviewer']->id,
                'released_at' => $start, 'due_at' => $end,
            ]);
            $references[] = $reference;
        }

        $this->travelTo(CarbonImmutable::parse('2026-11-27 12:00', 'Asia/Manila'));
        $page = $this->get(route('staff.equipment-overdue.index'))->assertOk();
        $firstPage = [$references[20], ...array_slice($references, 0, 19)];
        $page->assertSeeTextInOrder($firstPage)->assertDontSee($references[19]);
        $next = $page->viewData('records')->nextPageUrl();
        $this->assertNotNull($next);
        $page = $this->get($next)->assertOk()->assertSee($references[19]);
        foreach ($firstPage as $reference) {
            $page->assertDontSee($reference);
        }
        $this->assertNull($page->viewData('records')->nextPageUrl());
        $previous = $page->viewData('records')->previousPageUrl();
        $this->assertNotNull($previous);
        $this->get($previous)->assertOk()->assertSeeTextInOrder($firstPage)->assertDontSee($references[19]);
    }

    private function overdueViewer(string $pool): User
    {
        $user = User::factory()->create(['name' => 'Synthetic overdue list viewer']);
        Assignments::assign($user, $pool, [self::ABILITY]);

        return $user;
    }
}
