<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

trait EquipmentLoanResolutionCommands
{
    public function previewRepair(User $actor, string $occurrenceId, array $input): array
    {
        return $this->loanResolution($actor, $occurrenceId, $input, EquipmentDecisionAccess::CONDITION, false);
    }

    public function repair(User $actor, string $occurrenceId, array $input): array
    {
        return $this->loanResolution($actor, $occurrenceId, $input, EquipmentDecisionAccess::CONDITION, true);
    }

    public function previewClosure(User $actor, string $occurrenceId, array $input): array
    {
        return $this->loanResolution($actor, $occurrenceId, $input, EquipmentDecisionAccess::CLOSE, false);
    }

    public function closeLoan(User $actor, string $occurrenceId, array $input): array
    {
        return $this->loanResolution($actor, $occurrenceId, $input, EquipmentDecisionAccess::CLOSE, true);
    }

    private function loanResolution(User $actor, string $occurrenceId, array $input, string $ability, bool $confirm): array
    {
        $this->validateId($occurrenceId);
        $repair = $ability === EquipmentDecisionAccess::CONDITION;
        $data = $this->resolutionInput($input, $repair, $confirm);
        $actorId = (string) $actor->getRawOriginal('id');
        $operation = $repair ? 'custody.resolve-damage' : 'custody.close';

        return DB::transaction(function () use ($actorId, $occurrenceId, $data, $ability, $operation, $repair, $confirm): array {
            [$staff, $scope, $pool, $group] = $this->lockCustody($actorId, $occurrenceId, $ability);
            $access = app(EquipmentDecisionAccess::class);
            if (! $confirm) {
                abort_if($access->scope($staff, (string) $pool->id, RoomDecisionAccess::VIEW, true) === null, 404);
            }
            $loan = DB::table('equipment_loans')->where('occurrence_id', $occurrenceId)->lockForUpdate()->first();
            abort_if($loan === null, 404);
            $versions = ['expected_loan_version' => (string) $loan->version, 'expected_resource_version' => (string) $pool->version,
                'expected_scope_revision' => (string) $scope->revision];
            if ($repair) {
                $stockScope = $access->scope($staff, (string) $pool->id, EquipmentDecisionAccess::RECONCILE, true);
                abort_if($stockScope === null, 404);
                $versions['expected_reconcile_revision'] = (string) $stockScope->revision;
            }
            if ($confirm) {
                $hash = $this->hash(['occurrence_id' => $occurrenceId, ...$data]);
                if ($previous = $this->replay($actorId, $operation, $data, $hash)) {
                    return $previous;
                }
                $this->requireReviewedLoanVersions($versions, $data);
            }
            abort_if($loan->closed_at !== null, 409, 'This equipment loan is closed.');
            abort_if((int) $loan->version >= 2147483647, 409, 'The loan version cannot advance safely.');

            $now = CarbonImmutable::now('UTC');
            $balance = $this->loanReceiptBalance($loan);
            $this->requireCustodyTime($loan, $balance, $now);
            $result = ['group_id' => (string) $group->id, 'occurrence_id' => $occurrenceId, 'loan_id' => (string) $loan->id,
                'resource_id' => (string) $pool->id, 'outstanding_qty' => $balance['outstanding']];
            if ($repair) {
                $result += $this->reviewDamage($loan, $pool, $data, $now);
            } else {
                abort_if($balance['outstanding'] !== 0, 409, 'All released units must be received before closing this loan.');
                $this->requireResolvedIssues($loan, $pool, $now);
            }
            if (! $confirm) {
                return [...$result, 'input' => $data, 'versions' => $versions];
            }

            $at = RoomBookingPolicy::stamp($now);
            $result['recorded_at'] = $at;
            if (! $repair) {
                $result['closed_at'] = $at;
            }
            $this->receipt($actorId, $operation, $data, $hash, $result);
            if ($repair) {
                // PDO preserves unsigned IDs as strings; this transaction uses a single writing connection.
                $commandId = DB::connection()->getPdo()->lastInsertId();
                $this->recordDamageResolution($actorId, $commandId, $result);
            }
            $updates = $repair ? [] : ['closed_at' => $at, 'closed_by' => $actorId];
            DB::table('equipment_loans')->where('id', $loan->id)->increment('version', 1, $updates);
            $auditKey = (string) Str::uuid();
            DB::table('audit_events')->insert([
                'event_key' => $auditKey, 'subject_type' => 'reservation_group', 'subject_id' => $group->id,
                'event_type' => $repair ? 'equipment.damage-resolved' : 'equipment.loan-closed', 'actor_id' => $actorId,
                'before' => json_encode($repair ? ['unavailable_on_hand' => (int) $pool->unavailable_on_hand,
                    'unresolved_qty' => $result['remaining_issue_qty'] + $result['restored_qty']] : ['closed_at' => null], JSON_THROW_ON_ERROR),
                'after' => json_encode([...$result, 'actor_name' => $staff->name], JSON_THROW_ON_ERROR),
                'reason' => $repair ? $data['reason'] : null, 'recorded_at' => $at,
            ]);
            if (! $repair) {
                // A receipt correction can reopen the loan for a later closure.
                $this->queueStatusNotice($group, $auditKey, 'equipment.loan-closed:'.$loan->id.':'.($loan->version + 1),
                    ['public_reference' => $group->public_reference], $occurrenceId);
            }

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function reviewDamage(object $loan, object $pool, array $data, CarbonImmutable $now): array
    {
        $issue = DB::table('condition_issues')->where('loan_id', $loan->id)->where('resource_id', $pool->id)
            ->where('id', $data['issue_id'])->where('kind', 'damaged')->lockForUpdate()->first();
        abort_if($issue === null || (string) $issue->id !== $data['issue_id'], 404);
        $events = DB::table('condition_events')->where('issue_id', $issue->id)->sharedLock()
            ->selectRaw('COALESCE(SUM(resolved_delta), 0) AS resolved, MAX(recorded_at) AS latest')->first();
        abort_if($now < RoomBookingPolicy::utc($issue->opened_at) || ($events->latest !== null
            && $now < RoomBookingPolicy::utc($events->latest)), 409, 'An inspection or repair cannot precede the condition record.');

        $quantity = (int) $data['quantity'];
        $resolved = (int) $events->resolved;
        $remaining = (int) $issue->opened_qty - $resolved;
        abort_if($resolved < 0 || $quantity > $remaining, 409, 'The quantity exceeds the unresolved damage on this issue.');
        abort_if($quantity > (int) $pool->unavailable_on_hand || (int) $pool->version >= 2147483647,
            409, 'The pool balance cannot record this restoration.');

        return ['issue_id' => (string) $issue->id, 'action' => $data['action'], 'restored_qty' => $quantity,
            'remaining_issue_qty' => $remaining - $quantity, 'unavailable_after' => (int) $pool->unavailable_on_hand - $quantity,
            'reason' => $data['reason'], 'evidence_ref' => $data['evidence_ref']];
    }

    private function requireResolvedIssues(object $loan, object $pool, CarbonImmutable $now): void
    {
        abort_if($this->hasUnresolvedDamage($loan, $pool, $now), 409, 'Every condition issue must be resolved before closing this loan.');

        $missing = $this->missingBalance($loan, $pool, $now);
        abort_if($missing['total'] !== 0, 409, 'Every missing issue must have a linked recovery receipt before closing this loan.');
        abort_if($this->hasUntrackedDamage($loan, $pool), 409, 'A damaged receipt needs a matching condition issue before closure.');
    }

    private function hasUnresolvedDamage(object $loan, object $pool, CarbonImmutable $now): bool
    {
        // Check each obligation independently so an over-resolution on one issue cannot mask another.
        $at = RoomBookingPolicy::stamp($now);

        return DB::table('condition_issues as i')->leftJoin('condition_events as e', 'e.issue_id', '=', 'i.id')
            ->where('i.loan_id', $loan->id)->where('i.kind', 'damaged')->select('i.id')->groupBy('i.id', 'i.opened_qty', 'i.resource_id', 'i.opened_at')
            ->havingRaw('i.opened_qty <> COALESCE(SUM(e.resolved_delta), 0) OR i.resource_id <> ? OR i.opened_at > ? OR MAX(e.recorded_at) > ?',
                [$pool->id, $at, $at])->sharedLock()->first() !== null;
    }

    private function hasUntrackedDamage(object $loan, object $pool): bool
    {
        // Older damaged receipts can predate condition tracking.
        return DB::table('custody_receipts as r')->leftJoin('condition_issues as i', 'i.receipt_id', '=', 'r.id')
            ->where('r.loan_id', $loan->id)->where('r.kind', 'receipt')->where('r.damaged_delta', '>', 0)
            ->where(fn ($query) => $query->whereNull('i.id')->orWhereColumn('i.opened_qty', '<>', 'r.damaged_delta')
                ->orWhere('i.resource_id', '<>', $pool->id))->sharedLock()->first(['r.id']) !== null;
    }

    private function recordDamageResolution(string $actorId, string $commandId, array $result): void
    {
        DB::table('condition_events')->insert([
            'issue_id' => $result['issue_id'], 'resolved_delta' => $result['restored_qty'], 'action' => $result['action'],
            'actor_id' => $actorId, 'observed_at' => $result['recorded_at'], 'recorded_at' => $result['recorded_at'],
            'evidence_ref' => $result['evidence_ref'], 'reason' => $result['reason'],
        ]);
        $eventId = DB::connection()->getPdo()->lastInsertId();
        DB::table('inventory_events')->insert([
            'resource_id' => $result['resource_id'], 'condition_event_id' => $eventId, 'command_id' => $commandId,
            'actor_id' => $actorId, 'total_delta' => 0, 'unavailable_delta' => -$result['restored_qty'],
            'reason' => $result['reason'], 'recorded_at' => $result['recorded_at'],
        ]);
        DB::table('resources')->where('id', $result['resource_id'])->increment('version', 1, ['unavailable_on_hand' => $result['unavailable_after']]);
    }

    private function resolutionInput(array $input, bool $repair, bool $confirm): array
    {
        $rules = [];
        if ($repair) {
            $rules = ['issue_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
                'action' => ['required', 'string', 'in:inspection,repair'],
                'quantity' => ['bail', 'required', 'string', 'regex:/\A[1-9][0-9]{0,9}\z/', 'integer', 'max:2147483647'],
                'reason' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:1000'],
                'evidence_ref' => ['bail', 'required', 'string', 'encoding:UTF-8', 'max:255']];
            if (is_int($input['quantity'] ?? null)) {
                $input['quantity'] = (string) $input['quantity'];
            }
            foreach (['reason', 'evidence_ref'] as $field) {
                if (is_string($input[$field] ?? null)) {
                    if (str_contains($input[$field], "\0")) {
                        throw ValidationException::withMessages([$field => 'Enter text without null characters.']);
                    }
                    $input[$field] = Str::trim($input[$field]);
                }
            }
        }
        if ($confirm) {
            $revision = ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,19})\z/'];
            $rules += ['expected_loan_version' => $revision, 'expected_resource_version' => $revision,
                'expected_scope_revision' => $revision, 'idempotency_key' => $this->keyRules()];
            if ($repair) {
                $rules['expected_reconcile_revision'] = $revision;
            }
        }
        $this->rejectUnknown($input, array_keys($rules));

        return Validator::make($input, $rules)->validate();
    }
}
