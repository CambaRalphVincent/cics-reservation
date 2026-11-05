<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AffiliationService
{
    /** @return array<string, array<int, string>> */
    public static function createRules(): array
    {
        return [
            'kind' => ['required', 'string', 'in:organization,department'],
            'name' => ['required', 'string', 'max:160'],
            'adviser_or_head_name' => ['required', 'string', 'max:160'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
            'id' => ['prohibited'],
            'normalized_name' => ['prohibited'],
            'active' => ['prohibited'],
            'revision' => ['prohibited'],
            'expected_revision' => ['prohibited'],
            'action' => ['prohibited'],
        ];
    }

    /** @return array<string, array<int, string>> */
    public static function changeRules(): array
    {
        return [
            'action' => ['required', 'string', 'in:update,activate,deactivate'],
            'expected_revision' => ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'],
            'name' => ['required_if:action,update', 'prohibited_unless:action,update', 'string', 'max:160'],
            'adviser_or_head_name' => ['required_if:action,update', 'prohibited_unless:action,update', 'string', 'max:160'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
            'id' => ['prohibited'],
            'kind' => ['prohibited'],
            'normalized_name' => ['prohibited'],
            'active' => ['prohibited'],
            'revision' => ['prohibited'],
        ];
    }

    /** @return array{affiliation_id: string, active: bool, revision: string, event_key: string, replayed: bool} */
    public function create(User $actor, array $input): array
    {
        $data = Validator::make($this->normalize($input), self::createRules())->validate();
        $normalizedName = $this->normalizedName($data['name']);
        $hash = $this->payloadHash('create', null, $data);

        return DB::transaction(function () use ($actor, $data, $normalizedName, $hash): array {
            $currentActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            abort_unless($currentActor !== null && app(AffiliationAccess::class)->allows($currentActor, true), 403);

            if ($replay = $this->replay($currentActor, $data['idempotency_key'], $hash)) {
                return $replay;
            }

            try {
                DB::table('affiliations')->insert([
                    'kind' => $data['kind'],
                    'name' => $data['name'],
                    'normalized_name' => $normalizedName,
                    'adviser_or_head_name' => $data['adviser_or_head_name'],
                    'active' => false,
                    'revision' => '0',
                ]);
            } catch (UniqueConstraintViolationException $exception) {
                $this->rejectDuplicateName($exception);
            }

            // Read our unique row instead of narrowing an unsigned ID through insertGetId().
            $affiliation = DB::table('affiliations')->where('kind', $data['kind'])
                ->where('normalized_name', $normalizedName)->lockForUpdate()->firstOrFail();

            return $this->record($currentActor, $affiliation, 'affiliation.created', null, $data, $hash);
        }, 3);
    }

    /** @return array{affiliation_id: string, active: bool, revision: string, event_key: string, replayed: bool} */
    public function change(User $actor, string $affiliationId, array $input): array
    {
        Validator::make(['affiliation_id' => $affiliationId], [
            'affiliation_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
        ])->validate();
        $data = Validator::make($this->normalize($input), self::changeRules())->validate();
        $normalizedName = $data['action'] === 'update' ? $this->normalizedName($data['name']) : null;
        $hash = $this->payloadHash($data['action'], $affiliationId, $data);

        return DB::transaction(function () use ($actor, $affiliationId, $data, $normalizedName, $hash): array {
            $currentActor = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
            $affiliation = DB::table('affiliations')->where('id', $affiliationId)->lockForUpdate()->first();
            $access = app(AffiliationAccess::class);
            $ownMembership = $currentActor !== null && $affiliation !== null && $data['action'] === 'activate'
                && $access->hasConfirmedMembership($currentActor, $affiliationId, true);

            // Authority and independence are current after every business-record lock wait.
            abort_unless($currentActor !== null && $access->allows($currentActor, true), 403);
            abort_if($affiliation === null, 404);
            abort_if($ownMembership, 403, 'Another authorized administrator must activate this affiliation.');

            if ($replay = $this->replay($currentActor, $data['idempotency_key'], $hash)) {
                return $replay;
            }

            $this->assertCoherent($affiliation);
            abort_unless($data['expected_revision'] === (string) $affiliation->revision, 409,
                'The affiliation changed. Reload it before making another change.');
            $before = $this->snapshot($affiliation);

            if ($data['action'] === 'update') {
                abort_if($affiliation->name === $data['name'] && $affiliation->adviser_or_head_name === $data['adviser_or_head_name'],
                    409, 'The affiliation already has these details. Reload it before making another change.');
                $changes = [
                    'name' => $data['name'],
                    'normalized_name' => $normalizedName,
                    'adviser_or_head_name' => $data['adviser_or_head_name'],
                ];
                $event = 'affiliation.updated';
            } else {
                $active = $data['action'] === 'activate';
                abort_if((bool) $affiliation->active === $active, 409,
                    'The affiliation already has this status. Reload it before making another change.');
                $changes = ['active' => $active];
                $event = $active ? 'affiliation.activated' : 'affiliation.deactivated';
            }

            $changes['revision'] = $this->nextRevision((string) $affiliation->revision);
            try {
                DB::table('affiliations')->where('id', $affiliationId)->update($changes);
            } catch (UniqueConstraintViolationException $exception) {
                $this->rejectDuplicateName($exception);
            }
            $affiliation = DB::table('affiliations')->where('id', $affiliationId)->lockForUpdate()->firstOrFail();

            return $this->record($currentActor, $affiliation, $event, $before, $data, $hash);
        }, 3);
    }

    private function normalize(array $input): array
    {
        foreach (['name', 'adviser_or_head_name', 'reason'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = Str::trim($input[$field]);
            }
        }

        return $input;
    }

    private function normalizedName(string $name): string
    {
        $normalized = Str::lower($name);
        if (mb_strlen($normalized) > 160) {
            throw ValidationException::withMessages(['name' => 'The normalized name must not exceed 160 characters.']);
        }

        return $normalized;
    }

    private function payloadHash(string $action, ?string $id, array $data): string
    {
        return hash('sha256', json_encode([
            'action' => $action,
            'affiliation_id' => $id,
            'expected_revision' => $data['expected_revision'] ?? null,
            'kind' => $action === 'create' ? $data['kind'] : null,
            'name' => in_array($action, ['create', 'update'], true) ? $data['name'] : null,
            'adviser_or_head_name' => in_array($action, ['create', 'update'], true) ? $data['adviser_or_head_name'] : null,
            'reason' => $data['reason'],
        ], JSON_THROW_ON_ERROR));
    }

    private function replay(User $actor, string $key, string $hash): ?array
    {
        $receipt = DB::table('command_receipts')->where('actor_id', $actor->getKey())
            ->where('operation', 'affiliation.catalog')->where('idempotency_key', $key)->lockForUpdate()->first();
        if ($receipt === null) {
            return null;
        }
        abort_unless(hash_equals($receipt->payload_hash, $hash), 409,
            'This command key was already used for different input. Reload the affiliation.');

        // A receipt describes a past command, never the catalog's current state.
        return [...json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
    }

    private function assertCoherent(object $affiliation): void
    {
        $coherent = in_array($affiliation->kind, ['organization', 'department'], true)
            && in_array($affiliation->active, [0, 1, '0', '1', false, true], true);
        foreach (['name', 'normalized_name', 'adviser_or_head_name'] as $field) {
            $value = $affiliation->{$field};
            $coherent = $coherent && is_string($value) && Str::trim($value) === $value
                && $value !== '' && mb_strlen($value) <= 160;
        }
        $coherent = $coherent && $affiliation->normalized_name === Str::lower($affiliation->name);
        abort_unless($coherent, 409, 'The affiliation requires catalog-state review before another change.');
    }

    private function nextRevision(string $value): string
    {
        $maximum = DB::getDriverName() === 'sqlite' ? '9223372036854775807' : '18446744073709551615';
        abort_unless(preg_match('/\A(?:0|[1-9][0-9]*)\z/', $value) === 1
            && (strlen($value) < strlen($maximum) || (strlen($value) === strlen($maximum) && strcmp($value, $maximum) < 0)),
            409, 'The affiliation revision cannot be advanced safely.');

        // Exact decimal increment preserves values above PHP_INT_MAX without floats.
        for ($index = strlen($value) - 1; $index >= 0; $index--) {
            if ($value[$index] !== '9') {
                $value[$index] = (string) ((int) $value[$index] + 1);

                return $value;
            }
            $value[$index] = '0';
        }

        return '1'.$value;
    }

    private function rejectDuplicateName(UniqueConstraintViolationException $exception): never
    {
        if ($exception->index === 'affiliations_kind_normalized_name_unique' || $exception->columns === ['kind', 'normalized_name']) {
            throw ValidationException::withMessages(['name' => 'This name is already reserved by an affiliation of the same kind.']);
        }

        throw $exception;
    }

    private function snapshot(object $affiliation): array
    {
        return [
            'id' => (string) $affiliation->id,
            'kind' => $affiliation->kind,
            'name' => $affiliation->name,
            'normalized_name' => $affiliation->normalized_name,
            'adviser_or_head_name' => $affiliation->adviser_or_head_name,
            'active' => (bool) $affiliation->active,
            'revision' => (string) $affiliation->revision,
        ];
    }

    private function record(User $actor, object $affiliation, string $event, ?array $before, array $data, string $hash): array
    {
        $eventKey = (string) Str::uuid();
        DB::table('audit_events')->insert([
            'event_key' => $eventKey,
            'actor_id' => $actor->getKey(),
            'subject_type' => 'affiliation',
            'subject_id' => $affiliation->id,
            'event_type' => $event,
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($this->snapshot($affiliation), JSON_THROW_ON_ERROR),
            'reason' => $data['reason'],
            'recorded_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);
        $result = [
            'affiliation_id' => (string) $affiliation->id,
            'active' => (bool) $affiliation->active,
            'revision' => (string) $affiliation->revision,
            'event_key' => $eventKey,
        ];
        DB::table('command_receipts')->insert([
            'actor_id' => $actor->getKey(),
            'operation' => 'affiliation.catalog',
            'idempotency_key' => $data['idempotency_key'],
            'payload_hash' => $hash,
            'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'committed_at' => now()->utc()->format('Y-m-d H:i:s.u'),
        ]);

        return [...$result, 'replayed' => false];
    }
}
