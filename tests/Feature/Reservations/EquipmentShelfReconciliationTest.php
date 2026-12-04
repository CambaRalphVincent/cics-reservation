<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentShelfReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = 'staff.equipment-shelf-counts.';

    private const GRANTS = ['reservation.view-assigned', 'equipment.reconcile-assigned'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_a_shelf_count_restricts_booking_and_release_without_changing_the_catalog_or_existing_reservations(): void
    {
        $f = Equipment::approvedForRelease();
        $pool = $f['pool'];
        $actor = $f['reviewer'];
        Assignments::assign($actor, $pool, ['equipment.reconcile-assigned']);
        $pending = app(EquipmentReservationService::class)->submit($f['requester'], Equipment::command($f, ['requested_qty' => '1']));
        $before = Bookings::state();

        $index = route(self::ROUTE.'index');
        $show = route(self::ROUTE.'show', $pool);
        $this->actingAs($actor)->get(route('dashboard'))->assertOk()->assertSee($index);
        $this->get($index)->assertOk()->assertSee($show);
        $this->get($show)->assertOk()->assertSee('Synthetic camera pool');
        $input = ['counted_qty' => '2', 'reason' => 'Two cameras were present at the shelf count.', 'evidence_ref' => 'STAFF-SHELF-7'];
        $review = $this->post(route(self::ROUTE.'preview', $pool), $input)->assertOk();
        $preview = $review->viewData('preview');
        $this->assertSame(5, $preview['expected_qty']);
        $this->assertSame(3, $preview['shortage_after']);
        $this->assertDatabaseCount('equipment_shelf_counts', 0);
        $form = ['idempotency_key' => $review->viewData('idempotencyKey'), 'confirm_shelf_count' => '1'];
        $this->post(route(self::ROUTE.'store', $pool), $form)->assertRedirect($show);
        $this->post(route(self::ROUTE.'store', $pool), $form)->assertRedirect($show);
        $this->assertDatabaseCount('equipment_shelf_counts', 1);
        $this->assertDatabaseHas('equipment_shelf_counts', [
            'resource_id' => $pool, 'actor_id' => $actor->id, 'expected_qty' => 5, 'counted_qty' => 2,
            'shortage_before' => 0, 'shortage_after' => 3, 'reason' => $input['reason'], 'evidence_ref' => $input['evidence_ref'],
        ]);
        $this->assertDatabaseHas('resources', ['id' => $pool, 'total_qty' => 5, 'unavailable_on_hand' => 0]);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.shelf-reconciled')->count());

        $affected = $this->get(route('staff.equipment-shortages.index', ['resource_id' => $pool, 'week_start' => '2026-11-23']))
            ->assertOk()->assertSeeText($f['reference'])->assertSeeText($pending['public_reference'])->viewData('shortages');
        $this->assertCount(1, $affected);
        $this->assertSame(2, $affected[0]['shortage_qty']);
        $this->actingAs($f['requester'])->get(route('availability.equipment', [...$f['window'], 'week' => '2026-11-23']))
            ->assertOk()->assertSeeText('Stock shortage')->assertDontSee($input['evidence_ref']);
        $this->get(route('reservations.show', $f['group']))->assertOk()->assertDontSee($input['evidence_ref']);
        $this->post(route('equipment-reservations.preview'), [...$f['equipment_input'], 'requested_qty' => '1'])
            ->assertConflict()->assertSeeText('There are not enough units for the entire borrowing interval.');

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
        $release = [...Equipment::releaseCommand(), 'expected_resource_version' => (string) DB::table('resources')->where('id', $pool)->value('version')];
        $this->actingAs($f['custodian'])->post(route('staff.equipment-releases.store', $f['occurrence']), $release)
            ->assertConflict()->assertSeeText('There are not enough units to release the full approved quantity.');
        $after = Bookings::state();
        $this->assertSame($before['reservation_groups'], $after['reservation_groups']);
        $this->assertSame($before['reservation_occurrences'], $after['reservation_occurrences']);
        $this->assertSame($before['notification_outbox'], $after['notification_outbox']);
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_review_and_confirmation_require_current_grants_on_the_same_pool_and_the_original_actor(): void
    {
        $f = Equipment::make();
        $pool = $f['pool'];
        $other = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Other shelf', 'total_qty' => 3, 'unavailable_on_hand' => 0]);
        $actor = $f['reviewer'];
        $index = route(self::ROUTE.'index');
        $show = route(self::ROUTE.'show', $pool);
        $store = route(self::ROUTE.'store', $pool);
        $input = ['counted_qty' => '4', 'reason' => 'Counted four on the shelf.', 'evidence_ref' => 'PRIVATE-SH-4'];
        $this->get($index)->assertRedirect(route('login'));
        $unverified = User::factory()->unverified()->create();
        Assignments::assign($unverified, $pool, self::GRANTS);
        $this->actingAs($unverified)->get($show)->assertRedirect(route('verification.notice'));
        Assignments::assign($actor, $pool, ['reservation.view-assigned']);
        Assignments::assign($actor, $other, ['equipment.reconcile-assigned']);
        $this->actingAs($actor)->get(route('dashboard'))->assertOk()->assertDontSee($index);
        $this->get($index)->assertForbidden();
        $this->get($show)->assertNotFound();
        Assignments::assign($actor, $pool, ['equipment.reconcile-assigned']);
        $this->get($index)->assertOk()->assertDontSee('Other shelf');
        $this->get(route(self::ROUTE.'show', $other))->assertNotFound();

        $review = $this->post(route(self::ROUTE.'preview', $pool), $input)->assertOk();
        $form = ['idempotency_key' => $review->viewData('idempotencyKey'), 'confirm_shelf_count' => '1'];
        $this->post($store, ['idempotency_key' => $form['idempotency_key']])->assertUnprocessable();
        $this->post($store, [...$form, 'counted_qty' => '0'])->assertUnprocessable();
        Assignments::assign($actor, $other, ['reservation.view-assigned']);
        $this->post(route(self::ROUTE.'store', $other), $form)->assertConflict()->assertDontSee($input['evidence_ref']);
        $secondActor = User::factory()->create();
        Assignments::assign($secondActor, $pool, self::GRANTS);
        $this->actingAs($secondActor)->post($store, $form)->assertConflict()->assertDontSee($input['evidence_ref']);
        DB::table('staff_scopes')->where('user_id', $actor->id)->where('resource_id', $pool)
            ->where('capability', 'reservation.view-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->actingAs($actor)->post($store, $form)->assertNotFound()->assertDontSee($input['evidence_ref']);
        $this->assertDatabaseCount('equipment_shelf_counts', 0);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.shelf-reconciled']);
    }

    public function test_invalid_input_and_unreviewed_confirmations_cannot_change_the_pool(): void
    {
        $f = Equipment::make();
        Assignments::assign($f['reviewer'], $f['pool'], self::GRANTS);
        $this->actingAs($f['reviewer']);
        $url = route(self::ROUTE.'preview', $f['pool']);
        $input = ['counted_qty' => '1', 'reason' => 'Counted one usable camera.', 'evidence_ref' => 'Shelf sheet A'];
        foreach ([['counted_qty' => '-1'], ['counted_qty' => '1.5'], ['counted_qty' => ['1']], ['reason' => ' '],
            ['evidence_ref' => ' '], ['loan_id' => '1'], ['total_qty' => '1']] as $invalid) {
            $this->post($url, [...$input, ...$invalid])->assertUnprocessable();
        }
        $store = route(self::ROUTE.'store', $f['pool']);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post($store)->assertUnprocessable();
        }
        $this->post($store)->assertTooManyRequests();
        $this->assertDatabaseCount('equipment_shelf_counts', 0);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 0, 'version' => 0]);
    }
}
