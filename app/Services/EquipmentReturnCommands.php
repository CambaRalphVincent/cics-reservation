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

    private function returnCommand(User $actor, string $occurrenceId, array $input, bool $confirm, bool $recovery = false): array
    {
        $this->validateId($occurrenceId);
        $data = $this->returnInput($input, $confirm, $recovery);
        $operation = $recovery ? 'custody.recover-missing' : 'custody.receive';
        $actorId = (string) $actor->getRawOriginal('id');

        return DB::transaction(function () use ($actorId, $occurrenceId, $data, $confirm, $recovery, $operation): array {
            [$custodian, $pool, $group, $loan, $versions] = $this->lockReviewedLoan($actorId, $occurrenceId, EquipmentDecisionAccess::RECEIVE, $confirm);
            if ($recovery) {
                $condition = app(EquipmentDecisionAccess::class)->scope($custodian, (string) $pool->id, EquipmentDecisionAccess::CONDITION, true);
                abort_if($condition === null, 404);
                $versions['expected_condition_revision'] = (string) $condition->revision;
            }
            if ($confirm) {
                $hash = $this->hash(['occurrence_id' => $occurrenceId, ...$data]);
                if ($result = $this->replay($actorId, $operation, $data, $hash)) {
                    return $result;
                }
                $this->requireReviewedLoanVersions($versions, $data);
            }

            abort_if($loan->closed_at !== null, 409, 'This equipment loan is closed.');
            $now = CarbonImmutable::now('UTC');
            $balance = $this->loanReceiptBalance($loan);
            $this->requireCustodyTime($loan, $balance, $now);
            $outstanding = $balance['outstanding'];
            $missing = $this->missingBalance($loan, $pool, $now, $data['issue_id'] ?? null);
            abort_if($missing['total'] > $outstanding, 409, 'The missing balance exceeds the units outstanding.');
            $received = $data['good_qty'] + $data['damaged_qty'];
            $remaining = $outstanding - $received;
            abort_if($remaining < 0, 409, 'This receipt exceeds the outstanding quantity.');
            if ($recovery) {
                abort_if($received > $missing['selected'], 409, 'This receipt exceeds the unresolved quantity on the selected missing issue.');
            } else {
                abort_if($remaining < $missing['total'], 409, 'Record a linked recovery for units flagged as missing.');
            }
            abort_if((int) $loan->version >= 2147483647 || ($data['damaged_qty'] > 0
                && ((int) $pool->version >= 2147483647 || $data['damaged_qty'] > 2147483647 - (int) $pool->unavailable_on_hand)),
                409, 'The equipment custody balances cannot advance safely.');

            $result = [
                'group_id' => (string) $group->id, 'occurrence_id' => $occurrenceId, 'loan_id' => (string) $loan->id,
                'released_qty' => (int) $loan->released_qty, 'good_qty' => $data['good_qty'], 'damaged_qty' => $data['damaged_qty'],
                'outstanding_before' => $outstanding, 'outstanding_after' => $remaining,
            ];
            if ($recovery) {
                $result += ['issue_id' => $data['issue_id'], 'missing_before' => $missing['total'],
                    'missing_after' => $missing['total'] - $received, 'remaining_issue_qty' => $missing['selected'] - $received];
            }
            if (! $confirm) {
                return [...$result, 'missing_before' => $missing['total'], 'input' => $data, 'versions' => $versions];
            }

            if ($remaining === 0) {
                // Save the whole loan's condition while the pool and loan are locked.
                $result['damage_review_needed'] = $data['damaged_qty'] > 0
                    || $this->hasUnresolvedDamage($loan, $pool, $now)
                    || $this->hasUntrackedDamage($loan, $pool);
            }
            $result['recorded_at'] = RoomBookingPolicy::stamp($now);
            $this->receipt($actorId, $operation, $data, $hash, $result);
            // Read unique keys rather than narrowing unsigned MySQL IDs through insertGetId().
            $commandId = DB::table('command_receipts')->where('actor_id', $actorId)->where('operation', $operation)
                ->where('idempotency_key', $data['idempotency_key'])->sharedLock()->firstOrFail(['id'])->id;
            $auditKey = $this->recordReturn($custodian, $pool, $result, (string) $commandId, $data['condition_notes'], $data['evidence_ref'] ?? null);
            $kind = RoomReservationOutbox::receiptNoticeKind($result);
            if ($kind !== null) {
                $this->queueStatusNotice($group, $auditKey, $kind.':'.$commandId,
                    ['public_reference' => $group->public_reference], $occurrenceId, $kind);
            }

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

        return ['good' => $good, 'outstanding' => $released - $good - $damaged, 'last_received_at' => $totals->latest];
    }

    private function returnInput(array $input, bool $confirm, bool $recovery): array
    {
        $quantity = ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})\z/', 'integer', 'max:2147483647'];
        $rules = [
            'good_qty' => $quantity, 'damaged_qty' => $quantity,
            'condition_notes' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000'],
        ];
        if ($recovery) {
            $rules += ['issue_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
                'evidence_ref' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:255']];
        }
        if ($confirm) {
            $rules += $this->reviewedLoanRules($recovery);
        }
        $this->rejectUnknown($input, array_keys($rules));
        foreach (['good_qty', 'damaged_qty'] as $field) {
            if (is_int($input[$field] ?? null)) {
                $input[$field] = (string) $input[$field];
            }
        }
        $input = $this->trimCustodyText($input, ['condition_notes', 'evidence_ref']);
        $data = Validator::make($input, $rules)->validate();
        $data['good_qty'] = (int) $data['good_qty'];
        $data['damaged_qty'] = (int) $data['damaged_qty'];
        if ($data['good_qty'] === 0 && $data['damaged_qty'] === 0) {
            throw ValidationException::withMessages(['good_qty' => 'Record at least one physically received unit.']);
        }

        return $data;
    }

    private function recordReturn(User $custodian, object $pool, array $result, string $commandId, string $notes, ?string $recoveryEvidence): string
    {
        $actorId = (string) $custodian->getRawOriginal('id');
        $at = $result['recorded_at'];
        DB::table('custody_receipts')->insert([
            'loan_id' => $result['loan_id'], 'kind' => 'receipt', 'good_delta' => $result['good_qty'], 'damaged_delta' => $result['damaged_qty'],
            'actor_id' => $actorId, 'observed_at' => $at, 'recorded_at' => $at, 'reason' => $notes, 'command_id' => $commandId,
        ]);
        $receiptId = DB::table('custody_receipts')->where('command_id', $commandId)->sharedLock()->firstOrFail(['id'])->id;
        if ($recoveryEvidence !== null) {
            DB::table('equipment_missing_recoveries')->insert([
                'issue_id' => $result['issue_id'], 'loan_id' => $result['loan_id'], 'receipt_id' => $receiptId,
                'evidence_ref' => $recoveryEvidence,
            ]);
        }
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
        $auditKey = (string) Str::uuid();
        DB::table('audit_events')->insert([
            'event_key' => $auditKey, 'actor_id' => $actorId, 'subject_type' => 'reservation_group', 'subject_id' => $result['group_id'],
            'event_type' => $recoveryEvidence === null ? 'equipment.returned' : 'equipment.missing-recovered',
            'before' => json_encode(['loan_id' => $result['loan_id'], 'outstanding_qty' => $result['outstanding_before']], JSON_THROW_ON_ERROR),
            'after' => json_encode([...$result, 'receipt_id' => (string) $receiptId, 'resource_id' => (string) $pool->id,
                'actor_name' => $custodian->name], JSON_THROW_ON_ERROR),
            'reason' => $notes, 'recorded_at' => $at,
        ]);

        return $auditKey;
    }
}
