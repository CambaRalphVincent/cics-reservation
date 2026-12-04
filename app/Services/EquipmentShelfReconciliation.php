<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EquipmentShelfReconciliation
{
    use CommandReceiptSupport;

    private const OPERATION = 'equipment.shelf-reconcile';

    public function __construct(private EquipmentDecisionAccess $access, private EquipmentPoolAvailability $availability) {}

    public function detail(User $actor, string $poolId): array
    {
        return DB::transaction(function () use ($actor, $poolId): array {
            [$pool] = $this->lockPool($actor, $poolId, false);

            return ['pool' => $pool, 'stock' => $this->availability->shelfStock($pool)];
        }, 3);
    }

    public function preview(User $actor, string $poolId, array $input): array
    {
        return $this->reconcile($actor, $poolId, $input, false);
    }

    public function confirm(User $actor, string $poolId, array $command): array
    {
        return $this->reconcile($actor, $poolId, $command, true);
    }

    private function lockPool(User $actor, string $poolId, bool $confirm): array
    {
        abort_unless(preg_match('/\A[1-9][0-9]{0,19}\z/', $poolId) === 1, 404);
        // All custody writers lock the actor before the pool. Same-actor confirms also serialize key reuse across pools.
        $users = User::query()->where('id', $actor->getRawOriginal('id'));
        $staff = ($confirm ? $users->lockForUpdate() : $users->sharedLock())->first();
        abort_if($staff === null, 404);
        $resources = DB::table('resources')->where('id', $poolId)->where('kind', 'equipment');
        $pool = ($confirm ? $resources->lockForUpdate() : $resources->sharedLock())->first();
        abort_if($pool === null || (string) $pool->id !== $poolId, 404);

        $view = $this->access->scope($staff, $poolId, RoomDecisionAccess::VIEW, true);
        $reconcile = $this->access->scope($staff, $poolId, EquipmentDecisionAccess::RECONCILE, true);
        abort_if($view === null || $reconcile === null, 404);

        return [$pool, [
            'expected_resource_version' => (string) $pool->version, 'expected_view_revision' => (string) $view->revision,
            'expected_reconcile_revision' => (string) $reconcile->revision,
        ]];
    }

    private function reconcile(User $actor, string $poolId, array $input, bool $confirm): array
    {
        return DB::transaction(function () use ($actor, $poolId, $input, $confirm): array {
            [$pool, $versions] = $this->lockPool($actor, $poolId, $confirm);
            $data = $this->validateCount($input, $confirm);
            $actorId = (string) $actor->getRawOriginal('id');
            if ($confirm) {
                $hash = $this->hash(['resource_id' => $poolId, ...$data]);
                if ($previous = $this->replay($actorId, self::OPERATION, $data, $hash)) {
                    return $previous;
                }
            }

            $stock = $this->availability->shelfStock($pool);
            // A good return or handover can change physical stock without changing the resource version.
            $versions['expected_shelf_qty'] = (string) $stock['expected_qty'];
            if ($confirm) {
                foreach ($versions as $field => $current) {
                    abort_unless($data[$field] === $current, 409, 'The pool count or your assignment changed. Recount the shelf and review again.');
                }
            }

            abort_if((int) $pool->version >= 2147483647, 409, 'The pool version cannot advance safely.');
            $counts = $this->compareCount($stock, $data);
            if (! $confirm) {
                return ['pool' => $pool, 'stock' => $stock, ...$counts, 'input' => $data, 'versions' => $versions];
            }

            return $this->record($actorId, $poolId, $data, $hash, $counts);
        }, 3);
    }

    private function validateCount(array $input, bool $confirm): array
    {
        $number = ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})\z/', 'integer', 'max:2147483647'];
        $rules = [
            'counted_qty' => $number, 'reason' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000'],
            'evidence_ref' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:255'],
            'verified_recovery' => ['sometimes', 'required', 'string', 'in:1'],
        ];
        if ($confirm) {
            $revision = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
            $rules += [
                'expected_resource_version' => $number, 'expected_view_revision' => $revision,
                'expected_reconcile_revision' => $revision, 'expected_shelf_qty' => $number, 'idempotency_key' => $this->keyRules(),
            ];
        }
        $this->rejectUnknown($input, array_keys($rules));
        if (is_int($input['counted_qty'] ?? null)) {
            $input['counted_qty'] = (string) $input['counted_qty'];
        }
        foreach (['reason', 'evidence_ref'] as $field) {
            if (is_string($input[$field] ?? null)) {
                if (str_contains($input[$field], "\0")) {
                    throw ValidationException::withMessages([$field => 'Enter text without null characters.']);
                }
                $input[$field] = Str::trim($input[$field]);
            }
        }
        $data = Validator::make($input, $rules)->validate();
        $data['counted_qty'] = (int) $data['counted_qty'];

        return $data;
    }

    private function compareCount(array $stock, array $data): array
    {
        $expected = $stock['expected_qty'];
        $counted = $data['counted_qty'];
        $before = $stock['shortage_qty'];
        abort_if($expected < 0, 409, 'The equipment balances need review before another shelf count.');
        abort_if($expected === $counted, 409, 'The count matches the expected shelf quantity.');
        $after = $before + $expected - $counted;
        abort_if($after < 0, 409, 'The increase exceeds the units withheld for shelf shortages. Review the count.');
        $verified = isset($data['verified_recovery']);
        if (($counted > $expected) !== $verified) {
            throw ValidationException::withMessages(['verified_recovery' => $counted > $expected
                ? 'Verify that the recovered units were located and inspected as usable.'
                : 'Use recovery verification only when locating previously withheld units.']);
        }

        return ['expected_qty' => $expected, 'counted_qty' => $counted, 'shortage_before' => $before,
            'shortage_after' => $after, 'verified_recovery' => $verified];
    }

    private function record(string $actorId, string $poolId, array $data, string $hash, array $counts): array
    {
        $at = RoomBookingPolicy::stamp(CarbonImmutable::now('UTC'));
        $result = ['resource_id' => $poolId, ...$counts, 'recorded_at' => $at];
        $this->receipt($actorId, self::OPERATION, $data, $hash, $result);
        $commandId = DB::connection()->getPdo()->lastInsertId();
        DB::table('equipment_shelf_counts')->insert([
            ...$result, 'command_id' => $commandId, 'actor_id' => $actorId, 'reason' => $data['reason'], 'evidence_ref' => $data['evidence_ref'],
        ]);
        $countId = DB::connection()->getPdo()->lastInsertId();
        DB::table('resources')->where('id', $poolId)->increment('version');
        DB::table('audit_events')->insert([
            'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'resource', 'subject_id' => $poolId,
            'event_type' => 'equipment.shelf-reconciled',
            'before' => json_encode(['expected_qty' => $counts['expected_qty'], 'shortage_qty' => $counts['shortage_before']], JSON_THROW_ON_ERROR),
            'after' => json_encode(['shelf_count_id' => $countId, 'counted_qty' => $counts['counted_qty'],
                'shortage_qty' => $counts['shortage_after'], 'verified_recovery' => $counts['verified_recovery']], JSON_THROW_ON_ERROR),
            'reason' => $data['reason'], 'recorded_at' => $at,
        ]);

        return [...$result, 'replayed' => false];
    }
}
