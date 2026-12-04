<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait EquipmentReceiptCorrectionCommands
{
    public function previewReceiptCorrection(User $actor, string $occurrenceId, array $input): array
    {
        return $this->receiptCorrection($actor, $occurrenceId, $input, false);
    }

    public function correctReceipt(User $actor, string $occurrenceId, array $input): array
    {
        return $this->receiptCorrection($actor, $occurrenceId, $input, true);
    }

    private function receiptCorrection(User $actor, string $occurrenceId, array $input, bool $confirm): array
    {
        $this->validateId($occurrenceId);
        $this->requireStoredId('occurrence_id', $occurrenceId);
        $data = $this->correctionInput($input, $confirm);
        $actorId = (string) $actor->getRawOriginal('id');

        return DB::transaction(function () use ($actorId, $occurrenceId, $data, $confirm): array {
            [$staff, $pool, $group, $loan, $versions] = $this->lockReviewedLoan($actorId, $occurrenceId, EquipmentDecisionAccess::CORRECT, $confirm);
            if ($confirm) {
                $hash = $this->hash(['occurrence_id' => $occurrenceId, ...$data]);
                if ($previous = $this->replay($actorId, 'custody.correct', $data, $hash)) {
                    unset($previous['evidence_ref']);

                    return $previous;
                }
                $this->requireReviewedLoanVersions($versions, $data);
            }

            $now = CarbonImmutable::now('UTC');
            $balance = $this->loanReceiptBalance($loan);
            $this->requireCustodyTime($loan, $balance, $now);
            $outstanding = $balance['outstanding'];
            $reopened = $loan->closed_at !== null;
            abort_if($reopened && ($outstanding !== 0 || $now < RoomBookingPolicy::utc($loan->closed_at)),
                409, 'Review the balance and time of the previous loan closure.');
            abort_if($this->missingBalance($loan, $pool, $now)['total'] > $outstanding,
                409, 'The missing balance exceeds the units outstanding.');
            abort_if((int) $loan->version >= 2147483647, 409, 'The loan version cannot advance safely.');

            $goodBefore = $this->correctableGoodBalance($loan, $data['receipt_id']);
            $delta = $data['corrected_good_qty'] - $goodBefore;
            abort_if($delta >= 0, 409, 'The corrected good quantity must be lower than the current good quantity on this receipt.');
            abort_if(-$delta > $balance['good'], 409, 'The equipment custody balances need administrator review.');
            $result = [
                'group_id' => (string) $group->id, 'occurrence_id' => $occurrenceId, 'loan_id' => (string) $loan->id,
                'resource_id' => (string) $pool->id, 'receipt_id' => $data['receipt_id'], 'good_before' => $goodBefore,
                'corrected_good_qty' => $data['corrected_good_qty'], 'good_delta' => $delta,
                'outstanding_before' => $outstanding, 'outstanding_after' => $outstanding - $delta, 'reopened' => $reopened,
            ];
            if (! $confirm) {
                return [...$result, 'input' => $data, 'versions' => $versions];
            }

            $at = RoomBookingPolicy::stamp($now);
            $result['recorded_at'] = $at;
            // Keep the staff reference with the private command record. Group history is visible to the borrower.
            $this->receipt($actorId, 'custody.correct', $data, $hash, [...$result, 'evidence_ref' => $data['evidence_ref']]);
            $commandId = DB::connection()->getPdo()->lastInsertId();
            DB::table('custody_receipts')->insert([
                'loan_id' => $loan->id, 'kind' => 'correction', 'corrects_id' => $data['receipt_id'],
                'good_delta' => $delta, 'damaged_delta' => 0, 'actor_id' => $actorId, 'reason' => $data['reason'],
                'observed_at' => $at, 'recorded_at' => $at, 'command_id' => $commandId,
            ]);
            $correctionId = DB::connection()->getPdo()->lastInsertId();
            $updates = $reopened ? ['closed_at' => null, 'closed_by' => null] : [];
            DB::table('equipment_loans')->where('id', $loan->id)->increment('version', 1, $updates);
            DB::table('audit_events')->insert([
                'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'reservation_group',
                'subject_id' => $group->id, 'event_type' => 'equipment.receipt-corrected',
                'before' => json_encode(['receipt_id' => $data['receipt_id'], 'good_qty' => $goodBefore,
                    'outstanding_qty' => $outstanding, 'closed_at' => $loan->closed_at, 'closed_by' => $loan->closed_by], JSON_THROW_ON_ERROR),
                'after' => json_encode([...$result, 'correction_receipt_id' => $correctionId, 'actor_name' => $staff->name], JSON_THROW_ON_ERROR),
                'reason' => $data['reason'], 'recorded_at' => $at,
            ]);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function correctableGoodBalance(object $loan, string $receiptId): int
    {
        // Use current locking reads after the pool and loan locks, even if parent discovery opened an older snapshot.
        $original = DB::table('custody_receipts as r')
            ->leftJoin('equipment_missing_recoveries as link', 'link.receipt_id', '=', 'r.id')
            ->where('r.loan_id', $loan->id)->where('r.id', $receiptId)->where('r.kind', 'receipt')
            ->where('r.good_delta', '>', 0)->whereNull('link.receipt_id')->sharedLock()->first(['r.id', 'r.good_delta']);
        abort_if($original === null || (string) $original->id !== $receiptId, 404);

        $adjustments = DB::table('custody_receipts as c')
            ->leftJoin('custody_receipts as nested', 'nested.corrects_id', '=', 'c.id')
            ->where('c.loan_id', $loan->id)->where('c.corrects_id', $receiptId)
            ->selectRaw('COALESCE(SUM(c.good_delta), 0) AS good, COUNT(nested.id) AS nested_count')->sharedLock()->first();
        $good = (int) $original->good_delta + (int) $adjustments->good;
        abort_if((int) $adjustments->nested_count > 0 || $good < 0 || $good > (int) $loan->released_qty,
            409, 'The correction history on this receipt needs administrator review.');

        return $good;
    }

    private function correctionInput(array $input, bool $confirm): array
    {
        $rules = [
            'receipt_id' => ['bail', 'required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'corrected_good_qty' => ['bail', 'required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})\z/', 'integer', 'max:2147483647'],
            'reason' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000'],
            'evidence_ref' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:255'],
        ];
        if ($confirm) {
            $rules += $this->reviewedLoanRules();
        }
        $this->rejectUnknown($input, array_keys($rules));
        if (is_int($input['corrected_good_qty'] ?? null)) {
            $input['corrected_good_qty'] = (string) $input['corrected_good_qty'];
        }
        $data = Validator::make($this->trimCustodyText($input, ['reason', 'evidence_ref']), $rules)->validate();
        $this->requireStoredId('receipt_id', $data['receipt_id']);
        $data['corrected_good_qty'] = (int) $data['corrected_good_qty'];

        return $data;
    }

    private function requireStoredId(string $field, string $id): void
    {
        $maximum = DB::getDriverName() === 'sqlite' ? '9223372036854775807' : '18446744073709551615';
        if (strlen($id) > strlen($maximum) || (strlen($id) === strlen($maximum) && strcmp($id, $maximum) > 0)) {
            throw ValidationException::withMessages([$field => 'Enter a valid record identifier.']);
        }
    }
}
