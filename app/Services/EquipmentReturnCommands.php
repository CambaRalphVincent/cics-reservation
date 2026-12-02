<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait EquipmentReturnCommands
{
    public function previewReturn(User $actor, string $occurrenceId, array $input): array
    {
        return $this->returnCommand($actor, $occurrenceId, $input, false);
    }

    public function receive(User $actor, string $occurrenceId, array $input): array
    {
        return $this->returnCommand($actor, $occurrenceId, $input, true);
    }

    private function returnCommand(User $actor, string $occurrenceId, array $input, bool $confirm): array
    {
        $this->validateId($occurrenceId);
        $data = $this->returnInput($input, $confirm);
        $actorId = (string) $actor->getRawOriginal('id');

        return DB::transaction(function () use ($actorId, $occurrenceId, $data, $confirm): array {
            [$custodian, $scope, $pool, $group, $occurrence] = $this->lockCustody($actorId, $occurrenceId, EquipmentDecisionAccess::RECEIVE);
            if (! $confirm) {
                abort_if(app(EquipmentDecisionAccess::class)->scope($custodian, (string) $pool->id, RoomDecisionAccess::VIEW, true) === null, 404);
            }
            $loan = DB::table('equipment_loans')->where('occurrence_id', $occurrence->id)->lockForUpdate()->first();
            abort_if($loan === null, 404);

            $versions = [
                'expected_loan_version' => (string) $loan->version, 'expected_scope_revision' => (string) $scope->revision,
                'expected_resource_version' => (string) $pool->version,
            ];
            if ($confirm) {
                $hash = $this->hash(['occurrence_id' => $occurrenceId, ...$data]);
                if ($result = $this->replay($actorId, 'custody.receive', $data, $hash)) {
                    return $result;
                }
                foreach ($versions as $field => $expected) {
                    abort_unless($data[$field] === $expected, 409, 'The return review changed. Preview the receipt again.');
                }
            }

            abort_if($loan->closed_at !== null, 409, 'This equipment loan is closed.');
            $now = CarbonImmutable::now('UTC');
            abort_if($now < RoomBookingPolicy::utc($loan->released_at), 409, 'A return cannot precede the physical handover.');

            $released = (int) $loan->released_qty;
            $outstanding = $this->loanReceiptBalance($loan)['outstanding'];
            $remaining = $outstanding - $data['good_qty'] - $data['damaged_qty'];
            abort_if($remaining < 0, 409, 'This receipt exceeds the outstanding quantity.');
            abort_if((int) $loan->version >= 2147483647 || ($data['damaged_qty'] > 0
                && ((int) $pool->version >= 2147483647 || $data['damaged_qty'] > 2147483647 - (int) $pool->unavailable_on_hand)),
                409, 'The equipment custody balances cannot advance safely.');

            $result = [
                'group_id' => (string) $group->id, 'occurrence_id' => $occurrenceId, 'loan_id' => (string) $loan->id,
                'released_qty' => $released, 'good_qty' => $data['good_qty'], 'damaged_qty' => $data['damaged_qty'],
                'outstanding_before' => $outstanding, 'outstanding_after' => $remaining,
            ];
            if (! $confirm) {
                return [...$result, 'input' => $data, 'versions' => $versions];
            }

            $result['recorded_at'] = RoomBookingPolicy::stamp($now);
            $this->receipt($actorId, 'custody.receive', $data, $hash, $result);
            // Read unique keys rather than narrowing unsigned MySQL IDs through insertGetId().
            $commandId = DB::table('command_receipts')->where('actor_id', $actorId)->where('operation', 'custody.receive')
                ->where('idempotency_key', $data['idempotency_key'])->sharedLock()->firstOrFail(['id'])->id;
            $this->recordReturn($custodian, $pool, $result, (string) $commandId, $data['condition_notes']);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function loanReceiptBalance(object $loan): array
    {
        // Read the current receipts after acquiring the pool and loan locks.
        $totals = DB::table('custody_receipts')->where('loan_id', $loan->id)->sharedLock()
            ->selectRaw('COALESCE(SUM(good_delta), 0) AS good, COALESCE(SUM(damaged_delta), 0) AS damaged, MAX(recorded_at) AS latest')->first();
        $released = (int) $loan->released_qty;
        $good = (int) $totals->good;
        $damaged = (int) $totals->damaged;
        abort_if($good < 0 || $damaged < 0 || $good > $released || $damaged > $released - $good,
            409, 'The equipment custody balances need administrator review.');

        return ['outstanding' => $released - $good - $damaged, 'last_received_at' => $totals->latest];
    }

    private function returnInput(array $input, bool $confirm): array
    {
        $quantity = ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})\z/', 'integer', 'max:2147483647'];
        $rules = [
            'good_qty' => $quantity, 'damaged_qty' => $quantity,
            'condition_notes' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000'],
        ];
        if ($confirm) {
            $revision = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
            $rules += ['expected_loan_version' => $revision, 'expected_scope_revision' => $revision,
                'expected_resource_version' => $revision, 'idempotency_key' => $this->keyRules()];
        }
        $this->rejectUnknown($input, array_keys($rules));
        foreach (['good_qty', 'damaged_qty'] as $field) {
            if (is_int($input[$field] ?? null)) {
                $input[$field] = (string) $input[$field];
            }
        }
        if (is_string($input['condition_notes'] ?? null)) {
            if (str_contains($input['condition_notes'], "\0")) {
                throw ValidationException::withMessages(['condition_notes' => 'Enter condition notes without null characters.']);
            }
            $input['condition_notes'] = Str::trim($input['condition_notes']);
        }
        $data = Validator::make($input, $rules)->validate();
        $data['good_qty'] = (int) $data['good_qty'];
        $data['damaged_qty'] = (int) $data['damaged_qty'];
        if ($data['good_qty'] === 0 && $data['damaged_qty'] === 0) {
            throw ValidationException::withMessages(['good_qty' => 'Record at least one physically received unit.']);
        }

        return $data;
    }

    private function recordReturn(User $custodian, object $pool, array $result, string $commandId, string $notes): void
    {
        $actorId = (string) $custodian->getRawOriginal('id');
        $at = $result['recorded_at'];
        DB::table('custody_receipts')->insert([
            'loan_id' => $result['loan_id'], 'kind' => 'receipt', 'good_delta' => $result['good_qty'], 'damaged_delta' => $result['damaged_qty'],
            'actor_id' => $actorId, 'observed_at' => $at, 'recorded_at' => $at, 'reason' => $notes, 'command_id' => $commandId,
        ]);
        $receiptId = DB::table('custody_receipts')->where('command_id', $commandId)->sharedLock()->firstOrFail(['id'])->id;
        if ($result['damaged_qty'] > 0) {
            // The units have returned physically but are unavailable until a later repair.
            DB::table('condition_issues')->insert([
                'resource_id' => $pool->id, 'loan_id' => $result['loan_id'], 'receipt_id' => $receiptId, 'kind' => 'damaged',
                'opened_qty' => $result['damaged_qty'], 'opened_by' => $actorId, 'opened_at' => $at,
            ]);
            DB::table('inventory_events')->insert([
                'resource_id' => $pool->id, 'receipt_id' => $receiptId, 'command_id' => $commandId, 'actor_id' => $actorId,
                'total_delta' => 0, 'unavailable_delta' => $result['damaged_qty'], 'reason' => $notes, 'recorded_at' => $at,
            ]);
            DB::table('resources')->where('id', $pool->id)->update([
                'unavailable_on_hand' => (int) $pool->unavailable_on_hand + $result['damaged_qty'], 'version' => (int) $pool->version + 1,
            ]);
        }
        DB::table('equipment_loans')->where('id', $result['loan_id'])->increment('version');
        DB::table('audit_events')->insert([
            'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'reservation_group', 'subject_id' => $result['group_id'],
            'event_type' => 'equipment.returned',
            'before' => json_encode(['loan_id' => $result['loan_id'], 'outstanding_qty' => $result['outstanding_before']], JSON_THROW_ON_ERROR),
            'after' => json_encode([...$result, 'receipt_id' => (string) $receiptId, 'resource_id' => (string) $pool->id,
                'actor_name' => $custodian->name], JSON_THROW_ON_ERROR),
            'reason' => $notes, 'recorded_at' => $at,
        ]);
    }
}
