<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentShortageReviewTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = 'staff.equipment-shortages.index';

    private const GRANTS = ['reservation.view-assigned', 'equipment.reconcile-assigned'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_correcting_a_return_exposes_one_pool_shortfall_until_the_outstanding_unit_returns(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.close-assigned', 'equipment.correct-assigned']);
        $service = app(EquipmentReservationService::class);
        $closure = $service->previewClosure($f['receiver'], $f['occurrence'], []);
        $service->closeLoan($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($closure));

        $start = '2026-11-27 04:00:00.000000';
        $end = '2026-11-27 05:00:00.000000';
        [$approved] = $this->hold($f, $start, $end, 3);
        [$pending] = $this->hold($f, $start, $end, 2, 'pending');
        Assignments::assign($f['reviewer'], $f['pool'], ['equipment.reconcile-assigned']);
        $this->actingAs($f['reviewer']);
        $url = route(self::ROUTE, ['resource_id' => $f['pool']]);
        $this->assertSame([], $this->get($url)->assertOk()->viewData('shortages'));

        $input = [
            'receipt_id' => (string) DB::table('custody_receipts')->where('loan_id', $f['loan'])->soleValue('id'),
            'corrected_good_qty' => '2', 'reason' => 'A desk recount found two returned cameras.',
            'evidence_ref' => 'STAFF-ONLY-RECOUNT-81',
        ];
        $preview = $service->previewReceiptCorrection($f['receiver'], $f['occurrence'], $input);
        $service->correctReceipt($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($preview));
        $before = Bookings::state();
        $response = $this->get($url)->assertOk()->assertSeeText($approved)->assertSeeText($pending)
            ->assertDontSee($f['reference'])->assertDontSee($f['requester']->name)->assertDontSee($f['requester']->email)
            ->assertDontSee('Synthetic existing commitment')->assertDontSee($input['evidence_ref'])->assertDontSee($input['reason']);
        $rows = $response->viewData('shortages');
        $this->assertCount(1, $rows);
        $this->assertSame(1, $rows[0]['shortage_qty']);
        $this->assertSame([$start, $end], [$rows[0]['starts_at'], $rows[0]['ends_at']]);
        $affected = collect($rows[0]['commitments'])->keyBy('public_reference');
        $this->assertCount(2, $affected);
        $this->assertEquals([3, 'approved'], [$affected[$approved]['requested_qty'], $affected[$approved]['state']]);
        $this->assertEquals([2, 'pending'], [$affected[$pending]['requested_qty'], $affected[$pending]['state']]);
        $this->assertSame($before, Bookings::state());

        Equipment::recordReturn($f, 1, 0);
        $cleared = $this->get($url)->assertOk()->assertDontSee($approved)->assertDontSee($pending);
        $this->assertSame([], $cleared->viewData('shortages'));
        $this->assertDatabaseHas('reservation_groups', ['public_reference' => $approved, 'decision_state' => 'approved']);
        $this->assertDatabaseHas('reservation_groups', ['public_reference' => $pending, 'decision_state' => 'pending']);
    }

    public function test_receipt_correction_blocks_a_previously_previewed_overlapping_hold(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.correct-assigned']);
        [$borrower, $membership] = Bookings::additionalRequester($f['reviewer'], $f['affiliation']);

        // The December 4 pickup is still within its filing window on November 27.
        $window = [...$f['window'], 'pickup_date' => '2026-12-04', 'due_date' => '2026-12-04'];
        $start = '2026-12-04 02:15:00.000000';
        $end = '2026-12-04 03:15:00.000000';
        [$approved] = $this->hold($f, $start, $end, 2);
        [$pending] = $this->hold($f, $start, $end, 2, 'pending');

        $review = $this->actingAs($borrower)->post(route('equipment-reservations.preview'), [
            ...$window, 'user_affiliation_id' => $membership, 'requested_qty' => '1', 'purpose' => 'Borrow the remaining camera.',
        ])->assertOk();
        $preview = $review->viewData('preview');
        $this->assertSame(1, $preview['available_qty']);
        $command = [...$preview['input'], ...$preview['versions'], 'idempotency_key' => $review->viewData('idempotencyKey')];

        $service = app(EquipmentReservationService::class);
        $correction = $service->previewReceiptCorrection($f['receiver'], $f['occurrence'], [
            'receipt_id' => (string) DB::table('custody_receipts')->where('loan_id', $f['loan'])->soleValue('id'),
            'corrected_good_qty' => '1', 'reason' => 'Only one camera was received.', 'evidence_ref' => 'Synthetic recount 18.',
        ]);
        $service->correctReceipt($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($correction));
        $this->assertTrue($service->availability($borrower, $window)['shortage']);

        $before = Bookings::state();
        $this->post(route('equipment-reservations.store'), $command)->assertStatus(409)
            ->assertSeeText('There are not enough units for the entire borrowing interval.');
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseHas('reservation_groups', ['public_reference' => $approved, 'decision_state' => 'approved', 'requested_qty' => 2]);
        $this->assertDatabaseHas('reservation_groups', ['public_reference' => $pending, 'decision_state' => 'pending', 'requested_qty' => 2]);
    }

    public function test_equal_demand_at_a_handoff_flags_the_correct_references_on_each_side(): void
    {
        $f = Equipment::make();
        DB::table('resources')->where('id', $f['pool'])->update(['unavailable_on_hand' => 1]);
        $pickup = '2026-11-20 00:15:00.000000';
        $swap = '2026-11-20 02:00:00.000000';
        $end = '2026-11-20 03:00:00.000000';
        [$continuous] = $this->hold($f, $pickup, $end, 3);
        [$leaving] = $this->hold($f, '2026-11-20 00:30:00.000000', $swap, 2);
        [$arriving] = $this->hold($f, $swap, $end, 2);
        [$adjacent] = $this->hold($f, $end, '2026-11-20 04:00:00.000000', 4);
        Assignments::assign($f['reviewer'], $f['pool'], self::GRANTS);

        $page = $this->actingAs($f['reviewer'])->get(route(self::ROUTE, ['resource_id' => $f['pool']]))
            ->assertOk()->assertDontSee($adjacent);
        $rows = $page->viewData('shortages');
        $this->assertCount(2, $rows);
        $this->assertSame([1, 1], array_column($rows, 'shortage_qty'));
        $this->assertSame(['2026-11-20 01:00:00.000000', $swap], array_column($rows, 'starts_at'));
        $this->assertSame([$swap, $end], array_column($rows, 'ends_at'));
        $this->assertEqualsCanonicalizing([$continuous, $leaving], array_column($rows[0]['commitments'], 'public_reference'));
        $this->assertEqualsCanonicalizing([$continuous, $arriving], array_column($rows[1]['commitments'], 'public_reference'));
        $this->assertSame($pickup, collect($rows[0]['commitments'])->firstWhere('public_reference', $continuous)['starts_at']);

        $week = app(EquipmentReservationService::class)->week($f['requester'], $f['pool'], '2026-11-16');
        $shortfalls = array_values(array_filter($week['intervals'], fn ($interval) => $interval['shortage']));
        $this->assertSame([['starts_at' => '2026-11-20 00:30:00.000000', 'ends_at' => $end,
            'available_qty' => 0, 'shortage' => true]], $shortfalls);
    }

    public function test_only_active_unreleased_commitments_in_the_selected_week_are_flagged(): void
    {
        $f = Equipment::releasedForReturn(); // Two cameras remain in stock.
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:45', 'Asia/Manila'));
        $start = '2026-11-27 02:30:00.000000';
        $now = '2026-11-27 02:45:00.000000';
        $end = '2026-11-27 03:15:00.000000';
        [$active] = $this->hold($f, $start, $end, 3);
        [$cancelled] = $this->hold($f, $start, $end, 1, 'cancelled');
        [$expired] = $this->hold($f, $now, $end, 1, 'pending');
        [$ended] = $this->hold($f, $start, $now, 2);
        [$noShow, $absentOccurrence] = $this->hold($f, '2026-11-27 02:15:00.000000', $end, 2);
        DB::table('equipment_no_shows')->insert(['occurrence_id' => $absentOccurrence, 'recorded_by' => $f['custodian']->id,
            'recorded_at' => $now, 'reason' => 'Pickup window ended.']);
        [$nextWeek] = $this->hold($f, '2026-12-01 02:30:00.000000', '2026-12-01 03:15:00.000000', 3);
        DB::table('resources')->where('id', $f['pool'])->update(['retired_at' => $now]);
        Assignments::assign($f['reviewer'], $f['pool'], ['equipment.reconcile-assigned']);

        $current = $this->actingAs($f['reviewer'])->get(route(self::ROUTE, ['resource_id' => $f['pool']]))
            ->assertOk()->assertSee($active)->assertDontSee($cancelled)->assertDontSee($expired)
            ->assertDontSee($ended)->assertDontSee($noShow)->assertDontSee($f['reference'])->assertDontSee($nextWeek);
        $intervals = $current->viewData('shortages');
        $this->assertCount(1, $intervals);
        $this->assertSame([$now, $end, 1], [$intervals[0]['starts_at'], $intervals[0]['ends_at'], $intervals[0]['shortage_qty']]);
        $this->assertSame([$active], array_column($intervals[0]['commitments'], 'public_reference'));
        $this->get(route(self::ROUTE, ['resource_id' => $f['pool'], 'week_start' => '2026-12-03']))
            ->assertOk()->assertSee($nextWeek)->assertDontSee($active);
    }

    public function test_review_requires_current_view_and_reconciliation_access_on_the_same_pool(): void
    {
        $f = Equipment::make();
        $other = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Restricted pool', 'total_qty' => 1, 'unavailable_on_hand' => 1,
        ]);
        [$privateRef] = $this->hold([...$f, 'pool' => $other], '2026-11-20 02:00:00', '2026-11-20 03:00:00', 1);
        $index = route(self::ROUTE);
        $private = route(self::ROUTE, ['resource_id' => $other]);
        $this->get($index)->assertRedirect(route('login'));
        $unverified = User::factory()->unverified()->create();
        Assignments::assign($unverified, $other, self::GRANTS);
        $this->actingAs($unverified)->get($private)->assertRedirect(route('verification.notice'));

        $viewer = $f['reviewer'];
        Assignments::assign($viewer, $f['pool'], ['reservation.view-assigned']);
        Assignments::assign($viewer, $other, ['equipment.reconcile-assigned']);
        $this->actingAs($viewer)->get(route('dashboard'))->assertOk()->assertDontSee($index);
        $this->get($index)->assertForbidden()->assertDontSee($privateRef);
        Assignments::assign($viewer, $f['pool'], ['equipment.reconcile-assigned']);
        $this->get(route('dashboard'))->assertOk()->assertSee($index);
        $this->get($index)->assertOk()->assertDontSee($privateRef)->assertDontSee('Restricted pool');
        $this->get($private)->assertNotFound()->assertDontSee($privateRef);
        Assignments::assign($viewer, $other, ['reservation.view-assigned']);
        $this->get($private)->assertOk()->assertSeeText($privateRef);

        DB::table('staff_scopes')->where('user_id', $viewer->id)->where('resource_id', $other)
            ->where('capability', 'reservation.view-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->get($private)->assertNotFound()->assertDontSee($privateRef);
        $viewer->revokePermissionTo('equipment.reconcile-assigned');
        $this->get($index)->assertForbidden();
        $this->get(route('dashboard'))->assertOk()->assertDontSee($index);
    }

    public function test_shortage_pages_keep_all_affected_references_when_equal_sized_holds_swap(): void
    {
        $f = Equipment::make();
        Assignments::assign($f['reviewer'], $f['pool'], self::GRANTS);
        $start = CarbonImmutable::parse('2026-11-24 08:00', 'Asia/Manila')->utc();
        $stamp = 'Y-m-d H:i:s.u';
        [$continuous] = $this->hold($f, $start->format($stamp), $start->addMinutes(21 * 15)->format($stamp), 4);
        $rotating = [];
        for ($i = 0; $i < 21; $i++) {
            $from = $start->addMinutes($i * 15);
            [$reference] = $this->hold($f, $from->format($stamp), $from->addMinutes(15)->format($stamp), 2);
            $rotating[] = $reference;
        }

        $filters = ['resource_id' => $f['pool'], 'week_start' => '2026-11-23'];
        $first = $this->actingAs($f['reviewer'])->get(route(self::ROUTE, $filters))->assertOk()
            ->assertSeeText($continuous)->assertSeeTextInOrder(array_slice($rotating, 0, 20))->assertDontSee($rotating[20]);
        $first->assertSee('page=2');
        $second = $this->get(route(self::ROUTE, [...$filters, 'page' => 2]))->assertOk()
            ->assertSeeText($continuous)->assertSeeText($rotating[20]);
        foreach (array_slice($rotating, 0, 20) as $onFirstPage) {
            $second->assertDontSee($onFirstPage);
        }
    }

    public function test_invalid_pool_or_week_is_rejected_and_the_screen_supports_only_reads(): void
    {
        $f = Equipment::make();
        Assignments::assign($f['reviewer'], $f['pool'], self::GRANTS);
        $url = route(self::ROUTE);
        $this->actingAs($f['reviewer']);
        foreach ([['resource_id' => '01'], ['resource_id' => [$f['pool']]], ['resource_id' => '1e1'],
            ['week_start' => '2026-11-31'], ['week_start' => ['2026-11-20']], ['week_start' => '2026-11-09'], ['page' => '0'], ['page' => ['2']]] as $input) {
            $this->get($url.'?'.http_build_query($input))->assertStatus(422);
        }
        $this->post($url)->assertStatus(405);
    }

    private function hold(array $fixture, string $start, string $end, int $quantity, string $state = 'approved'): array
    {
        $reference = (string) Str::uuid();
        [, $occurrence] = Bookings::storedGroup($fixture, [
            'public_reference' => $reference, 'resource_id' => $fixture['pool'], 'decision_state' => $state,
            'requested_qty' => $quantity, 'fixed_expiry' => $start,
        ], ['starts_at' => $start, 'ends_at' => $end, 'state' => $state]);

        return [$reference, $occurrence];
    }
}
