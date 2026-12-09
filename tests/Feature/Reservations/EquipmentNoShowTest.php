<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentNoShowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_an_explicit_no_show_releases_only_the_remaining_hold_and_shows_the_outcome_to_the_borrower(): void
    {
        $f = Equipment::approvedForNoShow();
        $this->atPickup('10:50:00');
        $service = app(EquipmentReservationService::class);
        $remaining = [...$f['window'], 'pickup_time' => '10:50'];
        $beforeRecord = [...$f['window'], 'due_time' => '10:50'];
        $this->assertEquals(2, $service->availability($f['requester'], $remaining)['available_qty']);
        $this->assertDatabaseCount('equipment_no_shows', 0);

        $queue = route('staff.equipment-no-shows.index');
        $show = route('staff.equipment-no-shows.show', $f['occurrence']);
        $this->actingAs($f['custodian'])->get(route('dashboard'))->assertOk()->assertSee($queue)
            ->assertDontSee(route('staff.equipment-releases.index'));
        $this->get($queue)->assertOk()->assertSee($f['reference'])->assertSee($show);
        $review = $this->get($show)->assertOk()->assertSee('name="reason"', false);
        $command = [...$review->viewData('form'), 'reason' => 'Borrower did not attend the pickup desk.'];
        $this->post(route('staff.equipment-no-shows.store', $f['occurrence']), $command)->assertRedirect($show);

        $outcome = DB::table('equipment_no_shows')->sole();
        $this->assertEquals($f['occurrence'], $outcome->occurrence_id);
        $this->assertEquals($f['custodian']->id, $outcome->recorded_by);
        $this->assertSame($command['reason'], $outcome->reason);
        $this->assertSame('2026-11-27 02:50:00', substr($outcome->recorded_at, 0, 19));
        $this->assertDatabaseHas('audit_events', ['subject_id' => $f['group'], 'subject_type' => 'reservation_group',
            'event_type' => 'equipment.no-show', 'actor_id' => $f['custodian']->id, 'reason' => $command['reason']]);
        $this->assertDatabaseHas('command_receipts', ['actor_id' => $f['custodian']->id,
            'operation' => 'custody.no-show', 'idempotency_key' => $command['idempotency_key']]);
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved']);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 0]);
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertEquals(5, $service->availability($f['requester'], $remaining)['available_qty']);
        $this->assertEquals(2, $service->availability($f['requester'], $beforeRecord)['available_qty']);
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertOk()->assertSeeText('Uncollected')->assertDontSee('name="reason"', false);
        Assignments::assign($f['custodian'], $f['pool'], [EquipmentDecisionAccess::RELEASE]);
        $this->get(route('staff.equipment-releases.index'))->assertOk()->assertDontSee($f['reference']);
        $owner = route('reservations.show', $f['group']);
        $this->get($owner)->assertNotFound();
        $this->actingAs($f['requester'])->get($owner)->assertOk()->assertSeeText('Uncollected')
            ->assertSeeText($command['reason'])->assertSeeText($f['custodian']->name)->assertSeeText('27 Nov 2026 10:50:00');

        // An earlier clock reading on another worker must not make this pickup cancellable again.
        $this->atPickup('10:14:59');
        $this->get($owner)->assertOk()->assertDontSee('Review cancellation');
        $this->post(route('reservations.cancel', $f['group']), ['expected_version' => '1',
            'reason' => 'Change of plan.', 'idempotency_key' => (string) Str::uuid()])->assertConflict();
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved']);
    }

    #[DataProvider('cutoffs')]
    public function test_pickup_review_opens_at_the_shared_cutoff(array $window, string $before, string $cutoff): void
    {
        $f = Equipment::approvedForNoShow($window);
        $queue = route('staff.equipment-no-shows.index');
        $show = route('staff.equipment-no-shows.show', $f['occurrence']);
        $store = route('staff.equipment-no-shows.store', $f['occurrence']);
        $this->actingAs($f['custodian']);
        $this->atPickup($before);
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertOk()->assertSeeText('Refresh pickup status')->assertDontSee('name="reason"', false);
        $this->post($store, Equipment::noShowCommand())->assertStatus(409);
        $this->assertDatabaseCount('equipment_no_shows', 0);

        $this->atPickup($cutoff);
        $localCutoff = CarbonImmutable::parse('2026-11-27 '.$cutoff, 'Asia/Manila');
        $this->get($queue)->assertOk()->assertSee($f['reference'])
            ->assertSeeText('Pickup window (Manila time)')->assertSeeText($localCutoff->format('g:i A'))
            ->assertSee('datetime="'.$localCutoff->toAtomString().'"', false)->assertSeeText('Pickup window closed');
        $this->get($show)->assertOk()->assertSee('datetime="'.$localCutoff->toAtomString().'"', false)
            ->assertSee('name="reason"', false)->assertDontSee('name="confirm_release"', false);
        $this->post($store, Equipment::noShowCommand())->assertRedirect($show);
        $this->assertDatabaseCount('equipment_no_shows', 1);
    }

    public static function cutoffs(): array
    {
        return [
            'thirty minute window' => [[], '10:44:59', '10:45:00'],
            'due time first' => [['due_time' => '10:20'], '10:19:59', '10:20:00'],
            'desk closing first' => [['pickup_time' => '16:50', 'due_date' => '2026-11-30', 'due_time' => '09:15'], '16:59:59', '17:00:00'],
        ];
    }

    public function test_unresolved_pickups_remain_actionable_after_the_due_date_and_retries_remain_scoped(): void
    {
        $f = Equipment::approvedForNoShow();
        $this->travelTo(CarbonImmutable::parse('2026-11-30 09:00', 'Asia/Manila'));
        $store = route('staff.equipment-no-shows.store', $f['occurrence']);
        $this->actingAs($f['custodian'])->get(route('staff.equipment-no-shows.index'))->assertOk()->assertSee($f['reference']);
        $command = Equipment::noShowCommand();
        $this->post($store, $command)->assertRedirect();
        $saved = Bookings::state();
        $row = (array) DB::table('equipment_no_shows')->sole();
        $this->post($store, $command)->assertRedirect();
        $this->post($store, [...$command, 'reason' => 'A different account of the pickup.'])->assertStatus(409);
        $this->post($store, Equipment::noShowCommand())->assertStatus(409);
        DB::table('staff_scopes')->where('user_id', $f['custodian']->id)->where('resource_id', $f['pool'])
            ->where('capability', EquipmentDecisionAccess::NO_SHOW)->update(['active' => 0, 'revision' => 1]);
        $this->post($store, $command)->assertNotFound();
        $this->assertSame($saved, Bookings::state());
        $this->assertSame($row, (array) DB::table('equipment_no_shows')->sole());
    }

    public function test_the_no_show_action_requires_the_exact_grant_pool_and_an_independent_verified_custodian(): void
    {
        $f = Equipment::approvedForRelease();
        $queue = route('staff.equipment-no-shows.index');
        $show = route('staff.equipment-no-shows.show', $f['occurrence']);
        $store = route('staff.equipment-no-shows.store', $f['occurrence']);
        $command = Equipment::noShowCommand();
        $before = Bookings::state();
        $this->atPickup('10:46');
        $this->get($queue)->assertRedirect(route('login'));
        $this->post($store, $command)->assertRedirect(route('login'));
        $this->actingAs($f['custodian'])->get($queue)->assertForbidden();
        $this->post($store, $command)->assertNotFound();

        $staff = User::factory()->unverified()->create();
        $other = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Other pool', 'total_qty' => 5, 'unavailable_on_hand' => 0]);
        Assignments::assign($staff, $other, ['reservation.view-assigned', EquipmentDecisionAccess::NO_SHOW]);
        $this->actingAs($staff)->post($store, $command)->assertRedirect(route('verification.notice'));
        $staff->markEmailAsVerified();
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertNotFound();
        $this->post($store, $command)->assertNotFound();
        Assignments::assign($staff, $f['pool'], [EquipmentDecisionAccess::NO_SHOW]);
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertNotFound();
        $staff->revokePermissionTo(EquipmentDecisionAccess::NO_SHOW);
        $this->post($store, $command)->assertNotFound();

        Assignments::assign($f['requester'], $f['pool'], ['reservation.view-assigned', EquipmentDecisionAccess::NO_SHOW]);
        $this->actingAs($f['requester'])->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertNotFound();
        $this->post($store, $command)->assertForbidden();
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_no_shows', 0);
    }

    public function test_no_show_authority_alone_cannot_disclose_private_details(): void
    {
        $f = Equipment::approvedForNoShow();
        $staff = User::factory()->create();
        Assignments::assign($staff, $f['pool'], [EquipmentDecisionAccess::NO_SHOW]);
        $this->atPickup('11:15');
        $store = route('staff.equipment-no-shows.store', $f['occurrence']);
        $this->actingAs($staff)->get(route('staff.equipment-no-shows.index'))->assertForbidden();
        $this->get(route('staff.equipment-no-shows.show', $f['occurrence']))->assertNotFound();
        $this->post($store, Equipment::noShowCommand(['reason' => "Desk\0closed"]))->assertStatus(422)
            ->assertDontSee($f['reference'])->assertDontSee($f['requester']->name);
        $this->post($store, Equipment::noShowCommand())->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('equipment_no_shows', ['recorded_by' => $staff->id, 'occurrence_id' => $f['occurrence']]);
    }

    public function test_blank_reasons_unknown_fields_and_stale_revisions_cannot_record_non_collection(): void
    {
        $f = Equipment::approvedForNoShow();
        $this->atPickup('10:45');
        $this->actingAs($f['custodian']);
        $store = route('staff.equipment-no-shows.store', $f['occurrence']);
        $before = Bookings::state();
        $this->post($store, Equipment::noShowCommand(['reason' => '   ']))->assertStatus(422);
        $this->post($store, Equipment::noShowCommand(['recorded_by' => (string) $f['requester']->id]))->assertStatus(422);
        foreach (['expected_version', 'expected_scope_revision', 'expected_resource_version'] as $field) {
            $this->post($store, Equipment::noShowCommand([$field => '9']))->assertStatus(409);
        }
        $this->post($store, Equipment::noShowCommand(['reason' => str_repeat('x', 1001)]))->assertStatus(422);
        $this->post($store, Equipment::noShowCommand())->assertStatus(429);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_no_shows', 0);
    }

    #[DataProvider('unapprovedStates')]
    public function test_only_an_approved_occurrence_can_be_marked_as_uncollected(string $decision): void
    {
        $f = Equipment::pendingDecision();
        if ($decision === 'rejected') {
            app(EquipmentReservationService::class)->decide($f['reviewer'], $f['group'], Equipment::decision('reject'));
        }
        Assignments::assign($f['reviewer'], $f['pool'], [EquipmentDecisionAccess::NO_SHOW]);
        $this->atPickup('11:15');
        $occurrence = DB::table('reservation_occurrences')->where('group_id', $f['group'])->sole();
        $version = DB::table('reservation_groups')->where('id', $f['group'])->value('version');
        $before = Bookings::state();
        $this->actingAs($f['reviewer'])->get(route('staff.equipment-no-shows.index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.equipment-no-shows.show', $occurrence->id))->assertNotFound();
        $denied = $this->post(route('staff.equipment-no-shows.store', $occurrence->id), Equipment::noShowCommand(['expected_version' => (string) $version]));
        $this->assertContains($denied->getStatusCode(), [404, 409]);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_no_shows', 0);
    }

    public static function unapprovedStates(): array
    {
        return [['pending'], ['rejected']];
    }

    public function test_release_and_no_show_cannot_both_be_reported_for_one_occurrence(): void
    {
        $f = Equipment::approvedForRelease();
        Assignments::assign($f['custodian'], $f['pool'], [EquipmentDecisionAccess::NO_SHOW]);
        $this->atPickup('10:44:59');
        $this->actingAs($f['custodian'])->post(route('staff.equipment-releases.store', $f['occurrence']), Equipment::releaseCommand())->assertRedirect();
        $this->atPickup('10:45:00');
        $this->get(route('staff.equipment-no-shows.index'))->assertOk()->assertDontSee($f['reference']);
        $this->post(route('staff.equipment-no-shows.store', $f['occurrence']), Equipment::noShowCommand())->assertConflict();
        $this->assertDatabaseCount('equipment_loans', 1);
        $this->assertDatabaseCount('equipment_no_shows', 0);
    }

    private function atPickup(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27 '.$time, 'Asia/Manila'));
    }
}
