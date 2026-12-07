<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EquipmentReservationService
{
    use EquipmentLoanResolutionCommands;
    use EquipmentMissingCommands;
    use EquipmentReceiptCorrectionCommands;
    use EquipmentReturnCommands;
    use ReservationSubmissionSupport;

    private const REVISION_FIELDS = [
        'expected_identity_revision', 'expected_affiliation_revision', 'expected_resource_version',
        'expected_term_id', 'expected_term_revision', 'expected_config_revision', 'expected_calendar_revision',
        'expected_policy_version_id',
    ];

    public function availability(User $actor, array $input): array
    {
        $data = $this->validateInput($input);

        return DB::transaction(function () use ($actor, $data): array {
            [, $term] = $this->context();
            $pool = $this->readablePool($actor, $data['resource_id']);
            $exceptions = $this->exceptions((string) $term->id, (string) $pool->id);
            $now = CarbonImmutable::now('UTC');
            $times = app(EquipmentBookingPolicy::class)->evaluate($data, $term, $exceptions, $now, false);

            return ['resource' => ['id' => (string) $pool->id, 'label' => $pool->label],
                ...$times, ...$this->capacity($pool, $times, $now)];
        }, 3);
    }

    public function week(User $actor, string $resourceId, string $weekStart): array
    {
        $this->validateId($resourceId);
        $monday = app(RoomBookingPolicy::class)->localDateTime($weekStart, '00:00')->startOfWeek(CarbonImmutable::MONDAY);
        $next = $monday->addWeek();
        $from = RoomBookingPolicy::stamp($monday);
        $until = RoomBookingPolicy::stamp($next);

        return DB::transaction(function () use ($actor, $resourceId, $monday, $next, $from, $until): array {
            [, $term] = $this->context();
            $pool = $this->readablePool($actor, $resourceId);
            $exceptions = [];
            foreach ($this->exceptions((string) $term->id, $resourceId) as $exception) {
                if (in_array($exception->kind, ['holiday', 'closure'], true)
                    && $exception->starts_at < $until && $exception->ends_at > $from) {
                    $exceptions[] = ['kind' => $exception->kind, 'starts_at' => $exception->starts_at, 'ends_at' => $exception->ends_at];
                }
            }

            return [
                'resource' => ['id' => (string) $pool->id, 'label' => $pool->label],
                'week_start' => $monday->toDateString(), 'previous_week' => $monday->subWeek()->toDateString(),
                'next_week' => $next->toDateString(), 'total_qty' => (int) $pool->total_qty,
                'term_starts_at' => $term->starts_at, 'term_ends_at' => $term->ends_at, 'exceptions' => $exceptions,
                'intervals' => app(EquipmentPoolAvailability::class)->segments($pool, $from, $until, CarbonImmutable::now('UTC')),
            ];
        }, 3);
    }

    private function readablePool(User $actor, string $resourceId): object
    {
        $user = User::query()->whereKey($actor->getRawOriginal('id'))->sharedLock()->first();
        abort_if($user === null, 403);
        $pool = DB::table('resources')->where('id', $resourceId)->where('kind', 'equipment')->sharedLock()->first();
        abort_unless($pool !== null && (string) $pool->id === $resourceId, 404);
        abort_if($pool->retired_at !== null, 409, 'This equipment type is retired.');

        return $pool;
    }

    public function preview(User $actor, array $input): array
    {
        return $this->request($actor, $this->validateInput($input, true), false);
    }

    public function submit(User $actor, array $input): array
    {
        return $this->request($actor, $this->validateInput($input, true, true), true);
    }

    public function issueLetterQr(User $actor, string $groupId, mixed $expectedId): array
    {
        abort_unless($actor->hasVerifiedEmail(), 403);

        return DB::transaction(function () use ($actor, $groupId, $expectedId): array {
            $group = DB::table('reservation_groups')->where('id', $groupId)->where('requester_id', $actor->getKey())
                ->whereIn('resource_id', DB::table('resources')->select('id')->where('kind', 'equipment'))
                ->lockForUpdate()->first(['id', 'decision_state', 'fixed_expiry']);
            abort_unless($group !== null && (string) $group->id === $groupId, 404);
            $now = CarbonImmutable::now('UTC');
            $lastReturn = DB::table('reservation_occurrences')->where('group_id', $groupId)
                ->whereIn('state', ['pending', 'approved'])->max('ends_at');
            $expiresAt = EquipmentBookingPolicy::letterQrExpiry($group, $lastReturn, $now);
            abort_if($expiresAt === null, 409, 'This letter can no longer issue a QR code. Use the printed reservation reference.');

            // Serialize replacements on the group, including the first issue when there is no token row yet.
            $tokens = DB::table('reference_tokens')->where('group_id', $groupId)->whereNull('occurrence_id');
            $latest = (clone $tokens)->orderByDesc('id')->lockForUpdate()->value('id');
            abort_unless($expectedId === (string) ($latest ?? 0), 409, 'The QR code has changed. Reopen the letter before replacing it.');

            $secret = bin2hex(random_bytes(32));
            $code = new QrCode(data: $secret, errorCorrectionLevel: ErrorCorrectionLevel::Medium, size: 256, margin: 40);
            $image = (new SvgWriter)->write($code)->getDataUri();
            $tokens->whereNull('revoked_at')->update(['revoked_at' => RoomBookingPolicy::stamp($now)]);
            DB::table('reference_tokens')->insert([
                'group_id' => $groupId, 'token_hash' => hash('sha256', $secret), 'expires_at' => RoomBookingPolicy::stamp($expiresAt),
            ]);

            return ['qrImage' => $image, 'qrExpiresAt' => $expiresAt];
        }, 3);
    }

    public function decide(User $actor, string $groupId, array $input): array
    {
        return $this->decideReservation($actor, $groupId, $input, 'equipment');
    }

    public function release(User $actor, string $occurrenceId, array $input): array
    {
        return $this->pickupCommand($actor, $occurrenceId, $input, EquipmentDecisionAccess::RELEASE);
    }

    public function noShow(User $actor, string $occurrenceId, array $input): array
    {
        if (is_string($input['reason'] ?? null)) {
            if (str_contains($input['reason'], "\0")) {
                throw ValidationException::withMessages(['reason' => 'Enter a reason without null characters.']);
            }
            $input['reason'] = Str::trim($input['reason']);
        }

        return $this->pickupCommand($actor, $occurrenceId, $input, EquipmentDecisionAccess::NO_SHOW);
    }

    private function pickupCommand(User $actor, string $occurrenceId, array $input, string $ability): array
    {
        $this->validateId($occurrenceId);
        $noShow = $ability === EquipmentDecisionAccess::NO_SHOW;
        $operation = $noShow ? 'custody.no-show' : 'custody.release';
        $revision = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
        $rules = $noShow
            ? ['reason' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000']]
            : ['confirm_release' => ['required', 'string', 'in:1']];
        $rules += [
            'expected_version' => $revision, 'expected_scope_revision' => $revision,
            'expected_resource_version' => $revision, 'idempotency_key' => $this->keyRules(),
        ];
        $this->rejectUnknown($input, array_keys($rules));
        $data = Validator::make($input, $rules)->validate();
        $actorId = (string) $actor->getRawOriginal('id');
        $hash = $this->hash(['occurrence_id' => $occurrenceId, ...$data]);

        return DB::transaction(function () use ($actorId, $occurrenceId, $data, $hash, $ability, $operation, $noShow): array {
            [$custodian, $scope, $pool, $group, $occurrence] = $this->lockCustody($actorId, $occurrenceId, $ability);
            if ($result = $this->replay($actorId, $operation, $data, $hash)) {
                return $result;
            }
            abort_unless($data['expected_version'] === (string) $group->version
                && $data['expected_scope_revision'] === (string) $scope->revision
                && $data['expected_resource_version'] === (string) $pool->version, 409,
                $noShow ? 'The pickup review changed. Review the occurrence again.' : 'The release review changed. Review the handover again.');
            abort_unless($group->decision_state === 'approved' && $occurrence->state === 'approved',
                409, $noShow ? 'Only an approved equipment occurrence can be recorded as uncollected.' : 'Only an approved equipment occurrence can be released.');
            abort_if(DB::table('equipment_loans')->where('occurrence_id', $occurrenceId)->lockForUpdate()->first(['id']) !== null,
                409, 'This equipment occurrence already has a release record.');
            abort_if(DB::table('equipment_no_shows')->where('occurrence_id', $occurrenceId)->lockForUpdate()->first(['occurrence_id']) !== null,
                409, 'This equipment pickup was already recorded as uncollected.');

            [$pickup, $due, $quantity] = $this->savedEquipmentHold($group, $occurrence);
            $cutoff = EquipmentBookingPolicy::releaseCutoff($pickup, $due);
            if ($noShow) {
                $now = CarbonImmutable::now('UTC');
                abort_if($now < $cutoff, 409, 'An uncollected pickup can be recorded at or after the pickup cutoff.');
                $result = $this->recordNoShow($custodian, $group, $occurrenceId, $data['reason'], RoomBookingPolicy::stamp($now));
                $this->receipt($actorId, $operation, $data, $hash, $result);

                return [...$result, 'replayed' => false];
            }

            $exceptions = $this->exceptions((string) $group->term_id, (string) $pool->id);
            $now = $this->releaseTime($pickup, $cutoff, $exceptions);
            $times = ['starts_at' => RoomBookingPolicy::stamp($now), 'ends_at' => RoomBookingPolicy::stamp($due)];
            $capacity = $this->capacity($pool, $times, $now, $occurrenceId);
            abort_if($quantity > $capacity['available_qty'], 409, 'There are not enough units to release the full approved quantity.');

            $releasedAt = RoomBookingPolicy::stamp($this->releaseTime($pickup, $cutoff, $exceptions));
            $result = $this->recordRelease($custodian, $group, $occurrence, $quantity, $releasedAt);
            $this->receipt($actorId, $operation, $data, $hash, $result);
            // A lock wait during the loan, audit or receipt write cannot push a release past closing.
            $this->releaseTime($pickup, $cutoff, $exceptions);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function lockCustody(string $actorId, string $occurrenceId, string $ability): array
    {
        // Discover immutable parents only. Use current locking reads for all decision inputs.
        $parents = DB::table('reservation_occurrences as o')->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->where('o.id', $occurrenceId)->first(['g.id', 'g.term_id', 'g.resource_id']);
        abort_if($parents === null, 404);
        DB::table('system_settings')->where('id', 1)->sharedLock()->firstOrFail(['id']);
        DB::table('terms')->where('id', $parents->term_id)->sharedLock()->firstOrFail(['id']);
        $custodian = User::query()->whereKey($actorId)->lockForUpdate()->first();
        $pool = DB::table('resources')->where('id', $parents->resource_id)->lockForUpdate()->first();
        abort_unless($custodian !== null && $pool?->kind === 'equipment', 404);
        $scope = app(EquipmentDecisionAccess::class)->scope($custodian, (string) $pool->id, $ability, true);
        abort_if($scope === null, 404);
        $group = DB::table('reservation_groups')->where('id', $parents->id)->lockForUpdate()->firstOrFail();
        abort_unless((string) $group->resource_id === (string) $pool->id && (string) $group->term_id === (string) $parents->term_id, 404);
        $noShow = $ability === EquipmentDecisionAccess::NO_SHOW;
        abort_if((string) $group->requester_id === $actorId, 403, match ($ability) {
            EquipmentDecisionAccess::RECEIVE => 'Another assigned custodian must receive this equipment.',
            EquipmentDecisionAccess::CORRECT => 'Another assigned custodian must correct this receipt.',
            EquipmentDecisionAccess::CONDITION => 'Another assigned custodian must record this condition.',
            EquipmentDecisionAccess::CLOSE => 'Another assigned custodian must close this loan.',
            EquipmentDecisionAccess::NO_SHOW => 'Another assigned custodian must record this uncollected pickup.',
            default => 'Another assigned custodian must release this equipment.',
        });
        $children = DB::table('reservation_occurrences')->where('group_id', $group->id);
        if (in_array($ability, [EquipmentDecisionAccess::RECEIVE, EquipmentDecisionAccess::CONDITION,
            EquipmentDecisionAccess::CORRECT, EquipmentDecisionAccess::CLOSE], true)) {
            $occurrence = $children->where('id', $occurrenceId)->lockForUpdate()->first();
            abort_unless($occurrence !== null && (string) $occurrence->id === $occurrenceId, 404);

            return [$custodian, $scope, $pool, $group, $occurrence];
        }
        $occurrences = $children->orderBy('id')->limit(2)->lockForUpdate()->get();
        abort_unless($occurrences->count() === 1, 409,
            $noShow ? 'A no-show requires a single-occurrence equipment request.' : 'Release requires a single-occurrence equipment request.');
        $occurrence = $occurrences->first();
        abort_unless((string) $occurrence->id === $occurrenceId, 404);

        return [$custodian, $scope, $pool, $group, $occurrence];
    }

    public function pickupClosureMessage(string $termId, string $poolId, CarbonImmutable $at): ?string
    {
        return $this->closureMessageAt($at, $this->exceptions($termId, $poolId));
    }

    private function releaseTime(CarbonImmutable $pickup, CarbonImmutable $cutoff, array $exceptions): CarbonImmutable
    {
        $now = CarbonImmutable::now('UTC');
        $local = $now->setTimezone('Asia/Manila');
        abort_if($now < $pickup || $now >= $cutoff || ! $local->isWeekday()
            || $local->format('H:i') < EquipmentBookingPolicy::rules()['handoff_open'], 409, 'The equipment pickup window is closed.');
        $closure = $this->closureMessageAt($now, $exceptions);
        if ($closure !== null) {
            abort(409, $closure);
        }

        return $now;
    }

    private function closureMessageAt(CarbonImmutable $at, array $exceptions): ?string
    {
        foreach ($exceptions as $exception) {
            if (in_array($exception->kind, ['holiday', 'closure'], true)
                && $at >= RoomBookingPolicy::utc($exception->starts_at) && $at < RoomBookingPolicy::utc($exception->ends_at)) {
                return $exception->kind === 'holiday'
                    ? 'Equipment pickup is unavailable during this holiday.'
                    : 'Equipment pickup is unavailable during this closure.';
            }
        }

        return null;
    }

    private function recordRelease(User $custodian, object $group, object $occurrence, int $quantity, string $releasedAt): array
    {
        $actorId = (string) $custodian->getRawOriginal('id');
        DB::table('equipment_loans')->insert([
            'occurrence_id' => $occurrence->id, 'released_by' => $actorId, 'released_qty' => $quantity,
            'released_at' => $releasedAt, 'due_at' => $occurrence->ends_at,
        ]);
        $loan = DB::table('equipment_loans')->where('occurrence_id', $occurrence->id)->sharedLock()->firstOrFail(['id']);
        $result = [
            'group_id' => (string) $group->id, 'occurrence_id' => (string) $occurrence->id, 'loan_id' => (string) $loan->id,
            'released_qty' => $quantity, 'released_at' => $releasedAt, 'due_at' => $occurrence->ends_at,
        ];
        $auditKey = (string) Str::uuid();
        DB::table('audit_events')->insert([
            'event_key' => $auditKey, 'actor_id' => $actorId, 'subject_type' => 'reservation_group', 'subject_id' => $group->id,
            'event_type' => 'equipment.released',
            'before' => json_encode(['occurrence_id' => (string) $occurrence->id, 'loan_id' => null], JSON_THROW_ON_ERROR),
            'after' => json_encode([...$result, 'resource_id' => (string) $group->resource_id,
                'released_by' => $actorId, 'actor_name' => $custodian->name], JSON_THROW_ON_ERROR),
            'reason' => null, 'recorded_at' => $releasedAt,
        ]);
        $this->queueStatusNotice($group, $auditKey, 'equipment.released:'.$occurrence->id,
            ['public_reference' => $group->public_reference], $result['occurrence_id']);

        return $result;
    }

    private function recordNoShow(User $custodian, object $group, string $occurrenceId, string $reason, string $recordedAt): array
    {
        $actorId = (string) $custodian->getRawOriginal('id');
        DB::table('equipment_no_shows')->insert([
            'occurrence_id' => $occurrenceId, 'recorded_by' => $actorId,
            'recorded_at' => $recordedAt, 'reason' => $reason,
        ]);
        $result = ['group_id' => (string) $group->id, 'occurrence_id' => $occurrenceId, 'recorded_at' => $recordedAt];
        DB::table('audit_events')->insert([
            'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'reservation_group', 'subject_id' => $group->id,
            'event_type' => 'equipment.no-show',
            'before' => json_encode(['occurrence_id' => $occurrenceId, 'uncollected' => false], JSON_THROW_ON_ERROR),
            'after' => json_encode([...$result, 'uncollected' => true, 'resource_id' => (string) $group->resource_id,
                'recorded_by' => $actorId, 'actor_name' => $custodian->name], JSON_THROW_ON_ERROR),
            'reason' => $reason, 'recorded_at' => $recordedAt,
        ]);

        return $result;
    }

    private function savedEquipmentHold(object $group, object $occurrence): array
    {
        $pickup = RoomBookingPolicy::utc($occurrence->starts_at);
        $due = RoomBookingPolicy::utc($occurrence->ends_at);
        $quantity = (int) $group->requested_qty;
        $snapshot = json_decode($group->snapshots, true, 512, JSON_THROW_ON_ERROR);
        abort_unless(($snapshot['resource_kind'] ?? null) === 'equipment'
            && ($snapshot['requested_qty'] ?? null) === $quantity
            && $pickup->equalTo(RoomBookingPolicy::utc($group->fixed_expiry)),
            409, 'The saved equipment hold differs from the request.');
        $savedRules = $snapshot['equipment_policy_rules'] ?? null;
        $rules = EquipmentBookingPolicy::rules();
        abort_unless(($snapshot['equipment_policy_code'] ?? null) === EquipmentBookingPolicy::CODE && is_array($savedRules),
            409, 'The saved borrowing policy requires review.');
        // JSON object key order can differ between SQLite and MySQL.
        ksort($savedRules);
        ksort($rules);
        abort_unless($savedRules === $rules, 409, 'The saved borrowing policy requires review.');

        return [$pickup, $due, $quantity];
    }

    private function checkApproval(object $group, object $occurrence, object $pool, object $term, CarbonImmutable $now): void
    {
        [$pickup, $due, $quantity] = $this->savedEquipmentHold($group, $occurrence);
        $exceptions = $this->exceptions((string) $term->id, (string) $pool->id);
        $errors = app(EquipmentBookingPolicy::class)->intervalErrors($pickup, $due, $term, $exceptions);
        if ($errors !== []) {
            abort(409, reset($errors));
        }
        // This occurrence already holds its full quantity. Only competing obligations
        // count against the capacity available to convert its hold into a commitment.
        $times = ['starts_at' => RoomBookingPolicy::stamp($pickup), 'ends_at' => RoomBookingPolicy::stamp($due)];
        $capacity = $this->capacity($pool, $times, $now, (string) $occurrence->id);
        abort_if($quantity > $capacity['available_qty'], 409, 'There are not enough units to approve the full requested quantity.');
    }

    private function request(User $actor, array $data, bool $submit): array
    {
        return DB::transaction(function () use ($actor, $data, $submit): array {
            // Match room submissions' parent lock order. The requester lock protects
            // the shared quota, and the pool lock serializes all competing borrowers.
            [$settings, $term, $policy] = $this->context();
            [$user, $membership, $affiliation, $pool] = $this->requester($actor, $data, 'equipment');
            $actorId = (string) $user->getRawOriginal('id');
            $versions = array_combine(self::REVISION_FIELDS, array_map(strval(...), [
                $user->identity_revision, $affiliation->revision, $pool->version, $term->id, $term->revision,
                $settings->config_revision, $settings->calendar_revision, $policy->id,
            ]));
            $versions['expected_equipment_policy_code'] = EquipmentBookingPolicy::CODE;
            if ($submit) {
                $hash = $this->hash($data);
                if ($result = $this->replay($actorId, 'reservation.submit', $data, $hash)) {
                    return $result;
                }
                foreach ($versions as $field => $value) {
                    abort_unless($data[$field] === $value, 409, 'The reviewed borrowing context changed. Preview the request again.');
                }
            }

            abort_if($pool->retired_at !== null, 409, 'This equipment type is retired.');
            $now = CarbonImmutable::now('UTC');
            $exceptions = $this->exceptions((string) $term->id, (string) $pool->id);
            $times = app(EquipmentBookingPolicy::class)->evaluate($data, $term, $exceptions, $now);
            if ($submit) {
                $this->expireLockedResource((string) $pool->id, $now, 'equipment');
            }
            $this->checkQuota($actorId, $now);
            $capacity = $this->capacity($pool, $times, $now);
            $quantity = (int) $data['requested_qty'];
            abort_if($quantity > $capacity['available_qty'], 409, 'There are not enough units for the entire borrowing interval.');
            $snapshots = [...$this->snapshots($user, $affiliation, $pool, $policy),
                'resource_kind' => 'equipment', 'requested_qty' => $quantity,
                'equipment_policy_code' => EquipmentBookingPolicy::CODE, 'equipment_policy_rules' => EquipmentBookingPolicy::rules()];
            if (! $submit) {
                return ['input' => $data, 'versions' => $versions, 'snapshots' => $snapshots, ...$times, ...$capacity];
            }

            [$group] = $this->createPendingGroup($user, $membership, $pool, $term, $policy, $quantity, $data, $times, $snapshots);
            $this->record($actorId, $group, 'reservation.submitted', null, null, [
                'resource_kind' => 'equipment', 'resource_id' => (string) $pool->id, 'requested_qty' => $quantity,
            ]);
            $result = $this->result($group);
            $this->receipt($actorId, 'reservation.submit', $data, $hash, $result);
            // A wait during the last writes must not let a filing across the cutoff commit.
            if (CarbonImmutable::now('UTC') > RoomBookingPolicy::utc($times['filing_deadline'])) {
                throw ValidationException::withMessages(['pickup_date' => 'Filing closed before submission completed.']);
            }

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function context(): array
    {
        $settings = DB::table('system_settings')->where('id', 1)->sharedLock()->first();
        abort_if($settings === null, 409, 'The borrowing term and policy need administrator review.');
        $term = DB::table('terms')->where('id', $settings->active_term_id)->sharedLock()->first();
        $policy = DB::table('policy_versions')->where('id', $settings->active_policy_version_id)->sharedLock()->first();
        abort_unless($term !== null && $policy !== null && RoomBookingPolicy::utc($term->starts_at) < RoomBookingPolicy::utc($term->ends_at),
            409, 'The borrowing term and policy need administrator review.');
        $this->assertSupportedPolicy($policy);

        return [$settings, $term, $policy];
    }

    private function capacity(object $pool, array $times, CarbonImmutable $now, ?string $ownOccurrence = null): array
    {
        $segments = app(EquipmentPoolAvailability::class)->segments($pool, $times['starts_at'], $times['ends_at'], $now, $ownOccurrence);

        return ['available_qty' => min(array_column($segments, 'available_qty')),
            'shortage' => in_array(true, array_column($segments, 'shortage'), true)];
    }

    private function validateInput(array $input, bool $request = false, bool $submit = false): array
    {
        $id = ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'];
        $date = ['required', 'string', 'date_format:Y-m-d'];
        $time = ['required', 'string', 'regex:/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/'];
        $rules = ['resource_id' => $id, 'pickup_date' => $date, 'pickup_time' => $time, 'due_date' => $date, 'due_time' => $time];
        if ($request) {
            $rules['user_affiliation_id'] = $id;
            $rules['requested_qty'] = ['bail', 'required', 'string', 'regex:/\A[1-9][0-9]{0,9}\z/', 'integer', 'max:2147483647'];
            $rules['purpose'] = ['required', 'string', 'max:2000'];
            if (is_int($input['requested_qty'] ?? null)) {
                $input['requested_qty'] = (string) $input['requested_qty'];
            }
            if (is_string($input['purpose'] ?? null)) {
                $input['purpose'] = Str::trim($input['purpose']);
            }
        }
        if ($submit) {
            foreach (self::REVISION_FIELDS as $field) {
                $rules[$field] = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
            }
            $rules['expected_equipment_policy_code'] = ['required', 'string', 'max:80'];
            $rules['idempotency_key'] = $this->keyRules();
        }
        $this->rejectUnknown($input, array_keys($rules));

        return Validator::make($input, $rules)->validate();
    }
}
