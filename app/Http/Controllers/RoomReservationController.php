<?php

namespace App\Http\Controllers;

use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RoomReservationController extends Controller
{
    public function index(Request $request)
    {
        return view('reservations.index', [
            'reservations' => DB::table('reservation_groups')->where('requester_id', $request->user()->getKey())
                ->orderByDesc('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->withQueryString(),
        ]);
    }

    public function create(Request $request)
    {
        return view('reservations.create', $this->choices($request));
    }

    public function preview(Request $request, RoomReservationService $service)
    {
        try {
            $preview = $service->preview($request->user(), $request->except('_token'));
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }

            return response()->view('reservations.create', [...$this->choices($request),
                'draft' => $request->only(['resource_id', 'user_affiliation_id', 'date', 'start_time', 'end_time', 'purpose']),
                'failure' => [$exception->getMessage()],
            ], 409);
        }
        $key = (string) Str::uuid();
        $reviews = $request->session()->get('room_booking_reviews', []);
        $reviews[$key] = $preview;
        $request->session()->put('room_booking_reviews', array_slice($reviews, -5, null, true));

        return view('reservations.preview', ['preview' => $preview, 'idempotencyKey' => $key, 'failure' => []]);
    }

    public function store(Request $request, RoomReservationService $service)
    {
        try {
            $result = $service->submit($request->user(), $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
            if (! in_array($status, [409, 422], true)) {
                throw $exception;
            }
            $key = $request->input('idempotency_key');
            $reviews = $request->session()->get('room_booking_reviews', []);
            $preview = is_string($key) ? ($reviews[$key] ?? null) : null;
            if (! is_array($preview)) {
                throw $exception;
            }
            $errors = $exception instanceof ValidationException ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];

            // Keep the exact reviewed versions/key after failure; only an explicit new preview refreshes them.
            return response()->view('reservations.preview', ['preview' => $preview, 'idempotencyKey' => $key, 'failure' => $errors], $status);
        }

        return redirect()->route('reservations.show', ['reservation' => $result['group_id']])
            ->with('status', $result['replayed'] ? 'Your previous submission was retrieved.' : 'Your room request is pending. It is not approved yet.');
    }

    public function show(Request $request, string $reservation)
    {
        return view('reservations.show', $this->detail($request, $reservation));
    }

    public function letter(Request $request, string $reservation)
    {
        return view('reservations.letter', $this->detail($request, $reservation));
    }

    public function cancelPreview(Request $request, string $reservation)
    {
        $data = $this->detail($request, $reservation);
        $failed = $request->session()->get('room_cancellation_failed');
        if ($request->isMethod('get') && $request->boolean('fresh')) {
            $request->session()->forget('room_cancellation_failed');
            $failed = null;
        }
        $useFailed = is_array($failed) && ($failed['target'] ?? null) === $reservation;
        $input = $useFailed ? $failed['input'] : [];
        $value = static fn (string $key, string $default = ''): string => $useFailed
            ? (isset($input[$key]) && is_string($input[$key]) ? $input[$key] : '') : $default;

        return view('reservations.cancel', [...$data, 'expectedVersion' => $value('expected_version', (string) $data['reservation']->version),
            'reason' => $value('reason'), 'idempotencyKey' => $value('idempotency_key', (string) Str::uuid()),
            'failure' => $useFailed ? $failed['errors'] : []]);
    }

    public function cancel(Request $request, string $reservation, RoomReservationService $service)
    {
        try {
            $result = $service->cancel($request->user(), $reservation, $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $status = $exception instanceof ValidationException ? 422 : $exception->getStatusCode();
            if (! in_array($status, [409, 422], true)) {
                throw $exception;
            }
            $errors = $exception instanceof ValidationException ? array_merge(...array_values($exception->errors())) : [$exception->getMessage()];
            $request->session()->put('room_cancellation_failed', ['target' => $reservation, 'input' => $request->except('_token'), 'errors' => $errors]);
            $view = $this->cancelPreview($request, $reservation);

            return response()->view('reservations.cancel', $view->getData(), $status);
        }
        $request->session()->forget('room_cancellation_failed');

        return redirect()->route('reservations.show', ['reservation' => $reservation])
            ->with('status', $result['replayed'] ? 'Your previous cancellation was retrieved.' : 'Your room request was cancelled.');
    }

    public function availability(Request $request, RoomReservationService $service)
    {
        $data = $request->validate([
            'resource_id' => ['nullable', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'week' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $result = null;
        $failure = null;
        if (isset($data['resource_id'])) {
            try {
                $result = $service->availability($request->user(), $data['resource_id'], $data['week'] ?? now('Asia/Manila')->startOfWeek()->format('Y-m-d'));
            } catch (HttpExceptionInterface $exception) {
                if ($exception->getStatusCode() !== 409) {
                    throw $exception;
                }
                $failure = $exception->getMessage();
            }
        }

        return view('reservations.availability', [
            'rooms' => DB::table('resources')->where('kind', 'room')->whereNull('retired_at')->orderBy('id')
                ->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->withQueryString(),
            'availability' => $result, 'failure' => $failure,
        ]);
    }

    private function choices(Request $request): array
    {
        $resourceId = $request->input('resource_id', $request->old('resource_id', ''));
        $membershipId = $request->input('user_affiliation_id', $request->old('user_affiliation_id', ''));
        $validId = static fn ($id): bool => is_string($id) && preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1;
        $membershipQuery = DB::table('user_affiliations as memberships')->join('affiliations', 'affiliations.id', '=', 'memberships.affiliation_id')
            ->where('memberships.user_id', $request->user()->getKey())->whereNull('memberships.withdrawn_at')
            ->whereNotNull('memberships.confirmed_by')->whereNotNull('memberships.confirmed_at')->where('affiliations.active', true)
            ->select(['memberships.id as id', 'affiliations.name', 'affiliations.kind']);

        return [
            'rooms' => DB::table('resources')->where('kind', 'room')->whereNull('retired_at')
                ->orderBy('id')->cursorPaginate(20, ['*'], 'rooms_cursor', $this->cursor($request, 'rooms_cursor'))->withQueryString(),
            'memberships' => (clone $membershipQuery)->orderBy('id')
                ->cursorPaginate(20, ['*'], 'memberships_cursor', $this->cursor($request, 'memberships_cursor'))->withQueryString(),
            'selectedRoom' => $validId($resourceId) ? DB::table('resources')->where('id', $resourceId)->where('kind', 'room')->whereNull('retired_at')->first() : null,
            'selectedMembership' => $validId($membershipId) ? $membershipQuery->where('memberships.id', $membershipId)->first() : null,
        ];
    }

    private function detail(Request $request, string $id): array
    {
        $record = DB::table('reservation_groups')->where('id', $id)->where('requester_id', $request->user()->getKey())->first();
        abort_if($record === null, 404);
        $occurrences = DB::table('reservation_occurrences')->where('group_id', $record->id)->orderBy('sequence')->get();
        $expired = CarbonImmutable::parse($record->fixed_expiry, 'UTC')->lte(now()->utc());
        $state = $record->decision_state === 'pending' && $expired ? 'expired' : $record->decision_state;
        $canCancel = $occurrences->count() === 1 && in_array($state, ['pending', 'approved'], true)
            && CarbonImmutable::parse($occurrences->first()->starts_at, 'UTC')->gt(now()->utc());

        return ['reservation' => $record, 'snapshots' => json_decode($record->snapshots, true, 512, JSON_THROW_ON_ERROR),
            'occurrences' => $occurrences, 'state' => $state, 'canCancel' => $canCancel,
            'history' => DB::table('audit_events')->where('subject_type', 'reservation_group')->where('subject_id', $record->id)
                ->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->withQueryString(),
            'notifications' => DB::table('notification_outbox')->where('group_id', $record->id)
                ->where('recipient_id', $request->user()->getKey())->orderBy('id')->limit(20)->get(['kind', 'delivery_state', 'due_at']),
        ];
    }

    private function cursor(Request $request, string $name = 'cursor'): ?Cursor
    {
        $value = $request->query($name);
        if ($value === null) {
            return null;
        }
        abort_unless(is_string($value) && strlen($value) <= 512, 422);
        $decoded = json_decode(base64_decode(strtr($value, '-_', '+/'), true) ?: '', true);
        abort_unless(is_array($decoded) && count($decoded) === 2 && isset($decoded['id'], $decoded['_pointsToNextItems'])
            && (is_string($decoded['id']) || is_int($decoded['id']))
            && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $decoded['id']) === 1
            && is_bool($decoded['_pointsToNextItems']), 422);

        return new Cursor(['id' => $decoded['id']], $decoded['_pointsToNextItems']);
    }
}
