<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EquipmentBookingPolicy;
use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentReservationService;
use App\Services\RoomBookingPolicy;
use App\Services\RoomDecisionAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentReleaseController extends ReservationFormController
{
    public function __construct(private EquipmentDecisionAccess $access, private EquipmentReservationService $service) {}

    public function index(Request $request)
    {
        $actor = $request->user();
        $pools = $this->access->releasablePools($actor);
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $now = CarbonImmutable::now('UTC');
        $occurrences = $this->assignedOccurrences($actor, $pools)
            ->whereNull('loan.id')->where('o.ends_at', '>', RoomBookingPolicy::stamp($now))
            ->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request));

        return view('equipment-releases.index', ['occurrences' => $occurrences, 'now' => $now]);
    }

    public function show(Request $request, string $occurrence)
    {
        return view('equipment-releases.show', $this->review($request->user(), $occurrence));
    }

    public function store(Request $request, string $occurrence)
    {
        $actor = $request->user();
        $target = DB::table('reservation_occurrences as o')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->where('o.id', $occurrence)->first(['o.id', 'g.resource_id', 'g.requester_id']);
        abort_unless($target !== null && (string) $target->id === $occurrence
            && $this->access->scope($actor, (string) $target->resource_id, EquipmentDecisionAccess::RELEASE) !== null, 404);
        abort_if((string) $target->requester_id === (string) $actor->getRawOriginal('id'), 403);

        try {
            $result = $this->service->release($actor, $occurrence, $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
            if (! in_array($status, [409, 422], true)) {
                throw $exception;
            }

            // Release authority alone does not grant a view of the borrower's record.
            abort_if($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null, $status);
            $problems = $exception instanceof ValidationException
                ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];

            return response()->view('equipment-releases.show', $this->review($actor, $occurrence, $problems), $status);
        }

        $message = $result['replayed'] ? 'This equipment handover was already recorded.' : 'Equipment handover recorded.';
        if ($this->access->scope($actor, (string) $target->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('equipment_release_status', $message);
        }

        return redirect()->route('staff.equipment-releases.show', $occurrence)->with('status', $message);
    }

    private function review(User $actor, string $id, array $problems = []): array
    {
        $pools = $this->access->releasablePools($actor);
        abort_if($pools === null, 404);
        $record = $this->assignedOccurrences($actor, $pools)->where('o.id', $id)
            ->addSelect('g.resource_id', 'g.term_id', 'g.version', 'g.snapshots->requester_name as borrower',
                'loan.released_at', 'loan.released_qty')
            ->first();
        abort_unless($record !== null && (string) $record->id === $id, 404);
        $scope = $this->access->scope($actor, (string) $record->resource_id, EquipmentDecisionAccess::RELEASE);
        abort_if($scope === null, 404);
        $pickup = RoomBookingPolicy::utc($record->starts_at)->setTimezone('Asia/Manila');
        $due = RoomBookingPolicy::utc($record->ends_at)->setTimezone('Asia/Manila');
        $cutoff = EquipmentBookingPolicy::releaseCutoff($pickup, $due)->setTimezone('Asia/Manila');
        $now = CarbonImmutable::now('Asia/Manila');
        if ($problems === [] && $record->released_at === null && $now >= $pickup && $now < $cutoff) {
            $closure = $this->service->pickupClosureMessage((string) $record->term_id, (string) $record->resource_id, $now);
            if ($closure !== null) {
                $problems[] = $closure;
            }
        }

        return [
            'record' => $record, 'pickup' => $pickup, 'due' => $due, 'cutoff' => $cutoff, 'now' => $now,
            'problems' => $problems,
            'form' => ['expected_version' => (string) $record->version, 'expected_scope_revision' => (string) $scope->revision,
                'expected_resource_version' => (string) $scope->resource_version, 'idempotency_key' => (string) Str::uuid()],
        ];
    }

    private function assignedOccurrences(User $actor, Builder $pools): Builder
    {
        return DB::table('reservation_occurrences as o')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->join('resources as pool', 'pool.id', '=', 'g.resource_id')
            ->leftJoin('equipment_loans as loan', 'loan.occurrence_id', '=', 'o.id')
            ->whereIn('g.resource_id', $pools)->where('g.requester_id', '<>', $actor->getRawOriginal('id'))
            ->where('g.decision_state', 'approved')->where('o.state', 'approved')
            ->whereNotExists(fn (Builder $other) => $other->select('id')->from('reservation_occurrences as other')
                ->whereColumn('other.group_id', 'o.group_id')->whereColumn('other.id', '<>', 'o.id'))
            ->select('o.id as id', 'o.starts_at', 'o.ends_at', 'g.public_reference', 'g.requested_qty', 'pool.label');
    }
}
