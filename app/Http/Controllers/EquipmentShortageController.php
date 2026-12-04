<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentPoolAvailability;
use App\Services\RoomBookingPolicy;
use App\Services\RoomDecisionAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class EquipmentShortageController extends ReservationFormController
{
    private const INTERVALS_PER_PAGE = 20;

    public function __invoke(Request $request, EquipmentDecisionAccess $access, EquipmentPoolAvailability $availability): View
    {
        $review = DB::transaction(function () use ($request, $access, $availability): array {
            $actor = User::query()->whereKey($request->user()->getRawOriginal('id'))->sharedLock()->first();
            abort_if($actor === null, 403);
            $assigned = $access->shortagePools($actor);
            abort_unless($assigned !== null && (clone $assigned)->exists(), 403);

            $validator = Validator::make($request->query(), [
                'resource_id' => ['bail', 'sometimes', 'required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
                'week_start' => ['bail', 'sometimes', 'required', 'string', 'date_format:Y-m-d'],
                'page' => ['bail', 'sometimes', 'required', 'regex:/\A[1-9][0-9]{0,18}\z/', 'integer', 'max:'.intdiv(PHP_INT_MAX, self::INTERVALS_PER_PAGE)],
            ]);
            abort_if($validator->fails(), 422, 'Choose a valid pool, week and page.');
            $filters = $validator->validated();

            $choices = DB::table('resources')->whereIn('id', $assigned)->orderBy('id');
            $pools = (clone $choices)->cursorPaginate(20, ['id', 'label'], 'cursor', $this->cursor($request))
                ->appends($validator->safe()->only(['resource_id', 'week_start']));
            $selectedId = $filters['resource_id'] ?? $pools->first()?->id;
            if ($selectedId !== null) {
                $choices->where('id', $selectedId);
            }
            $pool = $choices->sharedLock()->first(['id', 'label', 'retired_at', 'total_qty', 'unavailable_on_hand']);
            abort_if($pool === null || ($selectedId !== null && (string) $pool->id !== (string) $selectedId), 404);
            $poolId = (string) $pool->id;
            abort_if($access->scope($actor, $poolId, RoomDecisionAccess::VIEW, true) === null
                || $access->scope($actor, $poolId, EquipmentDecisionAccess::RECONCILE, true) === null, 404);

            $now = CarbonImmutable::now('Asia/Manila');
            $currentWeek = $now->startOfWeek(CarbonImmutable::MONDAY);
            $weekStart = isset($filters['week_start'])
                ? app(RoomBookingPolicy::class)->localDateTime($filters['week_start'], '00:00')->startOfWeek(CarbonImmutable::MONDAY)
                : $currentWeek;
            abort_if($weekStart < $currentWeek, 422, 'Choose the current Manila week or a future week.');
            $until = $weekStart->addWeek();
            if ($until->year > 9999) {
                // The first Manila midnight of year 10000 still fits in a four-digit UTC year.
                $until = $until->startOfYear();
            }
            $page = (int) ($filters['page'] ?? 1);
            $rows = $availability->shortages(
                $pool, RoomBookingPolicy::stamp(max($weekStart, $now)), RoomBookingPolicy::stamp($until), $now,
                ($page - 1) * self::INTERVALS_PER_PAGE, self::INTERVALS_PER_PAGE + 1
            );
            $intervals = new Paginator($rows, self::INTERVALS_PER_PAGE, $page, [
                'path' => route('staff.equipment-shortages.index'),
                'query' => ['resource_id' => $poolId, 'week_start' => $weekStart->toDateString(), 'cursor' => $pools->cursor()?->encode()],
            ]);
            $shortages = $intervals->items();

            return compact('pool', 'pools', 'currentWeek', 'weekStart', 'intervals', 'shortages');
        }, 3);

        return view('equipment-shortages.index', $review);
    }
}
