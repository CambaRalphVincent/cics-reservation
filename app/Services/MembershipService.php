<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class MembershipService
{
    /** @return array<string, array<int, string>> */
    public static function createRules(): array
    {
        return [...self::commonRules(), 'action' => ['prohibited']];
    }

    /** @return array<string, array<int, string>> */
    public static function changeRules(): array
    {
        return [...self::commonRules(), 'action' => ['required', 'string', 'in:confirm,withdraw']];
    }

    private static function commonRules(): array
    {
        return [
            'user_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'affiliation_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'expected_identity_revision' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'],
            'expected_affiliation_revision' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
            'id' => ['prohibited'],
            'state' => ['prohibited'],
            'confirmed_by' => ['prohibited'],
            'confirmed_at' => ['prohibited'],
            'withdrawn_at' => ['prohibited'],
            'open_marker' => ['prohibited'],
            'identity_revision' => ['prohibited'],
            'email_revision' => ['prohibited'],
        ];
    }

    /** @return array{membership_id: string, user_id: string, affiliation_id: string, state: string, identity_revision: string, affiliation_revision: string, event_key: string, replayed: bool} */
    public function create(User $actor, array $input): array
    {
        $data = Validator::make($this->normalize($input), self::createRules())->validate();

        return $this->execute($actor, null, [...$data, 'action' => 'create']);
    }

    /** @return array{membership_id: string, user_id: string, affiliation_id: string, state: string, identity_revision: string, affiliation_revision: string, event_key: string, replayed: bool} */
    public function change(User $actor, string $membershipId, array $input): array
    {
        Validator::make(['membership_id' => $membershipId], [
            'membership_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
        ])->validate();
        $data = Validator::make($this->normalize($input), self::changeRules())->validate();

        return $this->execute($actor, $membershipId, $data);
    }

    private function execute(User $actor, ?string $membershipId, array $data): array
    {
        $actorId = (string) $actor->getRawOriginal('id');
        $hash = $this->payloadHash($membershipId, $data);

        return DB::transaction(function () use ($actorId, $membershipId, $data, $hash): array {
            // Discover immutable parents without taking the child lock first. Recheck
            // the association after locking; a submitted pair never redirects a command.
            $reference = $membershipId === null ? null : DB::table('user_affiliations')->where('id', $membershipId)->first();
            $targetId = $reference === null ? $data['user_id'] : (string) $reference->user_id;
            $affiliationId = $reference === null ? $data['affiliation_id'] : (string) $reference->affiliation_id;
            $ids = array_values(array_unique([$actorId, $targetId]));
            usort($ids, static fn (string $a, string $b): int => (strlen($a) <=> strlen($b)) ?: strcmp($a, $b));
            $users = [];
            foreach ($ids as $id) {
                $users[$id] = User::query()->whereKey($id)->lockForUpdate()->first();
                // Keep unsigned IDs exact for the current permission reader too.
                $users[$id]?->setKeyType('string');
            }

            $currentActor = $users[$actorId];
            $target = $users[$targetId];
            $affiliation = DB::table('affiliations')->where('id', $affiliationId)->lockForUpdate()->first();
            $membership = $membershipId === null
                ? DB::table('user_affiliations')->where('user_id', $targetId)->where('affiliation_id', $affiliationId)
                    ->whereNull('withdrawn_at')->orderBy('id')->lockForUpdate()->first()
                : DB::table('user_affiliations')->where('id', $membershipId)->lockForUpdate()->first();

            // Recheck after every business-record wait, before disclosing records or
            // honoring a receipt. Grant writers must lock their affected user first.
            abort_unless($currentActor !== null && app(MembershipAccess::class)->allows($currentActor, true), 403);
            abort_if($actorId === $targetId, 403, 'Another authorized administrator must manage your membership.');
            abort_if($target === null || $affiliation === null || ($membershipId !== null && $membership === null), 404);
            if ($membershipId !== null) {
                abort_unless((string) $membership->user_id === $targetId && (string) $membership->affiliation_id === $affiliationId
                    && $data['user_id'] === $targetId && $data['affiliation_id'] === $affiliationId,
                    409, 'The membership does not match the reviewed account and affiliation. Reload it.');
            }

            if ($replay = $this->replay($actorId, $data['idempotency_key'], $hash)) {
                return $replay;
            }

            abort_unless($data['expected_identity_revision'] === (string) $target->identity_revision
                && $data['expected_affiliation_revision'] === (string) $affiliation->revision,
                409, 'The account or affiliation changed. Reload it before deciding again.');
            $this->assertReviewedState($target, $affiliation);
            if ($data['action'] !== 'withdraw') {
                abort_unless((bool) $affiliation->active, 409, 'New and confirmed memberships require an active affiliation.');
            }
            $nextRevision = $this->nextRevision((string) $target->identity_revision);
            $before = $membership === null ? null : $this->snapshot($membership, (string) $target->identity_revision, (string) $affiliation->revision);
            $timestamp = now()->utc()->format('Y-m-d H:i:s.u');

            if ($data['action'] === 'create') {
                abort_if($membership !== null, 409, 'This account already has an open membership in this affiliation.');
                try {
                    DB::table('user_affiliations')->insert([
                        'user_id' => $targetId,
                        'affiliation_id' => $affiliationId,
                        'confirmed_by' => null,
                        'confirmed_at' => null,
                        'withdrawn_at' => null,
                    ]);
                } catch (UniqueConstraintViolationException $exception) {
                    if ($exception->index !== 'user_affiliations_user_id_affiliation_id_open_marker_unique'
                        && $exception->columns !== ['user_id', 'affiliation_id', 'open_marker']) {
                        throw $exception;
                    }
                    abort(409, 'This account already has an open membership in this affiliation.');
                }
                // Read the unique row instead of narrowing an unsigned ID through insertGetId().
                $membership = DB::table('user_affiliations')->where('user_id', $targetId)->where('affiliation_id', $affiliationId)
                    ->whereNull('withdrawn_at')->lockForUpdate()->firstOrFail();
                $event = 'membership.created';
            } else {
                $this->assertCoherent($membership);
                abort_if($membership->withdrawn_at !== null, 409, 'This membership is withdrawn. Rejoining requires a new pending membership.');
                if ($data['action'] === 'confirm') {
                    abort_if($membership->confirmed_by !== null, 409, 'This membership is already confirmed.');
                    $changes = ['confirmed_by' => $actorId, 'confirmed_at' => $timestamp];
                    $event = 'membership.confirmed';
                } else {
                    abort_if($membership->confirmed_at !== null && strcmp($timestamp, (string) $membership->confirmed_at) < 0,
                        409, 'The confirmation time is ahead of the current clock. Review it before withdrawing.');
                    $changes = ['withdrawn_at' => $timestamp];
                    $event = 'membership.withdrawn';
                }
                DB::table('user_affiliations')->where('id', $membershipId)->update($changes);
                $membership = DB::table('user_affiliations')->where('id', $membershipId)->lockForUpdate()->firstOrFail();
            }

            DB::table('users')->where('id', $targetId)->update(['identity_revision' => $nextRevision, 'updated_at' => $timestamp]);

            return $this->record($actorId, $membership, $event, $before, $nextRevision, (string) $affiliation->revision, $data, $hash);
        }, 3);
    }

    private function normalize(array $input): array
    {
        if (isset($input['reason']) && is_string($input['reason'])) {
            $input['reason'] = Str::trim($input['reason']);
        }

        return $input;
    }

    private function payloadHash(?string $membershipId, array $data): string
    {
        return hash('sha256', json_encode([
            'action' => $data['action'],
            'membership_id' => $membershipId,
            'user_id' => $data['user_id'],
            'affiliation_id' => $data['affiliation_id'],
            'expected_identity_revision' => $data['expected_identity_revision'],
            'expected_affiliation_revision' => $data['expected_affiliation_revision'],
            'reason' => $data['reason'],
        ], JSON_THROW_ON_ERROR));
    }

    private function replay(string $actorId, string $key, string $hash): ?array
    {
        $receipt = DB::table('command_receipts')->where('actor_id', $actorId)
            ->where('operation', 'membership.lifecycle')->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($receipt === null) {
            return null;
        }
        abort_unless(hash_equals($receipt->payload_hash, $hash), 409,
            'This command key was already used for different input. Reload the membership.');

        // Historical success is distinct from the membership's current state.
        return [...json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
    }

    private function assertCoherent(object $membership): void
    {
        abort_unless(($membership->confirmed_by === null) === ($membership->confirmed_at === null)
            && ($membership->confirmed_by === null || (string) $membership->confirmed_by !== (string) $membership->user_id),
            409, 'The membership confirmation requires administrator review.');
    }

    private function assertReviewedState(User $target, object $affiliation): void
    {
        $confirmed = $target->eligibility_state === 'confirmed';
        abort_unless(in_array($target->eligibility_state, ['pending', 'confirmed', 'withdrawn'], true)
            && ($confirmed
                ? $target->eligibility_confirmed_by !== null && $target->eligibility_confirmed_at !== null
                    && (string) $target->eligibility_confirmed_by !== (string) $target->getKey()
                : $target->eligibility_confirmed_by === null && $target->eligibility_confirmed_at === null),
            409, 'The account identity state requires administrator review.');
        abort_unless(in_array($affiliation->kind, ['organization', 'department'], true)
            && in_array($affiliation->active, [0, 1, '0', '1', false, true], true),
            409, 'The affiliation requires catalog-state review.');
    }

    private function nextRevision(string $value): string
    {
        $maximum = DB::getDriverName() === 'sqlite' ? '9223372036854775807' : '18446744073709551615';
        abort_unless(preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1
            && (strlen($value) < strlen($maximum) || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) < 0)),
            409, 'The account identity revision cannot be advanced safely.');
        for ($index = strlen($value) - 1; $index >= 0; $index--) {
            if ($value[$index] !== '9') {
                $value[$index] = (string) ((int) $value[$index] + 1);

                return $value;
            }
            $value[$index] = '0';
        }

        return '1'.$value;
    }

    private function snapshot(object $membership, string $identityRevision, string $affiliationRevision): array
    {
        return [
            'id' => (string) $membership->id,
            'user_id' => (string) $membership->user_id,
            'affiliation_id' => (string) $membership->affiliation_id,
            'confirmed_by' => $membership->confirmed_by === null ? null : (string) $membership->confirmed_by,
            'confirmed_at' => $membership->confirmed_at,
            'withdrawn_at' => $membership->withdrawn_at,
            'identity_revision' => $identityRevision,
            'affiliation_revision' => $affiliationRevision,
        ];
    }

    private function record(string $actorId, object $membership, string $event, ?array $before, string $identityRevision, string $affiliationRevision, array $data, string $hash): array
    {
        $eventKey = (string) Str::uuid();
        DB::table('audit_events')->insert([
            'event_key' => $eventKey,
            'actor_id' => $actorId,
            'subject_type' => 'user_affiliation',
            'subject_id' => $membership->id,
            'event_type' => $event,
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($this->snapshot($membership, $identityRevision, $affiliationRevision), JSON_THROW_ON_ERROR),
            'reason' => $data['reason'],
            'recorded_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);
        $result = [
            'membership_id' => (string) $membership->id,
            'user_id' => (string) $membership->user_id,
            'affiliation_id' => (string) $membership->affiliation_id,
            'state' => $membership->withdrawn_at !== null ? 'withdrawn' : ($membership->confirmed_by !== null ? 'confirmed' : 'pending'),
            'identity_revision' => $identityRevision,
            'affiliation_revision' => $affiliationRevision,
            'event_key' => $eventKey,
        ];
        DB::table('command_receipts')->insert([
            'actor_id' => $actorId,
            'operation' => 'membership.lifecycle',
            'idempotency_key' => $data['idempotency_key'],
            'payload_hash' => $hash,
            'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'committed_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);

        return [...$result, 'replayed' => false];
    }
}
