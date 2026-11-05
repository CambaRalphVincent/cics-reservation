<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class IdentityService
{
    public function register(string $name, string $email, string $password): User
    {
        $passwordHash = Hash::make($password);

        return DB::transaction(function () use ($name, $email, $passwordHash): User {
            try {
                $user = User::create(['name' => $name, 'email' => $email, 'password' => $passwordHash]);
            } catch (UniqueConstraintViolationException $exception) {
                $this->rejectDuplicateEmail($exception);
            }

            $user->refresh();
            // Self-registration identifies the new account, not a verified person or system actor.
            $this->audit($user, $user, 'user.registered', null);

            return $user;
        }, 3);
    }

    public function updateProfile(User $actor, string $name, string $email, string $expectedIdentityRevision): User
    {
        return DB::transaction(function () use ($actor, $name, $email, $expectedIdentityRevision): User {
            $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();
            $this->assertCoherentIdentity($user);

            abort_unless(
                $expectedIdentityRevision === (string) $user->identity_revision,
                409,
                'Your account changed. Reload the profile before saving again.',
            );

            $before = $this->snapshot($user);
            $emailChanged = $email !== $user->email;

            if (! $emailChanged && $name === $user->name) {
                return $user;
            }

            $user->name = $name;
            $user->email = $email;
            $user->identity_revision = $this->nextRevision($user, 'identity_revision');

            if ($emailChanged) {
                $user->email_revision = $this->nextRevision($user, 'email_revision');
                $user->email_verified_at = null;
                $user->eligibility_confirmed_by = null;
                $user->eligibility_confirmed_at = null;

                if ($user->eligibility_state === 'confirmed') {
                    $user->eligibility_state = 'pending';
                }
            }

            try {
                $user->save();
            } catch (UniqueConstraintViolationException $exception) {
                $this->rejectDuplicateEmail($exception);
            }

            $this->audit($user, $user, $emailChanged ? 'user.email_changed' : 'user.profile_updated', $before);

            return $user;
        }, 3);
    }

    public function verifyEmail(User $actor, string $hash, string $emailRevision): User
    {
        return DB::transaction(function () use ($actor, $hash, $emailRevision): User {
            $user = User::query()->whereKey($actor->getKey())->lockForUpdate()->firstOrFail();

            // Check freshness even on replay: an earlier A address must not work after A -> B -> A.
            abort_unless(
                hash_equals((string) $user->email_revision, $emailRevision)
                    && hash_equals(sha1($user->getEmailForVerification()), $hash),
                403,
                'This verification link no longer matches your account.',
            );

            $this->assertCoherentIdentity($user);

            if ($user->hasVerifiedEmail()) {
                return $user;
            }

            $before = $this->snapshot($user);
            $user->identity_revision = $this->nextRevision($user, 'identity_revision');
            $user->email_verified_at = $user->freshTimestamp();
            $user->save();
            $this->audit($user, $user, 'user.email_verified', $before);

            DB::afterCommit(static fn () => event(new Verified($user)));

            return $user;
        }, 3);
    }

    /** @return array<string, array<int, string>> */
    public static function eligibilityDecisionRules(): array
    {
        return [
            'decision' => ['required', 'string', 'in:confirm,withdraw'],
            'expected_identity_revision' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
        ];
    }

    /** @return array{target_id: string, eligibility_state: string, identity_revision: string, event_key: string, replayed: bool} */
    public function decideEligibility(
        User $actor,
        string $targetId,
        string $decision,
        string $expectedIdentityRevision,
        string $reason,
        string $idempotencyKey,
    ): array {
        $data = Validator::make([
            'target_id' => $targetId,
            'decision' => $decision,
            'expected_identity_revision' => $expectedIdentityRevision,
            'reason' => Str::trim($reason),
            'idempotency_key' => $idempotencyKey,
        ], [
            'target_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            ...self::eligibilityDecisionRules(),
        ])->validate();

        // Fixed field order and string revisions define the canonical command payload.
        $payloadHash = hash('sha256', json_encode([
            'target_id' => $data['target_id'],
            'decision' => $data['decision'],
            'expected_identity_revision' => $data['expected_identity_revision'],
            'reason' => $data['reason'],
        ], JSON_THROW_ON_ERROR));
        $actorId = (string) $actor->getKey();

        return DB::transaction(function () use ($actorId, $targetId, $data, $payloadHash): array {
            $ids = array_values(array_unique([$actorId, $targetId]));
            // Decimal comparison avoids overflowing BIGINT IDs while fixing lock order.
            usort($ids, static fn (string $a, string $b): int => (strlen($a) <=> strlen($b)) ?: strcmp($a, $b));
            $users = [];
            foreach ($ids as $id) {
                $users[$id] = User::query()->whereKey($id)->lockForUpdate()->first();
            }

            $currentActor = $users[$actorId];
            abort_unless($currentActor !== null && app(EligibilityAccess::class)->allows($currentActor, true), 403);
            abort_if($actorId === $targetId, 403, 'Another authorized administrator must make this decision.');
            $target = $users[$targetId];
            abort_if($target === null, 404);

            $receipt = DB::table('command_receipts')->where('actor_id', $actorId)
                ->where('operation', 'eligibility.decide')->where('idempotency_key', $data['idempotency_key'])
                ->lockForUpdate()->first();

            if ($receipt !== null) {
                abort_unless(hash_equals($receipt->payload_hash, $payloadHash), 409, 'This decision key was already used for different input. Reload the account.');

                // A receipt describes a past decision, never the target's current eligibility.
                return [...json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
            }

            $this->assertCoherentIdentity($target);
            abort_unless($data['expected_identity_revision'] === (string) $target->identity_revision,
                409, 'The account changed. Reload it before deciding again.');
            $nextState = $data['decision'] === 'confirm' ? 'confirmed' : 'withdrawn';
            abort_if($target->eligibility_state === $nextState, 409, 'The account already has this eligibility state. Reload it before deciding again.');

            $before = $this->snapshot($target);
            $target->identity_revision = $this->nextRevision($target, 'identity_revision');
            $target->eligibility_state = $nextState;
            $target->eligibility_confirmed_by = $nextState === 'confirmed' ? $currentActor->getKey() : null;
            $target->eligibility_confirmed_at = $nextState === 'confirmed' ? now()->utc()->format('Y-m-d H:i:s.u') : null;
            $target->save();

            $eventKey = $this->audit($currentActor, $target, 'user.eligibility_'.$nextState, $before, $data['reason']);
            $result = [
                'target_id' => (string) $target->getKey(),
                'eligibility_state' => $nextState,
                'identity_revision' => (string) $target->identity_revision,
                'event_key' => $eventKey,
            ];
            DB::table('command_receipts')->insert([
                'actor_id' => $actorId,
                'operation' => 'eligibility.decide',
                'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $payloadHash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR),
                'committed_at' => now()->utc()->format('Y-m-d H:i:s.u'),
            ]);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function assertCoherentIdentity(User $user): void
    {
        $confirmed = $user->eligibility_state === 'confirmed';
        $coherent = in_array($user->eligibility_state, ['pending', 'confirmed', 'withdrawn'], true)
            && ($confirmed
                ? $user->eligibility_confirmed_by !== null && $user->eligibility_confirmed_at !== null
                    && (string) $user->eligibility_confirmed_by !== (string) $user->getKey()
                : $user->eligibility_confirmed_by === null && $user->eligibility_confirmed_at === null);

        abort_unless($coherent, 409, 'The account identity state requires administrator review.');
    }

    private function nextRevision(User $user, string $field): string
    {
        $value = (string) $user->getAttribute($field);
        $maximum = $user->getConnection()->getDriverName() === 'sqlite'
            ? '9223372036854775807'
            : '18446744073709551615';

        abort_unless(
            preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1
                && (strlen($value) < strlen($maximum)
                    || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) < 0)),
            409,
            'The account revision cannot be advanced safely.',
        );

        // BIGINT UNSIGNED can exceed PHP_INT_MAX; never round revisions through floats.
        for ($index = strlen($value) - 1; $index >= 0; $index--) {
            if ($value[$index] !== '9') {
                $value[$index] = (string) ((int) $value[$index] + 1);

                return $value;
            }

            $value[$index] = '0';
        }

        return '1'.$value;
    }

    private function rejectDuplicateEmail(UniqueConstraintViolationException $exception): never
    {
        if ($exception->index === 'users_email_unique' || $exception->columns === ['email']) {
            throw ValidationException::withMessages(['email' => 'The email has already been taken.']);
        }

        throw $exception;
    }

    /** @return array<string, mixed> */
    private function snapshot(User $user): array
    {
        return [
            'name' => $user->name,
            'email' => $user->email,
            'email_verified_at' => $user->email_verified_at?->utc()->format('Y-m-d H:i:s.u'),
            'eligibility_state' => $user->eligibility_state,
            'eligibility_confirmed_by' => $user->eligibility_confirmed_by === null
                ? null : (string) $user->eligibility_confirmed_by,
            'eligibility_confirmed_at' => $user->eligibility_confirmed_at,
            'identity_revision' => (string) $user->identity_revision,
            'email_revision' => (string) $user->email_revision,
        ];
    }

    /** @param array<string, mixed>|null $before */
    private function audit(User $actor, User $user, string $event, ?array $before, ?string $reason = null): string
    {
        $eventKey = (string) Str::uuid();
        DB::table('audit_events')->insert([
            'event_key' => $eventKey,
            'actor_id' => $actor->getKey(),
            'subject_type' => 'user',
            'subject_id' => $user->getKey(),
            'event_type' => $event,
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($this->snapshot($user), JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'recorded_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);

        return $eventKey;
    }
}
