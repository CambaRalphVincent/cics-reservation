<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EquipmentDecisionAccess;
use App\Services\RoomDecisionAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentReturnController extends EquipmentLoanController
{
    public function index(Request $request)
    {
        $actor = $request->user();
        $pools = $this->access->receivablePools($actor);
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $query = $this->assignedLoans($actor, $pools)->whereNull('loan.closed_at')
            ->where('loan.released_qty', '>', DB::table('custody_receipts')
                ->whereColumn('loan_id', 'loan.id')->selectRaw('COALESCE(SUM(good_delta + damaged_delta), 0)'));
        $reference = $this->filterByCustodyReference($request, $query);
        $records = $this->custodyQueuePage($request, $query, $reference);

        return response()->view('equipment-returns.index', ['records' => $records, 'reference' => $reference],
            headers: $request->isMethod('post') ? ['Cache-Control' => 'private, no-store'] : []);
    }

    public function show(Request $request, string $occurrence)
    {
        return view('equipment-returns.show', ['record' => $this->record($request->user(), $occurrence)]);
    }

    public function preview(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $record = $this->record($actor, $occurrence);
        try {
            $preview = $this->service->previewReturn($actor, $occurrence, $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            return $this->reviewError($request, $occurrence, $exception);
        }

        $key = $this->reviewKey($request, $occurrence, 'return', $preview);

        return view('equipment-returns.show', ['record' => $record, 'preview' => $preview, 'idempotencyKey' => $key]);
    }

    public function store(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $target = $this->actionTarget($actor, $occurrence, EquipmentDecisionAccess::RECEIVE);

        try {
            $result = $this->service->receive($actor, $occurrence, $this->confirmedCommand($request, $occurrence, 'return'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
                abort($exception instanceof ValidationException ? 422 : $exception->getStatusCode());
            }

            return $this->reviewError($request, $occurrence, $exception);
        }

        $message = $result['replayed'] ? 'This equipment return was already recorded.' : 'Equipment return recorded.';
        if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('equipment_release_status', $message);
        }

        return redirect()->route('staff.equipment-returns.show', $occurrence)->with('status', $message);
    }

    private function reviewError(Request $request, string $occurrence, ValidationException|HttpExceptionInterface $exception)
    {
        $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
        if (! in_array($status, [409, 422], true)) {
            throw $exception;
        }

        $problems = $exception instanceof ValidationException
            ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];
        $draft = array_filter($request->only('good_qty', 'damaged_qty', 'condition_notes'), 'is_scalar');

        return response()->view('equipment-returns.show', [
            'record' => $this->record($request->user(), $occurrence), 'problems' => $problems, 'draft' => $draft,
        ], $status);
    }

    private function record(User $actor, string $occurrence): object
    {
        $record = $this->visibleLoan($actor, $occurrence, $this->access->receivablePools($actor));
        $poolId = (string) $record->resource_id;
        $record->canReviewRecovery = $record->closed_at === null && $record->missing_qty > 0
            && $this->access->scope($actor, $poolId, EquipmentDecisionAccess::CONDITION) !== null;
        $record->canReviewDamage = $record->closed_at === null && $record->returned_damaged > 0
            && $this->access->scope($actor, $poolId, EquipmentDecisionAccess::CONDITION) !== null
            && $this->access->scope($actor, $poolId, EquipmentDecisionAccess::RECONCILE) !== null;
        $record->canReviewClosure = $record->closed_at === null && $record->released_qty - $record->returned_good - $record->returned_damaged === 0
            && $this->access->scope($actor, $poolId, EquipmentDecisionAccess::CLOSE) !== null;

        return $record;
    }
}
