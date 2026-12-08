<?php

namespace App\Http\Controllers;

use App\Services\EquipmentBookingPolicy;
use App\Services\EquipmentReservationService;
use App\Services\RoomReservationHistory;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class RoomReservationController extends ReservationFormController
{
    private const DRAFT_FIELDS = ['resource_id', 'user_affiliation_id', 'date', 'start_time', 'end_time', 'purpose'];

    public function index(Request $request)
    {
        $user = $request->user();

        return view('reservations.index', [
            'canStartRequest' => $this->canStartRequest($user),
            'reservations' => DB::table('reservation_groups')->where('requester_id', $user->getRawOriginal('id'))
                ->orderByDesc('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->withQueryString(),
        ]);
    }

    public function create(Request $request)
    {
        $roomSearch = $this->pickerSearch($request, 'room_search', self::DRAFT_FIELDS);

        return view('reservations.create', $this->roomForm($request, $roomSearch));
    }

    private function roomForm(Request $request, string $roomSearch = ''): array
    {
        $draft = $request->isMethod('post')
            ? Arr::only($request->post(), self::DRAFT_FIELDS)
            : Arr::only($request->old(), self::DRAFT_FIELDS) + $request->only(['resource_id', 'user_affiliation_id']);

        return [...$this->choices($request, 'room', $roomSearch, $draft), 'draft' => $draft, 'roomSearch' => $roomSearch];
    }

    public function preview(Request $request, RoomReservationService $service)
    {
        try {
            $preview = $service->preview($request->user(), $request->except('_token', 'room_search'));
        } catch (ValidationException $exception) {
            throw $exception->redirectTo(route('reservations.create'));
        } catch (HttpExceptionInterface $exception) {
            if ($exception->getStatusCode() !== 409) {
                throw $exception;
            }

            return response()->view('reservations.create', [...$this->roomForm($request),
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
            ->with('status', $result['replayed'] ? 'Your previous submission was retrieved.' : 'Room request submitted.');
    }

    public function show(Request $request, string $reservation)
    {
        return view('reservations.show', $this->detail($request, $reservation));
    }

    public function letter(Request $request, string $reservation)
    {
        $data = $this->detail($request, $reservation);
        if ($data['isEquipment'] && $request->user()->hasVerifiedEmail()) {
            $lastReturn = $data['occurrences']->whereIn('state', ['pending', 'approved'])->max('ends_at');
            $data['qrExpiresAt'] = EquipmentBookingPolicy::letterQrExpiry($data['reservation'], $lastReturn, CarbonImmutable::now('UTC'));
            if ($data['qrExpiresAt'] !== null) {
                $data['qrExpectedId'] = (string) (DB::table('reference_tokens')->where('group_id', $reservation)
                    ->whereNull('occurrence_id')->max('id') ?? 0);
            }
        }

        return view('reservations.letter', $data);
    }

    public function issueLetterQr(Request $request, string $reservation, EquipmentReservationService $service)
    {
        $data = $this->detail($request, $reservation);
        $qr = $service->issueLetterQr($request->user(), $reservation, $request->post('expected_qr_id'));

        return response()->view('reservations.letter', [...$data, ...$qr], headers: ['Cache-Control' => 'private, no-store']);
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

        $expectedVersion = $value('expected_version', (string) $data['reservation']->version);

        return view('reservations.cancel', [...$data, 'expectedVersion' => $expectedVersion,
            'reason' => $value('reason'), 'idempotencyKey' => $value('idempotency_key', (string) Str::uuid()),
            'requiresFreshReview' => $expectedVersion !== (string) $data['reservation']->version
                || ($useFailed && ($failed['requires_fresh_review'] ?? true)),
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
            $fieldErrors = $exception instanceof ValidationException ? $exception->errors() : [];
            $request->session()->put('room_cancellation_failed', [
                'target' => $reservation,
                'input' => $request->except('_token'),
                'errors' => $exception instanceof ValidationException ? array_merge(...array_values($fieldErrors)) : [$exception->getMessage()],
                'requires_fresh_review' => $status === 409 || isset($fieldErrors['expected_version']) || isset($fieldErrors['idempotency_key']),
            ]);
            $view = $this->cancelPreview($request, $reservation);

            return response()->view('reservations.cancel', $view->getData(), $status);
        }
        $request->session()->forget('room_cancellation_failed');

        return redirect()->route('reservations.show', ['reservation' => $reservation])
            ->with('status', $result['replayed'] ? 'Your previous cancellation was retrieved.' : 'Your request was cancelled.');
    }

    public function availability(Request $request, RoomReservationService $service)
    {
        $data = $request->validate([
            'resource_id' => ['nullable', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'week' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $roomSearch = $this->availabilitySearch($request);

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

        $cursor = $this->cursor($request);
        $rooms = $result === null ? $this->availabilityPage('room', $roomSearch, $cursor) : null;

        return view('reservations.availability', [
            'rooms' => $rooms, 'roomSearch' => $roomSearch,
            'availability' => $result, 'failure' => $failure,
            'canStartRequest' => $result !== null && $this->canStartRequest($request->user()),
        ]);
    }

    private function detail(Request $request, string $id): array
    {
        $record = DB::table('reservation_groups as g')->join('resources', 'resources.id', '=', 'g.resource_id')
            ->where('g.id', $id)->where('g.requester_id', $request->user()->getKey())
            ->first(['g.*', 'resources.kind as resource_kind']);
        abort_unless($record !== null && (string) $record->id === $id, 404);
        $isEquipment = $record->resource_kind === 'equipment';
        $occurrencesQuery = DB::table('reservation_occurrences as o')
            ->where('o.group_id', $record->id)->orderBy('o.sequence');
        if ($isEquipment) {
            $occurrencesQuery->leftJoin('equipment_loans as loan', 'loan.occurrence_id', '=', 'o.id')
                ->leftJoin('equipment_no_shows as missed', 'missed.occurrence_id', '=', 'o.id')
                ->select(['o.*', 'loan.id as loan_id', 'loan.released_qty', 'loan.released_at', 'loan.due_at as loan_due_at', 'loan.closed_at',
                    'missed.recorded_at as no_show_at', 'missed.reason as no_show_reason']);
            $this->addReturnTotals($occurrencesQuery);
        }
        $occurrences = $occurrencesQuery->get();
        $expired = CarbonImmutable::parse($record->fixed_expiry, 'UTC')->lte(now()->utc());
        $state = $record->decision_state === 'pending' && $expired ? 'expired' : $record->decision_state;
        $canCancel = $occurrences->count() === 1 && in_array($state, ['pending', 'approved'], true)
            && CarbonImmutable::parse($occurrences->first()->starts_at, 'UTC')->gt(now()->utc());
        if ($isEquipment && $canCancel) {
            $canCancel = $occurrences->first()->loan_id === null && $occurrences->first()->no_show_at === null;
        }

        return ['reservation' => $record, 'snapshots' => json_decode($record->snapshots, true, 512, JSON_THROW_ON_ERROR),
            'occurrences' => $occurrences, 'isEquipment' => $isEquipment, 'state' => $state, 'canCancel' => $canCancel,
            'history' => RoomReservationHistory::query((string) $record->id)
                ->addSelect('after->good_qty as receipt_good', 'after->damaged_qty as receipt_damaged', 'after->restored_qty as restored_qty', 'after->action as condition_action',
                    'after->quantity as observed_qty', 'after->missing_after as missing_after', 'after->receipt_id as original_receipt_id',
                    'after->good_before as good_before', 'after->corrected_good_qty as corrected_good_qty',
                    'after->outstanding_after as outstanding_after', 'after->reopened as reopened')
                ->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->withQueryString(),
            'notifications' => DB::table('notification_outbox')->where('group_id', $record->id)
                ->where('recipient_id', $request->user()->getKey())->orderByDesc('id')->limit(20)->get(['kind', 'delivery_state']),
        ];
    }
}
