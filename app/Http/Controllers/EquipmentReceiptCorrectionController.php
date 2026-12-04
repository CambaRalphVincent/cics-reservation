<?php

namespace App\Http\Controllers;

use App\Services\EquipmentCorrectableReceipts;
use App\Services\EquipmentDecisionAccess;
use App\Services\RoomDecisionAccess;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentReceiptCorrectionController extends EquipmentLoanController
{
    public function index(Request $request)
    {
        $actor = $request->user();
        $pools = $this->access->correctablePools($actor);
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $loans = $this->assignedLoans($actor, $pools)
            ->whereExists(EquipmentCorrectableReceipts::query()->whereColumn('loan_id', 'loan.id'));

        return view('equipment-receipt-corrections.index', [
            'records' => $loans->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request)),
        ]);
    }

    public function show(Request $request, string $occurrence)
    {
        return view('equipment-receipt-corrections.show', $this->detail($request, $occurrence));
    }

    public function preview(Request $request, string $occurrence)
    {
        $detail = $this->detail($request, $occurrence);
        try {
            $preview = $this->service->previewReceiptCorrection($request->user(), $occurrence, Arr::except($request->post(), '_token'));
        } catch (ValidationException|HttpExceptionInterface $error) {
            return $this->reviewError($request, $occurrence, $error);
        }

        return view('equipment-receipt-corrections.show', [
            ...$detail, 'preview' => $preview, 'idempotencyKey' => $this->reviewKey($request, $occurrence, 'correction', $preview),
        ]);
    }

    public function store(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $target = $this->actionTarget($actor, $occurrence, EquipmentDecisionAccess::CORRECT);
        try {
            $command = $this->confirmedCommand($request, $occurrence, 'correction');
            $result = $this->service->correctReceipt($actor, $occurrence, $command);
        } catch (ValidationException|HttpExceptionInterface $error) {
            if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
                abort($error instanceof ValidationException ? 422 : $error->getStatusCode());
            }

            return $this->reviewError($request, $occurrence, $error);
        }

        $message = $result['replayed'] ? 'This receipt correction was already recorded.' : 'Receipt correction recorded.';
        if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('equipment_release_status', $message);
        }

        return redirect()->route('staff.equipment-receipt-corrections.show', $occurrence)->with('status', $message);
    }

    private function detail(Request $request, string $occurrence): array
    {
        $actor = $request->user();
        $record = $this->visibleLoan($actor, $occurrence, $this->access->correctablePools($actor));
        $receipts = EquipmentCorrectableReceipts::query()->where('loan_id', $record->loan_id)->orderBy('id')
            ->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))
            ->withPath(route('staff.equipment-receipt-corrections.show', $occurrence));

        return compact('record', 'receipts');
    }

    private function reviewError(Request $request, string $occurrence, ValidationException|HttpExceptionInterface $error)
    {
        $status = $error instanceof ValidationException ? 422 : $error->getStatusCode();
        if (! in_array($status, [409, 422], true)) {
            throw $error;
        }

        $problems = $error instanceof ValidationException ? array_merge(...array_values($error->errors())) : [$error->getMessage()];
        $draft = array_filter($request->only('receipt_id', 'corrected_good_qty', 'reason', 'evidence_ref'), 'is_scalar');

        return response()->view('equipment-receipt-corrections.show', [
            ...$this->detail($request, $occurrence), 'problems' => $problems, 'draft' => $draft,
        ], $status);
    }
}
