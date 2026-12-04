<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentReceiptCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private const ROUTE = 'staff.equipment-receipt-corrections.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_staff_correct_a_closed_receipt_and_the_borrower_sees_the_reopened_balance_and_history(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        $service = app(EquipmentReservationService::class);
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.close-assigned']);
        $closure = $service->previewClosure($f['receiver'], $f['occurrence'], []);
        $service->closeLoan($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($closure));
        $this->travelTo(CarbonImmutable::parse('2026-11-27 11:16', 'Asia/Manila'));

        $actor = User::factory()->create();
        Assignments::assign($actor, $f['pool'], ['reservation.view-assigned', 'equipment.correct-assigned', 'overdue.view-assigned']);
        $index = route(self::ROUTE.'index');
        $show = route(self::ROUTE.'show', $f['occurrence']);
        $overdue = route('staff.equipment-overdue.index');
        $this->actingAs($actor)->get(route('dashboard'))->assertOk()->assertSee($index);
        $this->get($index)->assertOk()->assertSee($f['reference'])->assertSee($show);
        $this->get($show)->assertOk()->assertSee($f['reference'])->assertSee('name="corrected_good_qty"', false);
        $this->get($overdue)->assertOk()->assertDontSee($f['reference']);
        $availability = fn () => $service->availability($f['requester'], [...$f['window'], 'pickup_time' => '14:00', 'due_time' => '15:00'])['available_qty'];
        $this->assertEquals(5, $availability());

        $input = $this->correctionInput($f);
        $preview = $this->post(route(self::ROUTE.'preview', $f['occurrence']), $input)->assertOk()
            ->assertSee($input['reason'])->assertSee($input['evidence_ref'])->assertSee('name="confirm_correction"', false);
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_by' => $f['receiver']->id]);

        $confirm = ['confirm_correction' => '1', 'idempotency_key' => $preview->viewData('idempotencyKey')];
        $endpoint = route(self::ROUTE.'store', $f['occurrence']);
        $this->post($endpoint, $confirm)->assertRedirect();
        $this->post($endpoint, $confirm)->assertRedirect();
        $this->assertDatabaseCount('custody_receipts', 2);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null, 'closed_by' => null]);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.receipt-corrected')->count());
        $this->assertEquals(4, $availability());
        $this->get($overdue)->assertOk()->assertSee($f['reference'])->assertSeeText('Outstanding quantity · 1');
        $this->actingAs($f['receiver'])->post(route('staff.equipment-closures.preview', $f['occurrence']))->assertConflict();
        $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSeeTextInOrder(['Loan status', 'Open', 'Partially returned. 2 of 3 units received.'])
            ->assertSeeTextInOrder(['Returned in good condition', '2', 'Returned damaged', '0', 'Outstanding quantity', '1'])
            ->assertSeeTextInOrder(['Equipment return recorded', 'Loan closed', 'Receipt corrected'])
            ->assertSeeText('Receipt #'.$input['receipt_id'].': good units corrected from 3 to 2.')
            ->assertSeeText('Outstanding after correction · 1')->assertSeeText('Loan reopened.')
            ->assertSee($input['reason'])->assertDontSee($input['evidence_ref']);

        Equipment::recordReturn($f, 1, 0);
        $this->assertEquals(5, $availability());
        $this->actingAs($actor)->get($overdue)->assertOk()->assertDontSee($f['reference']);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $closure = $service->previewClosure($f['receiver'], $f['occurrence'], []);
        $service->closeLoan($f['receiver'], $f['occurrence'], Equipment::reviewedCustodyCommand($closure));
        $this->assertSame(2, DB::table('audit_events')->where('event_type', 'equipment.loan-closed')->count());
    }

    public function test_review_needs_verified_view_and_correction_grants_for_the_same_pool_and_excludes_the_borrower(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        $show = route(self::ROUTE.'show', $f['occurrence']);
        $index = route(self::ROUTE.'index');
        $this->get($show)->assertRedirect(route('login'));
        $actor = User::factory()->unverified()->create();
        Assignments::assign($actor, $f['pool'], ['equipment.correct-assigned']);
        $this->actingAs($actor)->get($show)->assertRedirect(route('verification.notice'));
        $actor->markEmailAsVerified();

        $otherPool = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Another pool', 'total_qty' => 1, 'unavailable_on_hand' => 0,
        ]);
        Assignments::assign($actor, $otherPool, ['reservation.view-assigned']);
        $this->get($show)->assertNotFound();
        $this->get(route('dashboard'))->assertOk()->assertDontSee($index);
        $this->actingAs($f['receiver'])->get($show)->assertNotFound();
        Assignments::assign($f['requester'], $f['pool'], ['reservation.view-assigned', 'equipment.correct-assigned']);
        $this->actingAs($f['requester'])->get($index)->assertOk()->assertDontSee($f['reference']);
        $this->get($show)->assertNotFound();
        $this->post(route(self::ROUTE.'preview', $f['occurrence']), $this->correctionInput($f))->assertNotFound();
        $this->assertDatabaseCount('custody_receipts', 1);
    }

    public function test_confirmation_is_bound_to_the_actor_and_reviewed_fields_and_rechecks_the_assignment(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        $reviewer = $f['receiver'];
        Assignments::assign($reviewer, $f['pool'], ['equipment.correct-assigned']);
        $preview = $this->actingAs($reviewer)->post(route(self::ROUTE.'preview', $f['occurrence']), $this->correctionInput($f))->assertOk();
        $key = $preview->viewData('idempotencyKey');
        $form = ['idempotency_key' => $key, 'confirm_correction' => '1'];
        $store = route(self::ROUTE.'store', $f['occurrence']);
        $this->post($store, ['idempotency_key' => $key])->assertStatus(422);
        $this->post($store, [...$form, 'corrected_good_qty' => '0'])->assertStatus(422);
        $other = User::factory()->create();
        Assignments::assign($other, $f['pool'], ['reservation.view-assigned', 'equipment.correct-assigned']);
        $this->actingAs($other)->post($store, $form)->assertConflict();
        DB::table('staff_scopes')->where('user_id', $reviewer->id)->where('resource_id', $f['pool'])
            ->where('capability', 'equipment.correct-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->actingAs($reviewer)->post($store, $form)->assertNotFound();
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.receipt-corrected']);
    }

    public function test_preview_rejects_invalid_counts_blank_notes_and_unreviewed_fields(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.correct-assigned']);
        $this->actingAs($f['receiver']);
        $preview = route(self::ROUTE.'preview', $f['occurrence']);
        $input = $this->correctionInput($f);
        foreach ([
            ['corrected_good_qty' => '-1'], ['corrected_good_qty' => '1.5'], ['receipt_id' => ['1']],
            ['reason' => '   '], ['evidence_ref' => '   '], ['damaged_delta' => '1'],
        ] as $invalid) {
            $this->post($preview, [...$input, ...$invalid])->assertStatus(422);
        }
        $this->assertDatabaseCount('custody_receipts', 1);
    }

    public function test_a_second_page_receipt_can_be_corrected_after_review_without_exposing_detail_after_view_access_ends(): void
    {
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 1, 0);
        Equipment::recordReturn($f, 2, 0);
        $receipts = DB::table('custody_receipts')->where('loan_id', $f['loan'])->orderBy('id')->pluck('id');
        $first = (string) $receipts[0];
        $second = (string) $receipts[1];
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.correct-assigned']);
        $this->actingAs($f['receiver']);
        $params = ['occurrence' => $f['occurrence'], 'cursor' => (new Cursor(['id' => $first]))->encode()];
        $this->get(route(self::ROUTE.'show', $params))->assertOk()->assertSee('name="receipt_id" value="'.$second.'"', false)
            ->assertDontSee('name="receipt_id" value="'.$first.'"', false);
        $preview = $this->post(route(self::ROUTE.'preview', $params), ['receipt_id' => $second, 'corrected_good_qty' => '0',
            'reason' => 'The second receipt counted cameras still on loan.', 'evidence_ref' => 'PRIVATE-RC-2'])->assertOk();
        DB::table('staff_scopes')->where('user_id', $f['receiver']->id)->where('resource_id', $f['pool'])
            ->where('capability', 'reservation.view-assigned')->update(['active' => 0, 'revision' => 1]);
        $confirm = ['confirm_correction' => '1', 'idempotency_key' => $preview->viewData('idempotencyKey')];
        $this->post(route(self::ROUTE.'store', $f['occurrence']), $confirm)->assertRedirect(route('dashboard'));
        $this->get(route(self::ROUTE.'show', $f['occurrence']))->assertNotFound()->assertDontSee('PRIVATE-RC-2');
        $this->assertDatabaseHas('custody_receipts', ['corrects_id' => $second, 'good_delta' => -2]);
        $this->assertDatabaseMissing('custody_receipts', ['corrects_id' => $first]);
    }

    public function test_unreviewed_confirmations_share_the_custody_write_limit(): void
    {
        $f = Equipment::releasedForReturn();
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.correct-assigned']);
        $this->actingAs($f['receiver']);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post(route(self::ROUTE.'store', $f['occurrence']))->assertStatus(422);
        }
        $this->post(route('staff.equipment-returns.store', $f['occurrence']))->assertTooManyRequests();
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    private function correctionInput(array $f): array
    {
        return [
            'receipt_id' => (string) DB::table('custody_receipts')->where('loan_id', $f['loan'])->soleValue('id'),
            'corrected_good_qty' => '2', 'reason' => 'The desk recount found two returned cameras.',
            'evidence_ref' => 'STAFF-ONLY-RECOUNT-41',
        ];
    }
}
