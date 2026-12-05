<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\TestCase;

class EquipmentMissingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_custodian_and_borrower_see_the_missing_balance_then_linked_recovery(): void
    {
        $f = Equipment::releasedForMissingReview();
        Equipment::recordReturn($f, 2, 0);
        $occurrence = $f['occurrence'];
        $request = route('reservations.show', $f['group']);
        $missing = 'staff.equipment-missing.';
        $recover = 'staff.equipment-recoveries.';
        $this->actingAs($f['receiver'])->get(route('dashboard'))->assertOk()
            ->assertSee(route($missing.'index'))->assertSee(route($recover.'index'));
        $this->get(route($missing.'index'))->assertOk()->assertSee($f['reference'])->assertSee(route($missing.'show', $occurrence));
        $this->get(route($recover.'index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route($missing.'show', $occurrence))->assertOk()->assertSee('name="quantity"', false);
        $input = Equipment::missingInput();
        $preview = $this->post(route($missing.'preview', $occurrence), $input)->assertOk()
            ->assertSee($input['reason'])->assertSee($input['evidence_ref'])->assertSee('name="confirm_missing"', false);
        $this->assertDatabaseCount('condition_issues', 0);
        $confirm = ['idempotency_key' => $preview->viewData('idempotencyKey'), 'confirm_missing' => '1'];
        $this->post(route($missing.'store', $occurrence), $confirm)->assertRedirect();
        $this->post(route($missing.'store', $occurrence), $confirm)->assertRedirect();
        $issueId = (string) DB::table('condition_issues')->soleValue('id');
        $this->get(route($recover.'index'))->assertOk()->assertSee($f['reference'])->assertSee(route($recover.'show', $occurrence));
        $this->actingAs($f['requester'])->get($request)->assertOk()->assertSee('Approved')
            ->assertSeeText('Missing equipment reported')->assertSee($f['receiver']->name)->assertSee($input['reason'])
            ->assertDontSee($input['evidence_ref'])->assertSeeTextInOrder(['Outstanding quantity', '1'])
            ->assertSeeTextInOrder(['Reported missing', '1']);

        $this->actingAs($f['receiver'])->get(route($recover.'show', $occurrence))->assertOk()->assertSee($f['reference']);
        $recovery = Equipment::recoveryInput($issueId);
        $preview = $this->post(route($recover.'preview', $occurrence), $recovery)->assertOk()
            ->assertSee($recovery['condition_notes'])->assertSee($recovery['evidence_ref'])->assertSee('name="confirm_recovery"', false);
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);
        $confirm = ['idempotency_key' => $preview->viewData('idempotencyKey'), 'confirm_recovery' => '1'];
        $this->post(route($recover.'store', $occurrence), $confirm)->assertRedirect();
        $this->post(route($recover.'store', $occurrence), $confirm)->assertRedirect();
        $this->get(route($recover.'index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route($missing.'index'))->assertOk()->assertDontSee($f['reference']);
        $this->actingAs($f['requester'])->get($request)->assertOk()->assertSeeText('Missing equipment reported')
            ->assertSeeText('Missing equipment recovered')->assertSee($recovery['condition_notes'])->assertSee('Open')
            ->assertDontSee($input['evidence_ref'])->assertDontSee($recovery['evidence_ref'])
            ->assertSeeTextInOrder(['Returned in good condition', '3'])->assertSeeTextInOrder(['Outstanding quantity', '0'])
            ->assertSeeTextInOrder(['Reported missing', '0']);
        $this->assertDatabaseCount('custody_receipts', 2);
        $this->assertDatabaseCount('equipment_missing_recoveries', 1);
    }

    public function test_ordinary_return_preview_shows_how_many_outstanding_units_are_reported_missing(): void
    {
        $f = Equipment::releasedForMissingReview();
        $actor = $f['receiver'];
        $occurrence = $f['occurrence'];
        $service = app(EquipmentReservationService::class);
        $missing = $service->previewMissing($actor, $occurrence, Equipment::missingInput(1));
        $service->observeMissing($actor, $occurrence, Equipment::reviewedCustodyCommand($missing));

        $response = $this->actingAs($actor)->post(route('staff.equipment-returns.preview', $occurrence), [
            'good_qty' => '2', 'damaged_qty' => '0', 'condition_notes' => 'Two units received in good condition.',
        ])->assertOk()->assertSee('name="confirm_return"', false);

        $text = strip_tags($response->getContent());
        $this->assertMatchesRegularExpression('/Outstanding quantity\s*3\b/', $text);
        $this->assertMatchesRegularExpression('/Reported missing\s*1\b/', $text);
        $this->assertMatchesRegularExpression('/Outstanding after this return\s*1\b/', $text);
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_ordinary_returns_limit_unflagged_units_and_only_link_to_recovery_for_assigned_condition_staff(): void
    {
        $f = Equipment::releasedForMissingReview();
        $occurrence = $f['occurrence'];
        $actor = $f['receiver'];
        $service = app(EquipmentReservationService::class);
        $preview = $service->previewMissing($actor, $occurrence, Equipment::missingInput(2));
        $service->observeMissing($actor, $occurrence, Equipment::reviewedCustodyCommand($preview));
        $returns = route('staff.equipment-returns.show', $occurrence);
        $ordinaryForm = route('staff.equipment-returns.preview', $occurrence);
        $recovery = route('staff.equipment-recoveries.show', $occurrence);
        $this->actingAs($actor)->get($returns)->assertOk()->assertSee($ordinaryForm)
            ->assertSee('max="1"', false)->assertSee($recovery);

        Equipment::recordReturn($f, 1, 0);
        $this->get($returns)->assertOk()->assertSeeText('All outstanding units are reported missing.')
            ->assertDontSee($ordinaryForm)->assertSee($recovery);

        $receiveOnly = User::factory()->create();
        Assignments::assign($receiveOnly, $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        $this->actingAs($receiveOnly)->get($returns)->assertOk()->assertDontSee($ordinaryForm)->assertDontSee($recovery);
        $this->get($recovery)->assertNotFound();
    }

    public function test_review_requires_verification_same_pool_and_a_custodian_other_than_the_borrower(): void
    {
        $f = Equipment::releasedForMissingReview();
        $wrongPool = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Different camera pool', 'total_qty' => 3, 'unavailable_on_hand' => 0,
        ]);
        $wrongActor = User::factory()->unverified()->create();
        $abilities = ['reservation.view-assigned', 'equipment.condition-assigned', 'equipment.receive-assigned'];
        Assignments::assign($wrongActor, $wrongPool, $abilities);
        Assignments::assign($f['requester'], $f['pool'], $abilities);
        $flows = ['staff.equipment-missing.', 'staff.equipment-recoveries.'];
        foreach ($flows as $flow) {
            $this->get(route($flow.'show', $f['occurrence']))->assertRedirect(route('login'));
        }
        $this->actingAs($wrongActor);
        foreach ($flows as $flow) {
            $this->get(route($flow.'show', $f['occurrence']))->assertRedirect(route('verification.notice'));
        }
        $wrongActor->markEmailAsVerified();
        foreach ([$wrongActor, $f['requester']] as $denied) {
            $this->actingAs($denied);
            foreach ($flows as $flow) {
                $this->get(route($flow.'index'))->assertOk()->assertDontSee($f['reference']);
                $this->get(route($flow.'show', $f['occurrence']))->assertNotFound();
                $this->post(route($flow.'preview', $f['occurrence']), [])->assertNotFound();
                $this->post(route($flow.'store', $f['occurrence']), [])->assertStatus($denied->is($f['requester']) ? 403 : 404);
            }
        }
        $this->assertDatabaseCount('condition_issues', 0);
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    public function test_observer_needs_condition_authority_and_recovery_also_needs_receipt_authority_for_that_pool(): void
    {
        $f = Equipment::releasedForReturn();
        $observer = User::factory()->create();
        Assignments::assign($observer, $f['pool'], ['reservation.view-assigned', 'equipment.condition-assigned']);
        $missing = 'staff.equipment-missing.';
        $recovery = 'staff.equipment-recoveries.';
        $target = $f['occurrence'];
        $this->actingAs($f['receiver'])->get(route($missing.'show', $target))->assertNotFound();
        $preview = $this->actingAs($observer)->post(route($missing.'preview', $target), Equipment::missingInput())->assertOk();
        $key = $preview->viewData('idempotencyKey');
        $this->post(route($missing.'store', $target), ['idempotency_key' => $key])->assertStatus(422);
        $form = ['idempotency_key' => $key, 'confirm_missing' => '1'];
        $this->post(route($missing.'store', $target), [...$form, 'quantity' => '2'])->assertStatus(422);
        $this->post(route($missing.'store', $target), $form)->assertRedirect();
        $input = Equipment::recoveryInput((string) DB::table('condition_issues')->soleValue('id'));
        $this->post(route($recovery.'preview', $target), $input)->assertNotFound();
        $this->actingAs($f['receiver'])->post(route($recovery.'preview', $target), $input)->assertNotFound();
        Assignments::assign($observer, $f['pool'], ['equipment.receive-assigned']);
        $preview = $this->actingAs($observer)->post(route($recovery.'preview', $target), $input)->assertOk();
        $form = ['idempotency_key' => $preview->viewData('idempotencyKey'), 'confirm_recovery' => '1'];
        $this->post(route($recovery.'store', $target), [...$form, 'issue_id' => $input['issue_id']])->assertStatus(422);
        DB::table('staff_scopes')->where('user_id', $observer->id)->where('resource_id', $f['pool'])
            ->where('capability', 'equipment.condition-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->post(route($recovery.'store', $target), $form)->assertNotFound();
        $this->assertDatabaseCount('custody_receipts', 0);
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_quantities_evidence_and_unreviewed_fields_cannot_be_confirmed(string $flow, array $overrides, int $status): void
    {
        $f = Equipment::releasedForMissingReview();
        $target = $f['occurrence'];
        $this->actingAs($f['receiver']);
        if ($flow === 'recoveries') {
            $service = app(EquipmentReservationService::class);
            $preview = $service->previewMissing($f['receiver'], $target, Equipment::missingInput());
            $service->observeMissing($f['receiver'], $target, Equipment::reviewedCustodyCommand($preview));
            $input = Equipment::recoveryInput((string) DB::table('condition_issues')->soleValue('id'));
        } else {
            $input = Equipment::missingInput();
        }
        $this->post(route('staff.equipment-'.$flow.'.preview', $target), [...$input, ...$overrides])->assertStatus($status);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);
    }

    public static function invalidInputs(): array
    {
        return [
            'zero observations' => ['missing', ['quantity' => '0'], 422],
            'fractional observation' => ['missing', ['quantity' => '1.5'], 422],
            'above physical outstanding' => ['missing', ['quantity' => '4'], 409],
            'blank reason' => ['missing', ['reason' => '  '], 422],
            'no observation reference' => ['missing', ['evidence_ref' => ''], 422],
            'forged actor' => ['missing', ['actor_id' => '1'], 422],
            'no recovered units' => ['recoveries', ['good_qty' => '0'], 422],
            'negative quantity' => ['recoveries', ['damaged_qty' => '-1'], 422],
            'quantity exceeds selected issue' => ['recoveries', ['good_qty' => '2'], 409],
            'no recovery reference' => ['recoveries', ['evidence_ref' => '   '], 422],
            'nonexistent missing issue' => ['recoveries', ['issue_id' => '98765'], 404],
        ];
    }

    public function test_unreviewed_confirmation_attempts_use_the_shared_custody_rate_limit(): void
    {
        $f = Equipment::releasedForMissingReview();
        $this->actingAs($f['receiver']);
        for ($i = 0; $i < 6; $i++) {
            $this->post(route('staff.equipment-missing.store', $f['occurrence']))->assertStatus(422);
        }
        $this->post(route('staff.equipment-recoveries.store', $f['occurrence']))->assertTooManyRequests();
        $this->assertDatabaseCount('condition_issues', 0);
    }
}
