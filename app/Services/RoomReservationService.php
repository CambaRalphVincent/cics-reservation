<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RoomReservationService
{
    private const VERSION_FIELDS = [
        'expected_identity_revision', 'expected_affiliation_revision', 'expected_resource_version',
        'expected_term_revision', 'expected_config_revision', 'expected_calendar_revision',
        'expected_policy_version_id', 'expected_import_id',
    ];

    public function preview(User $actor, array $input): array
    {
        $data = $this->validateRequest($input, false);

        return DB::transaction(function () use ($actor, $data): array {
            [$settings, $term, $policy, $import] = $this->context();
            [$user, $membership, $affiliation, $resource] = $this->requester($actor, $data);
            $this->assertReviewedRoom($import, (string) $resource->id);
            $exceptions = $this->exceptions((string) $term->id, (string) $resource->id);
            $times = app(RoomBookingPolicy::class)->evaluate($data, $term, $exceptions, CarbonImmutable::now('UTC'));
            abort_if($resource->retired_at !== null, 409, 'This room is retired.');
            $this->checkAvailability($resource, $import, $times, CarbonImmutable::now('UTC'));
            $this->checkQuota((string) $user->getKey(), CarbonImmutable::now('UTC'));

            return [
                'input' => $data,
                'snapshots' => $this->snapshots($user, $affiliation, $resource, $policy),
                ...$times,
                'versions' => $this->versions($user, $affiliation, $resource, $settings, $term, $policy, $import),
            ];
        }, 3);
    }

    public function submit(User $actor, array $input): array
    {
        $data = $this->validateRequest($input, true);
        $hash = $this->hash($data);
        $actorId = (string) $actor->getRawOriginal('id');

        return DB::transaction(function () use ($actor, $actorId, $data, $hash): array {
            // Configuration precedes identities. Identity-only services never acquire
            // these locks, so their existing user-first protocol remains compatible.
            [$settings, $term, $policy, $import] = $this->context();
            [$user, $membership, $affiliation, $resource] = $this->requester($actor, $data);
            if ($result = $this->replay($actorId, 'reservation.submit', $data, $hash)) {
                return $result;
            }
            $expected = $this->versions($user, $affiliation, $resource, $settings, $term, $policy, $import);
            foreach ($expected as $field => $value) {
                abort_unless($data[$field] === $value, 409, 'The reviewed booking context changed. Preview the request again.');
            }
            abort_if($resource->retired_at !== null, 409, 'This room is retired.');
            $this->assertReviewedRoom($import, (string) $resource->id);
            $exceptions = $this->exceptions((string) $term->id, (string) $resource->id);
            $now = CarbonImmutable::now('UTC');
            $times = app(RoomBookingPolicy::class)->evaluate($data, $term, $exceptions, $now);
            $this->expireLockedResource((string) $resource->id, $now);
            $this->checkQuota($actorId, $now);
            $this->checkAvailability($resource, $import, $times, $now);
            // Re-evaluate authoritative time immediately before writing.
            $times = app(RoomBookingPolicy::class)->evaluate($data, $term, $exceptions, CarbonImmutable::now('UTC'));
            $reference = (string) Str::uuid();
            DB::table('reservation_groups')->insert([
                'public_reference' => $reference,
                'requester_id' => $actorId,
                'user_affiliation_id' => $membership->id,
                'resource_id' => $resource->id,
                'term_id' => $term->id,
                'policy_version_id' => $policy->id,
                'requested_qty' => 1,
                'purpose' => $data['purpose'],
                'snapshots' => json_encode($this->snapshots($user, $affiliation, $resource, $policy), JSON_THROW_ON_ERROR),
                'decision_state' => 'pending',
                'fixed_expiry' => $times['fixed_expiry'],
                'pending_reminder_at' => $times['pending_reminder_at'],
                'submitted_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
                'version' => 0,
            ]);
            $group = DB::table('reservation_groups')->where('public_reference', $reference)->firstOrFail();
            DB::table('reservation_occurrences')->insert([
                'group_id' => $group->id, 'sequence' => 1,
                'starts_at' => $times['starts_at'], 'ends_at' => $times['ends_at'],
                'state' => 'pending', 'exclusion_reason' => null, 'primary_exception_id' => null,
            ]);
            $occurrence = DB::table('reservation_occurrences')->where('group_id', $group->id)->firstOrFail();
            foreach ($this->slots($times['starts_at'], $times['ends_at']) as $slot) {
                DB::table('room_claims')->insert([
                    'resource_id' => $resource->id, 'slot_start' => $slot,
                    'occurrence_id' => $occurrence->id, 'class_block_id' => null,
                    'pending_expires_at' => $times['fixed_expiry'],
                ]);
            }
            $this->record($actorId, $group, 'reservation.submitted', null, null);
            $result = $this->result($group);
            $this->receipt($actorId, 'reservation.submit', $data, $hash, $result);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    public function decide(User $actor, string $groupId, array $input): array
    {
        $this->validateId($groupId);
        $data = $this->validateDecision($input);
        $actorId = (string) $actor->getRawOriginal('id');
        $hash = $this->hash(['group_id' => $groupId, ...$data]);

        return DB::transaction(function () use ($groupId, $actorId, $data, $hash): array {
            // The initial read discovers immutable parents only. Every decision below
            // uses current locking reads, including after a MySQL snapshot or lock wait.
            $parents = DB::table('reservation_groups')->where('id', $groupId)->first(['term_id', 'resource_id', 'requester_id', 'policy_version_id']);
            abort_if($parents === null, 404);
            $settings = DB::table('system_settings')->where('id', 1)->sharedLock()->first();
            $term = DB::table('terms')->where('id', $parents->term_id)->sharedLock()->firstOrFail();
            $savedPolicy = $data['decision'] === 'approve'
                ? DB::table('policy_versions')->where('id', $parents->policy_version_id)->sharedLock()->firstOrFail() : null;
            $users = User::query()->whereIn('id', [$actorId, $parents->requester_id])->orderBy('id')->lockForUpdate()->get();
            $reviewer = $users->first(fn ($user) => (string) $user->getRawOriginal('id') === $actorId);
            $reviewer?->setKeyType('string');
            $room = DB::table('resources')->where('id', $parents->resource_id)->lockForUpdate()->first();
            abort_unless($reviewer !== null && $room?->kind === 'room', 404);
            $scope = app(RoomDecisionAccess::class)->scope($reviewer, (string) $room->id, RoomDecisionAccess::DECIDE, true);
            abort_if($scope === null, 404);
            $group = DB::table('reservation_groups')->where('id', $groupId)->lockForUpdate()->firstOrFail();
            abort_unless((string) $group->id === $groupId && (string) $group->resource_id === (string) $room->id
                && (string) $group->term_id === (string) $term->id
                && (string) $group->requester_id === (string) $parents->requester_id
                && (string) $group->policy_version_id === (string) $parents->policy_version_id, 404);
            abort_if((string) $group->requester_id === $actorId, 403, 'An independent assigned approver must decide this request.');
            $occurrences = DB::table('reservation_occurrences')->where('group_id', $groupId)->orderBy('id')->limit(2)->lockForUpdate()->get();
            abort_unless($occurrences->count() === 1, 409, 'This review is for a single room occurrence.');
            $occurrence = $occurrences->first();

            if ($result = $this->replay($actorId, 'reservation.decide', $data, $hash)) {
                return $result;
            }
            abort_unless($settings !== null && $data['expected_version'] === (string) $group->version
                && $data['expected_scope_revision'] === (string) $scope->revision
                && $data['expected_term_revision'] === (string) $term->revision
                && $data['expected_config_revision'] === (string) $settings->config_revision
                && $data['expected_calendar_revision'] === (string) $settings->calendar_revision,
                409, 'The request or its review context changed. Review it again.');
            abort_unless($group->decision_state === 'pending' && $occurrence->state === 'pending', 409, 'This request is no longer pending.');
            $expiry = RoomBookingPolicy::utc($group->fixed_expiry);
            $now = CarbonImmutable::now('UTC');
            abort_if($now >= $expiry, 409, 'The pending hold has expired.');

            $before = $this->eventSnapshot($group);
            $nextVersion = $this->nextVersion($group);
            $claims = DB::table('room_claims')->where('occurrence_id', $occurrence->id);
            $approved = $data['decision'] === 'approve';
            if ($approved) {
                $this->assertSupportedPolicy($savedPolicy);
                $this->checkApproval($group, $occurrence, $room, $term, $now);
                $claims->update(['pending_expires_at' => null]);
            } else {
                $claims->delete();
            }
            $group->decision_state = $approved ? 'approved' : 'rejected';
            $group->version = $nextVersion;
            DB::table('reservation_groups')->where('id', $groupId)->update(['decision_state' => $group->decision_state, 'version' => $nextVersion]);
            DB::table('reservation_occurrences')->where('id', $occurrence->id)->update(['state' => $group->decision_state]);
            $this->record($actorId, $group, 'reservation.'.$group->decision_state, $before, $data['reason'], [
                'paper_reviewed' => $data['paper_reviewed'], 'actor_name' => $reviewer->name,
            ]);
            $result = ['group_id' => $groupId, 'state' => $group->decision_state, 'version' => (string) $nextVersion];
            $this->receipt($actorId, 'reservation.decide', $data, $hash, $result);
            // A wait on any late write rolls back the entire decision at the boundary.
            abort_if(CarbonImmutable::now('UTC') >= $expiry, 409, 'The pending hold has expired.');

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function validateDecision(array $input): array
    {
        $revision = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
        $rules = [
            'decision' => ['required', 'string', 'in:approve,reject'],
            'paper_reviewed' => ['required_if:decision,approve', 'nullable', 'string', 'in:1'],
            'reason' => ['required_if:decision,reject', 'nullable', 'string', 'max:1000'],
            'expected_version' => $revision, 'expected_scope_revision' => $revision,
            'expected_term_revision' => $revision, 'expected_calendar_revision' => $revision,
            'expected_config_revision' => $revision, 'idempotency_key' => $this->keyRules(),
        ];
        $this->rejectUnknown($input, array_keys($rules));
        if (is_string($input['reason'] ?? null)) {
            $input['reason'] = Str::trim($input['reason']);
        }
        $data = Validator::make($input, $rules)->validate();
        $data['paper_reviewed'] = ($data['paper_reviewed'] ?? null) === '1';
        $data['reason'] = ($data['reason'] ?? '') === '' ? null : $data['reason'];

        return $data;
    }

    private function checkApproval(object $group, object $occurrence, object $room, object $term, CarbonImmutable $now): void
    {
        // Use the request's saved term and interval. Filing deadlines and requester
        // admission checks applied at submission; the live safety checks still apply.
        $import = DB::table('schedule_imports')->where('id', $term->active_import_id)->where('term_id', $term->id)
            ->where('state', 'active')->whereNotNull('validated_at')->sharedLock()->first();
        abort_if($import === null, 409, 'A reviewed timetable for the request term is required.');
        $this->assertReviewedRoom($import, (string) $room->id);
        $start = RoomBookingPolicy::utc($occurrence->starts_at);
        $end = RoomBookingPolicy::utc($occurrence->ends_at);
        abort_if($now >= $start, 409, 'The saved room interval has started.');
        $exceptions = $this->exceptions((string) $term->id, (string) $room->id);
        $errors = app(RoomBookingPolicy::class)->intervalErrors($start, $end, $term, $exceptions);
        if ($errors !== []) {
            abort(409, reset($errors));
        }
        $times = ['starts_at' => $occurrence->starts_at, 'ends_at' => $occurrence->ends_at];
        $this->checkAvailability($room, $import, $times, $now, (string) $occurrence->id);

        // Fail closed if the saved hold has a gap, an extra slot or a different
        // expiry. Converting these locked rows in place preserves the commitment.
        $expected = $this->slots($occurrence->starts_at, $occurrence->ends_at);
        $claims = DB::table('room_claims')->where('occurrence_id', $occurrence->id)->orderBy('slot_start')->limit(17)->lockForUpdate()->get();
        abort_unless($claims->count() === count($expected), 409, 'The saved room hold is incomplete.');
        foreach ($claims as $i => $claim) {
            abort_unless((string) $claim->resource_id === (string) $room->id && $claim->class_block_id === null
                && RoomBookingPolicy::stamp(RoomBookingPolicy::utc($claim->slot_start)) === $expected[$i]
                && $claim->pending_expires_at !== null && RoomBookingPolicy::utc($claim->pending_expires_at)->equalTo(RoomBookingPolicy::utc($group->fixed_expiry)),
                409, 'The saved room hold differs from the request.');
        }
    }

    public function cancel(User $actor, string $groupId, array $input): array
    {
        $rules = [
            'expected_version' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => $this->keyRules(),
        ];
        $this->rejectUnknown($input, array_keys($rules));
        if (is_string($input['reason'] ?? null)) {
            $input['reason'] = Str::trim($input['reason']);
        }
        $data = Validator::make($input, $rules)->validate();
        $this->validateId($groupId);
        $actorId = (string) $actor->getRawOriginal('id');
        $hash = $this->hash(['group_id' => $groupId, ...$data]);

        return DB::transaction(function () use ($actorId, $groupId, $data, $hash): array {
            // Discover immutable parents first, without exposing another owner's data.
            $reference = DB::table('reservation_groups')->where('id', $groupId)->where('requester_id', $actorId)->first();
            abort_if($reference === null, 404);
            DB::table('system_settings')->where('id', 1)->sharedLock()->first();
            DB::table('terms')->where('id', $reference->term_id)->sharedLock()->firstOrFail();
            $user = User::query()->whereKey($actorId)->lockForUpdate()->first();
            abort_if($user === null, 403);
            $resource = DB::table('resources')->where('id', $reference->resource_id)->lockForUpdate()->firstOrFail();
            $group = DB::table('reservation_groups')->where('id', $groupId)->lockForUpdate()->firstOrFail();
            abort_unless((string) $group->requester_id === $actorId && (string) $group->resource_id === (string) $resource->id, 404);
            // Owner rights survive email, eligibility, affiliation and retirement changes.
            if ($result = $this->replay($actorId, 'reservation.cancel', $data, $hash)) {
                return $result;
            }
            abort_unless($resource->kind === 'room', 409, 'Use the appropriate equipment cancellation workflow.');
            abort_unless($data['expected_version'] === (string) $group->version, 409, 'This request changed. Review it again.');
            $occurrences = DB::table('reservation_occurrences')->where('group_id', $groupId)->orderBy('id')->lockForUpdate()->get();
            abort_unless($occurrences->count() === 1, 409, 'This screen only handles single-occurrence room requests.');
            $occurrence = $occurrences->first();
            $now = CarbonImmutable::now('UTC');
            abort_unless(in_array($occurrence->state, ['pending', 'approved'], true)
                && $now < RoomBookingPolicy::utc($occurrence->starts_at)
                && ($occurrence->state !== 'pending' || $now < RoomBookingPolicy::utc($group->fixed_expiry)),
                409, 'This occurrence is no longer eligible for cancellation.');
            $before = $this->eventSnapshot($group);
            $version = $this->nextVersion($group);
            DB::table('reservation_occurrences')->where('id', $occurrence->id)->update(['state' => 'cancelled']);
            DB::table('room_claims')->where('occurrence_id', $occurrence->id)->delete();
            DB::table('reservation_groups')->where('id', $groupId)->update(['decision_state' => 'cancelled', 'version' => $version]);
            $group = DB::table('reservation_groups')->where('id', $groupId)->firstOrFail();
            $this->record($actorId, $group, 'reservation.cancelled', $before, $data['reason']);
            $result = $this->result($group);
            $this->receipt($actorId, 'reservation.cancel', $data, $hash, $result);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    public function availability(User $actor, string $resourceId, string $weekStart): array
    {
        $this->validateId($resourceId);
        $start = app(RoomBookingPolicy::class)->localDateTime($weekStart, '00:00')->startOfWeek();
        $end = $start->addWeek();

        return DB::transaction(function () use ($actor, $resourceId, $start, $end): array {
            [$settings, $term, $policy, $import] = $this->context();
            $user = User::query()->whereKey($actor->getRawOriginal('id'))->sharedLock()->first();
            abort_unless($user !== null && $user->hasVerifiedEmail(), 403);
            $room = DB::table('resources')->where('id', $resourceId)->sharedLock()->first();
            abort_unless($room !== null && $room->kind === 'room', 404);
            abort_if($room->retired_at !== null, 409, 'This room is retired.');
            $this->assertReviewedRoom($import, $resourceId);
            $a = RoomBookingPolicy::stamp($start);
            $b = RoomBookingPolicy::stamp($end);
            $intervals = [];
            $classes = DB::table('class_blocks')->where('import_id', $import->id)->where('resource_id', $resourceId)
                ->where('starts_at', '<', $b)->where('ends_at', '>', $a)->orderBy('starts_at')->sharedLock()->limit(1001)->get();
            abort_if($classes->count() > 1000, 409, 'This timetable needs administrator review.');
            foreach ($classes as $class) {
                $intervals[] = ['starts_at' => $class->starts_at, 'ends_at' => $class->ends_at, 'state' => 'class'];
            }
            $bookings = DB::table('reservation_occurrences as o')->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
                ->where('g.resource_id', $resourceId)->where('o.starts_at', '<', $b)->where('o.ends_at', '>', $a)
                ->where(function ($query): void {
                    $query->where('o.state', 'approved')->orWhere(function ($pending): void {
                        $pending->where('o.state', 'pending')->where('g.fixed_expiry', '>', RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')));
                    });
                })->orderBy('o.starts_at')->sharedLock()->limit(1001)->get(['o.starts_at', 'o.ends_at', 'o.state']);
            abort_if($bookings->count() > 1000, 409, 'Narrow the availability window.');
            foreach ($bookings as $booking) {
                $intervals[] = (array) $booking;
            }
            foreach ($this->exceptions((string) $term->id, $resourceId) as $exception) {
                if ($exception->starts_at < $b && $exception->ends_at > $a) {
                    $intervals[] = ['starts_at' => $exception->starts_at, 'ends_at' => $exception->ends_at, 'state' => $exception->kind];
                }
            }

            return [
                'resource' => ['id' => (string) $room->id, 'label' => $room->label],
                'week_start' => $start->format('Y-m-d'),
                'next_week' => $end->format('Y-m-d'), 'previous_week' => $start->subWeek()->format('Y-m-d'),
                'intervals' => $intervals, 'last_import_at' => $import->validated_at,
            ];
        }, 3);
    }

    public function expire(int $limit = 100): int
    {
        $resources = DB::table('reservation_groups as g')->join('resources as r', 'r.id', '=', 'g.resource_id')
            ->where('r.kind', 'room')->where('g.fixed_expiry', '<=', RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')))
            ->whereExists(function ($query): void {
                $query->selectRaw('1')->from('reservation_occurrences as o')->whereColumn('o.group_id', 'g.id')->where('o.state', 'pending');
            })->orderBy('g.resource_id')->distinct()->limit(max(1, min($limit, 100)))->pluck('g.resource_id');
        $count = 0;
        foreach ($resources as $resourceId) {
            $count += DB::transaction(function () use ($resourceId): int {
                DB::table('system_settings')->where('id', 1)->sharedLock()->first();
                // Expiry removes obligations only; no requester lock or active-config requirement.
                DB::table('resources')->where('id', $resourceId)->lockForUpdate()->firstOrFail();

                return $this->expireLockedResource((string) $resourceId, CarbonImmutable::now('UTC'));
            }, 3);
        }

        return $count;
    }

    private function context(): array
    {
        $settings = DB::table('system_settings')->where('id', 1)->sharedLock()->first();
        abort_if($settings === null, 409, 'Schedule configuration is incomplete. An administrator must review the term, policy and timetable.');
        $term = DB::table('terms')->where('id', $settings->active_term_id)->sharedLock()->first();
        $policy = DB::table('policy_versions')->where('id', $settings->active_policy_version_id)->sharedLock()->first();
        abort_unless($term !== null && $policy !== null && $term->active_import_id !== null, 409, 'Schedule configuration is incomplete.');
        $import = DB::table('schedule_imports')->where('id', $term->active_import_id)->sharedLock()->first();
        abort_unless($import !== null && (string) $import->term_id === (string) $term->id && $import->state === 'active'
            && $import->validated_at !== null && RoomBookingPolicy::utc($term->starts_at) < RoomBookingPolicy::utc($term->ends_at),
            409, 'An explicitly reviewed active timetable is required.');
        $this->assertSupportedPolicy($policy);

        return [$settings, $term, $policy, $import];
    }

    private function assertSupportedPolicy(object $policy): void
    {
        $rules = json_decode($policy->rules, true, 512, JSON_THROW_ON_ERROR);
        abort_unless($policy->code === RoomBookingPolicy::CODE && is_array($rules)
            && count($rules) === count(RoomBookingPolicy::rules()), 409, 'The policy version is unsupported.');
        foreach (RoomBookingPolicy::rules() as $name => $value) {
            abort_unless(array_key_exists($name, $rules) && $rules[$name] === $value, 409, 'The policy version requires review.');
        }
    }

    private function assertReviewedRoom(object $import, string $roomId): void
    {
        $ids = json_decode($import->reviewed_room_ids, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(is_array($ids) && array_is_list($ids) && count($ids) >= 1 && count($ids) <= 100,
            409, 'The active timetable has no reviewed room coverage.');
        foreach ($ids as $id) {
            abort_unless(is_string($id) && preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1,
                409, 'The timetable room coverage requires review.');
        }
        abort_unless(in_array($roomId, $ids, true), 409, 'This room is not covered by the reviewed active timetable.');
    }

    private function requester(User $actor, array $data): array
    {
        $user = User::query()->whereKey($actor->getRawOriginal('id'))->lockForUpdate()->first();
        $user?->setKeyType('string');
        // Read immutable membership parents without taking the child lock first.
        $reference = DB::table('user_affiliations')->where('id', $data['user_affiliation_id'])->first();
        $affiliation = $reference === null ? null : DB::table('affiliations')->where('id', $reference->affiliation_id)->lockForUpdate()->first();
        $membership = DB::table('user_affiliations')->where('id', $data['user_affiliation_id'])->lockForUpdate()->first();
        $resource = DB::table('resources')->where('id', $data['resource_id'])->lockForUpdate()->first();
        abort_unless($user !== null && $user->hasVerifiedEmail() && $user->eligibility_state === 'confirmed'
            && $user->eligibility_confirmed_by !== null && $user->eligibility_confirmed_at !== null
            && (string) $user->eligibility_confirmed_by !== (string) $user->getKey(), 403, 'Current email verification and independent eligibility confirmation are required.');
        abort_unless($membership !== null && (string) $membership->user_id === (string) $user->getKey()
            && $affiliation !== null && (string) $membership->affiliation_id === (string) $affiliation->id
            && $membership->confirmed_by !== null && $membership->confirmed_at !== null && $membership->withdrawn_at === null
            && (string) $membership->confirmed_by !== (string) $user->getKey()
            && in_array($affiliation->active, [1, '1', true], true)
            && in_array($affiliation->kind, ['organization', 'department'], true), 403, 'Choose your own confirmed membership in an active affiliation.');
        abort_unless($resource !== null && $resource->kind === 'room', 404);

        return [$user, $membership, $affiliation, $resource];
    }

    private function exceptions(string $termId, string $resourceId): array
    {
        $exceptions = DB::table('calendar_exceptions as e')->where('e.term_id', $termId)
            ->where(fn ($query) => $query->whereNull('e.resource_id')->orWhere('e.resource_id', $resourceId))
            ->orderBy('e.id')->sharedLock()->limit(1001)->get();
        abort_if($exceptions->count() > 1000, 409, 'The configured calendar needs administrator review.');

        $superseded = $exceptions->pluck('supersedes_id')->filter()->map(strval(...))->all();

        return $exceptions->reject(fn ($exception) => in_array((string) $exception->id, $superseded, true))->values()->all();
    }

    private function checkAvailability(object $resource, object $import, array $times, CarbonImmutable $now, ?string $ownOccurrence = null): void
    {
        // Read active class rows as well as physical claims: missing class claims
        // in a manually provisioned baseline must never allow a conflicting booking.
        $classConflict = DB::table('class_blocks')->where('import_id', $import->id)->where('resource_id', $resource->id)
            ->where('starts_at', '<', $times['ends_at'])->where('ends_at', '>', $times['starts_at'])->sharedLock()->limit(1)->get(['id'])->isNotEmpty();
        $claimConflict = DB::table('room_claims')->where('resource_id', $resource->id)
            ->when($ownOccurrence !== null, fn ($query) => $query->where(fn ($rows) => $rows
                ->whereNull('occurrence_id')->orWhere('occurrence_id', '<>', $ownOccurrence)))
            ->where('slot_start', '>=', $times['starts_at'])->where('slot_start', '<', $times['ends_at'])
            ->where(fn ($query) => $query->whereNull('pending_expires_at')->orWhere('pending_expires_at', '>', RoomBookingPolicy::stamp($now)))
            ->sharedLock()->limit(1)->get(['resource_id'])->isNotEmpty();
        $bookingConflict = DB::table('reservation_occurrences as o')->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->when($ownOccurrence !== null, fn ($query) => $query->where('o.id', '<>', $ownOccurrence))
            ->where('g.resource_id', $resource->id)->where('o.starts_at', '<', $times['ends_at'])->where('o.ends_at', '>', $times['starts_at'])
            ->where(fn ($query) => $query->where('o.state', 'approved')->orWhere(fn ($pending) => $pending
                ->where('o.state', 'pending')->where('g.fixed_expiry', '>', RoomBookingPolicy::stamp($now))))
            ->sharedLock()->limit(1)->get(['o.id'])->isNotEmpty();
        abort_if($classConflict || $claimConflict || $bookingConflict, 409, 'This room interval is no longer available.');
    }

    private function checkQuota(string $requesterId, CarbonImmutable $now): void
    {
        // Shared across resource kinds. The locked user serializes competing submissions.
        $count = DB::table('reservation_groups as g')->join('reservation_occurrences as o', 'o.group_id', '=', 'g.id')
            ->where('g.requester_id', $requesterId)->where('g.fixed_expiry', '>', RoomBookingPolicy::stamp($now))
            ->where('o.state', 'pending')->orderBy('g.id')->distinct()->sharedLock()->limit(3)->get(['g.id'])->count();
        abort_if($count >= 3, 409, 'You already have three live Pending request groups.');
    }

    private function expireLockedResource(string $resourceId, CarbonImmutable $now): int
    {
        $groups = DB::table('reservation_groups')->where('resource_id', $resourceId)
            ->where('fixed_expiry', '<=', RoomBookingPolicy::stamp($now))
            ->where('decision_state', 'pending')
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($groups as $group) {
            $occurrences = DB::table('reservation_occurrences')->where('group_id', $group->id)->orderBy('id')->lockForUpdate()->get();
            $pendingIds = $occurrences->where('state', 'pending')->pluck('id')->all();
            if ($pendingIds === []) {
                continue;
            }
            $before = $this->eventSnapshot($group);
            DB::table('room_claims')->whereIn('occurrence_id', $pendingIds)->delete();
            DB::table('reservation_occurrences')->whereIn('id', $pendingIds)->update(['state' => 'expired']);
            DB::table('reservation_groups')->where('id', $group->id)->update([
                'decision_state' => $occurrences->contains('state', 'approved') ? 'approved' : 'expired',
                'version' => $this->nextVersion($group),
            ]);
            $group = DB::table('reservation_groups')->where('id', $group->id)->firstOrFail();
            $this->record(null, $group, 'reservation.expired', $before, 'The fixed pending expiry was reached.');
        }

        return $groups->count();
    }

    private function validateRequest(array $input, bool $submit): array
    {
        $idRule = ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'];
        $rules = [
            'resource_id' => $idRule, 'user_affiliation_id' => $idRule,
            'date' => ['required', 'string', 'regex:/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/'],
            'start_time' => ['required', 'string', 'regex:/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/'],
            'end_time' => ['required', 'string', 'regex:/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/'],
            'purpose' => ['required', 'string', 'max:2000'],
        ];
        if ($submit) {
            foreach (self::VERSION_FIELDS as $field) {
                $rules[$field] = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
            }
            $rules['idempotency_key'] = $this->keyRules();
        }
        $this->rejectUnknown($input, array_keys($rules));
        if (is_string($input['purpose'] ?? null)) {
            $input['purpose'] = Str::trim($input['purpose']);
        }

        return Validator::make($input, $rules)->validate();
    }

    private function rejectUnknown(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'Unexpected fields were supplied. Review the request form.']);
        }
    }

    private function validateId(string $id): void
    {
        Validator::make(['id' => $id], ['id' => ['required', 'regex:/\A[1-9][0-9]{0,19}\z/']])->validate();
    }

    private function keyRules(): array
    {
        return ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
    }

    private function versions(User $user, object $affiliation, object $resource, object $settings, object $term, object $policy, object $import): array
    {
        return array_combine(self::VERSION_FIELDS, array_map(strval(...), [
            $user->identity_revision, $affiliation->revision, $resource->version, $term->revision,
            $settings->config_revision, $settings->calendar_revision, $policy->id, $import->id,
        ]));
    }

    private function snapshots(User $user, object $affiliation, object $resource, object $policy): array
    {
        return [
            'requester_name' => $user->name, 'requester_email' => $user->email,
            'resource_label' => $resource->label, 'affiliation_name' => $affiliation->name,
            'affiliation_kind' => $affiliation->kind, 'adviser_or_head_name' => $affiliation->adviser_or_head_name,
            'policy_code' => $policy->code, 'policy_rules' => json_decode($policy->rules, true, 512, JSON_THROW_ON_ERROR),
        ];
    }

    private function slots(string $start, string $end): array
    {
        $slots = [];
        for ($slot = RoomBookingPolicy::utc($start); $slot < RoomBookingPolicy::utc($end); $slot = $slot->addMinutes(30)) {
            $slots[] = RoomBookingPolicy::stamp($slot);
        }

        return $slots;
    }

    private function hash(array $data): string
    {
        unset($data['idempotency_key']);
        ksort($data);

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function replay(string $actorId, string $operation, array $data, string $hash): ?array
    {
        $receipt = DB::table('command_receipts')->where('actor_id', $actorId)->where('operation', $operation)
            ->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
        if ($receipt === null) {
            return null;
        }
        abort_unless(hash_equals($receipt->payload_hash, $hash), 409, 'This command key was already used for different input.');

        return [...json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
    }

    private function receipt(string $actorId, string $operation, array $data, string $hash, array $result): void
    {
        DB::table('command_receipts')->insert([
            'actor_id' => $actorId, 'operation' => $operation, 'idempotency_key' => $data['idempotency_key'],
            'payload_hash' => $hash, 'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'committed_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
        ]);
    }

    private function nextVersion(object $group): int
    {
        abort_if((int) $group->version >= 2147483647, 409, 'This request version cannot advance safely.');

        return (int) $group->version + 1;
    }

    private function result(object $group): array
    {
        return ['group_id' => (string) $group->id, 'public_reference' => $group->public_reference,
            'state' => $group->decision_state, 'version' => (string) $group->version];
    }

    private function eventSnapshot(object $group): array
    {
        return [...$this->result($group), 'occurrences' => DB::table('reservation_occurrences')
            ->where('group_id', $group->id)->orderBy('sequence')->sharedLock()->get(['id', 'sequence', 'starts_at', 'ends_at', 'state'])
            ->map(fn ($row) => ['id' => (string) $row->id, 'sequence' => $row->sequence,
                'starts_at' => $row->starts_at, 'ends_at' => $row->ends_at, 'state' => $row->state])->all()];
    }

    private function record(?string $actorId, object $group, string $event, ?array $before, ?string $reason, array $evidence = []): void
    {
        $key = (string) Str::uuid();
        $timestamp = RoomBookingPolicy::stamp(CarbonImmutable::now('UTC'));
        DB::table('audit_events')->insert([
            'event_key' => $key, 'actor_id' => $actorId, 'subject_type' => 'reservation_group', 'subject_id' => $group->id,
            'event_type' => $event, 'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode([...$this->eventSnapshot($group), ...$evidence], JSON_THROW_ON_ERROR),
            'reason' => $reason, 'recorded_at' => $timestamp,
        ]);
        $audit = DB::table('audit_events')->where('event_key', $key)->firstOrFail();
        DB::table('notification_outbox')->insert([
            'recipient_id' => $group->requester_id, 'audit_event_id' => $audit->id, 'group_id' => $group->id,
            'occurrence_id' => null, 'kind' => $event,
            'logical_key' => $event.':'.$group->id.':'.$group->version,
            'payload' => json_encode($this->result($group), JSON_THROW_ON_ERROR),
            'due_at' => $timestamp, 'attempts' => 0, 'delivery_state' => 'pending',
            'claimed_at' => null, 'delivered_at' => null, 'last_error' => null,
        ]);
    }
}
