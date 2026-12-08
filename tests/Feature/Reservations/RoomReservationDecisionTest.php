<?php

namespace Tests\Feature\Reservations;

use App\Models\User;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Decisions;
use Tests\TestCase;

class RoomReservationDecisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->travelTo(CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC'));
    }

    public function test_room_queue_search_matches_full_references_and_literal_saved_names_within_scope(): void
    {
        $f = Bookings::make();
        Decisions::assign($f['reviewer'], $f['room']);
        $f['requester']->update(['name' => 'Morgan Ruiz']);
        $catalog = DB::table('resources')->where('id', $f['room']);
        $catalog->update(['label' => 'Optics! 100%_Lab']);
        $reference = (string) Str::uuid();
        [$group] = Bookings::storedGroup($f, ['public_reference' => $reference]);

        $unassigned = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Optics! 100%_Lab Annex']);
        Bookings::storedGroup($f, ['resource_id' => $unassigned]);
        $catalog->update(['label' => 'Renamed classroom']);
        $f['requester']->update(['name' => 'Renamed requester']);
        Bookings::storedGroup($f);

        $this->actingAs($f['reviewer']);
        foreach ([$reference, 'pTiCs', 'gAn rU', '%', '_', '!'] as $search) {
            $this->get(route('staff.room-decisions.index', ['q' => $search]))->assertOk()
                ->assertSee(route('staff.room-decisions.show', $group))
                ->assertViewHas('requests', fn ($rows) => $rows->pluck('public_reference')->all() === [$reference]);
        }
        $this->get(route('staff.room-decisions.index', ['q' => substr($reference, 0, 16)]))->assertOk()
            ->assertViewHas('requests', fn ($rows) => $rows->isEmpty());
        $this->get(route('staff.room-decisions.index', ['q' => str_repeat('x', 255)]))->assertOk();
        foreach ([['invalid'], str_repeat('x', 256)] as $search) {
            $this->get(route('staff.room-decisions.index', ['q' => $search]))->assertStatus(422);
        }
    }

    public function test_room_queue_search_respects_effective_expiry_and_lists_each_manila_occurrence(): void
    {
        $f = Bookings::make();
        Decisions::assign($f['reviewer'], $f['room']);
        $expired = (string) Str::uuid();
        [$group] = Bookings::storedGroup($f, ['public_reference' => $expired]);
        DB::table('reservation_occurrences')->insert([
            'group_id' => $group, 'sequence' => 2, 'state' => 'pending',
            'starts_at' => '2026-11-23 15:00:00', 'ends_at' => '2026-11-23 17:00:00',
        ]);
        $pending = (string) Str::uuid();
        Bookings::storedGroup($f, ['public_reference' => $pending, 'fixed_expiry' => '2026-11-20 01:01:00']);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 01:00:00', 'UTC'));
        $this->actingAs($f['reviewer']);

        $this->get(route('staff.room-decisions.index'))->assertOk()->assertSeeText($pending)->assertDontSeeText($expired);
        $this->get(route('staff.room-decisions.index', ['state' => 'expired', 'q' => 'sYnThEtIC rOoM']))->assertOk()
            ->assertSeeText($expired)->assertDontSeeText($pending);
        $all = $this->get(route('staff.room-decisions.index', ['state' => 'all', 'q' => 'sYnThEtIC rOoM']))->assertOk()
            ->assertSeeText($expired)->assertSeeText($pending);
        $all->assertSeeInOrder([
            'datetime="2026-11-20T09:00:00+08:00"', 'datetime="2026-11-20T10:00:00+08:00"',
            'datetime="2026-11-23T23:00:00+08:00"', 'datetime="2026-11-24T01:00:00+08:00"',
        ], false);
    }

    public function test_approval_preserves_the_same_claims_and_owner_rights_after_filing_closes(): void
    {
        $f = Decisions::pending();
        $original = DB::table('reservation_groups')->where('id', $f['group'])->first();
        $slots = fn () => DB::table('room_claims')->orderBy('slot_start')->get(['resource_id', 'slot_start', 'occurrence_id'])
            ->map(fn ($row) => (array) $row)->all();
        $held = $slots();
        $this->assertCount(2, $held);
        $this->travelTo(CarbonImmutable::parse('2026-11-20 00:59:59.999999', 'UTC'));
        DB::table('resources')->where('id', $f['room'])->update(['retired_at' => now()]);
        DB::table('user_affiliations')->where('id', $f['membership'])->update(['withdrawn_at' => now()]);
        DB::table('users')->where('id', $f['requester']->id)->update(['email_verified_at' => null]);

        $result = $this->decide($f);
        $this->assertSame('approved', $result['state']);
        $this->assertSame('1', $result['version']);
        $this->assertSame($held, $slots());
        $this->assertSame(2, DB::table('room_claims')->whereNull('pending_expires_at')->count());
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $f['group'], 'state' => 'approved']);
        $after = DB::table('reservation_groups')->where('id', $f['group'])->first();
        $this->assertSame($original->snapshots, $after->snapshots);
        $this->assertSame($original->fixed_expiry, $after->fixed_expiry);
        $event = DB::table('audit_events')->where('event_type', 'reservation.approved')->sole();
        $this->assertSame((string) $f['reviewer']->id, (string) $event->actor_id);
        $this->assertTrue(json_decode($event->after, true, 512, JSON_THROW_ON_ERROR)['paper_reviewed']);
        $this->assertDatabaseHas('notification_outbox', ['group_id' => $f['group'], 'audit_event_id' => $event->id, 'kind' => 'reservation.approved']);
        DB::table('users')->where('id', $f['reviewer']->id)->update(['name' => 'Renamed Synthetic Reviewer']);
        $this->actingAs($f['requester']->fresh())->get(route('reservations.show', $f['group']))
            ->assertOk()->assertSee($f['reviewer']->name)->assertDontSee('Renamed Synthetic Reviewer');
        $this->get(route('reservations.letter', $f['group']))->assertOk()->assertSee($f['reference']);
        $cancelled = app(RoomReservationService::class)->cancel($f['requester'], $f['group'], [
            'expected_version' => '1', 'reason' => 'Owner cancelled before start.', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $this->assertSame('cancelled', $cancelled['state']);
        $this->assertDatabaseCount('room_claims', 0);
    }

    public function test_rejection_without_paper_releases_only_its_slots_and_shows_the_reason(): void
    {
        $f = Decisions::pending();
        $other = app(RoomReservationService::class)->submit($f['requester'], Bookings::command($f, ['start_time' => '10:00', 'end_time' => '11:00']));
        $otherOccurrence = DB::table('reservation_occurrences')->where('group_id', $other['group_id'])->value('id');
        $command = Decisions::command('reject');
        $this->actingAs($f['reviewer'])->get(route('staff.room-decisions.index'))->assertOk()->assertSee($f['reference']);
        $this->get(route('staff.room-decisions.show', $f['group']))->assertOk()->assertSee('name="decision"', false);
        $this->post(route('staff.room-decisions.update', $f['group']), $command)->assertRedirect();
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'rejected', 'version' => 1]);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $f['group'], 'state' => 'rejected']);
        $this->assertDatabaseCount('room_claims', 2);
        $this->assertSame(2, DB::table('room_claims')->where('occurrence_id', $otherOccurrence)->whereNotNull('pending_expires_at')->count());
        $this->get(route('staff.room-decisions.show', $f['group']))->assertOk()->assertSee($command['reason'])->assertSee($f['reviewer']->name);
        $this->actingAs($f['requester'])->get(route('reservations.show', $f['group']))->assertOk()->assertSee($command['reason'])->assertSee($f['reviewer']->name);
        $this->assertDatabaseHas('audit_events', ['subject_id' => $f['group'], 'event_type' => 'reservation.rejected',
            'actor_id' => $f['reviewer']->id, 'reason' => $command['reason']]);
    }

    public function test_replay_is_bound_to_payload_and_current_authority_and_does_not_repeat_effects(): void
    {
        $f = Decisions::pending();
        $command = Decisions::command('reject');
        $this->assertFalse($this->decide($f, $command)['replayed']);
        $before = Bookings::state();
        $this->assertTrue($this->decide($f, $command)['replayed']);
        $this->assertHttpStatus(409, fn () => $this->decide($f, [...$command, 'reason' => 'Different decision evidence.']));
        $this->assertHttpStatus(409, fn () => $this->decide($f, Decisions::command('approve', ['expected_version' => '1'])));
        $f['reviewer']->load('permissions');
        $f['reviewer']->revokePermissionTo('reservation.decide-assigned');
        $this->assertHttpStatus(404, fn () => $this->decide($f, $command));
        $this->assertSame($before, Bookings::state());
    }

    public function test_scope_and_permission_are_both_required_for_the_exact_room_and_capability(): void
    {
        $f = Decisions::pending();
        $intruder = User::factory()->create();
        Gate::before(fn () => true);
        $otherRoom = (string) DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Other demo room']);
        Decisions::assign($intruder, $otherRoom);
        $before = Bookings::state();
        $this->actingAs($intruder)->get(route('staff.room-decisions.index'))->assertOk()->assertDontSee($f['reference']);
        $this->get(route('staff.room-decisions.show', $f['group']))->assertNotFound();
        $this->post(route('staff.room-decisions.update', $f['group']), Decisions::command())->assertNotFound();
        $this->get(route('reservations.letter', $f['group']))->assertNotFound();
        $this->assertHttpStatus(404, fn () => $this->decide([...$f, 'reviewer' => $intruder]));
        Decisions::assign($intruder, $f['room']);
        $intruder->revokePermissionTo('reservation.decide-assigned');
        $this->get(route('staff.room-decisions.show', $f['group']))->assertOk()->assertDontSee('name="decision"', false);
        $this->assertHttpStatus(404, fn () => $this->decide([...$f, 'reviewer' => $intruder]));
        $intruder->givePermissionTo(Permission::findByName('reservation.decide-assigned', 'web'));
        DB::table('staff_scopes')->where('user_id', $intruder->id)->where('resource_id', $f['room'])
            ->where('capability', 'reservation.decide-assigned')->update(['active' => 0, 'revision' => 1]);
        $this->assertHttpStatus(404, fn () => $this->decide([...$f, 'reviewer' => $intruder]));
        $this->assertSame($before, Bookings::state());
    }

    public function test_staff_read_requires_verification_and_view_authority_separate_from_decide(): void
    {
        $f = Decisions::pending();
        $this->get(route('staff.room-decisions.index'))->assertRedirect(route('login'));
        $this->post(route('staff.room-decisions.update', $f['group']), Decisions::command())->assertRedirect(route('login'));
        $staff = User::factory()->unverified()->create();
        Decisions::assign($staff, $f['room']);
        $this->actingAs($staff)->get(route('staff.room-decisions.show', $f['group']))->assertRedirect(route('verification.notice'));
        $this->assertHttpStatus(404, fn () => $this->decide([...$f, 'reviewer' => $staff]));
        $staff->markEmailAsVerified();
        $staff->revokePermissionTo('reservation.view-assigned');
        $this->get(route('staff.room-decisions.index'))->assertForbidden();
        $this->get(route('staff.room-decisions.show', $f['group']))->assertNotFound();
        $this->assertSame('approved', $this->decide([...$f, 'reviewer' => $staff])['state']);
    }

    public function test_owners_cannot_approve_or_reject_their_own_request_despite_assigned_authority(): void
    {
        $f = Decisions::pending();
        Decisions::assign($f['requester'], $f['room']);
        Gate::before(fn () => true);
        $before = Bookings::state();
        foreach (['approve', 'reject'] as $decision) {
            $this->assertHttpStatus(403, fn () => $this->decide([...$f, 'reviewer' => $f['requester']], Decisions::command($decision)));
        }
        $this->assertSame($before, Bookings::state());
    }

    public function test_invalid_submission_and_reactivated_scope_do_not_refresh_a_stale_review(): void
    {
        $f = Decisions::pending();
        $this->actingAs($f['reviewer']);
        $url = route('staff.room-decisions.update', $f['group']);
        $before = Bookings::state();
        $command = Decisions::command('reject');
        $this->post($url, [...$command, 'reason' => '   '])->assertStatus(422);
        $this->post($url, [...$command, 'decision' => 'approve'])->assertStatus(422);
        $this->post($url, [...$command, 'actor_id' => $f['requester']->id])->assertStatus(422);
        DB::table('staff_scopes')->where('user_id', $f['reviewer']->id)->where('capability', 'reservation.decide-assigned')
            ->update(['revision' => 2]);
        $this->post($url, $command)->assertStatus(409)->assertSee($command['idempotency_key'])->assertSee($command['reason']);
        $this->assertSame($before, Bookings::state());
    }

    public function test_cross_site_post_requires_session_token_and_valid_form_records_one_decision(): void
    {
        $f = Decisions::pending();
        $url = route('staff.room-decisions.update', $f['group']);
        $this->actingAs($f['reviewer'])->withSession(['_token' => 'synthetic-decision-csrf']);
        $this->withHeader('Sec-Fetch-Site', 'cross-site');
        // Exercise the framework's real origin and token checks in this one test.
        $middleware = new class($this->app, $this->app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        };
        $this->app->instance(PreventRequestForgery::class, $middleware);
        $before = Bookings::state();
        $command = Decisions::command('reject');
        $this->post($url, $command)->assertStatus(419);
        $this->post($url, [...$command, '_token' => 'mismatch'])->assertStatus(419);
        $this->assertSame($before, Bookings::state());
        $this->withSession(['_token' => 'synthetic-decision-csrf'])
            ->post($url, [...$command, '_token' => 'synthetic-decision-csrf'])->assertRedirect();
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'rejected']);
    }

    public function test_repeated_invalid_decisions_are_throttled_without_effects(): void
    {
        $f = Decisions::pending();
        $url = route('staff.room-decisions.update', $f['group']);
        $this->actingAs($f['reviewer']);
        $before = Bookings::state();
        $invalid = Decisions::command('reject', ['reason' => '']);
        for ($i = 0; $i < 6; $i++) {
            $this->post($url, $invalid)->assertStatus(422);
        }
        $this->post($url, Decisions::command())->assertStatus(429);
        $this->assertSame($before, Bookings::state());
    }

    public function test_approval_at_saved_expiry_is_denied_even_before_expiry_processing(): void
    {
        $f = Decisions::pending();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 01:00:00', 'UTC'));
        $this->assertHttpStatus(409, fn () => $this->decide($f));
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'reservation.approved']);
        $this->assertDatabaseMissing('reservation_occurrences', ['state' => 'approved']);
        $this->assertDatabaseMissing('notification_outbox', ['kind' => 'reservation.approved']);
    }

    #[DataProvider('conflicts')]
    public function test_approval_rechecks_current_safety_and_ownership_of_every_slot(string $conflict): void
    {
        $f = Decisions::pending();
        $interval = ['resource_id' => $f['room'], 'starts_at' => '2026-11-20 01:30:00.000000', 'ends_at' => '2026-11-20 02:00:00.000000'];
        if ($conflict === 'class') {
            DB::table('class_blocks')->insert([...$interval, 'import_id' => $f['import']]);
        } elseif ($conflict === 'closure') {
            DB::table('calendar_exceptions')->insert([...$interval, 'term_id' => $f['term'], 'kind' => 'closure', 'reason' => 'Synthetic room closure']);
        } elseif ($conflict === 'off-grid end') {
            // Both original claim rows still exist, even though the saved end no longer aligns.
            DB::table('reservation_occurrences')->where('group_id', $f['group'])->update(['ends_at' => '2026-11-20 01:59:59.999999']);
        } elseif ($conflict === 'missing slot') {
            DB::table('room_claims')->where('resource_id', $f['room'])->where('slot_start', $interval['starts_at'])->delete();
        } else {
            // Normal submission prevents two overlapping live holds. Model an imported
            // competing occurrence without physical claims to exercise the safety check.
            Bookings::storedGroup($f, ['decision_state' => 'approved'], ['state' => 'approved']);
        }
        $before = Bookings::state();
        $this->assertHttpStatus(409, fn () => $this->decide($f));
        $this->assertSame($before, Bookings::state());
    }

    public static function conflicts(): array
    {
        return [['class'], ['closure'], ['off-grid end'], ['missing slot'], ['competing occurrence']];
    }

    private function decide(array $fixture, ?array $input = null): array
    {
        return app(RoomReservationService::class)->decide($fixture['reviewer'], $fixture['group'], $input ?? Decisions::command());
    }

    private function assertHttpStatus(int $status, Closure $action): void
    {
        try {
            $action();
            $this->fail('The decision unexpectedly succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
