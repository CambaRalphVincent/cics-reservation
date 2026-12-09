<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Closure;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\RoomBookingFixtures as Fixtures;
use Tests\Support\RoomDecisionFixtures;
use Tests\TestCase;

class RoomReservationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC'));
    }

    public function test_preview_does_not_write_and_submission_commits_claims_audit_receipt_and_outbox(): void
    {
        $fixture = Fixtures::make();
        $before = Fixtures::state();
        $preview = $this->service()->preview($fixture['requester'], $fixture['input']);
        $this->assertSame($before, Fixtures::state());
        $this->assertSame('2026-11-20 01:00:00', substr($preview['starts_at'], 0, 19));
        $this->assertSame('2026-11-17 09:00:00', substr($preview['filing_deadline'], 0, 19));
        $this->assertSame('2026-11-18 01:00:00', substr($preview['pending_reminder_at'], 0, 19));
        $result = $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        $this->assertFalse($result['replayed']);
        $this->assertSame('pending', $result['state']);
        $this->assertDatabaseCount('reservation_groups', 1);
        $this->assertDatabaseCount('reservation_occurrences', 1);
        $this->assertDatabaseCount('room_claims', 2);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertGreaterThanOrEqual(1, DB::table('notification_outbox')->count());
        $this->assertDatabaseHas('reservation_groups', ['id' => $result['group_id'], 'requester_id' => $fixture['requester']->id]);
    }

    public function test_guests_cannot_reach_booking_or_owner_routes(): void
    {
        $fixture = Fixtures::make();
        [$group] = Fixtures::storedGroup($fixture);
        foreach (['reservations.index', 'reservations.create', 'reservations.preview'] as $name) {
            $this->get(route($name))->assertRedirect(route('login'));
        }
        foreach (['reservations.show', 'reservations.letter', 'reservations.cancel-preview'] as $name) {
            $this->get(route($name, $group))->assertRedirect(route('login'));
        }
        $this->post(route('reservations.create'), ['picker' => 'search', 'room_search' => 'room'])->assertRedirect(route('login'));
        $this->post(route('reservations.preview'), $fixture['input'])->assertRedirect(route('login'));
        $this->post(route('reservations.store'), $fixture['input'])->assertRedirect(route('login'));
        $this->post(route('reservations.cancel', $group), [])->assertRedirect(route('login'));
    }

    public function test_booking_screens_require_review_and_redirect_to_saved_details(): void
    {
        $fixture = Fixtures::make();
        $this->actingAs($fixture['requester'])->get(route('reservations.create'))->assertOk();
        $this->post(route('reservations.preview'), $fixture['input'])->assertOk()->assertSee($fixture['input']['purpose']);
        $this->assertDatabaseCount('reservation_groups', 0);
        $response = $this->post(route('reservations.store'), Fixtures::command($fixture));
        $group = DB::table('reservation_groups')->sole();
        $response->assertRedirect(route('reservations.show', (string) $group->id));
        $this->get(route('reservations.show', (string) $group->id))->assertOk()->assertSee($fixture['input']['purpose'])
            ->assertSeeTextInOrder(['Reservation status', 'Pending approval'])->assertDontSeeText('Loan status')
            ->assertSeeTextInOrder(['Schedule', 'Manila time', 'Friday, 20 Nov 2026', '9:00 AM', '10:00 AM'])
            ->assertSee($group->public_reference)->assertSee(route('reservations.letter', $group->id))
            ->assertSee(route('reservations.cancel-preview', $group->id))
            ->assertSeeTextInOrder(['Email delivery', 'Request submitted', 'Queued for sending'])->assertDontSeeText('reservation.submitted');
        $this->get(route('reservations.index'))->assertOk()->assertSee($group->public_reference)
            ->assertSeeText('New room request')->assertSeeText('New equipment request');
    }

    public function test_opening_the_room_preview_url_returns_to_the_form(): void
    {
        $fixture = Fixtures::make();
        $before = Fixtures::state();
        $this->actingAs($fixture['requester'])->get(route('reservations.preview', $fixture['input']))
            ->assertRedirect(route('reservations.create'))->assertSessionMissing('room_booking_reviews');
        $this->assertSame($before, Fixtures::state());
    }

    public function test_room_preview_validation_returns_to_the_form_with_the_draft_after_a_conflict(): void
    {
        $fixture = Fixtures::make();
        Fixtures::storedGroup($fixture);
        $before = Fixtures::state();
        $preview = route('reservations.preview');
        $this->actingAs($fixture['requester'])->post($preview, $fixture['input'])
            ->assertConflict()->assertViewIs('reservations.create');

        $draft = [...$fixture['input'], 'date' => '2026-11-18'];
        $redirect = $this->from($preview)->post($preview, $draft)->assertRedirect(route('reservations.create'))
            ->assertSessionHasErrors('date')->assertSessionMissing('room_booking_reviews');
        $sessionCookie = config('session.cookie');
        $this->withCookie($sessionCookie, $redirect->getCookie($sessionCookie)->getValue())
            ->get(route('reservations.create'))->assertOk()->assertSeeText('Filing closed')
            ->assertViewHas('draft', $draft);
        $this->assertSame($before, Fixtures::state());
    }

    public function test_room_request_picker_finds_rooms_beyond_the_first_page_and_keeps_an_incomplete_draft(): void
    {
        $rooms = [];
        foreach (range(1, 20) as $number) {
            $rooms[] = ['kind' => 'room', 'label' => "Lecture Room {$number}"];
        }
        DB::table('resources')->insert($rooms);
        $fixture = Fixtures::make();
        $target = (string) DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Studio 207']);
        $draft = [...$fixture['input'], 'end_time' => '', 'purpose' => 'Synthetic rehearsal & planning'];
        $url = route('reservations.create');
        $this->actingAs($fixture['requester']);
        $before = Fixtures::state();

        $entry = $this->get(route('reservations.create', ['resource_id' => $fixture['room']]))->assertOk()
            ->assertDontSeeText('Studio 207');
        $selectedRoom = 'string(//select[@name="resource_id"]//option[@selected]/@value)';
        $this->assertSame($fixture['room'], $this->availabilityMarkup($entry->getContent())->evaluate($selectedRoom));

        $search = $this->post($url, [...$draft, 'picker' => 'search', 'room_search' => '207'])->assertOk()
            ->assertViewHas('resources', fn ($rooms) => $rooms->pluck('label')->all() === ['Studio 207'])
            ->assertSeeText('1 matching room on this page.')->assertSeeText('Studio 207');
        $form = $this->availabilityMarkup($search->getContent());
        $this->assertSame($fixture['room'], $form->evaluate($selectedRoom));
        $this->assertSame($draft['purpose'], $form->evaluate('normalize-space(//textarea[@name="purpose"])'));
        $this->assertSame($draft['start_time'], $form->evaluate('string(//input[@name="start_time"]/@value)'));
        $this->assertSame('', $form->evaluate('string(//input[@name="end_time"]/@value)'));

        $cleared = $this->post($url, [...$draft, 'resource_id' => $target, 'picker' => 'clear', 'room_search' => '207'])
            ->assertOk()->assertSeeText('Lecture Room 1')->assertSeeText('Studio 207');
        $this->assertSame($target, $this->availabilityMarkup($cleared->getContent())->evaluate($selectedRoom));
        $this->assertSame($before, Fixtures::state());
    }

    public function test_room_request_picker_pages_affiliations_without_losing_the_schedule_or_putting_it_in_a_url(): void
    {
        $fixture = Fixtures::make();
        foreach (range(1, 20) as $number) {
            $name = "Synthetic Club {$number}";
            $affiliation = DB::table('affiliations')->insertGetId([
                'name' => $name, 'normalized_name' => strtolower($name), 'kind' => 'organization',
                'adviser_or_head_name' => 'Synthetic Adviser', 'active' => true,
            ]);
            DB::table('user_affiliations')->insert([
                'user_id' => $fixture['requester']->id, 'affiliation_id' => $affiliation,
                'confirmed_by' => $fixture['reviewer']->id, 'confirmed_at' => now(),
            ]);
        }
        $draft = $fixture['input'];
        $search = $this->actingAs($fixture['requester'])->post(route('reservations.create'), [
            ...$draft, 'picker' => 'search', 'room_search' => 'Synthetic Room',
        ])->assertOk()->assertDontSeeText('Synthetic Club 20');
        $form = $this->availabilityMarkup($search->getContent());
        $next = $form->evaluate('string(//button[contains(@formaction, "memberships_cursor=")]/@formaction)');
        $this->assertNotSame('', $next);
        foreach ($form->query('//@formaction | //form/@action | //a/@href') as $attribute) {
            parse_str(parse_url($attribute->value, PHP_URL_QUERY) ?: '', $query);
            $this->assertSame([], array_intersect_key($query, $draft));
        }

        $second = $this->post($next, [...$draft, 'room_search' => 'Synthetic Room'])
            ->assertOk()->assertSeeText('Synthetic Club 20');
        $form = $this->availabilityMarkup($second->getContent());
        foreach (['resource_id', 'user_affiliation_id'] as $field) {
            $this->assertSame($draft[$field], $form->evaluate("string(//select[@name='{$field}']//option[@selected]/@value)"));
        }
        foreach (['date', 'start_time', 'end_time'] as $field) {
            $this->assertSame($draft[$field], $form->evaluate("string(//input[@name='{$field}']/@value)"));
        }
        $this->assertSame($draft['purpose'], $form->evaluate('normalize-space(//textarea[@name="purpose"])'));
    }

    public function test_my_reservations_shows_new_request_links_to_staff_only_with_requester_eligibility_and_membership(): void
    {
        $f = Fixtures::make();
        $result = $this->service()->submit($f['requester'], Fixtures::command($f));
        RoomDecisionFixtures::assign($f['reviewer'], $f['room']);
        $this->actingAs($f['reviewer'])->get(route('reservations.index'))->assertOk()
            ->assertSee(route('staff.room-decisions.index'))->assertDontSee($result['public_reference'])
            ->assertDontSee(route('reservations.create'))->assertDontSee(route('equipment-reservations.create'))
            ->assertSee(route('availability.rooms'))->assertSee(route('availability.equipment'));

        RoomDecisionFixtures::assign($f['requester'], $f['room']);
        $this->actingAs($f['requester'])->get(route('reservations.index'))->assertOk()
            ->assertSee(route('staff.room-decisions.index'))->assertSee($result['public_reference'])
            ->assertSee(route('reservations.create'))->assertSee(route('equipment-reservations.create'));
    }

    public function test_requester_sees_their_email_delivery_status_without_staff_diagnostics(): void
    {
        $f = Fixtures::make();
        $result = $this->service()->submit($f['requester'], Fixtures::command($f));
        $this->actingAs($f['requester']);
        $detail = route('reservations.show', $result['group_id']);
        $notice = DB::table('notification_outbox')->where('group_id', $result['group_id'])
            ->where('recipient_id', $f['requester']->id)->where('kind', 'reservation.submitted');

        foreach (['sending' => 'Sending', 'sent' => 'Accepted by mail service', 'failed' => 'Delivery failed', 'suppressed' => 'Not sent'] as $state => $label) {
            $notice->update(['delivery_state' => $state, 'last_error' => 'Private transport diagnostic']);
            $this->get($detail)->assertOk()->assertSeeTextInOrder(['Email delivery', 'Request submitted', $label])
                ->assertDontSee('Private transport diagnostic')->assertDontSeeText('reservation.submitted');
        }

        $notice->update(['recipient_id' => $f['reviewer']->id, 'delivery_state' => 'failed']);
        $this->get($detail)->assertOk()->assertDontSeeText('Delivery failed')->assertDontSee('Private transport diagnostic');
    }

    public function test_requester_sees_the_twenty_most_recent_email_notices_first(): void
    {
        $f = Fixtures::make();
        [$group] = Fixtures::storedGroup($f);
        $kinds = ['reservation.submitted', ...array_fill(0, 19, 'reservation.pending-reminder'), 'reservation.expired'];
        $rows = [];
        foreach ($kinds as $index => $kind) {
            $rows[] = ['group_id' => $group, 'recipient_id' => $f['requester']->id, 'kind' => $kind,
                'logical_key' => 'synthetic-notice-'.$index, 'due_at' => now()->utc(), 'payload' => '{}'];
        }
        DB::table('notification_outbox')->insert($rows);

        $response = $this->actingAs($f['requester'])->get(route('reservations.show', $group))->assertOk()
            ->assertSeeTextInOrder(['Email delivery', 'Request expired', 'Pending request reminder'])
            ->assertDontSeeText('Request submitted');
        $this->assertCount(20, $response->viewData('notifications'));
    }

    public function test_normal_form_csrf_fields_are_removed_before_strict_domain_validation(): void
    {
        $fixture = Fixtures::make();
        $this->actingAs($fixture['requester'])->withSession(['_token' => 'synthetic-csrf-token']);
        $this->post(route('reservations.preview'), [...$fixture['input'], '_token' => 'synthetic-csrf-token', 'room_search' => 'Synthetic'])
            ->assertOk()->assertViewIs('reservations.preview');
        $this->post(route('reservations.preview'), [...$fixture['input'], 'unrecognized' => 'value'])
            ->assertSessionHasErrors('request');
        $this->post(route('reservations.store'), [...Fixtures::command($fixture), '_token' => 'synthetic-csrf-token'])->assertRedirect();
        $group = DB::table('reservation_groups')->sole();
        $this->post(route('reservations.cancel', (string) $group->id), [
            '_token' => 'synthetic-csrf-token', 'expected_version' => '0', 'reason' => 'Synthetic form cancellation',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertRedirect();
        $this->assertDatabaseHas('reservation_groups', ['id' => $group->id, 'decision_state' => 'cancelled']);
        // This proves form/domain integration. Laravel skips real CSRF enforcement
        // in HTTP tests; the owner still performs the browser CSRF acceptance check.
    }

    public function test_stale_confirmation_keeps_the_reviewed_versions_instead_of_silently_refreshing_them(): void
    {
        $fixture = Fixtures::make();
        $preview = $this->actingAs($fixture['requester'])->post(route('reservations.preview'), $fixture['input'])->assertOk();
        $key = $preview->viewData('idempotencyKey');
        $data = $preview->viewData('preview');
        DB::table('resources')->where('id', $fixture['room'])->increment('version');
        $this->post(route('reservations.store'), [...$data['input'], ...$data['versions'], 'idempotency_key' => $key])
            ->assertStatus(409)->assertSee('name="expected_resource_version" value="0"', false)
            ->assertSee('name="idempotency_key" value="'.$key.'"', false);
        $this->assertDatabaseCount('reservation_groups', 0);
    }

    public function test_missing_settings_or_timetable_fails_closed_without_writes(): void
    {
        $fixture = Fixtures::make();
        DB::table('system_settings')->delete();
        $before = Fixtures::state();
        $this->assertStatus(409, fn () => $this->service()->preview($fixture['requester'], $fixture['input']));
        DB::table('system_settings')->insert(['id' => 1, 'active_term_id' => $fixture['term'], 'active_policy_version_id' => $fixture['policy']]);
        DB::table('terms')->where('id', $fixture['term'])->update(['active_import_id' => null]);
        $this->assertStatus(409, fn () => $this->service()->preview($fixture['requester'], $fixture['input']));
        $this->assertSame($before, Fixtures::state());
    }

    public function test_an_unreviewed_room_is_not_assumed_to_have_an_empty_timetable(): void
    {
        $fixture = Fixtures::make();
        $room = (string) DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Unreviewed synthetic room']);
        $before = Fixtures::state();
        $this->assertStatus(409, fn () => $this->service()->preview($fixture['requester'], [...$fixture['input'], 'resource_id' => $room]));
        $this->assertStatus(409, fn () => $this->service()->availability($fixture['requester'], $room, '2026-11-16'));
        $this->actingAs($fixture['requester'])->get(route('availability.rooms', ['resource_id' => $room, 'week' => '2026-11-16']))
            ->assertOk()->assertSee('role="alert"', false)->assertSeeText('This room is not covered by the reviewed active timetable.')
            ->assertDontSeeText('No calendar entries this week.')->assertDontSeeText('Request this room');
        $this->assertSame($before, Fixtures::state());
    }

    #[DataProvider('authorityChanges')]
    public function test_current_identity_and_membership_are_rechecked_after_preview(string $change): void
    {
        $fixture = Fixtures::make();
        // Another user's active membership must never keep this requester's booking links visible.
        Fixtures::additionalRequester($fixture['reviewer'], $fixture['affiliation']);
        $command = Fixtures::command($fixture);
        match ($change) {
            'email' => DB::table('users')->where('id', $fixture['requester']->id)->update(['email_verified_at' => null]),
            'eligibility' => DB::table('users')->where('id', $fixture['requester']->id)->update(['eligibility_state' => 'withdrawn', 'eligibility_confirmed_by' => null, 'eligibility_confirmed_at' => null]),
            'self-confirmed eligibility' => DB::table('users')->where('id', $fixture['requester']->id)->update(['eligibility_confirmed_by' => $fixture['requester']->id]),
            'membership' => DB::table('user_affiliations')->where('id', $fixture['membership'])->update(['withdrawn_at' => now()->utc()->format('Y-m-d H:i:s.u')]),
            'self-confirmed membership' => DB::table('user_affiliations')->where('id', $fixture['membership'])->update(['confirmed_by' => $fixture['requester']->id]),
            'confirmation' => DB::table('user_affiliations')->where('id', $fixture['membership'])->update(['confirmed_by' => null, 'confirmed_at' => null]),
            'affiliation' => DB::table('affiliations')->where('id', $fixture['affiliation'])->update(['active' => false]),
        };
        Gate::before(fn () => true);
        $before = Fixtures::state();
        $this->assertStatus(403, fn () => $this->service()->submit($fixture['requester'], $command));
        $this->actingAs($fixture['requester']->fresh())->get(route('reservations.index'))->assertOk()
            ->assertDontSee(route('reservations.create'))->assertDontSee(route('equipment-reservations.create'))
            ->assertSee(route('availability.rooms'))->assertSee(route('availability.equipment'));
        $this->assertSame($before, Fixtures::state());
    }

    public static function authorityChanges(): array
    {
        return array_map(fn ($value) => [$value], ['email', 'eligibility', 'self-confirmed eligibility', 'membership', 'confirmation', 'self-confirmed membership', 'affiliation']);
    }

    public function test_another_requesters_membership_is_rejected(): void
    {
        $fixture = Fixtures::make();
        [, $membership] = Fixtures::additionalRequester($fixture['reviewer'], $fixture['affiliation']);
        $this->assertStatus(403, fn () => $this->service()->preview($fixture['requester'], [...$fixture['input'], 'user_affiliation_id' => $membership]));
        $this->assertDatabaseCount('reservation_groups', 0);
    }

    public function test_retirement_after_review_blocks_submission_without_rewriting_existing_history(): void
    {
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        DB::table('resources')->where('id', $fixture['room'])->update(['retired_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
        $before = Fixtures::state();
        $this->assertStatus(409, fn () => $this->service()->submit($fixture['requester'], $command));
        $this->assertSame($before, Fixtures::state());
    }

    public function test_an_equipment_resource_cannot_enter_the_room_submission_service(): void
    {
        $fixture = Fixtures::make();
        $equipment = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Synthetic type boundary', 'total_qty' => 1, 'unavailable_on_hand' => 0,
        ]);
        $this->assertStatus(404, fn () => $this->service()->preview($fixture['requester'], [...$fixture['input'], 'resource_id' => $equipment]));
        $this->assertDatabaseCount('reservation_groups', 0);
    }

    #[DataProvider('revisionChanges')]
    public function test_stale_reviewed_revisions_are_rejected_without_partial_writes(string $table, string $field): void
    {
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        DB::table($table)->increment($field);
        $before = Fixtures::state();
        $this->assertStatus(409, fn () => $this->service()->submit($fixture['requester'], $command));
        $this->assertSame($before, Fixtures::state());
    }

    public static function revisionChanges(): array
    {
        return [['users', 'identity_revision'], ['affiliations', 'revision'], ['resources', 'version'],
            ['terms', 'revision'], ['system_settings', 'config_revision'], ['system_settings', 'calendar_revision']];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_or_protected_inputs_do_not_create_records(array $overrides): void
    {
        $fixture = Fixtures::make();
        $before = Fixtures::state();
        try {
            $this->service()->preview($fixture['requester'], array_replace($fixture['input'], $overrides));
            $this->fail('Invalid booking input was accepted.');
        } catch (ValidationException $exception) {
            $this->assertNotEmpty($exception->errors());
        }
        $this->assertSame($before, Fixtures::state());
    }

    public static function invalidInputs(): array
    {
        return [
            'off-grid start' => [['start_time' => '09:10']], 'off-grid end' => [['end_time' => '10:15']],
            'seconds' => [['start_time' => '09:00:01']], 'reversed' => [['end_time' => '08:30']],
            'too early' => [['start_time' => '06:30']], 'too late' => [['end_time' => '19:30']],
            'over eight hours' => [['start_time' => '07:00', 'end_time' => '15:30']],
            'invalid calendar date' => [['date' => '2026-11-31']], 'Sunday' => [['date' => '2026-11-22']],
            'outside term' => [['date' => '2027-01-01']], 'empty purpose' => [['purpose' => '   ']],
            'forged owner' => [['requester_id' => '999']], 'forged approval' => [['decision_state' => 'approved']],
            'equipment quantity' => [['requested_qty' => '2']], 'recurrence' => [['repeat' => 'weekly']],
        ];
    }

    public function test_exact_filing_cutoff_passes_but_the_following_instant_fails(): void
    {
        $fixture = Fixtures::make();
        $this->travelTo(CarbonImmutable::parse('2026-11-17 09:00:00', 'UTC'));
        $this->service()->preview($fixture['requester'], $fixture['input']);
        $this->travelTo(CarbonImmutable::parse('2026-11-17 09:00:00.000001', 'UTC'));
        $this->expectException(ValidationException::class);
        $this->service()->preview($fixture['requester'], $fixture['input']);
    }

    public function test_holidays_change_the_working_day_deadline_and_closures_block_the_interval(): void
    {
        $fixture = Fixtures::make();
        DB::table('calendar_exceptions')->insert(['term_id' => $fixture['term'], 'kind' => 'holiday',
            'starts_at' => '2026-11-16 16:00:00.000000', 'ends_at' => '2026-11-17 16:00:00.000000', 'reason' => 'Synthetic holiday']);
        $preview = $this->service()->preview($fixture['requester'], $fixture['input']);
        $this->assertSame('2026-11-16 09:00:00', substr($preview['filing_deadline'], 0, 19));
        DB::table('calendar_exceptions')->insert(['term_id' => $fixture['term'], 'resource_id' => $fixture['room'], 'kind' => 'closure',
            'starts_at' => '2026-11-20 01:30:00.000000', 'ends_at' => '2026-11-20 02:30:00.000000', 'reason' => 'Synthetic closure']);
        $this->expectException(ValidationException::class);
        $this->service()->preview($fixture['requester'], $fixture['input']);
    }

    public function test_overlap_is_rejected_and_adjacent_booking_is_allowed(): void
    {
        $fixture = Fixtures::make();
        $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        $before = Fixtures::state();
        $this->assertStatus(409, fn () => $this->service()->preview($fixture['requester'], $fixture['input']));
        $this->assertSame($before, Fixtures::state());
        $this->service()->submit($fixture['requester'], Fixtures::command($fixture, ['start_time' => '10:00', 'end_time' => '11:00']));
        $this->assertDatabaseCount('room_claims', 4);
    }

    public function test_active_classes_block_submission_even_without_a_class_claim_fixture(): void
    {
        $fixture = Fixtures::make();
        DB::table('class_blocks')->insert(['import_id' => $fixture['import'], 'resource_id' => $fixture['room'],
            'starts_at' => '2026-11-20 01:00:00.000000', 'ends_at' => '2026-11-20 02:00:00.000000']);
        $this->assertStatus(409, fn () => $this->service()->preview($fixture['requester'], $fixture['input']));
        $this->assertDatabaseCount('reservation_groups', 0);
    }

    public function test_submit_replay_rechecks_authority_and_rejects_changed_payload(): void
    {
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        $first = $this->service()->submit($fixture['requester'], $command);
        $before = Fixtures::state();
        $again = $this->service()->submit($fixture['requester'], $command);
        $this->assertTrue($again['replayed']);
        $this->assertSame($first['group_id'], $again['group_id']);
        $this->assertSame($before, Fixtures::state());
        $this->assertStatus(409, fn () => $this->service()->submit($fixture['requester'], [...$command, 'purpose' => 'Different payload']));
        DB::table('users')->where('id', $fixture['requester']->id)->update(['email_verified_at' => null]);
        $this->assertStatus(403, fn () => $this->service()->submit($fixture['requester'], $command));
        $this->assertSame($before, Fixtures::state());
    }

    public function test_shared_pending_quota_counts_equipment_and_releases_a_fully_cancelled_group(): void
    {
        $fixture = Fixtures::make();
        $equipment = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Synthetic Camera', 'total_qty' => 10, 'unavailable_on_hand' => 0]);
        for ($i = 0; $i < 3; $i++) {
            Fixtures::storedGroup($fixture, ['resource_id' => $equipment]);
        }
        $this->assertStatus(409, fn () => $this->service()->preview($fixture['requester'], $fixture['input']));
        $group = DB::table('reservation_groups')->orderBy('id')->first();
        DB::table('reservation_occurrences')->where('group_id', $group->id)->update(['state' => 'cancelled']);
        $this->assertSame('pending', $this->service()->submit($fixture['requester'], Fixtures::command($fixture))['state']);
    }

    public function test_cancellation_review_allows_correcting_the_reason_without_reloading(): void
    {
        $fixture = Fixtures::make();
        [$group] = Fixtures::storedGroup($fixture);
        $review = route('reservations.cancel-preview', $group);
        $reload = route('reservations.cancel-preview', ['reservation' => $group, 'fresh' => 1]);
        $details = route('reservations.show', $group);
        $page = $this->actingAs($fixture['requester'])->get($review)->assertOk()->assertDontSee($reload);
        $form = $this->availabilityMarkup($page->getContent());
        $this->assertSame($details, $form->evaluate('string(//a[normalize-space(.)="Keep request"]/@href)'));
        $input = [
            'expected_version' => $form->evaluate('string(//input[@name="expected_version"]/@value)'),
            'idempotency_key' => $form->evaluate('string(//input[@name="idempotency_key"]/@value)'),
            'reason' => str_repeat('r', 1001),
        ];

        $url = route('reservations.cancel', $group);
        $failure = $this->post($url, $input)->assertUnprocessable()->assertDontSee($reload);
        $form = $this->availabilityMarkup($failure->getContent());
        $this->assertSame($input['reason'], $form->evaluate('string(//textarea[@name="reason"])'));
        $this->assertSame($input['idempotency_key'], $form->evaluate('string(//input[@name="idempotency_key"]/@value)'));
        $this->assertCount(1, $form->query('//form[input[@name="expected_version"]]//button[@type="submit" and not(@disabled)]'));

        $this->post($url, [...$input, 'reason' => 'Meeting moved online.'])->assertRedirect($details);
        $this->assertDatabaseHas('reservation_groups', ['id' => $group, 'decision_state' => 'cancelled']);
    }

    #[DataProvider('blockedCancellationReviews')]
    public function test_cancellation_review_recovers_from_stale_or_invalid_review_fields(int $currentVersion, string $key, int $status): void
    {
        $fixture = Fixtures::make();
        [$group] = Fixtures::storedGroup($fixture, ['version' => $currentVersion]);
        $review = route('reservations.cancel-preview', $group);
        $reload = route('reservations.cancel-preview', ['reservation' => $group, 'fresh' => 1]);
        $input = ['expected_version' => '0', 'idempotency_key' => $key, 'reason' => 'Meeting moved online.'];

        $failure = $this->actingAs($fixture['requester'])->post(route('reservations.cancel', $group), $input)
            ->assertStatus($status)->assertSee($reload)->assertSeeText($input['reason']);
        $form = $this->availabilityMarkup($failure->getContent());
        $this->assertCount(1, $form->query('//form[input[@name="expected_version"]]//button[@type="submit" and @disabled]'));
        $this->assertSame($key, $form->evaluate('string(//input[@name="idempotency_key"]/@value)'));

        $cookie = config('session.cookie');
        $this->withCookie($cookie, $failure->getCookie($cookie)->getValue())->get($review)
            ->assertOk()->assertSee($reload)->assertSeeText($input['reason']);
        $fresh = $this->get($reload)->assertOk()->assertDontSee($reload)->assertSessionMissing('room_cancellation_failed');
        $form = $this->availabilityMarkup($fresh->getContent());
        $this->assertSame((string) $currentVersion, $form->evaluate('string(//input[@name="expected_version"]/@value)'));
        $newKey = $form->evaluate('string(//input[@name="idempotency_key"]/@value)');
        $this->assertTrue(Str::isUuid($newKey));
        $this->assertNotSame($key, $newKey);
        $this->assertCount(1, $form->query('//form[input[@name="expected_version"]]//button[@type="submit" and not(@disabled)]'));
        $this->assertDatabaseHas('reservation_groups', ['id' => $group, 'decision_state' => 'pending']);
    }

    public static function blockedCancellationReviews(): array
    {
        return [
            'outdated review' => [1, '127eb906-bf5d-424e-a501-2e121cc321b8', 409],
            'unusable action key at the current version' => [0, 'invalid-key', 422],
        ];
    }

    public function test_owner_rights_survive_email_eligibility_and_membership_changes(): void
    {
        $fixture = Fixtures::make();
        $result = $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        DB::table('users')->where('id', $fixture['requester']->id)->update(['email_verified_at' => null, 'eligibility_state' => 'withdrawn',
            'eligibility_confirmed_by' => null, 'eligibility_confirmed_at' => null]);
        DB::table('user_affiliations')->where('id', $fixture['membership'])->update(['withdrawn_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
        $this->actingAs($fixture['requester']->fresh());
        foreach (['reservations.show', 'reservations.letter', 'reservations.cancel-preview'] as $route) {
            $this->get(route($route, $result['group_id']))->assertOk();
        }
        $this->get(route('reservations.index'))->assertOk()->assertSee($result['public_reference'])
            ->assertDontSeeText('New room request')->assertDontSeeText('New equipment request');
        $this->get(route('reservations.create'))->assertRedirect(route('verification.notice'));
        $cancel = ['expected_version' => '0', 'reason' => 'Synthetic cancellation', 'idempotency_key' => (string) Str::uuid()];
        $this->post(route('reservations.cancel', $result['group_id']), $cancel)->assertRedirect(route('reservations.show', $result['group_id']));
        $this->assertDatabaseCount('room_claims', 0);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $result['group_id'], 'state' => 'cancelled']);
        $this->assertTrue($this->service()->cancel($fixture['requester'], $result['group_id'], $cancel)['replayed']);
    }

    public function test_other_users_cannot_read_print_or_cancel_even_with_a_blanket_gate(): void
    {
        $fixture = Fixtures::make();
        $result = $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        Gate::before(fn () => true);
        $before = Fixtures::state();
        $this->actingAs($fixture['reviewer']);
        foreach (['reservations.show', 'reservations.letter', 'reservations.cancel-preview'] as $route) {
            $response = $this->get(route($route, $result['group_id']));
            $this->assertContains($response->status(), [403, 404]);
            $response->assertDontSee($fixture['input']['purpose']);
        }
        $response = $this->post(route('reservations.cancel', $result['group_id']), ['expected_version' => '0', 'reason' => 'Unauthorized', 'idempotency_key' => (string) Str::uuid()]);
        $this->assertContains($response->status(), [403, 404]);
        $this->assertSame($before, Fixtures::state());
    }

    public function test_letter_escapes_text_and_preserves_saved_resource_and_signatory_names(): void
    {
        $fixture = Fixtures::make();
        $originalRoom = DB::table('resources')->where('id', $fixture['room'])->value('label');
        $originalAffiliation = DB::table('affiliations')->where('id', $fixture['affiliation'])->value('name');
        $result = $this->service()->submit($fixture['requester'], Fixtures::command($fixture, ['purpose' => '<script>alert(1)</script>']));
        DB::table('resources')->where('id', $fixture['room'])->update(['label' => 'Renamed Room']);
        DB::table('affiliations')->where('id', $fixture['affiliation'])->update(['name' => 'Renamed Circle', 'adviser_or_head_name' => 'Replacement Signatory']);
        $before = Fixtures::state();
        $this->actingAs($fixture['requester'])->get(route('reservations.letter', $result['group_id']))->assertOk()
            ->assertSee($originalRoom)->assertSee($originalAffiliation)->assertSee('Synthetic Adviser')
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)->assertDontSee('<script>alert(1)</script>', false);
        $this->assertSame($before, Fixtures::state());
    }

    public function test_room_availability_picker_opens_the_selected_week_and_keeps_booking_actions_in_context(): void
    {
        $fixture = Fixtures::make();
        $this->actingAs($fixture['requester']);
        $room = ['resource_id' => $fixture['room']];
        $label = DB::table('resources')->where('id', $fixture['room'])->value('label');

        $picker = $this->get(route('availability.rooms'))->assertOk()
            ->assertDontSeeText('Request this room');
        $pickerDom = $this->availabilityMarkup($picker->getContent());
        $this->assertSame('Room availability', $pickerDom->evaluate('normalize-space(//h1)'));
        $rowText = $pickerDom->evaluate('normalize-space(//main//a[@href="'.route('availability.rooms', $room).'"])');
        $this->assertStringContainsString($label, $rowText);
        $this->assertStringContainsString('View timetable', $rowText);

        $week = $this->get(route('availability.rooms', [...$room, 'week' => '2026-11-16']))->assertOk()
            ->assertSeeText('No calendar entries this week. Booking rules still apply.');
        $weekDom = $this->availabilityMarkup($week->getContent());
        $this->assertSame($label, $weekDom->evaluate('normalize-space(//h1)'));
        $this->assertStringContainsString('What can block a booking?', $weekDom->evaluate('normalize-space(//main//details/summary)'));
        $destinations = [
            'Choose another room' => route('availability.rooms'),
            'Previous week' => route('availability.rooms', [...$room, 'week' => '2026-11-09']),
            'Next week' => route('availability.rooms', [...$room, 'week' => '2026-11-23']),
            'Request this room' => route('reservations.create', $room),
        ];
        foreach ($destinations as $action => $url) {
            $this->assertStringContainsString($action, $weekDom->evaluate('normalize-space(//main//a[@href="'.$url.'"])'));
        }

        $fixture['requester']->forceFill(['email_verified_at' => null])->save();
        $unverified = $this->actingAs($fixture['requester'])->get(route('availability.rooms'))->assertOk()
            ->assertSeeText($label)->assertDontSeeText('View timetable')->assertDontSee(route('availability.rooms', $room));
        $verifyRow = '//main//a[@href="'.route('verification.notice').'" and contains(., "'.$label.'")]';
        $this->assertStringContainsString('Verify email', $this->availabilityMarkup($unverified->getContent())->evaluate('normalize-space('.$verifyRow.')'));
    }

    public function test_room_availability_search_finds_rooms_across_pages_and_returns_to_the_filtered_list(): void
    {
        $earlierRooms = [];
        foreach (range(100, 119) as $number) {
            $earlierRooms[] = ['kind' => 'room', 'label' => "West Lab {$number}"];
        }
        DB::table('resources')->insert($earlierRooms);
        $fixture = Fixtures::make();
        $target = 'West Lab 204';
        DB::table('resources')->where('id', $fixture['room'])->update(['label' => $target]);
        DB::table('resources')->insert(['kind' => 'room', 'label' => 'Art Studio']);
        $this->actingAs($fixture['requester']);

        $this->get(route('availability.rooms', ['q' => ' ']))->assertOk()
            ->assertSeeText('West Lab 100')->assertDontSeeText($target);
        $this->get(route('availability.rooms', ['q' => '204']))->assertOk()
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === [$target]);

        $first = $this->get(route('availability.rooms', ['q' => 'st LaB']))->assertOk()
            ->assertDontSeeText($target);
        $nextUrl = $first->viewData('rooms')->nextPageUrl();
        $this->assertNotNull($nextUrl);
        $second = $this->get($nextUrl)->assertOk()
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === [$target]);
        $list = $this->availabilityMarkup($second->getContent());
        $searchForm = '//main//form[.//input[@name="q"]]';
        $this->assertSame(route('availability.rooms'), $list->evaluate("string({$searchForm}/@action)"));
        $this->assertCount(0, $list->query("{$searchForm}//input[@name='cursor']"));
        $this->assertSame(route('availability.rooms'), $list->evaluate('string(//main//a[contains(., "Clear search")]/@href)'));

        $roomUrl = $list->evaluate('string(//main//a[contains(., "West Lab 204")]/@href)');
        $room = $this->get($roomUrl)->assertOk()->assertSeeText($target);
        $timetable = $this->availabilityMarkup($room->getContent());
        $weekUrl = $timetable->evaluate('string(//main//a[contains(., "Next week")]/@href)');
        $week = $this->get($weekUrl)->assertOk()->assertSeeText($target)->assertSeeText('November 23, 2026');
        $timetable = $this->availabilityMarkup($week->getContent());
        $backUrl = $timetable->evaluate('string(//main//a[contains(., "Choose another room")]/@href)');
        $returned = $this->get($backUrl)->assertOk()
            ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === [$target]);
        $this->assertSame('st LaB', $this->availabilityMarkup($returned->getContent())->evaluate('string(//main//input[@name="q"]/@value)'));
    }

    public function test_room_availability_search_matches_literal_characters_only_in_active_room_labels(): void
    {
        $fixture = Fixtures::make();
        $target = 'Workshop 50%_A!';
        DB::table('resources')->where('id', $fixture['room'])->update(['label' => $target]);
        DB::table('resources')->insert(['kind' => 'room', 'label' => 'Workshop 500XA?']);
        DB::table('resources')->insert(['kind' => 'room', 'label' => 'Workshop 50%_A! retired', 'retired_at' => now()]);
        DB::table('resources')->insert(['kind' => 'equipment', 'label' => 'Workshop 50%_A! kit', 'total_qty' => 2, 'unavailable_on_hand' => 0]);
        $this->actingAs($fixture['requester']);

        foreach (['50%', '_A', 'A!'] as $query) {
            $this->get(route('availability.rooms', ['q' => $query]))->assertOk()
                ->assertViewHas('rooms', fn ($rooms) => $rooms->pluck('label')->all() === [$target]);
        }
        $this->get(route('availability.rooms', ['q' => 'unlisted']))->assertOk()->assertSeeText('No rooms match your search.');
        foreach ([['invalid'], str_repeat('x', 256)] as $query) {
            $this->get(route('availability.rooms', ['q' => $query]))->assertUnprocessable();
        }
    }

    public function test_room_timetable_displays_local_dates_and_times_for_same_day_and_overnight_entries(): void
    {
        $this->actingAs(User::factory()->make(['id' => 1]));
        // Direct view rendering skips the HTTP kernel that normally binds the signed-in user.
        request()->setUserResolver($this->app['auth']->userResolver());
        $page = $this->view('reservations.availability', [
            'rooms' => [], 'roomSearch' => '', 'failure' => null, 'canStartRequest' => false,
            'availability' => [
                'resource' => ['id' => '12', 'label' => 'Synthetic seminar room'],
                'week_start' => '2026-12-07', 'previous_week' => '2026-11-30', 'next_week' => '2026-12-14',
                'last_import_at' => '2026-12-01 00:00:00',
                'intervals' => [
                    ['starts_at' => '2026-12-11 02:00:00', 'ends_at' => '2026-12-11 03:00:00', 'state' => 'approved'],
                    ['starts_at' => '2026-12-11 15:30:00', 'ends_at' => '2026-12-11 17:00:00', 'state' => 'exam'],
                ],
            ],
        ]);

        $dom = $this->availabilityMarkup((string) $page);
        $entries = $dom->query('//main//*[contains(concat(" ", normalize-space(@class), " "), " room-entries ")]/li');
        $this->assertCount(2, $entries);
        $sameDay = $dom->evaluate('normalize-space(.)', $entries->item(0));
        $this->assertStringContainsString('Friday, December 11, 2026', $sameDay);
        $this->assertStringContainsString('10:00 AM to 11:00 AM', $sameDay);
        $this->assertStringContainsString('Unavailable', $sameDay);
        $this->assertStringContainsString('Approved reservation', $sameDay);

        $overnight = $dom->evaluate('normalize-space(.)', $entries->item(1));
        $this->assertMatchesRegularExpression('/From.*Friday, December 11, 2026.*11:30 PM.*Until.*Saturday, December 12, 2026.*1:00 AM/', $overnight);
        $this->assertStringContainsString('Exam notice', $overnight);
        $this->assertStringNotContainsString('Unavailable', $overnight);
    }

    public function test_shared_availability_hides_requester_and_purpose(): void
    {
        $fixture = Fixtures::make();
        $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        $this->actingAs($fixture['reviewer'])->get(route('availability.rooms', ['resource_id' => $fixture['room'], 'week' => '2026-11-16']))
            ->assertOk()->assertDontSee($fixture['requester']->email)->assertDontSee($fixture['input']['purpose']);
    }

    public function test_expiry_releases_pending_claims_once_and_preserves_approved_claims(): void
    {
        $fixture = Fixtures::make();
        $result = $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        [$approved, $occurrence] = Fixtures::storedGroup($fixture, ['decision_state' => 'approved'],
            ['state' => 'approved', 'starts_at' => '2026-11-20 02:00:00.000000', 'ends_at' => '2026-11-20 02:30:00.000000']);
        DB::table('room_claims')->insert(['resource_id' => $fixture['room'], 'slot_start' => '2026-11-20 02:00:00.000000', 'occurrence_id' => $occurrence]);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 01:00:00', 'UTC'));
        $this->service()->expire();
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $result['group_id'], 'state' => 'expired']);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $approved, 'state' => 'approved']);
        $this->assertDatabaseCount('room_claims', 1);
        $before = Fixtures::state();
        $this->service()->expire();
        $this->assertSame($before, Fixtures::state());
    }

    public function test_submission_cleans_expired_future_claims_without_waiting_for_the_scheduler(): void
    {
        $fixture = Fixtures::make();
        [$group, $occurrence] = Fixtures::storedGroup($fixture, [
            'fixed_expiry' => '2026-11-16 07:00:00.000000', 'pending_reminder_at' => '2026-11-12 01:00:00.000000',
        ], ['starts_at' => '2026-11-16 07:00:00.000000', 'ends_at' => '2026-11-16 08:00:00.000000']);
        $later = (string) DB::table('reservation_occurrences')->insertGetId([
            'group_id' => $group, 'sequence' => 2, 'starts_at' => '2026-11-20 01:00:00.000000',
            'ends_at' => '2026-11-20 02:00:00.000000', 'state' => 'pending',
        ]);
        foreach (['2026-11-20 01:00:00.000000', '2026-11-20 01:30:00.000000'] as $slot) {
            DB::table('room_claims')->insert([
                'resource_id' => $fixture['room'], 'slot_start' => $slot,
                'occurrence_id' => $later, 'pending_expires_at' => '2026-11-16 07:00:00.000000',
            ]);
        }
        $before = Fixtures::state();
        $command = Fixtures::command($fixture);
        $this->assertSame($before, Fixtures::state());
        $result = $this->service()->submit($fixture['requester'], $command);
        $this->assertSame('pending', $result['state']);
        $this->assertDatabaseHas('reservation_occurrences', ['id' => $occurrence, 'state' => 'expired']);
        $this->assertDatabaseHas('reservation_occurrences', ['id' => $later, 'state' => 'expired']);
        $this->assertDatabaseCount('room_claims', 2);
        $this->assertDatabaseMissing('room_claims', ['occurrence_id' => $later]);
    }

    public function test_cancellation_at_the_start_is_denied_and_a_stale_version_does_not_release_claims(): void
    {
        $fixture = Fixtures::make();
        $result = $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        $before = Fixtures::state();
        $input = ['expected_version' => '1', 'reason' => 'Synthetic cancellation', 'idempotency_key' => (string) Str::uuid()];
        $this->assertStatus(409, fn () => $this->service()->cancel($fixture['requester'], $result['group_id'], $input));
        $this->travelTo(CarbonImmutable::parse('2026-11-20 01:00:00', 'UTC'));
        $this->assertStatus(409, fn () => $this->service()->cancel($fixture['requester'], $result['group_id'], [...$input, 'expected_version' => '0']));
        $this->assertSame($before, Fixtures::state());
    }

    private function availabilityMarkup(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));

        return new DOMXPath($document);
    }

    private function service(): RoomReservationService
    {
        return app(RoomReservationService::class);
    }

    private function assertStatus(int $status, Closure $action): void
    {
        try {
            $action();
            $this->fail('A forbidden or conflicting reservation operation was accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
