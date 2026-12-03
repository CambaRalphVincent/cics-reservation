<?php

namespace App\Http\Controllers;

use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentReservationService;
use App\Services\RoomBookingPolicy;
use App\Services\RoomDecisionAccess;
use App\Services\RoomReservationHistory;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentDecisionController extends ReservationFormController
{
    private const STATES = ['pending', 'approved', 'rejected', 'cancelled', 'expired'];

    private const SESSION_KEY = 'equipment_decision_failed';

    public function __construct(private EquipmentDecisionAccess $access) {}

    public function index(Request $request)
    {
        $pools = $this->access->viewablePools($request->user());
        abort_unless($pools !== null && (clone $pools)->exists(), 403);
        $state = $request->query('state', 'pending');
        abort_unless(in_array($state, self::STATES, true), 422);

        $query = DB::table('reservation_groups')->whereIn('resource_id', $pools);
        $now = RoomBookingPolicy::stamp(CarbonImmutable::now('UTC'));
        if ($state === 'expired') {
            $query->where(fn ($q) => $q->where('decision_state', 'expired')
                ->orWhere(fn ($q) => $q->where('decision_state', 'pending')->where('fixed_expiry', '<=', $now)));
        } else {
            $query->where('decision_state', $state);
            if ($state === 'pending') {
                $query->where('fixed_expiry', '>', $now);
            }
        }

        return view('room-decisions.index', ['decisionKind' => 'equipment', 'state' => $state, 'states' => self::STATES,
            'requests' => $query->orderBy('id')->cursorPaginate(20, ['id', 'public_reference', 'snapshots', 'fixed_expiry'],
                'cursor', $this->cursor($request))->withQueryString(),
        ]);
    }

    public function show(Request $request, string $reservation)
    {
        if ($request->boolean('fresh')) {
            $request->session()->forget(self::SESSION_KEY);
        }

        return view('room-decisions.show', $this->review($request, $reservation));
    }

    public function update(Request $request, string $reservation, EquipmentReservationService $service)
    {
        $actor = $request->user();
        $group = DB::table('reservation_groups')->where('id', $reservation)->first(['id', 'resource_id', 'requester_id']);
        abort_unless($group !== null && (string) $group->id === $reservation
            && $this->access->scope($actor, (string) $group->resource_id, RoomDecisionAccess::DECIDE) !== null, 404);
        abort_if((string) $actor->getRawOriginal('id') === (string) $group->requester_id, 403);
        try {
            $result = $service->decide($actor, $reservation, $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
            if (! in_array($status, [409, 422], true)) {
                throw $exception;
            }
            // A decision grant alone does not disclose the request or its history.
            abort_if($this->access->scope($actor, (string) $group->resource_id, RoomDecisionAccess::VIEW) === null, $status);
            $errors = $exception instanceof ValidationException
                ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];
            $old = $request->only(['decision', 'reason', 'paper_reviewed', 'expected_version', 'expected_scope_revision',
                'expected_term_revision', 'expected_calendar_revision', 'expected_config_revision', 'expected_resource_version', 'idempotency_key']);
            $request->session()->put(self::SESSION_KEY, ['target' => $reservation, 'actor' => (string) $actor->getRawOriginal('id'),
                'input' => array_map(static fn ($value) => is_string($value) ? mb_substr($value, 0, 1000) : '', $old),
                'errors' => $errors, 'conflict' => $status === 409]);

            return response()->view('room-decisions.show', $this->review($request, $reservation), $status);
        }

        $request->session()->forget(self::SESSION_KEY);
        $message = $result['replayed'] ? 'Previous equipment decision retrieved.' : 'Equipment decision recorded.';
        if ($this->access->scope($actor, (string) $group->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('equipment_decision_status', $message);
        }

        return redirect()->route('staff.equipment-decisions.show', $reservation)->with('status', $message);
    }

    private function review(Request $request, string $id): array
    {
        $actor = $request->user();
        $pools = $this->access->viewablePools($actor);
        abort_if($pools === null, 404);
        $record = DB::table('reservation_groups')->where('id', $id)->whereIn('resource_id', $pools)->first();
        abort_unless($record !== null && (string) $record->id === $id, 404);
        $occurrences = DB::table('reservation_occurrences')->where('group_id', $id)->orderBy('sequence')->get();
        $state = $record->decision_state;
        if ($state === 'pending' && CarbonImmutable::parse($record->fixed_expiry, 'UTC')->lte(now()->utc())) {
            $state = 'expired';
        }
        $scope = $this->access->scope($actor, (string) $record->resource_id, RoomDecisionAccess::DECIDE);
        $settings = DB::table('system_settings')->where('id', 1)->first(['config_revision', 'calendar_revision']);
        $termRevision = DB::table('terms')->where('id', $record->term_id)->value('revision');
        $current = [
            'expected_version' => (string) $record->version,
            'expected_scope_revision' => (string) ($scope?->revision ?? ''),
            'expected_resource_version' => (string) ($scope?->resource_version ?? ''),
            'expected_config_revision' => (string) ($settings?->config_revision ?? ''),
            'expected_calendar_revision' => (string) ($settings?->calendar_revision ?? ''),
            'expected_term_revision' => (string) ($termRevision ?? ''),
        ];
        $failed = $request->session()->get(self::SESSION_KEY);
        if (($failed['actor'] ?? null) !== (string) $actor->getRawOriginal('id') || ($failed['target'] ?? null) !== $id) {
            $failed = null;
        }
        $form = $failed['input'] ?? $current + ['idempotency_key' => (string) Str::uuid()];
        $stale = ($failed['conflict'] ?? false) || array_diff_assoc($current, $form) !== [];
        $independent = (string) $record->requester_id !== (string) $actor->getRawOriginal('id');

        return [
            'decisionKind' => 'equipment', 'reservation' => $record, 'state' => $state, 'occurrences' => $occurrences,
            'snapshots' => json_decode($record->snapshots, true, 512, JSON_THROW_ON_ERROR),
            'canDecide' => $scope !== null && $independent && $settings !== null && $termRevision !== null
                && $state === 'pending' && $occurrences->count() === 1,
            'stale' => $stale, 'failure' => $failed['errors'] ?? [], 'form' => $form,
            'revisionFields' => array_keys($current),
            'history' => RoomReservationHistory::query($id)->cursorPaginate(20, ['*'], 'cursor',
                $this->cursor($request))->withQueryString(),
        ];
    }
}
