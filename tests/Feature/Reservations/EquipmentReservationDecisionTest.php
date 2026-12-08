<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentReservationService;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentReservationDecisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_equipment_queue_search_preserves_status_and_search_across_pages_and_excludes_other_resources(): void
    {
        $f = Equipment::make();
        $f['requester']->update(['name' => 'Casey Santos']);
        Assignments::assign($f['reviewer'], $f['pool']);
        Assignments::assign($f['reviewer'], $f['room']);
        DB::table('resources')->where('id', $f['room'])->update(['label' => 'Camera workshop room']);
        $otherPool = DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Camera spares', 'total_qty' => 4, 'unavailable_on_hand' => 0,
        ]);

        $microphones = DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Microphones', 'total_qty' => 4, 'unavailable_on_hand' => 0,
        ]);
        Assignments::assign($f['reviewer'], (string) $microphones);
        $references = [];
        for ($i = 0; $i < 21; $i++) {
            $reference = (string) Str::uuid();
            Bookings::storedGroup($f, [
                'resource_id' => $f['pool'], 'public_reference' => $reference, 'decision_state' => 'approved',
            ], ['state' => 'approved']);
            $references[] = $reference;
        }
        foreach ([$otherPool, $f['room'], $microphones] as $resource) {
            Bookings::storedGroup($f, ['resource_id' => $resource, 'decision_state' => 'approved'], ['state' => 'approved']);
        }
        $filters = ['q' => 'AmErA', 'state' => 'approved'];
        $first = $this->actingAs($f['reviewer'])->get(route('staff.equipment-decisions.index', $filters))->assertOk()
            ->assertSeeTextInOrder(array_slice($references, 0, 20))->assertDontSeeText($references[20]);
        $next = $first->viewData('requests')->nextPageUrl();
        $this->assertNotNull($next);
        $first->assertSee($next);
        parse_str(parse_url($next, PHP_URL_QUERY), $nextQuery);
        $this->assertSame($filters['q'], $nextQuery['q'] ?? null);
        $this->assertSame($filters['state'], $nextQuery['state'] ?? null);

        $this->get($next)->assertOk()->assertSeeText($references[20])->assertDontSeeText($references[0])
            ->assertViewHas('requests', fn ($rows) => $rows->pluck('public_reference')->all() === [$references[20]]);
    }

    public function test_assigned_staff_can_approve_the_existing_quantity_after_filing_closes(): void
    {
        $f = Equipment::pendingDecision();
        $group = DB::table('reservation_groups')->where('id', $f['group']);
        $saved = $group->firstOrFail();
        $occurrence = DB::table('reservation_occurrences')->where('group_id', $f['group'])->sole();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:14:59', 'Asia/Manila'));
        $this->assertEquals(2, $this->available($f));
        $this->actingAs($f['reviewer'])->get(route('dashboard'))->assertOk()->assertSee(route('staff.equipment-decisions.index'));
        $this->get(route('staff.equipment-decisions.index'))->assertOk()->assertSee($f['reference']);
        $review = $this->get(route('staff.equipment-decisions.show', $f['group']))
            ->assertOk()->assertSee($f['equipment_input']['purpose'])->assertSee('name="expected_resource_version"', false);
        $form = $review->viewData('form');
        $this->post(route('staff.equipment-decisions.update', $f['group']), [...$form, 'decision' => 'approve', 'paper_reviewed' => '1'])
            ->assertRedirect();

        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'version' => 1, 'decision_state' => 'approved', 'requested_qty' => 3]);
        $this->assertDatabaseHas('reservation_occurrences', ['id' => $occurrence->id, 'state' => 'approved',
            'starts_at' => $occurrence->starts_at, 'ends_at' => $occurrence->ends_at]);
        $this->assertSame($saved->snapshots, $group->value('snapshots'));
        $this->assertEquals(2, $this->available($f));
        $this->assertEquals(5, $this->available($f, ['pickup_time' => '11:15', 'due_time' => '12:15']));
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseCount('room_claims', 0);
        $event = DB::table('audit_events')->where('event_type', 'reservation.approved')->sole();
        $this->assertEquals($f['reviewer']->id, $event->actor_id);
        $this->assertTrue(json_decode($event->after, true, 512, JSON_THROW_ON_ERROR)['paper_reviewed']);
        $this->assertDatabaseHas('notification_outbox', ['group_id' => $f['group'], 'audit_event_id' => $event->id,
            'recipient_id' => $f['requester']->id, 'kind' => 'reservation.approved', 'delivery_state' => 'pending']);
        $this->assertDatabaseHas('command_receipts', ['actor_id' => $f['reviewer']->id, 'idempotency_key' => $form['idempotency_key']]);
        $this->get(route('staff.equipment-decisions.index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.equipment-decisions.index', ['state' => 'approved']))->assertOk()->assertSee($f['reference']);
        $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSee('Approved')->assertSee($f['reviewer']->name)->assertSee(route('reservations.letter', $f['group']));
        $this->get(route('reservations.letter', $f['group']))->assertOk()->assertSee('Equipment borrowing request')->assertSee($f['reference']);
    }

    public function test_rejection_without_paper_releases_only_the_target_hold_and_displays_the_reason(): void
    {
        $f = Equipment::pendingDecision();
        $other = app(EquipmentReservationService::class)->submit($f['requester'], Equipment::command($f, ['requested_qty' => '2']));
        $this->assertEquals(0, $this->available($f));
        $command = Equipment::decision('reject', ['reason' => 'The adviser signature is missing from the paper request.']);
        $this->actingAs($f['reviewer'])->post(route('staff.equipment-decisions.update', $f['group']), $command)->assertRedirect();
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'rejected', 'version' => 1]);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $f['group'], 'state' => 'rejected']);
        $this->assertDatabaseHas('reservation_groups', ['id' => $other['group_id'], 'decision_state' => 'pending', 'version' => 0]);
        $this->assertEquals(3, $this->available($f));
        $this->assertDatabaseHas('audit_events', ['subject_id' => $f['group'], 'event_type' => 'reservation.rejected',
            'actor_id' => $f['reviewer']->id, 'reason' => $command['reason']]);
        $this->assertDatabaseHas('notification_outbox', ['group_id' => $f['group'], 'kind' => 'reservation.rejected', 'delivery_state' => 'pending']);
        $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSee('Rejected')->assertSee($command['reason'])->assertSee($f['reviewer']->name);
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_review_validation_and_pool_version_conflict_preserve_the_original_review(): void
    {
        $f = Equipment::pendingDecision();
        $before = Bookings::state();
        $url = route('staff.equipment-decisions.update', $f['group']);
        $command = Equipment::decision('reject');
        $this->actingAs($f['reviewer'])->post($url, [...$command, 'decision' => 'approve'])->assertStatus(422);
        $this->post($url, [...$command, 'reason' => '  '])->assertStatus(422);
        $this->post($url, [...$command, 'requested_qty' => '1'])->assertStatus(422);
        DB::table('resources')->where('id', $f['pool'])->increment('version');
        $this->post($url, $command)->assertStatus(409)->assertSee($command['idempotency_key']);
        $this->assertSame($before, Bookings::state());
        $form = $this->get(route('staff.equipment-decisions.show', ['reservation' => $f['group'], 'fresh' => 1]))
            ->assertOk()->viewData('form');
        $this->assertSame('1', $form['expected_resource_version']);
        $this->assertNotSame($command['idempotency_key'], $form['idempotency_key']);
        DB::table('staff_scopes')->where('resource_id', $f['pool'])->where('user_id', $f['reviewer']->id)
            ->where('capability', 'reservation.decide-assigned')->increment('revision');
        $this->post($url, [...$form, 'decision' => 'reject', 'reason' => $command['reason']])->assertStatus(409);
        $this->assertSame($before, Bookings::state());
    }

    #[DataProvider('liveConflicts')]
    public function test_approval_rechecks_live_custody_stock_and_handoffs(string $conflict): void
    {
        $f = Equipment::pendingDecision();
        switch ($conflict) {
            case 'damaged stock':
                DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 3]);
                break;
            case 'overdue loan':
                [, $oldOccurrence] = Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'requested_qty' => 3, 'decision_state' => 'approved'],
                    ['starts_at' => '2026-11-18 03:00:00', 'ends_at' => '2026-11-18 04:00:00', 'state' => 'approved']);
                DB::table('equipment_loans')->insert(['occurrence_id' => $oldOccurrence, 'released_qty' => 3,
                    'released_by' => $f['reviewer']->id, 'released_at' => '2026-11-18 03:00:00', 'due_at' => '2026-11-18 04:00:00']);
                break;
            case 'overlapping hold':
                Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'requested_qty' => 3, 'decision_state' => 'approved'],
                    ['starts_at' => '2026-11-27 03:00:00', 'ends_at' => '2026-11-27 03:30:00', 'state' => 'approved']);
                break;
            case 'return closure':
                DB::table('calendar_exceptions')->insert(['resource_id' => $f['pool'], 'term_id' => $f['term'],
                    'kind' => 'closure', 'reason' => 'Synthetic service desk closure',
                    'starts_at' => '2026-11-27 03:15:00', 'ends_at' => '2026-11-27 04:00:00']);
                break;
        }

        $before = Bookings::state();
        $url = route('staff.equipment-decisions.update', $f['group']);
        $this->actingAs($f['reviewer'])->post($url, Equipment::decision())->assertStatus(409);
        $this->assertSame($before, Bookings::state());
        $this->post($url, Equipment::decision('reject'))->assertRedirect();
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'rejected']);
    }

    public static function liveConflicts(): array
    {
        return [['damaged stock'], ['overdue loan'], ['overlapping hold'], ['return closure']];
    }

    public function test_retirement_and_withdrawn_membership_preserve_a_saved_request_for_independent_review(): void
    {
        $f = Equipment::pendingDecision();
        DB::table('resources')->where('id', $f['pool'])->update(['version' => 1, 'retired_at' => now()->utc()]);
        DB::table('user_affiliations')->where('id', $f['membership'])->update(['withdrawn_at' => now()->utc()]);
        $command = Equipment::decision('approve', ['expected_resource_version' => '1']);
        $this->actingAs($f['reviewer'])->post(route('staff.equipment-decisions.update', $f['group']), $command)->assertRedirect();
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved', 'requested_qty' => 3]);
    }

    public function test_exact_pickup_expires_the_hold_for_both_decisions_before_cleanup(): void
    {
        $f = Equipment::pendingDecision();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
        $before = Bookings::state();
        $this->actingAs($f['reviewer'])->get(route('staff.equipment-decisions.index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.equipment-decisions.index', ['state' => 'expired']))->assertOk()->assertSee($f['reference']);
        foreach (['approve', 'reject'] as $action) {
            $this->post(route('staff.equipment-decisions.update', $f['group']), Equipment::decision($action))->assertStatus(409);
        }
        $this->assertSame($before, Bookings::state());
        $this->assertEquals(5, $this->available($f));
    }

    public function test_replay_requires_matching_input_and_current_authority_even_after_a_successful_decision(): void
    {
        $f = Equipment::pendingDecision();
        $command = Equipment::decision('reject');
        $url = route('staff.equipment-decisions.update', $f['group']);
        $this->actingAs($f['reviewer'])->post($url, $command)->assertRedirect();
        $saved = Bookings::state();
        $this->post($url, $command)->assertRedirect();
        $this->post($url, [...$command, 'reason' => 'Different evidence.'])->assertStatus(409);
        DB::table('staff_scopes')->where('user_id', $f['reviewer']->id)->where('resource_id', $f['pool'])
            ->where('capability', 'reservation.decide-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->post($url, $command)->assertNotFound();
        $this->assertSame($saved, Bookings::state());
    }

    public function test_only_verified_independent_staff_with_the_exact_pool_and_ability_can_act(): void
    {
        $f = Equipment::pendingDecision();
        $show = route('staff.equipment-decisions.show', $f['group']);
        $url = route('staff.equipment-decisions.update', $f['group']);
        $before = Bookings::state();
        $this->get($show)->assertRedirect(route('login'));
        $this->post($url, Equipment::decision())->assertRedirect(route('login'));
        $staff = User::factory()->unverified()->create();
        $otherPool = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Synthetic spare pool', 'total_qty' => 4, 'unavailable_on_hand' => 0]);
        Assignments::assign($staff, $otherPool);
        $this->actingAs($staff)->get($show)->assertRedirect(route('verification.notice'));
        $staff->markEmailAsVerified();
        $this->get(route('staff.equipment-decisions.index'))->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertNotFound();
        $this->post($url, Equipment::decision())->assertNotFound();
        Assignments::assign($staff, $f['pool'], ['reservation.view-assigned']);
        $this->get($show)->assertOk()->assertDontSee('name="decision"', false);
        $this->post($url, Equipment::decision())->assertNotFound();
        Assignments::assign($staff, $f['pool'], ['reservation.decide-assigned']);
        $staff->revokePermissionTo('reservation.decide-assigned');
        $this->post($url, Equipment::decision())->assertNotFound();
        Assignments::assign($f['requester'], $f['pool']);
        $this->actingAs($f['requester'])->get($show)->assertOk()->assertDontSee('name="decision"', false);
        foreach (['approve', 'reject'] as $action) {
            $this->post($url, Equipment::decision($action))->assertForbidden();
        }
        $this->assertSame($before, Bookings::state());
    }

    public function test_decision_only_assignment_cannot_disclose_private_review_details(): void
    {
        $f = Equipment::pendingDecision();
        $staff = User::factory()->create();
        Assignments::assign($staff, $f['pool'], ['reservation.decide-assigned']);
        $url = route('staff.equipment-decisions.update', $f['group']);
        $this->actingAs($staff)->get(route('staff.equipment-decisions.index'))->assertForbidden();
        $this->get(route('staff.equipment-decisions.show', $f['group']))->assertNotFound();
        $this->post($url, Equipment::decision('reject', ['reason' => '']))
            ->assertStatus(422)->assertDontSee($f['equipment_input']['purpose'])->assertDontSee($f['reference']);
        $this->post($url, Equipment::decision('reject'))->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'rejected']);
    }

    public function test_equipment_queue_and_command_exclude_rooms_even_for_dually_assigned_staff(): void
    {
        $f = Equipment::pendingDecision();
        $savedRoom = app(RoomReservationService::class)->submit($f['requester'], Bookings::command($f, ['date' => '2026-11-27']));
        Assignments::assign($f['reviewer'], $f['room']);
        $before = Bookings::state();
        $this->actingAs($f['reviewer'])->get(route('staff.equipment-decisions.index'))->assertOk()
            ->assertSee($f['reference'])->assertDontSee($savedRoom['public_reference']);
        $this->get(route('staff.equipment-decisions.show', $savedRoom['group_id']))->assertNotFound();
        $this->post(route('staff.equipment-decisions.update', $savedRoom['group_id']), Equipment::decision())->assertNotFound();
        $this->assertSame($before, Bookings::state());
    }

    public function test_invalid_equipment_decisions_are_rate_limited_before_any_state_change(): void
    {
        $f = Equipment::pendingDecision();
        $before = Bookings::state();
        $url = route('staff.equipment-decisions.update', $f['group']);
        $this->actingAs($f['reviewer']);
        for ($i = 0; $i < 6; $i++) {
            $this->post($url, Equipment::decision('reject', ['reason' => '']))->assertStatus(422);
        }
        $this->post($url, Equipment::decision())->assertStatus(429);
        $this->assertSame($before, Bookings::state());
    }

    private function available(array $fixture, array $overrides = []): int
    {
        return (int) app(EquipmentReservationService::class)
            ->availability($fixture['requester'], [...$fixture['window'], ...$overrides])['available_qty'];
    }
}
