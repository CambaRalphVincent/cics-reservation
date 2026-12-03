<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentMissingBalance;
use App\Services\RoomDecisionAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentMissingController extends EquipmentLoanController
{
    public function index(Request $request)
    {
        $recovery = $request->routeIs('staff.equipment-recoveries.*');
        $actor = $request->user();
        $pools = $this->pools($actor, $recovery);
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $loans = $this->assignedLoans($actor, $pools)->whereNull('loan.closed_at');
        $records = DB::query()->fromSub($loans, 'eligible_loans');
        if ($recovery) {
            $records->where('missing_qty', '>', 0);
        } else {
            $records->whereRaw('released_qty - returned_good - returned_damaged > missing_qty');
        }

        return view('equipment-missing.index', ['recovery' => $recovery,
            'records' => $records->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))]);
    }

    public function show(Request $request, string $occurrence)
    {
        return view('equipment-missing.show', $this->detail($request, $occurrence));
    }

    public function preview(Request $request, string $occurrence)
    {
        $detail = $this->detail($request, $occurrence);
        $actor = $request->user();
        $input = $request->except('_token');
        try {
            $preview = $detail['recovery']
                ? $this->service->previewRecovery($actor, $occurrence, $input)
                : $this->service->previewMissing($actor, $occurrence, $input);
        } catch (ValidationException|HttpExceptionInterface $error) {
            return $this->reviewError($request, $occurrence, $error);
        }

        $key = $this->reviewKey($request, $occurrence, $detail['recovery'] ? 'recovery' : 'missing', $preview);

        return view('equipment-missing.show', [...$detail, 'preview' => $preview, 'idempotencyKey' => $key]);
    }

    public function store(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $recovery = $request->routeIs('staff.equipment-recoveries.*');
        $target = $recovery
            ? $this->actionTarget($actor, $occurrence, EquipmentDecisionAccess::RECEIVE, EquipmentDecisionAccess::CONDITION)
            : $this->actionTarget($actor, $occurrence, EquipmentDecisionAccess::CONDITION);
        try {
            $input = $this->confirmedCommand($request, $occurrence, $recovery ? 'recovery' : 'missing');
            $result = $recovery
                ? $this->service->recoverMissing($actor, $occurrence, $input)
                : $this->service->observeMissing($actor, $occurrence, $input);
        } catch (ValidationException|HttpExceptionInterface $error) {
            if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
                abort($error instanceof ValidationException ? 422 : $error->getStatusCode());
            }

            return $this->reviewError($request, $occurrence, $error);
        }

        if ($recovery) {
            $message = $result['replayed'] ? 'This recovery was already recorded.' : 'Equipment recovery recorded.';
        } else {
            $message = $result['replayed'] ? 'This missing observation was already recorded.' : 'Missing equipment recorded.';
        }
        if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('equipment_release_status', $message);
        }

        return redirect()->route($recovery ? 'staff.equipment-recoveries.show' : 'staff.equipment-missing.show', $occurrence)
            ->with('status', $message);
    }

    private function pools(User $actor, bool $recovery): ?Builder
    {
        return $recovery ? $this->access->recoverablePools($actor) : $this->access->missingPools($actor);
    }

    private function detail(Request $request, string $occurrence): array
    {
        $recovery = $request->routeIs('staff.equipment-recoveries.*');
        $record = $this->visibleLoan($request->user(), $occurrence, $this->pools($request->user(), $recovery));
        $issues = null;
        if ($recovery && $record->closed_at === null) {
            $resolved = EquipmentMissingBalance::recoveredForIssue();
            $issues = DB::table('condition_issues as issue')->where('issue.loan_id', $record->loan_id)
                ->where('issue.resource_id', $record->resource_id)->where('issue.kind', 'missing')
                ->where('issue.opened_qty', '>', $resolved)
                ->select('issue.id as id', 'issue.opened_qty', 'issue.opened_at', 'issue.evidence_ref')
                ->selectSub($resolved, 'recovered_qty')->orderBy('id')
                ->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))
                ->withPath(route('staff.equipment-recoveries.show', $occurrence));
        }

        return compact('record', 'recovery', 'issues');
    }

    private function reviewError(Request $request, string $occurrence, ValidationException|HttpExceptionInterface $error)
    {
        $status = $error instanceof ValidationException ? 422 : $error->getStatusCode();
        if (! in_array($status, [409, 422], true)) {
            throw $error;
        }

        $problems = $error instanceof ValidationException ? array_merge(...array_values($error->errors())) : [$error->getMessage()];
        $draft = array_filter($request->only('quantity', 'reason', 'evidence_ref', 'issue_id', 'good_qty', 'damaged_qty', 'condition_notes'), 'is_scalar');

        return response()->view('equipment-missing.show', [
            ...$this->detail($request, $occurrence), 'problems' => $problems, 'draft' => $draft,
        ], $status);
    }
}
