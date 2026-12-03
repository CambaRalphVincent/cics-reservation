<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait EquipmentMissingCommands
{
    public function previewMissing(User $actor, string $occurrenceId, array $input): array
    {
        return $this->missingObservation($actor, $occurrenceId, $input, false);
    }

    public function observeMissing(User $actor, string $occurrenceId, array $input): array
    {
        return $this->missingObservation($actor, $occurrenceId, $input, true);
    }

    public function previewRecovery(User $actor, string $occurrenceId, array $input): array
    {
        return $this->returnCommand($actor, $occurrenceId, $input, false, true);
    }

    public function recoverMissing(User $actor, string $occurrenceId, array $input): array
    {
        return $this->returnCommand($actor, $occurrenceId, $input, true, true);
    }

    private function missingObservation(User $actor, string $occurrenceId, array $input, bool $confirm): array
    {
        $this->validateId($occurrenceId);
        $data = $this->missingInput($input, $confirm);
        $actorId = (string) $actor->getRawOriginal('id');

        return DB::transaction(function () use ($actorId, $occurrenceId, $data, $confirm): array {
            [$staff, $pool, $group, $loan, $versions] = $this->lockReviewedLoan($actorId, $occurrenceId, EquipmentDecisionAccess::CONDITION, $confirm);
            if ($confirm) {
                $hash = $this->hash(['occurrence_id' => $occurrenceId, ...$data]);
                if ($previous = $this->replay($actorId, 'custody.observe-missing', $data, $hash)) {
                    return $previous;
                }
                $this->requireReviewedLoanVersions($versions, $data);
            }

            abort_if($loan->closed_at !== null, 409, 'This equipment loan is closed.');
            abort_if((int) $loan->version >= 2147483647, 409, 'The loan version cannot advance safely.');
            $now = CarbonImmutable::now('UTC');
            $balance = $this->loanReceiptBalance($loan);
            $this->requireCustodyTime($loan, $balance, $now);
            $outstanding = $balance['outstanding'];
            $missing = $this->missingBalance($loan, $pool, $now)['total'];
            $quantity = $data['quantity'];
            abort_if($quantity > $outstanding - $missing, 409, 'Only outstanding units that have not already been flagged may be recorded as missing.');

            $result = ['group_id' => (string) $group->id, 'occurrence_id' => $occurrenceId, 'loan_id' => (string) $loan->id,
                'resource_id' => (string) $pool->id, 'quantity' => $quantity, 'outstanding_before' => $outstanding,
                'outstanding_after' => $outstanding, 'missing_before' => $missing, 'missing_after' => $missing + $quantity];
            if (! $confirm) {
                return [...$result, 'input' => $data, 'versions' => $versions];
            }

            $at = RoomBookingPolicy::stamp($now);
            DB::table('condition_issues')->insert([
                'resource_id' => $pool->id, 'loan_id' => $loan->id, 'kind' => 'missing', 'opened_qty' => $quantity,
                'opened_by' => $actorId, 'opened_at' => $at, 'evidence_ref' => $data['evidence_ref'],
            ]);
            // Preserve unsigned identifiers on the writing connection.
            $result['issue_id'] = DB::connection()->getPdo()->lastInsertId();
            $result['recorded_at'] = $at;
            $this->receipt($actorId, 'custody.observe-missing', $data, $hash, $result);
            DB::table('equipment_loans')->where('id', $loan->id)->increment('version');
            DB::table('audit_events')->insert([
                'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'reservation_group',
                'subject_id' => $group->id, 'event_type' => 'equipment.missing-observed',
                'before' => json_encode(['outstanding_qty' => $outstanding, 'missing_qty' => $missing], JSON_THROW_ON_ERROR),
                'after' => json_encode([...$result, 'actor_name' => $staff->name], JSON_THROW_ON_ERROR),
                'reason' => $data['reason'], 'recorded_at' => $at,
            ]);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function lockReviewedLoan(string $actorId, string $occurrenceId, string $ability, bool $confirm): array
    {
        [$staff, $scope, $pool, $group] = $this->lockCustody($actorId, $occurrenceId, $ability);
        if (! $confirm) {
            abort_if(app(EquipmentDecisionAccess::class)->scope($staff, (string) $pool->id, RoomDecisionAccess::VIEW, true) === null, 404);
        }
        $loan = DB::table('equipment_loans')->where('occurrence_id', $occurrenceId)->lockForUpdate()->first();
        abort_if($loan === null, 404);
        $versions = ['expected_loan_version' => (string) $loan->version, 'expected_scope_revision' => (string) $scope->revision,
            'expected_resource_version' => (string) $pool->version];

        return [$staff, $pool, $group, $loan, $versions];
    }

    private function requireReviewedLoanVersions(array $versions, array $data): void
    {
        foreach ($versions as $field => $current) {
            abort_unless($data[$field] === $current, 409, 'The loan review changed. Preview the action again.');
        }
    }

    private function requireCustodyTime(object $loan, array $balance, CarbonImmutable $now): void
    {
        abort_if($now < RoomBookingPolicy::utc($loan->released_at) || ($balance['last_received_at'] !== null
            && $now < RoomBookingPolicy::utc($balance['last_received_at'])), 409, 'This action cannot precede the handover or a recorded return.');
    }

    private function missingBalance(object $loan, object $pool, CarbonImmutable $now, ?string $selectedId = null): array
    {
        // Lock the source rows inside the grouped query. A caller may already have an older repeatable-read snapshot.
        $issues = DB::table('condition_issues as i')->leftJoin('equipment_missing_recoveries as link', 'link.issue_id', '=', 'i.id')
            ->leftJoin('custody_receipts as r', 'r.id', '=', 'link.receipt_id')
            ->where('i.loan_id', $loan->id)->where('i.kind', 'missing')
            ->groupBy('i.id', 'i.resource_id', 'i.opened_at', 'i.opened_qty')
            ->select('i.id', 'i.resource_id', 'i.opened_at')
            ->selectRaw('i.opened_qty - COALESCE(SUM(r.good_delta + r.damaged_delta), 0) AS remaining')
            ->sharedLock();
        $summary = DB::query()->fromSub($issues, 'obligations')
            ->selectRaw('COALESCE(SUM(remaining), 0) AS total, MIN(remaining) AS smallest, MAX(opened_at) AS latest')
            ->selectRaw('COUNT(CASE WHEN resource_id <> ? THEN 1 END) AS wrong_pool', [$pool->id]);
        if ($selectedId !== null) {
            // Compare the canonical decimal text exactly, including unsigned IDs above PHP_INT_MAX.
            $summary->selectRaw('MAX(CASE WHEN CAST(id AS CHAR) = ? THEN remaining END) AS selected_qty', [$selectedId]);
        }
        $balance = $summary->first();
        if ($selectedId !== null) {
            abort_if($balance->selected_qty === null, 404);
        }
        abort_if((int) $balance->smallest < 0 || (int) $balance->wrong_pool > 0, 409, 'The missing issues need reconciliation.');
        abort_if($balance->latest !== null && $now < RoomBookingPolicy::utc($balance->latest),
            409, 'This action cannot precede a recorded missing observation.');

        return ['total' => (int) $balance->total, 'selected' => $selectedId === null ? null : (int) $balance->selected_qty];
    }

    private function missingInput(array $input, bool $confirm): array
    {
        $rules = ['quantity' => ['bail', 'required', 'string', 'regex:/\A[1-9][0-9]{0,9}\z/', 'integer', 'max:2147483647'],
            'reason' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000'],
            'evidence_ref' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:255']];
        if ($confirm) {
            $rules += $this->reviewedLoanRules();
        }
        $this->rejectUnknown($input, array_keys($rules));
        if (is_int($input['quantity'] ?? null)) {
            $input['quantity'] = (string) $input['quantity'];
        }
        $data = Validator::make($this->trimCustodyText($input, ['reason', 'evidence_ref']), $rules)->validate();
        $data['quantity'] = (int) $data['quantity'];

        return $data;
    }

    private function trimCustodyText(array $input, array $fields): array
    {
        foreach ($fields as $field) {
            if (is_string($input[$field] ?? null)) {
                if (str_contains($input[$field], "\0")) {
                    throw ValidationException::withMessages([$field => 'Enter text without null characters.']);
                }
                $input[$field] = Str::trim($input[$field]);
            }
        }

        return $input;
    }

    private function reviewedLoanRules(bool $recovery = false): array
    {
        $revision = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
        $rules = ['expected_loan_version' => $revision, 'expected_scope_revision' => $revision,
            'expected_resource_version' => $revision, 'idempotency_key' => $this->keyRules()];
        if ($recovery) {
            $rules['expected_condition_revision'] = $revision;
        }

        return $rules;
    }
}
