<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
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

class EquipmentReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_custodian_releases_the_full_hold_once_and_borrower_sees_the_handover(): void
    {
        $f = Equipment::approvedForRelease();
        $service = app(EquipmentReservationService::class);
        $this->atPickup('10:15:00');
        $this->assertEquals(2, $service->availability($f['requester'], $f['window'])['available_qty']);
        $afterDue = [...$f['window'], 'pickup_time' => '11:15', 'due_time' => '12:15'];
        $this->assertEquals(5, $service->availability($f['requester'], $afterDue)['available_qty']);
        $queue = route('staff.equipment-releases.index');
        $show = route('staff.equipment-releases.show', $f['occurrence']);
        $store = route('staff.equipment-releases.store', $f['occurrence']);
        $this->actingAs($f['custodian'])->get(route('dashboard'))->assertOk()->assertSee($queue);
        $this->get($queue)->assertOk()->assertSee($f['reference'])->assertSee($show);
        $review = $this->get($show)->assertOk()->assertSee('name="confirm_release"', false);
        $form = [...$review->viewData('form'), 'confirm_release' => '1'];
        $this->post($store, $form)->assertRedirect($show);

        $loan = DB::table('equipment_loans')->sole();
        $this->assertEquals($f['occurrence'], $loan->occurrence_id);
        $this->assertEquals($f['custodian']->id, $loan->released_by);
        $this->assertEquals(3, $loan->released_qty);
        $this->assertSame('2026-11-27 02:15:00', substr($loan->released_at, 0, 19));
        $this->assertSame('2026-11-27 03:15:00', substr($loan->due_at, 0, 19));
        $this->assertNull($loan->closed_at);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 0]);
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved']);
        $this->assertDatabaseHas('audit_events', ['subject_type' => 'reservation_group', 'subject_id' => $f['group'],
            'actor_id' => $f['custodian']->id, 'event_type' => 'equipment.released']);
        $this->assertDatabaseHas('command_receipts', ['actor_id' => $f['custodian']->id, 'operation' => 'custody.release',
            'idempotency_key' => $form['idempotency_key']]);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertEquals(2, $service->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertDatabaseCount('notification_outbox', 3);
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.equipment-releases.index', ['reference' => $f['reference']]))->assertOk()
            ->assertSeeText('No matching assigned pickup.')->assertDontSee($show);
        $this->get($show)->assertOk()->assertSee('Released')->assertDontSee('name="confirm_release"', false);

        $this->atPickup('11:20:00');
        $this->assertEquals(2, $service->availability($f['requester'], $afterDue)['available_qty']);
        $owner = $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSee('Equipment handover')->assertSee('Released quantity');
        $this->assertEquals(3, $owner->viewData('occurrences')->sole()->released_qty);
        $this->actingAs($f['custodian'])->get(route('reservations.show', $f['group']))->assertNotFound();
    }

    public function test_reference_lookup_narrows_the_assigned_pickups_without_recording_a_handover(): void
    {
        $f = Equipment::approvedForRelease();
        $otherReference = (string) Str::uuid();
        Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'decision_state' => 'approved', 'public_reference' => $otherReference],
            ['state' => 'approved', 'starts_at' => '2026-11-27 02:15:00', 'ends_at' => '2026-11-27 03:15:00']);
        $queue = 'staff.equipment-releases.index';
        $show = route('staff.equipment-releases.show', $f['occurrence']);
        $before = Bookings::state();

        $this->actingAs($f['custodian'])->get(route($queue))->assertOk()
            ->assertSeeText($f['reference'])->assertSeeText($otherReference);
        $this->get(route($queue, ['reference' => strtoupper($f['reference'])]))->assertOk()
            ->assertSee($show)->assertSeeText($f['reference'])->assertDontSeeText($otherReference);

        foreach (['', substr($f['reference'], 0, 8), [$f['reference']], (string) Str::uuid()] as $miss) {
            $response = $this->get(route($queue, ['reference' => $miss]))->assertOk()->assertSeeText('No matching assigned pickup.');
            $this->assertCount(0, $response->viewData('occurrences'));
        }

        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_qr_lookup_finds_an_assigned_pickup_until_its_group_token_expires(): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15:00');
        $token = str_repeat('ab12', 16);
        DB::table('reference_tokens')->insert([
            'group_id' => $f['group'], 'token_hash' => hash('sha256', $token), 'expires_at' => '2026-11-27 02:15:01.000000',
        ]);
        $scan = route('staff.equipment-releases.scan');
        $show = route('staff.equipment-releases.show', $f['occurrence']);
        $before = Bookings::state();

        $this->post($scan, ['lookup_token' => $token])->assertRedirect(route('login'));
        $this->actingAs($f['reviewer'])->post($scan, ['lookup_token' => $token])->assertForbidden();
        $queue = route('staff.equipment-releases.index');
        $this->actingAs($f['custodian'])->get($queue)->assertOk()->assertSeeInOrder([
            '<form method="get" action="'.$queue.'"', 'name="reference"', '</form>',
            '<form method="post" action="'.$scan.'"', 'name="_token"', 'name="lookup_token"', 'data-camera-start', 'data-camera-stop', '</form>',
        ], false);
        Assignments::assign($f['custodian'], $f['pool'], ['equipment.no-show-assigned']);
        $this->get(route('staff.equipment-no-shows.index'))->assertOk()->assertDontSee($scan)
            ->assertDontSee('name="lookup_token"', false)->assertDontSee('data-camera-start')->assertDontSee('data-camera-stop');

        $response = $this->post($scan, ['lookup_token' => $token]);
        $response->assertOk()->assertSee($show)->assertSeeText($f['reference'])->assertDontSee($token);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        foreach ([[], ['lookup_token' => [$token]], ['lookup_token' => strtoupper($token)], ['lookup_token' => hash('sha256', $token)]] as $input) {
            $this->post($scan, $input)->assertOk()->assertSeeText('No matching assigned pickup.')->assertDontSee($show);
        }
        $this->post($scan.'?lookup_token='.$token)->assertOk()
            ->assertSeeText('No matching assigned pickup.')->assertDontSee($show)->assertDontSee($token);

        $this->atPickup('10:15:01');
        $this->post($scan, ['lookup_token' => $token])->assertOk()
            ->assertSeeText('No matching assigned pickup.')->assertDontSee($show)->assertDontSee($token);
        $this->get(route('staff.equipment-releases.index', ['reference' => $f['reference']]))->assertOk()->assertSee($show);

        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertDatabaseHas('reference_tokens', ['token_hash' => hash('sha256', $token), 'revoked_at' => null]);
    }

    public function test_retries_remain_actor_bound_and_only_the_first_release_writes_business_history(): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15');
        $command = Equipment::releaseCommand();
        $service = app(EquipmentReservationService::class);
        $result = $service->release($f['custodian'], $f['occurrence'], $command);
        $this->assertFalse($result['replayed']);
        $saved = Bookings::state();
        $url = route('staff.equipment-releases.store', $f['occurrence']);
        $this->actingAs($f['custodian'])->post($url, Equipment::releaseCommand())->assertStatus(409);
        $this->atPickup('11:15');
        $replay = $service->release($f['custodian'], $f['occurrence'], $command);
        $this->assertTrue($replay['replayed']);
        $this->assertEquals($result['loan_id'], $replay['loan_id']);
        $this->post($url, [...$command, 'expected_version' => '9'])->assertStatus(409);
        DB::table('staff_scopes')->where('user_id', $f['custodian']->id)->where('resource_id', $f['pool'])
            ->where('capability', 'equipment.release-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->post($url, $command)->assertNotFound();
        $this->assertSame($saved, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 1);
    }

    #[DataProvider('releaseTimes')]
    public function test_the_pickup_window_includes_start_and_excludes_its_earliest_cutoff(array $window, string $time, bool $allowed): void
    {
        $f = Equipment::approvedForRelease($window);
        $this->atPickup($time);
        $before = Bookings::state();
        $review = $this->actingAs($f['custodian'])->get(route('staff.equipment-releases.show', $f['occurrence']))->assertOk();
        $response = $this->post(route('staff.equipment-releases.store', $f['occurrence']), Equipment::releaseCommand());
        if ($allowed) {
            $review->assertSeeText('Pickup window open')->assertSee('name="confirm_release"', false);
            $response->assertRedirect();
            $this->assertDatabaseHas('equipment_loans', ['occurrence_id' => $f['occurrence'], 'released_qty' => 3]);
        } else {
            $review->assertDontSee('name="confirm_release"', false);
            $response->assertStatus(409);
            $this->assertSame($before, Bookings::state());
            $this->assertDatabaseCount('equipment_loans', 0);
        }
    }

    public static function releaseTimes(): array
    {
        return [
            'before start' => [[], '10:14:59', false],
            'last second of pickup' => [[], '10:44:59', true],
            'exact thirty minutes' => [[], '10:45:00', false],
            'short booking just before due' => [['due_time' => '10:20'], '10:19:59', true],
            'short booking at due' => [['due_time' => '10:20'], '10:20:00', false],
            'desk still open' => [['pickup_time' => '16:50', 'due_date' => '2026-11-30', 'due_time' => '09:15'], '16:59:59', true],
            'desk closed with a later due date' => [['pickup_time' => '16:50', 'due_date' => '2026-11-30', 'due_time' => '09:15'], '17:00:00', false],
        ];
    }

    public function test_confirmation_and_reviewed_versions_are_checked_before_any_handover(): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15');
        $url = route('staff.equipment-releases.store', $f['occurrence']);
        $before = Bookings::state();
        $this->actingAs($f['custodian']);
        $command = Equipment::releaseCommand();
        $this->post($url, [...$command, 'confirm_release' => ''])->assertStatus(422);
        $this->post($url, [...$command, 'released_qty' => '1'])->assertStatus(422);
        foreach (['expected_version', 'expected_scope_revision', 'expected_resource_version'] as $field) {
            $this->post($url, [...$command, $field => '9'])->assertStatus(409);
        }
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    #[DataProvider('stockConflicts')]
    public function test_insufficient_stock_blocks_the_whole_handover(string $source): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15');
        if ($source === 'unavailable') {
            DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 3]);
        } else {
            Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'decision_state' => 'approved', 'requested_qty' => 3],
                ['state' => 'approved', 'starts_at' => '2026-11-27 02:30:00', 'ends_at' => '2026-11-27 03:30:00']);
        }
        $before = Bookings::state();
        $this->actingAs($f['custodian'])->post(route('staff.equipment-releases.store', $f['occurrence']), Equipment::releaseCommand())
            ->assertStatus(409);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public static function stockConflicts(): array
    {
        return [['unavailable'], ['overlapping commitment']];
    }

    public function test_the_release_screen_requires_a_verified_independent_custodian_scoped_to_the_same_pool(): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15');
        $show = route('staff.equipment-releases.show', $f['occurrence']);
        $store = route('staff.equipment-releases.store', $f['occurrence']);
        $queue = route('staff.equipment-releases.index');
        $lookup = route('staff.equipment-releases.index', ['reference' => $f['reference']]);
        $before = Bookings::state();
        $command = Equipment::releaseCommand();
        $this->get($show)->assertRedirect(route('login'));
        $this->post($store, $command)->assertRedirect(route('login'));
        $staff = User::factory()->unverified()->create();
        $other = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Other pool', 'total_qty' => 3, 'unavailable_on_hand' => 0]);
        Assignments::assign($staff, $other, ['reservation.view-assigned', 'equipment.release-assigned']);
        $this->actingAs($staff)->post($store, $command)->assertRedirect(route('verification.notice'));
        $staff->markEmailAsVerified();
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($lookup)->assertOk()->assertSeeText('No matching assigned pickup.')->assertDontSee($show);
        $this->get($show)->assertNotFound();
        $this->post($store, $command)->assertNotFound();
        $this->actingAs($f['reviewer'])->get($queue)->assertForbidden();
        $this->get($lookup)->assertForbidden();
        $this->post($store, $command)->assertNotFound();
        Assignments::assign($f['reviewer'], $f['pool'], ['equipment.release-assigned']);
        $f['reviewer']->revokePermissionTo('equipment.release-assigned');
        $this->post($store, $command)->assertNotFound();
        Assignments::assign($f['requester'], $f['pool'], ['reservation.view-assigned', 'equipment.release-assigned']);
        $this->actingAs($f['requester'])->get($lookup)->assertOk()->assertSeeText('No matching assigned pickup.')->assertDontSee($show);
        $this->get($show)->assertNotFound();
        $this->post($store, $command)->assertForbidden();
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    #[DataProvider('unapprovedStates')]
    public function test_a_pending_or_rejected_request_cannot_be_handed_over(string $state): void
    {
        $f = Equipment::pendingDecision();
        if ($state === 'rejected') {
            app(EquipmentReservationService::class)->decide($f['reviewer'], $f['group'], Equipment::decision('reject'));
        }
        $custodian = User::factory()->create();
        Assignments::assign($custodian, $f['pool'], ['reservation.view-assigned', 'equipment.release-assigned']);
        $occurrence = DB::table('reservation_occurrences')->where('group_id', $f['group'])->sole();
        $version = DB::table('reservation_groups')->where('id', $f['group'])->value('version');
        $this->atPickup('10:15');
        $before = Bookings::state();
        $this->actingAs($custodian)->get(route('staff.equipment-releases.show', $occurrence->id))->assertNotFound();
        $response = $this->post(route('staff.equipment-releases.store', $occurrence->id), [...Equipment::releaseCommand(), 'expected_version' => (string) $version]);
        $this->assertContains($response->getStatusCode(), [404, 409]);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public static function unapprovedStates(): array
    {
        return [['pending'], ['rejected']];
    }

    #[DataProvider('pickupClosures')]
    public function test_a_calendar_closure_blocks_the_review_form_and_a_previously_opened_form(string $kind, string $message): void
    {
        $f = Equipment::approvedForRelease();
        DB::table('calendar_exceptions')->insert(['resource_id' => $kind === 'holiday' ? null : $f['pool'], 'term_id' => $f['term'],
            'kind' => $kind, 'reason' => 'Synthetic pickup interruption',
            'starts_at' => '2026-11-27 02:20:00', 'ends_at' => '2026-11-27 02:30:00']);
        $show = route('staff.equipment-releases.show', $f['occurrence']);
        $store = route('staff.equipment-releases.store', $f['occurrence']);

        $this->atPickup('10:19:59');
        $review = $this->actingAs($f['custodian'])->get($show)->assertOk()->assertSee('name="confirm_release"', false);
        $form = [...$review->viewData('form'), 'confirm_release' => '1'];

        $this->atPickup('10:20');
        $before = Bookings::state();
        $this->get($show)->assertOk()->assertSeeText($message)->assertDontSee('name="confirm_release"', false);
        $this->post($store, $form)->assertStatus(409)->assertSeeText($message);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);

        $this->atPickup('10:30');
        $this->get($show)->assertOk()->assertDontSeeText($message)->assertSee('name="confirm_release"', false);
    }

    public static function pickupClosures(): array
    {
        return [
            'pool closure' => ['closure', 'Equipment pickup is unavailable during this closure.'],
            'term holiday' => ['holiday', 'Equipment pickup is unavailable during this holiday.'],
        ];
    }

    public function test_repeated_invalid_release_commands_are_throttled_without_a_loan(): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15');
        $this->actingAs($f['custodian']);
        $store = route('staff.equipment-releases.store', $f['occurrence']);
        $before = Bookings::state();
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post($store, [...Equipment::releaseCommand(), 'confirm_release' => ''])->assertStatus(422);
        }
        $this->post($store, Equipment::releaseCommand())->assertStatus(429);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_release_only_grant_cannot_disclose_requester_details(): void
    {
        $f = Equipment::approvedForRelease();
        $this->atPickup('10:15');
        $staff = User::factory()->create();
        Assignments::assign($staff, $f['pool'], ['equipment.release-assigned']);
        $this->actingAs($staff)->get(route('staff.equipment-releases.index'))->assertForbidden();
        $this->get(route('staff.equipment-releases.show', $f['occurrence']))->assertNotFound();
        $command = Equipment::releaseCommand();
        $store = route('staff.equipment-releases.store', $f['occurrence']);
        $this->post($store, [...$command, 'confirm_release' => ''])->assertStatus(422)
            ->assertDontSee($f['reference'])->assertDontSee($f['requester']->email);
        $this->post($store, $command)->assertRedirect(route('dashboard'));
        $this->assertDatabaseHas('equipment_loans', ['occurrence_id' => $f['occurrence'], 'released_by' => $staff->id]);
    }

    private function atPickup(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27 '.$time, 'Asia/Manila'));
    }
}
