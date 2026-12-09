<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentLoanResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_a_damaged_fully_received_loan_can_be_found_repaired_and_separately_closed(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $repairs = route('staff.equipment-repairs.index');
        $closures = route('staff.equipment-closures.index');
        $this->actingAs($actor)->get(route('dashboard'))->assertOk()->assertSee($repairs)->assertSee($closures);
        $this->get($repairs)->assertOk()->assertSee($f['reference'])->assertSee(route('staff.equipment-repairs.show', $occurrence));
        $this->get($closures)->assertOk()->assertSee($f['reference'])
            ->assertSeeText('3 of 3')->assertSeeText('Awaiting condition resolution')->assertSeeText('1 unresolved issue')
            ->assertDontSeeText('Ready for closure review');

        $input = $this->repairInput($f);
        $preview = $this->post(route('staff.equipment-repairs.preview', $occurrence), $input)->assertOk();
        $preview->assertSee($input['reason'])->assertSee($input['evidence_ref'])->assertSee('name="confirm_repair"', false);
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'unavailable_on_hand' => 1]);
        $form = ['idempotency_key' => $preview->viewData('idempotencyKey'), 'confirm_repair' => '1'];
        $repair = route('staff.equipment-repairs.store', $occurrence);
        $this->post($repair, $form)->assertRedirect();
        $this->post($repair, $form)->assertRedirect();
        $this->assertDatabaseCount('condition_events', 1);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $this->get($repairs)->assertOk()->assertDontSee($f['reference']);
        $this->get($closures)->assertOk()->assertSee($f['reference'])->assertSee(route('staff.equipment-closures.show', $occurrence))
            ->assertSeeText('3 of 3')->assertSeeText('Ready for closure review')->assertDontSeeText('Awaiting condition resolution');

        $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSeeTextInOrder(['Returned in good condition', '2', 'Returned damaged', '1', 'Outstanding quantity', '0'])
            ->assertSeeTextInOrder(['Loan status', 'Open'])
            ->assertSeeText('Damage resolved')->assertSee($input['reason'])->assertDontSee($input['evidence_ref'])
            ->assertDontSeeText('Loan closed');
        $detail = route('staff.equipment-closures.show', $occurrence);
        $this->actingAs($actor)->get($detail)->assertOk()
            ->assertSeeTextInOrder(['Units received', '3', 'of 3 released', 'Outstanding quantity', '0', 'Unresolved condition issues', '0'])
            ->assertSeeText('Ready for closure review')->assertSeeText('Preview loan closure')->assertDontSeeText('Close equipment loan');
        $preview = $this->post(route('staff.equipment-closures.preview', $occurrence))->assertOk();
        $preview->assertSeeText('Confirm loan closure')->assertSeeText('Back to review')->assertSee($detail)
            ->assertSeeText('Confirming closes this loan and queues a closure email for the borrower.')
            ->assertSee('name="confirm_closure"', false);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
        $confirm = ['idempotency_key' => $preview->viewData('idempotencyKey'), 'confirm_closure' => '1'];
        $close = route('staff.equipment-closures.store', $occurrence);
        $this->post($close, $confirm)->assertRedirect();
        $this->post($close, $confirm)->assertRedirect();
        $this->get($detail)->assertOk()->assertSeeText('Closed loan')->assertSeeText('Closed at (Manila)')
            ->assertSeeText(CarbonImmutable::now('Asia/Manila')->format('d M Y H:i:s'))
            ->assertDontSeeText('Preview loan closure')->assertDontSee('name="confirm_closure"', false);
        $this->get($closures)->assertOk()->assertDontSee($f['reference'])
            ->assertSeeText('No fully received loans await closure in your assigned pools.');
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_by' => $actor->id]);
        $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()
            ->assertSeeTextInOrder(['Reservation status', 'Approved'])->assertSeeTextInOrder(['Loan status', 'Closed'])
            ->assertSeeTextInOrder(['Equipment return recorded', 'Damage resolved', 'Loan closed'])->assertSee($actor->name);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.loan-closed')->count());
    }

    public function test_unverified_wrong_pool_and_self_custody_requests_cannot_review_the_loan(): void
    {
        $f = Equipment::damagedForInspection();
        $otherPool = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Other pool', 'total_qty' => 1, 'unavailable_on_hand' => 0,
        ]);
        $other = User::factory()->unverified()->create();
        $grants = ['reservation.view-assigned', 'equipment.condition-assigned', 'equipment.reconcile-assigned', 'equipment.close-assigned'];
        Assignments::assign($other, $otherPool, $grants);
        Assignments::assign($f['requester'], $f['pool'], $grants);
        foreach (['repairs' => $this->repairInput($f), 'closures' => []] as $area => $input) {
            $name = 'staff.equipment-'.$area;
            $show = route($name.'.show', $f['occurrence']);
            $preview = route($name.'.preview', $f['occurrence']);
            if ($area === 'repairs') {
                $this->get($show)->assertRedirect(route('login'));
                $this->post($preview, $input)->assertRedirect(route('login'));
                $this->actingAs($other)->get($show)->assertRedirect(route('verification.notice'));
                $other->markEmailAsVerified();
            }
            foreach ([$other, $f['requester']] as $denied) {
                $this->actingAs($denied)->get(route($name.'.index'))->assertOk()->assertDontSee($f['reference']);
                $this->get($show)->assertNotFound();
                $this->post($preview, $input)->assertNotFound();
            }
        }
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
    }

    public function test_repair_requires_both_pool_capabilities_and_closure_has_independent_authority(): void
    {
        $f = Equipment::damagedForInspection();
        $repair = route('staff.equipment-repairs.show', $f['occurrence']);
        $closure = route('staff.equipment-closures.show', $f['occurrence']);
        $actor = User::factory()->create();
        Assignments::assign($actor, $f['pool'], ['reservation.view-assigned', 'equipment.reconcile-assigned']);
        $this->actingAs($actor)->get($repair)->assertNotFound();
        Assignments::assign($actor, $f['pool'], ['equipment.condition-assigned']);
        $this->get($repair)->assertOk()->assertSee($f['reference']);
        $this->get($closure)->assertNotFound();
        $closer = User::factory()->create();
        Assignments::assign($closer, $f['pool'], ['reservation.view-assigned', 'equipment.close-assigned']);
        $this->actingAs($closer)->get($repair)->assertNotFound();
        $this->get($closure)->assertOk()->assertSee($f['reference'])
            ->assertSeeText('Resolve the open condition issues before closing this loan.')
            ->assertDontSeeText('Preview loan closure');
        $this->post(route('staff.equipment-closures.preview', $f['occurrence']))->assertConflict();
    }

    #[DataProvider('invalidInspectionInputs')]
    public function test_a_repair_preview_rejects_invalid_quantities_actions_notes_and_unreviewed_fields(array $overrides, int $status): void
    {
        $f = Equipment::damagedForInspection();
        $response = $this->actingAs($f['receiver'])->post(route('staff.equipment-repairs.preview', $f['occurrence']),
            [...$this->repairInput($f), ...$overrides]);
        $response->assertStatus($status);
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'unavailable_on_hand' => 2]);
    }

    public static function invalidInspectionInputs(): array
    {
        return [
            'zero units' => [['quantity' => '0'], 422],
            'fractional units' => [['quantity' => '1.5'], 422],
            'more than this issue' => [['quantity' => '3'], 409],
            'unknown action' => [['action' => 'write-off'], 422],
            'blank reason' => [['reason' => '   '], 422],
            'blank evidence' => [['evidence_ref' => '   '], 422],
            'actor injection' => [['actor_id' => '7'], 422],
        ];
    }

    public function test_repair_and_closure_require_their_own_review_and_recheck_the_actors_authority(): void
    {
        $f = Equipment::damagedForInspection(2, 1);
        $target = $f['occurrence'];
        $repair = route('staff.equipment-repairs.store', $target);
        $close = route('staff.equipment-closures.store', $target);
        $preview = $this->actingAs($f['receiver'])->post(route('staff.equipment-repairs.preview', $target), $this->repairInput($f))->assertOk();
        $key = $preview->viewData('idempotencyKey');
        $this->post($repair, ['idempotency_key' => $key])->assertStatus(422);
        $form = ['idempotency_key' => $key, 'confirm_repair' => '1'];
        $this->post($repair, [...$form, 'quantity' => '2'])->assertStatus(422);
        $this->post($close, ['idempotency_key' => $key, 'confirm_closure' => '1'])->assertConflict();
        $other = User::factory()->create();
        Assignments::assign($other, $f['pool'], ['reservation.view-assigned', 'equipment.condition-assigned', 'equipment.reconcile-assigned']);
        $this->actingAs($other)->post($repair, $form)->assertConflict();
        DB::table('staff_scopes')->where('user_id', $f['receiver']->id)->where('resource_id', $f['pool'])
            ->where('capability', 'equipment.reconcile-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->actingAs($f['receiver'])->post($repair, $form)->assertNotFound();
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
    }

    public function test_repeated_unreviewed_confirmations_share_a_rate_limit_across_repair_and_closure(): void
    {
        $f = Equipment::damagedForInspection();
        $this->actingAs($f['receiver']);
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->post(route('staff.equipment-repairs.store', $f['occurrence']))->assertStatus(422);
        }
        $this->post(route('staff.equipment-closures.store', $f['occurrence']))->assertTooManyRequests();
        $this->assertDatabaseCount('condition_events', 0);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'closed_at' => null]);
    }

    private function repairInput(array $f): array
    {
        return ['issue_id' => $f['issue'], 'action' => 'repair', 'quantity' => '1',
            'reason' => 'Replaced the cracked screen and checked the display.', 'evidence_ref' => 'Synthetic desk record 17'];
    }
}
