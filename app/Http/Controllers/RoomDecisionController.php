<?php

namespace App\Http\Controllers;

use App\Services\RoomBookingPolicy;
use App\Services\RoomDecisionAccess;
use App\Services\RoomReservationHistory;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RoomDecisionController extends Controller
{
    private const STATES = ['pending', 'approved', 'rejected', 'cancelled', 'expired'];

    private const SESSION_KEY = 'room_decision_failed';

    public function __construct(private RoomDecisionAccess $access) {}

    public function index(Request $request)
    {
        $rooms = $this->access->viewableRooms($request->user());
        abort_unless($rooms !== null && (clone $rooms)->exists(), 403);
        $state = $request->query('state', 'pending');
        abort_unless(in_array($state, self::STATES, true), 422);

        $query = DB::table('reservation_groups')->whereIn('resource_id', $rooms);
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

        return view('room-decisions.index', ['state' => $state, 'states' => self::STATES,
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

    public function update(Request $request, string $reservation, RoomReservationService $service)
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
                'expected_term_revision', 'expected_calendar_revision', 'expected_config_revision', 'idempotency_key']);
            $request->session()->put(self::SESSION_KEY, ['target' => $reservation, 'actor' => (string) $actor->getRawOriginal('id'),
                'input' => array_map(static fn ($value) => is_string($value) ? mb_substr($value, 0, 1000) : '', $old),
                'errors' => $errors, 'conflict' => $status === 409]);

            return response()->view('room-decisions.show', $this->review($request, $reservation), $status);
        }

        $request->session()->forget(self::SESSION_KEY);
        $message = $result['replayed'] ? 'Previous room decision retrieved.' : 'Room decision recorded.';
        if ($this->access->scope($actor, (string) $group->resource_id, RoomDecisionAccess::VIEW) === null) {
            return redirect()->route('dashboard')->with('room_decision_status', $message);
        }

        return redirect()->route('staff.room-decisions.show', $reservation)->with('status', $message);
    }

    private function review(Request $request, string $id): array
    {
        $actor = $request->user();
        $rooms = $this->access->viewableRooms($actor);
        abort_if($rooms === null, 404);
        $record = DB::table('reservation_groups')->where('id', $id)->whereIn('resource_id', $rooms)->first();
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
            'reservation' => $record, 'state' => $state, 'occurrences' => $occurrences,
            'snapshots' => json_decode($record->snapshots, true, 512, JSON_THROW_ON_ERROR),
            'canDecide' => $scope !== null && $independent && $settings !== null && $termRevision !== null
                && $state === 'pending' && $occurrences->count() === 1,
            'stale' => $stale, 'failure' => $failed['errors'] ?? [], 'form' => $form,
            'revisionFields' => array_keys($current),
            'history' => RoomReservationHistory::query($id)->cursorPaginate(20, ['*'], 'cursor',
                $this->cursor($request))->withQueryString(),
        ];
    }

    private function cursor(Request $request): ?Cursor
    {
        $encoded = $request->query('cursor');
        if ($encoded === null) {
            return null;
        }
        abort_unless(is_string($encoded) && strlen($encoded) <= 512, 422);
        $data = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true) ?: '', true);
        abort_unless(is_array($data) && count($data) === 2 && isset($data['id'], $data['_pointsToNextItems'])
            && (is_int($data['id']) || is_string($data['id']))
            && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $data['id'])
            && is_bool($data['_pointsToNextItems']), 422);

        return new Cursor(['id' => $data['id']], $data['_pointsToNextItems']);
    }
}
