<?php

namespace App\Http\Controllers;

use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentReservationController extends ReservationFormController
{
    private const INTERVAL_FIELDS = ['resource_id', 'pickup_date', 'pickup_time', 'due_date', 'due_time'];

    private const DRAFT_FIELDS = [...self::INTERVAL_FIELDS, 'user_affiliation_id', 'requested_qty', 'purpose'];

    public function availability(Request $request, EquipmentReservationService $service)
    {
        $equipmentSearch = $this->availabilitySearch($request);
        $draft = $request->only(self::INTERVAL_FIELDS);
        $week = null;
        $interval = null;
        $errors = [];
        $status = 200;
        try {
            $selection = $request->validate([
                'resource_id' => ['sometimes', 'required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
                'week' => ['sometimes', 'required', 'date_format:Y-m-d'],
            ]);
            if (isset($selection['resource_id'])) {
                if ($request->hasAny(['pickup_date', 'pickup_time', 'due_date', 'due_time'])) {
                    $interval = $service->availability($request->user(), $draft);
                }
                $start = $interval ? CarbonImmutable::parse($interval['starts_at'], 'UTC')->setTimezone('Asia/Manila') : now('Asia/Manila');
                $week = $service->week($request->user(), $selection['resource_id'], $selection['week'] ?? $start->format('Y-m-d'));
            }
        } catch (ValidationException|HttpExceptionInterface $exception) {
            [$status, $errors] = $this->formErrors($exception);
        }

        $resourceId = $request->query('resource_id');
        $selectedResource = $this->validId($resourceId) ? $this->activeResources('equipment')->find($resourceId) : null;
        $cursor = $this->cursor($request, 'equipment_cursor');

        return response()->view('equipment-reservations.availability', [
            'resources' => $selectedResource === null ? $this->availabilityPage('equipment', $equipmentSearch, $cursor, 'equipment_cursor') : null,
            'selectedResource' => $selectedResource, 'equipmentSearch' => $equipmentSearch,
            'canStartRequest' => $selectedResource !== null && $this->canStartRequest($request->user()),
            'week' => $week, 'interval' => $interval, 'draft' => $draft, 'failure' => $errors,
        ], $status);
    }

    public function create(Request $request)
    {
        $equipmentSearch = $this->pickerSearch($request, 'equipment_search', self::DRAFT_FIELDS);

        return view('equipment-reservations.create', $this->equipmentForm($request, $equipmentSearch));
    }

    private function equipmentForm(Request $request, string $equipmentSearch = ''): array
    {
        $draft = $request->only($request->isMethod('post') ? self::DRAFT_FIELDS : [...self::INTERVAL_FIELDS, 'user_affiliation_id']);

        return [...$this->choices($request, 'equipment', $equipmentSearch, $draft), 'draft' => $draft, 'equipmentSearch' => $equipmentSearch];
    }

    public function preview(Request $request, EquipmentReservationService $service)
    {
        try {
            $preview = $service->preview($request->user(), $request->except('_token', 'equipment_search'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            [$status, $errors] = $this->formErrors($exception);
            $equipmentSearch = $this->availabilitySearch($request, 'equipment_search');

            return response()->view('equipment-reservations.create', [
                ...$this->equipmentForm($request, $equipmentSearch), 'failure' => $errors,
            ], $status);
        }
        $key = (string) Str::uuid();
        $reviews = $request->session()->get('equipment_booking_reviews', []);
        $reviews[$key] = ['actor' => (string) $request->user()->getKey(), 'preview' => $preview];
        $request->session()->put('equipment_booking_reviews', array_slice($reviews, -5, null, true));

        return view('equipment-reservations.preview', ['preview' => $preview, 'idempotencyKey' => $key, 'failure' => []]);
    }

    public function store(Request $request, EquipmentReservationService $service)
    {
        try {
            $result = $service->submit($request->user(), $request->except('_token'));
        } catch (ValidationException|HttpExceptionInterface $exception) {
            [$status, $errors] = $this->formErrors($exception);
            $key = $request->input('idempotency_key');
            $reviews = $request->session()->get('equipment_booking_reviews', []);
            $review = is_string($key) ? ($reviews[$key] ?? null) : null;
            if (($review['actor'] ?? null) !== (string) $request->user()->getKey()) {
                throw $exception;
            }

            return response()->view('equipment-reservations.preview', [
                'preview' => $review['preview'], 'idempotencyKey' => $key, 'failure' => $errors,
            ], $status);
        }

        return redirect()->route('reservations.show', $result['group_id'])
            ->with('status', $result['replayed'] ? 'Your previous submission was retrieved.' : 'Your equipment request is pending.');
    }

    private function formErrors(ValidationException|HttpExceptionInterface $exception): array
    {
        if ($exception instanceof ValidationException) {
            return [422, array_merge(...array_values($exception->errors()))];
        }
        if ($exception->getStatusCode() !== 409) {
            throw $exception;
        }

        return [409, [$exception->getMessage()]];
    }
}
