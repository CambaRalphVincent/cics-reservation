<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentReservationService;
use App\Services\RoomDecisionAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentReturnController extends ReservationFormController
{
    public function __construct(private EquipmentDecisionAccess $access, private EquipmentReservationService $service) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        $pools = $this->access->receivablePools($actor);
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $records = $this->assignedLoans($actor, $pools)->whereNull('loan.closed_at')
            ->where('loan.released_qty', '>', DB::table('custody_receipts')
                ->whereColumn('loan_id', 'loan.id')->selectRaw('COALESCE(SUM(good_delta + damaged_delta), 0)'))
            ->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request));

        return view('equipment-returns.index', ['records' => $records]);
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

        $key = (string) Str::uuid();
        $reviews = $request->session()->get('equipment_return_reviews', []);
        $reviews[$key] = ['actor' => (string) $actor->getRawOriginal('id'), 'occurrence' => $occurrence,
            'command' => [...$preview['input'], ...$preview['versions']]];
        $request->session()->put('equipment_return_reviews', array_slice($reviews, -5, null, true));

        return view('equipment-returns.show', ['record' => $record, 'preview' => $preview, 'idempotencyKey' => $key]);
    }

    public function store(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $target = $this->loans()->where('o.id', $occurrence)->first(['o.id', 'g.resource_id', 'g.requester_id']);
        abort_unless($target !== null && (string) $target->id === $occurrence
            && $this->access->scope($actor, (string) $target->resource_id, EquipmentDecisionAccess::RECEIVE) !== null, 404);
        abort_if((string) $target->requester_id === (string) $actor->getRawOriginal('id'), 403);

        try {
            $input = $request->except('_token');
            abort_unless(array_diff(array_keys($input), ['idempotency_key', 'confirm_return']) === []
                && in_array($input['confirm_return'] ?? null, ['1', 1], true)
                && is_string($input['idempotency_key'] ?? null) && Str::isUuid($input['idempotency_key']),
                422, 'Confirm the reviewed quantities before recording a return.');
            $key = $input['idempotency_key'];
            $review = $request->session()->get('equipment_return_reviews', [])[$key] ?? null;
            abort_unless(($review['actor'] ?? null) === (string) $actor->getRawOriginal('id')
                && $review['occurrence'] === $occurrence, 409, 'Preview this return again before confirming.');

            $result = $this->service->receive($actor, $occurrence, [...$review['command'], 'idempotency_key' => $key]);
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
        $pools = $this->access->receivablePools($actor);
        abort_if($pools === null, 404);
        $record = $this->assignedLoans($actor, $pools)->where('o.id', $occurrence)->first();
        abort_unless($record !== null && (string) $record->id === $occurrence, 404);

        return $record;
    }

    private function loans(): Builder
    {
        return DB::table('equipment_loans as loan')->join('reservation_occurrences as o', 'o.id', '=', 'loan.occurrence_id')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id');
    }

    private function assignedLoans(User $actor, Builder $pools): Builder
    {
        $query = $this->loans()->join('resources as pool', 'pool.id', '=', 'g.resource_id')
            ->whereIn('g.resource_id', $pools)->where('g.requester_id', '<>', $actor->getRawOriginal('id'))
            ->select('o.id as id', 'o.sequence', 'g.public_reference', 'g.snapshots->requester_name as borrower', 'pool.label',
                'loan.released_qty', 'loan.due_at', 'loan.closed_at');
        $this->addReturnTotals($query);

        return $query;
    }
}
