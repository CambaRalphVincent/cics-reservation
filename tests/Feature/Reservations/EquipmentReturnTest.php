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

class EquipmentReturnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_the_custodian_and_borrower_see_two_good_returns_then_one_damaged_return(): void
    {
        $f = Equipment::releasedForReturn();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:16:10', 'Asia/Manila'));
        $queue = route('staff.equipment-returns.index');
        $lookup = route('staff.equipment-returns.index', ['reference' => $f['reference']]);
        $show = route('staff.equipment-returns.show', $f['occurrence']);
        $store = route('staff.equipment-returns.store', $f['occurrence']);
        $this->actingAs($f['receiver'])->get(route('dashboard'))->assertOk()->assertSee($queue);
        $this->get($queue)->assertOk()->assertSee($f['reference'])->assertSee($show)
            ->assertSeeText('3 of 3')->assertSeeText('Occurrence 1')->assertSeeText('Due back (Manila time)')
            ->assertSeeText('Fri, 27 Nov 2026')->assertSeeText('11:15 AM');
        $this->get($show)->assertOk()->assertSee('name="good_qty"', false)
            ->assertSeeText('Enter between 1 and 3 units in total.')
            ->assertSeeText('Due back (Manila time)')->assertSeeText('Fri, 27 Nov 2026 · 11:15 AM')
            ->assertSee('datetime="2026-11-27T11:15:00+08:00"', false);
        $availability = fn () => app(EquipmentReservationService::class)->availability($f['requester'],
            [...$f['window'], 'pickup_time' => '14:00', 'due_time' => '15:00'])['available_qty'];
        $this->assertEquals(2, $availability());

        $first = $this->preview($f, 2, 0, 'Two working cameras.', 3, 1);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertEquals(2, $availability());
        $this->post($store, $first)->assertRedirect($show);
        $this->assertDatabaseHas('custody_receipts', ['loan_id' => $f['loan'], 'kind' => 'receipt',
            'actor_id' => $f['receiver']->id, 'good_delta' => 2, 'damaged_delta' => 0, 'reason' => 'Two working cameras.']);
        $this->assertDatabaseCount('condition_issues', 0);
        $this->assertDatabaseCount('inventory_events', 0);
        $this->assertEquals(4, $availability());
        $this->get($queue)->assertOk()->assertSee($f['reference'])->assertSeeText('1 of 3');
        $this->get($lookup)->assertOk()->assertSee($show);
        $this->get($show)->assertOk()->assertSeeText('Enter 1 unit in total.');
        $this->assertBorrowerBalance($f, 2, 0, 1);

        $this->actingAs($f['receiver']);
        $second = $this->preview($f, 0, 1, 'Cracked camera screen.', 1, 0);
        $this->post($store, $second)->assertRedirect($show);
        $damaged = DB::table('custody_receipts')->where('loan_id', $f['loan'])->where('damaged_delta', 1)->sole();
        $this->assertSame('Cracked camera screen.', $damaged->reason);
        $this->assertSame('2026-11-27 03:16:10', substr($damaged->recorded_at, 0, 19));
        $this->assertSame($damaged->recorded_at, $damaged->observed_at);
        $this->assertDatabaseHas('condition_issues', ['receipt_id' => $damaged->id, 'loan_id' => $f['loan'],
            'resource_id' => $f['pool'], 'opened_by' => $f['receiver']->id, 'opened_qty' => 1]);
        $this->assertDatabaseHas('inventory_events', ['receipt_id' => $damaged->id, 'command_id' => $damaged->command_id,
            'resource_id' => $f['pool'], 'actor_id' => $f['receiver']->id, 'unavailable_delta' => 1, 'total_delta' => 0]);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => 1]);
        $this->assertEquals(4, $availability());
        $this->assertDatabaseCount('custody_receipts', 2);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'released_qty' => 3, 'closed_at' => null, 'closed_by' => null]);
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved']);
        $this->assertSame(2, DB::table('audit_events')->where('subject_id', $f['group'])->where('actor_id', $f['receiver']->id)
            ->where('event_type', 'equipment.returned')->count());
        $this->get($queue)->assertOk()->assertDontSee($f['reference'])
            ->assertSeeText('No outstanding equipment returns for your assigned pools.');
        $this->get($lookup)->assertOk()->assertSeeText('No matching outstanding return.')->assertDontSee($show);
        $this->get($show)->assertOk()->assertSee('The loan is open.')->assertDontSee('name="good_qty"', false);
        $this->assertBorrowerBalance($f, 2, 1, 0);
        $this->actingAs($f['custodian'])->get(route('reservations.show', $f['group']))->assertNotFound();
    }

    public function test_reference_lookup_narrows_the_outstanding_returns_without_recording_a_receipt(): void
    {
        $f = Equipment::releasedForReturn();
        $otherReference = (string) Str::uuid();
        [, $otherOccurrence] = Bookings::storedGroup($f, [
            'resource_id' => $f['pool'], 'decision_state' => 'approved', 'public_reference' => $otherReference,
        ], ['state' => 'approved', 'starts_at' => '2026-11-27 02:15:00', 'ends_at' => '2026-11-27 03:15:00']);
        DB::table('equipment_loans')->insert([
            'occurrence_id' => $otherOccurrence, 'released_by' => $f['custodian']->id, 'released_qty' => 1,
            'released_at' => '2026-11-27 02:15:00', 'due_at' => '2026-11-27 03:15:00',
        ]);
        $queue = 'staff.equipment-returns.index';
        $show = route('staff.equipment-returns.show', $f['occurrence']);
        $before = Bookings::state();

        $this->actingAs($f['receiver'])->get(route($queue))->assertOk()
            ->assertSeeText($f['reference'])->assertSeeText($otherReference);
        $this->get(route($queue, ['reference' => strtoupper($f['reference'])]))->assertOk()
            ->assertSee($show)->assertSeeText($f['reference'])->assertDontSeeText($otherReference);

        foreach (['', substr($f['reference'], 0, 8), [$f['reference']], (string) Str::uuid()] as $miss) {
            $response = $this->get(route($queue, ['reference' => $miss]))->assertOk()->assertSeeText('No matching outstanding return.');
            $this->assertCount(0, $response->viewData('records'));
        }

        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 2);
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_qr_lookup_finds_only_the_targeted_outstanding_occurrence_and_honors_revocation(): void
    {
        $f = Equipment::releasedForReturn();
        $sibling = DB::table('reservation_occurrences')->insertGetId([
            'group_id' => $f['group'], 'sequence' => 2, 'state' => 'approved',
            'starts_at' => '2026-12-04 02:15:00', 'ends_at' => '2026-12-04 03:15:00',
        ]);
        DB::table('equipment_loans')->insert([
            'occurrence_id' => $sibling, 'released_by' => $f['custodian']->id, 'released_qty' => 3,
            'released_at' => '2026-12-04 02:15:00', 'due_at' => '2026-12-04 03:15:00',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:35', 'Asia/Manila'));
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256', $token);
        DB::table('reference_tokens')->insert([
            'group_id' => $f['group'], 'occurrence_id' => $sibling, 'token_hash' => $hash, 'expires_at' => '2026-12-05 00:00:00.000000',
        ]);
        $scan = route('staff.equipment-returns.scan');
        $show = route('staff.equipment-returns.show', $sibling);
        $other = route('staff.equipment-returns.show', $f['occurrence']);
        $before = Bookings::state();

        $queue = route('staff.equipment-returns.index');
        $this->actingAs($f['receiver'])->get($queue)->assertOk()->assertSeeInOrder([
            '<form method="get" action="'.$queue.'"', 'name="reference"', '</form>',
            '<form method="post" action="'.$scan.'"', 'name="_token"', 'name="lookup_token"', 'data-camera-start', 'data-camera-stop', '</form>',
        ], false);
        $this->post($scan, ['lookup_token' => $token])->assertOk()
            ->assertSee($show)->assertDontSee('href="'.$other.'"', false)->assertDontSee($token);
        DB::table('reference_tokens')->where('token_hash', $hash)->update(['revoked_at' => '2026-12-04 02:35:00.000000']);
        $this->post($scan, ['lookup_token' => $token])->assertOk()->assertSeeText('No matching outstanding return.')
            ->assertDontSee($show)->assertDontSee($other)->assertDontSee($token);
        $this->get(route('staff.equipment-returns.index', ['reference' => $f['reference']]))->assertOk()->assertSee($show)->assertSee($other);

        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 2);
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_qr_lookup_keeps_out_of_pool_and_self_borrowed_returns_private(): void
    {
        $f = Equipment::releasedForReturn();
        $token = bin2hex(random_bytes(32));
        DB::table('reference_tokens')->insert([
            'group_id' => $f['group'], 'token_hash' => hash('sha256', $token), 'expires_at' => '2026-11-28 00:00:00.000000',
        ]);
        $scan = route('staff.equipment-returns.scan');
        $show = route('staff.equipment-returns.show', $f['occurrence']);
        $input = ['lookup_token' => $token];
        $this->post($scan, $input)->assertRedirect(route('login'));
        $this->actingAs($f['custodian'])->post($scan, $input)->assertForbidden();

        $otherPool = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Other return desk',
            'total_qty' => 3, 'unavailable_on_hand' => 0]);
        $abilities = ['reservation.view-assigned', 'equipment.receive-assigned'];
        Assignments::assign($f['custodian'], $otherPool, $abilities);
        Assignments::assign($f['requester'], $f['pool'], $abilities);
        foreach ([$f['custodian'], $f['requester']] as $staff) {
            $this->actingAs($staff)->post($scan, $input)->assertOk()->assertSeeText('No matching outstanding return.')
                ->assertDontSee($show)->assertDontSee($f['reference'])->assertDontSee($token);
        }
        $this->actingAs($f['receiver'])->post($scan, $input)->assertOk()->assertSee($show)->assertDontSee($token);
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    #[DataProvider('singleFullReturns')]
    public function test_one_receipt_can_cover_the_entire_loan_without_implicitly_closing_it(int $good, int $damaged): void
    {
        $f = Equipment::releasedForReturn();
        $this->actingAs($f['receiver']);
        $form = $this->preview($f, $good, $damaged, 'Desk inspection complete.', 3, 0);
        $this->post(route('staff.equipment-returns.store', $f['occurrence']), $form)->assertRedirect();
        $this->assertDatabaseHas('custody_receipts', ['loan_id' => $f['loan'], 'good_delta' => $good, 'damaged_delta' => $damaged]);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'total_qty' => 5, 'unavailable_on_hand' => $damaged]);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $this->assertBorrowerBalance($f, $good, $damaged, 0);
        $this->assertDatabaseMissing('notification_outbox', ['occurrence_id' => $f['occurrence'], 'kind' => 'equipment.partial-receipt']);
    }

    public static function singleFullReturns(): array
    {
        return ['all good' => [3, 0], 'mixed condition' => [1, 2]];
    }

    public function test_guest_unverified_wrong_pool_and_own_loan_cannot_open_an_assigned_return(): void
    {
        $f = Equipment::releasedForReturn();
        $queue = route('staff.equipment-returns.index');
        $lookup = route('staff.equipment-returns.index', ['reference' => $f['reference']]);
        $show = route('staff.equipment-returns.show', $f['occurrence']);
        $preview = route('staff.equipment-returns.preview', $f['occurrence']);
        $input = ['good_qty' => '1', 'damaged_qty' => '0', 'condition_notes' => 'Good.'];
        $this->get($queue)->assertRedirect(route('login'));
        $this->post($preview, $input)->assertRedirect(route('login'));
        $other = User::factory()->unverified()->create();
        $otherPool = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Other pool',
            'total_qty' => 3, 'unavailable_on_hand' => 0]);
        Assignments::assign($other, $otherPool, ['reservation.view-assigned', 'equipment.receive-assigned']);
        $this->actingAs($other)->get($show)->assertRedirect(route('verification.notice'));
        $other->markEmailAsVerified();
        $this->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($lookup)->assertOk()->assertSeeText('No matching outstanding return.')->assertDontSee($show);
        $this->get($show)->assertNotFound();
        $this->post($preview, $input)->assertNotFound();

        $this->actingAs($f['custodian'])->get($queue)->assertForbidden();
        $this->get($lookup)->assertForbidden();
        $this->get($show)->assertNotFound();
        Assignments::assign($f['requester'], $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        $this->actingAs($f['requester'])->get($queue)->assertOk()->assertDontSee($f['reference']);
        $this->get($lookup)->assertOk()->assertSeeText('No matching outstanding return.')->assertDontSee($show);
        $this->get($show)->assertNotFound();
        $this->post($preview, $input)->assertNotFound();
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_unreleased_occurrence_is_excluded_from_returns(): void
    {
        $f = Equipment::approvedForRelease();
        Assignments::assign($f['custodian'], $f['pool'], ['equipment.receive-assigned']);
        $this->actingAs($f['custodian'])->get(route('staff.equipment-returns.index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.equipment-returns.show', $f['occurrence']))->assertNotFound();
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    #[DataProvider('badReceiptInputs')]
    public function test_invalid_receipts_cannot_progress_to_confirmation(array $override, int $status): void
    {
        $f = Equipment::releasedForReturn();
        $input = ['good_qty' => '1', 'damaged_qty' => '0', 'condition_notes' => 'Intact.', ...$override];
        $this->actingAs($f['receiver'])->post(route('staff.equipment-returns.preview', $f['occurrence']), $input)->assertStatus($status);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseMissing('command_receipts', ['operation' => 'custody.receive']);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'unavailable_on_hand' => 0]);
    }

    public static function badReceiptInputs(): array
    {
        return [
            'empty receipt' => [['good_qty' => '0'], 422],
            'negative' => [['damaged_qty' => '-1'], 422],
            'fraction' => [['good_qty' => '1.5'], 422],
            'no condition' => [['condition_notes' => '  '], 422],
            'oversized condition' => [['condition_notes' => str_repeat('z', 1001)], 422],
            'combined quantities exceed balance' => [['good_qty' => '2', 'damaged_qty' => '2'], 409],
            'client assigns custody actor' => [['actor_id' => '1'], 422],
        ];
    }

    public function test_only_the_previewed_actor_may_confirm_and_revoking_scope_blocks_confirmation(): void
    {
        $f = Equipment::releasedForReturn();
        $this->actingAs($f['receiver']);
        $form = $this->preview($f, 2, 0, 'Tested at the desk.', 3, 1);
        $other = User::factory()->create();
        Assignments::assign($other, $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        $store = route('staff.equipment-returns.store', $f['occurrence']);
        $response = $this->actingAs($other)->post($store, $form);
        $response->assertConflict();
        $this->actingAs($f['receiver']);
        DB::table('staff_scopes')->where('user_id', $f['receiver']->id)->where('resource_id', $f['pool'])
            ->where('capability', 'equipment.receive-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->post($store, $form)->assertNotFound();
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_confirmation_rejects_quantity_changes_and_requires_a_real_preview_and_explicit_confirmation(): void
    {
        $f = Equipment::releasedForReturn();
        $this->actingAs($f['receiver']);
        $store = route('staff.equipment-returns.store', $f['occurrence']);
        $form = $this->preview($f, 1, 0, 'Intact.', 3, 2);
        $this->post($store, [...$form, 'damaged_qty' => '2'])->assertStatus(422);
        $this->post($store, ['idempotency_key' => $form['idempotency_key']])->assertStatus(422);
        $unknown = $this->post($store, [...$form, 'idempotency_key' => (string) Str::uuid()]);
        $unknown->assertConflict();
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_confirmation_cannot_credit_a_sibling_occurrence_and_a_browser_retry_returns_the_original_receipt(): void
    {
        $f = Equipment::releasedForReturn();
        $sibling = DB::table('reservation_occurrences')->insertGetId([
            'group_id' => $f['group'], 'sequence' => 2, 'starts_at' => '2026-12-04 02:15:00', 'ends_at' => '2026-12-04 03:15:00',
            'state' => 'approved',
        ]);
        $otherLoan = DB::table('equipment_loans')->insertGetId([
            'occurrence_id' => $sibling, 'released_by' => $f['custodian']->id, 'released_qty' => 3,
            'released_at' => '2026-12-04 02:15:00', 'due_at' => '2026-12-04 03:15:00',
        ]);
        $this->travelTo(CarbonImmutable::parse('2026-12-04 10:35', 'Asia/Manila'));
        $this->actingAs($f['receiver']);
        $form = $this->preview($f, 1, 0, 'One intact camera from the November loan.', 3, 2);
        $this->post(route('staff.equipment-returns.store', (string) $sibling), $form)->assertConflict();
        $store = route('staff.equipment-returns.store', $f['occurrence']);
        $this->post($store, $form)->assertRedirect();
        $this->post($store, $form)->assertRedirect()->assertSessionHas('status', 'This equipment return was already recorded.');
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseMissing('custody_receipts', ['loan_id' => $otherLoan]);
    }

    public function test_losing_private_view_access_after_preview_does_not_disclose_the_loan_on_confirm(): void
    {
        $f = Equipment::releasedForReturn();
        $this->actingAs($f['receiver']);
        $form = $this->preview($f, 1, 0, 'One camera inspected.', 3, 2);
        $f['receiver']->revokePermissionTo('reservation.view-assigned');
        $this->get(route('staff.equipment-returns.show', $f['occurrence']))->assertNotFound();
        $this->post(route('staff.equipment-returns.store', $f['occurrence']), $form)->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertDontSee($f['reference'])->assertDontSee($f['requester']->email);
        $this->assertDatabaseHas('custody_receipts', ['loan_id' => $f['loan'], 'actor_id' => $f['receiver']->id, 'good_delta' => 1]);
    }

    public function test_repeated_invalid_confirmations_are_throttled_without_a_receipt(): void
    {
        $f = Equipment::releasedForReturn();
        $this->actingAs($f['receiver']);
        $store = route('staff.equipment-returns.store', $f['occurrence']);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post($store, [])->assertStatus(422);
        }
        $this->post($store, [])->assertTooManyRequests();
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.returned']);
    }

    private function preview(array $f, int $good, int $damaged, string $notes, int $before, int $after): array
    {
        $input = ['good_qty' => (string) $good, 'damaged_qty' => (string) $damaged, 'condition_notes' => $notes];
        $response = $this->post(route('staff.equipment-returns.preview', $f['occurrence']), $input)->assertOk();
        $preview = $response->viewData('preview');
        $this->assertEquals($before, $preview['outstanding_before']);
        $this->assertEquals($after, $preview['outstanding_after']);
        $response->assertSeeTextInOrder(['Outstanding quantity', (string) $before, 'Outstanding after this return', (string) $after])
            ->assertSee($notes)->assertSee('name="confirm_return"', false);
        $key = $response->viewData('idempotencyKey');
        $this->assertTrue(Str::isUuid($key));

        return ['idempotency_key' => $key, 'confirm_return' => '1'];
    }

    private function assertBorrowerBalance(array $f, int $good, int $damaged, int $outstanding): void
    {
        $owner = $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSeeTextInOrder(['Reservation status', 'Approved'])->assertSeeTextInOrder(['Loan status', 'Open'])
            ->assertSeeText('Equipment return recorded')->assertSee($f['receiver']->name);
        $owner->assertSeeTextInOrder(['Returned in good condition', (string) $good, 'Returned damaged', (string) $damaged,
            'Outstanding quantity', (string) $outstanding]);
    }
}
