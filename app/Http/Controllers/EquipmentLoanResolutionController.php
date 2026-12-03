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

class EquipmentLoanResolutionController extends EquipmentLoanController
{
    public function index(Request $request)
    {
        $repair = $request->routeIs('staff.equipment-repairs.*');
        $actor = $request->user();
        $pools = $this->reviewPools($actor, $repair);
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $records = $this->assignedLoans($actor, $pools)->whereNull('loan.closed_at');
        $issues = $this->openIssues()->whereColumn('issue.loan_id', 'loan.id');
        if ($repair) {
            $records->whereExists($issues->whereColumn('issue.resource_id', 'g.resource_id')->where('issue.kind', 'damaged'));
        } else {
            $records->where('loan.released_qty', '=', DB::table('custody_receipts')->whereColumn('loan_id', 'loan.id')
                ->selectRaw('COALESCE(SUM(good_delta + damaged_delta), 0)'))
                ->selectSub($issues->selectRaw('COUNT(*)'), 'open_issues');
        }

        return view('equipment-loan-resolution.index', ['repair' => $repair,
            'records' => $records->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))]);
    }

    public function show(Request $request, string $occurrence)
    {
        return view('equipment-loan-resolution.show', $this->detail($request, $occurrence));
    }

    public function preview(Request $request, string $occurrence)
    {
        $detail = $this->detail($request, $occurrence);
        $repair = $detail['repair'];
        $actor = $request->user();
        $input = $request->except('_token');
        try {
            $preview = $repair
                ? $this->service->previewRepair($actor, $occurrence, $input)
                : $this->service->previewClosure($actor, $occurrence, $input);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            return $this->reviewError($request, $occurrence, $exception);
        }

        $key = $this->reviewKey($request, $occurrence, $repair ? 'repair' : 'closure', $preview);

        return view('equipment-loan-resolution.show', [...$detail, 'preview' => $preview, 'idempotencyKey' => $key]);
    }

    public function store(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $repair = $request->routeIs('staff.equipment-repairs.*');
        $target = $repair
            ? $this->actionTarget($actor, $occurrence, EquipmentDecisionAccess::CONDITION, EquipmentDecisionAccess::RECONCILE)
            : $this->actionTarget($actor, $occurrence, EquipmentDecisionAccess::CLOSE);

        try {
            $command = $this->confirmedCommand($request, $occurrence, $repair ? 'repair' : 'closure');
            $result = $repair
                ? $this->service->repair($actor, $occurrence, $command)
                : $this->service->closeLoan($actor, $occurrence, $command);
        } catch (ValidationException|HttpExceptionInterface $exception) {
            if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
                abort($exception instanceof ValidationException ? 422 : $exception->getStatusCode());
            }

            return $this->reviewError($request, $occurrence, $exception);
        }

        if ($repair) {
            $message = $result['replayed'] ? 'This damage resolution was already recorded.' : 'Damage resolution recorded.';
        } else {
            $message = $result['replayed'] ? 'This loan closure was already recorded.' : 'Equipment loan closed.';
        }
        if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('equipment_release_status', $message);
        }

        return redirect()->route($repair ? 'staff.equipment-repairs.show' : 'staff.equipment-closures.show', $occurrence)->with('status', $message);
    }

    private function detail(Request $request, string $occurrence): array
    {
        $actor = $request->user();
        $repair = $request->routeIs('staff.equipment-repairs.*');
        $record = $this->visibleLoan($actor, $occurrence, $this->reviewPools($actor, $repair));
        $open = $this->openIssues()->where('issue.loan_id', $record->loan_id);
        $openCount = (clone $open)->count();
        $issues = null;
        if ($repair) {
            $issues = $open->where('issue.resource_id', $record->resource_id)->where('issue.kind', 'damaged')
                ->leftJoin('custody_receipts as original', 'original.id', '=', 'issue.receipt_id')
                ->select('issue.id as id', 'issue.opened_at', 'issue.opened_qty', 'original.reason as condition_notes')
                ->selectSub($this->resolvedQuantity(), 'resolved_qty')
                ->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))
                ->withPath(route('staff.equipment-repairs.show', $occurrence));
        }

        $canReviewClosure = $repair && $record->closed_at === null && $openCount === 0
            && $record->released_qty - $record->returned_good - $record->returned_damaged === 0
            && $this->access->scope($actor, (string) $record->resource_id, EquipmentDecisionAccess::CLOSE) !== null;

        return ['record' => $record, 'repair' => $repair, 'issues' => $issues, 'openCount' => $openCount, 'canReviewClosure' => $canReviewClosure];
    }

    private function reviewError(Request $request, string $occurrence, ValidationException|HttpExceptionInterface $exception)
    {
        $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
        if (! in_array($status, [409, 422], true)) {
            throw $exception;
        }

        $problems = $exception instanceof ValidationException
            ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];
        $draft = array_filter($request->only('issue_id', 'action', 'quantity', 'reason', 'evidence_ref'), 'is_scalar');

        return response()->view('equipment-loan-resolution.show', [
            ...$this->detail($request, $occurrence), 'problems' => $problems, 'draft' => $draft,
        ], $status);
    }

    private function reviewPools(User $actor, bool $repair): ?Builder
    {
        return $repair ? $this->access->conditionPools($actor) : $this->access->closablePools($actor);
    }

    private function openIssues(): Builder
    {
        return DB::table('condition_issues as issue')->where(function (Builder $query) {
            $query->where(function (Builder $damage) {
                $damage->where('issue.kind', 'damaged')->where('issue.opened_qty', '>', $this->resolvedQuantity());
            })->orWhere(function (Builder $missing) {
                $missing->where('issue.kind', 'missing')->where('issue.opened_qty', '>', EquipmentMissingBalance::recoveredForIssue());
            });
        });
    }

    private function resolvedQuantity(): Builder
    {
        return DB::table('condition_events')->whereColumn('issue_id', 'issue.id')->selectRaw('COALESCE(SUM(resolved_delta), 0)');
    }
}
