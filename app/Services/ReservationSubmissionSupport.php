<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait ReservationSubmissionSupport
{
    private function decideReservation(User $actor, string $groupId, array $input, string $kind): array
    {
        $this->validateId($groupId);
        $data = $this->validateDecision($input, $kind);
        $actorId = (string) $actor->getRawOriginal('id');
        $hash = $this->hash(['group_id' => $groupId, ...$data]);

        return DB::transaction(function () use ($groupId, $actorId, $data, $hash, $kind): array {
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
            $resource = DB::table('resources')->where('id', $parents->resource_id)->lockForUpdate()->first();
            abort_unless($reviewer !== null && $resource?->kind === $kind, 404);
            $access = $kind === 'equipment' ? app(EquipmentDecisionAccess::class) : app(RoomDecisionAccess::class);
            $scope = $access->scope($reviewer, (string) $resource->id, RoomDecisionAccess::DECIDE, true);
            abort_if($scope === null, 404);
            $group = DB::table('reservation_groups')->where('id', $groupId)->lockForUpdate()->firstOrFail();
            abort_unless((string) $group->id === $groupId && (string) $group->resource_id === (string) $resource->id
                && (string) $group->term_id === (string) $term->id
                && (string) $group->requester_id === (string) $parents->requester_id
                && (string) $group->policy_version_id === (string) $parents->policy_version_id, 404);
            abort_if((string) $group->requester_id === $actorId, 403, 'An independent assigned approver must decide this request.');
            $occurrences = DB::table('reservation_occurrences')->where('group_id', $groupId)->orderBy('id')->limit(2)->lockForUpdate()->get();
            abort_unless($occurrences->count() === 1, 409, 'This review is for a single occurrence.');
            $occurrence = $occurrences->first();

            if ($result = $this->replay($actorId, 'reservation.decide', $data, $hash)) {
                return $result;
            }
            abort_unless($settings !== null && $data['expected_version'] === (string) $group->version
                && ($kind !== 'equipment' || $data['expected_resource_version'] === (string) $resource->version)
                && $data['expected_scope_revision'] === (string) $scope->revision
                && $data['expected_term_revision'] === (string) $term->revision
                && $data['expected_config_revision'] === (string) $settings->config_revision
                && $data['expected_calendar_revision'] === (string) $settings->calendar_revision,
                409, 'The request or its review context changed. Review it again.');
            abort_unless($group->decision_state === 'pending' && $occurrence->state === 'pending', 409, 'This request is no longer pending.');
            if ($kind === 'equipment') {
                abort_if(DB::table('equipment_loans')->where('occurrence_id', $occurrence->id)->sharedLock()->first(['id']) !== null,
                    409, 'This equipment occurrence already has a release record.');
            }
            $expiry = RoomBookingPolicy::utc($group->fixed_expiry);
            $now = CarbonImmutable::now('UTC');
            abort_if($now >= $expiry, 409, 'The pending hold has expired.');

            $before = $this->eventSnapshot($group);
            $nextVersion = $this->nextVersion($group);
            $approved = $data['decision'] === 'approve';
            if ($approved) {
                $this->assertSupportedPolicy($savedPolicy);
                $this->checkApproval($group, $occurrence, $resource, $term, $now);
            }
            if ($kind === 'room') {
                $claims = DB::table('room_claims')->where('occurrence_id', $occurrence->id);
                if ($approved) {
                    $claims->update(['pending_expires_at' => null]);
                } else {
                    $claims->delete();
                }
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

    private function validateDecision(array $input, string $kind): array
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
        if ($kind === 'equipment') {
            $rules['expected_resource_version'] = $revision;
        }
        $this->rejectUnknown($input, array_keys($rules));
        if (is_string($input['reason'] ?? null)) {
            $input['reason'] = Str::trim($input['reason']);
        }
        $data = Validator::make($input, $rules)->validate();
        $data['paper_reviewed'] = ($data['paper_reviewed'] ?? null) === '1';
        $data['reason'] = ($data['reason'] ?? '') === '' ? null : $data['reason'];

        return $data;
    }

    private function createPendingGroup(User $user, object $membership, object $resource, object $term, object $policy, int $quantity, array $data, array $times, array $snapshots): array
    {
        $reference = (string) Str::uuid();
        DB::table('reservation_groups')->insert([
            'public_reference' => $reference,
            'requester_id' => $user->getRawOriginal('id'),
            'user_affiliation_id' => $membership->id,
            'resource_id' => $resource->id,
            'term_id' => $term->id,
            'policy_version_id' => $policy->id,
            'requested_qty' => $quantity,
            'purpose' => $data['purpose'],
            'snapshots' => json_encode($snapshots, JSON_THROW_ON_ERROR),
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

        return [$group, $occurrence];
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

    private function requester(User $actor, array $data, string $kind = 'room'): array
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
        abort_unless($membership !== null && (string) $membership->id === $data['user_affiliation_id'] && (string) $membership->user_id === (string) $user->getKey()
            && $affiliation !== null && (string) $membership->affiliation_id === (string) $affiliation->id
            && $membership->confirmed_by !== null && $membership->confirmed_at !== null && $membership->withdrawn_at === null
            && (string) $membership->confirmed_by !== (string) $user->getKey()
            && in_array($affiliation->active, [1, '1', true], true)
            && in_array($affiliation->kind, ['organization', 'department'], true), 403, 'Choose your own confirmed membership in an active affiliation.');
        abort_unless($resource !== null && (string) $resource->id === $data['resource_id'] && $resource->kind === $kind, 404);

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

    private function checkQuota(string $requesterId, CarbonImmutable $now): void
    {
        // Shared across resource kinds. The locked user serializes competing submissions.
        $count = DB::table('reservation_groups as g')->join('reservation_occurrences as o', 'o.group_id', '=', 'g.id')
            ->where('g.requester_id', $requesterId)->where('g.fixed_expiry', '>', RoomBookingPolicy::stamp($now))
            ->where('o.state', 'pending')->orderBy('g.id')->distinct()->sharedLock()->limit(3)->get(['g.id'])->count();
        abort_if($count >= 3, 409, 'You already have three live Pending request groups.');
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

    private function snapshots(User $user, object $affiliation, object $resource, object $policy): array
    {
        return [
            'requester_name' => $user->name, 'requester_email' => $user->email,
            'resource_label' => $resource->label, 'affiliation_name' => $affiliation->name,
            'affiliation_kind' => $affiliation->kind, 'adviser_or_head_name' => $affiliation->adviser_or_head_name,
            'policy_code' => $policy->code, 'policy_rules' => json_decode($policy->rules, true, 512, JSON_THROW_ON_ERROR),
        ];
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

    private function nextVersion(object $group): int
    {
        abort_if((int) $group->version >= 2147483647, 409, 'This request version cannot advance safely.');

        return (int) $group->version + 1;
    }

    private function expireLockedResource(string $resourceId, CarbonImmutable $now, string $kind = 'room'): int
    {
        $groups = DB::table('reservation_groups')->where('resource_id', $resourceId)
            ->where('fixed_expiry', '<=', RoomBookingPolicy::stamp($now))
            ->where('decision_state', 'pending')
            ->orderBy('id')->lockForUpdate()->get();
        $expired = 0;
        foreach ($groups as $group) {
            $occurrences = DB::table('reservation_occurrences')->where('group_id', $group->id)->orderBy('id')->lockForUpdate()->get();
            $pendingIds = $occurrences->where('state', 'pending')->pluck('id')->all();
            if ($pendingIds === []) {
                continue;
            }
            $expired++;
            $before = $this->eventSnapshot($group);
            if ($kind === 'room') {
                DB::table('room_claims')->whereIn('occurrence_id', $pendingIds)->delete();
            }
            DB::table('reservation_occurrences')->whereIn('id', $pendingIds)->update(['state' => 'expired']);
            DB::table('reservation_groups')->where('id', $group->id)->update([
                'decision_state' => $occurrences->contains('state', 'approved') ? 'approved' : 'expired',
                'version' => $this->nextVersion($group),
            ]);
            $group = DB::table('reservation_groups')->where('id', $group->id)->firstOrFail();
            $this->record(null, $group, 'reservation.expired', $before, 'The fixed pending expiry was reached.');
        }

        return $expired;
    }
}
