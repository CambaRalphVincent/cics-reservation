<?php

namespace App\Http\Controllers;

use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentShelfReconciliation;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class EquipmentShelfCountController extends ReservationFormController
{
    private const REVIEWS = 'equipment_shelf_count_reviews';

    public function __construct(private EquipmentShelfReconciliation $counts) {}

    public function index(Request $request, EquipmentDecisionAccess $access)
    {
        $assigned = $access->shortagePools($request->user());
        abort_unless($assigned !== null && (clone $assigned)->exists(), 403);
        $pools = DB::table('resources')->whereIn('id', $assigned)->orderBy('id')
            ->cursorPaginate(20, ['id', 'label', 'retired_at'], 'cursor', $this->cursor($request));

        return view('equipment-shelf-counts.index', compact('pools'));
    }

    public function show(Request $request, string $pool)
    {
        return view('equipment-shelf-counts.show', $this->counts->detail($request->user(), $pool));
    }

    public function preview(Request $request, string $pool)
    {
        try {
            $preview = $this->counts->preview($request->user(), $pool, Arr::except($request->post(), '_token'));
        } catch (ValidationException|HttpExceptionInterface $error) {
            return $this->reviewError($request, $pool, $error);
        }

        $key = (string) Str::uuid();
        $reviews = $request->session()->get(self::REVIEWS, []);
        $reviews[$key] = [
            'actor' => (string) $request->user()->getRawOriginal('id'), 'pool' => $pool,
            'command' => [...$preview['input'], ...$preview['versions']],
        ];
        $request->session()->put(self::REVIEWS, array_slice($reviews, -5, null, true));

        return view('equipment-shelf-counts.show', [
            'pool' => $preview['pool'], 'stock' => $preview['stock'], 'preview' => $preview, 'idempotencyKey' => $key,
        ]);
    }

    public function store(Request $request, string $pool)
    {
        try {
            $command = $this->confirmedCommand($request, $pool);
            $result = $this->counts->confirm($request->user(), $pool, $command);
        } catch (ValidationException|HttpExceptionInterface $error) {
            return $this->reviewError($request, $pool, $error);
        }

        return redirect()->route('staff.equipment-shelf-counts.show', $pool)
            ->with('status', $result['replayed'] ? 'This shelf count was already recorded.' : 'Shelf count recorded.');
    }

    private function confirmedCommand(Request $request, string $pool): array
    {
        $input = Arr::except($request->post(), '_token');
        $key = $input['idempotency_key'] ?? null;
        abort_unless(array_diff(array_keys($input), ['idempotency_key', 'confirm_shelf_count']) === []
            && in_array($input['confirm_shelf_count'] ?? null, ['1', 1], true)
            && is_string($key) && Str::isUuid($key), 422, 'Confirm the reviewed shelf count.');

        $review = $request->session()->get(self::REVIEWS, [])[$key] ?? null;
        abort_unless(($review['actor'] ?? null) === (string) $request->user()->getRawOriginal('id')
            && $review['pool'] === $pool, 409, 'Preview this shelf count again before confirming.');

        return [...$review['command'], 'idempotency_key' => $key];
    }

    private function reviewError(Request $request, string $pool, ValidationException|HttpExceptionInterface $error)
    {
        $status = $error instanceof ValidationException ? 422 : $error->getStatusCode();
        if (! in_array($status, [409, 422], true)) {
            throw $error;
        }

        $problems = $error instanceof ValidationException ? array_merge(...array_values($error->errors())) : [$error->getMessage()];
        $draft = array_filter(Arr::only($request->post(), ['counted_qty', 'reason', 'evidence_ref']), 'is_scalar');

        return response()->view('equipment-shelf-counts.show', [
            ...$this->counts->detail($request->user(), $pool), 'problems' => $problems, 'draft' => $draft,
        ], $status);
    }
}
