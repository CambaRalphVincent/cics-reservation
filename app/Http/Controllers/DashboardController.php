<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CurrentAdministrativeAccess;
use App\Services\EligibilityAccess;
use App\Services\EquipmentDecisionAccess;
use App\Services\RoomBookingPolicy;
use App\Services\RoomDecisionAccess;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __invoke(Request $request, CurrentAdministrativeAccess $access, RoomDecisionAccess $rooms, EquipmentDecisionAccess $equipment, EligibilityAccess $eligibility): View
    {
        $actor = $request->user();
        $now = CarbonImmutable::now('UTC');
        $staffSections = $access->staffSections($actor);
        $links = array_merge(...array_values($staffSections));
        $queues = [];

        if (isset($links['staff.room-decisions.index']) && ($scope = $rooms->viewableRooms($actor)) !== null) {
            $queues['staff.room-decisions.index'] = RoomDecisionAccess::requestsInState($scope, 'pending', $now)->count();
        }
        if (isset($links['staff.equipment-decisions.index']) && ($scope = $equipment->viewablePools($actor)) !== null) {
            $queues['staff.equipment-decisions.index'] = RoomDecisionAccess::requestsInState($scope, 'pending', $now)->count();
        }
        if (isset($links['eligibility.index']) && $eligibility->allows($actor)) {
            $queues['eligibility.index'] = $eligibility->readyForReview($actor)->count();
        }
        if (isset($links['staff.equipment-releases.index']) && ($scope = $equipment->releasablePools($actor)) !== null) {
            $queues['staff.equipment-releases.index'] = $equipment->pickupQueue($actor, $scope, 'due', $now)->count();
        }

        $staffTools = array_map(static fn (array $section) => array_diff_key($section, $queues), $staffSections);
        $requestQueuesOnly = $queues !== [] && array_diff(array_keys($queues), [
            'staff.room-decisions.index', 'staff.equipment-decisions.index',
        ]) === [];

        return view('dashboard', [
            'actor' => $actor,
            'staffSections' => $staffSections,
            'staffTools' => array_filter($staffTools),
            'requestQueuesOnly' => $requestQueuesOnly,
            'queues' => $queues,
            'queueLabels' => $links,
            'queueFilters' => ['eligibility.index' => ['state' => 'ready'], 'staff.equipment-releases.index' => ['window' => 'due']],
            'upcoming' => $this->upcoming($actor, $now),
        ]);
    }

    private function upcoming(User $actor, CarbonImmutable $now): Collection
    {
        $stamp = RoomBookingPolicy::stamp($now);

        return DB::table('reservation_groups as g')
            ->join('reservation_occurrences as o', 'o.group_id', '=', 'g.id')
            ->join('resources as r', 'r.id', '=', 'g.resource_id')
            ->where('g.requester_id', $actor->getKey())
            ->whereIn('o.state', ['pending', 'approved'])
            ->where('o.ends_at', '>', $stamp)
            ->where(function (Builder $live) use ($stamp) {
                $live->where('g.decision_state', 'approved')
                    ->orWhere(fn (Builder $pending) => $pending->where('g.decision_state', 'pending')->where('g.fixed_expiry', '>', $stamp));
            })
            ->whereNotExists(fn (Builder $missed) => $missed->select('occurrence_id')->from('equipment_no_shows')
                ->whereColumn('occurrence_id', 'o.id'))
            ->whereNotExists(fn (Builder $closed) => $closed->select('occurrence_id')->from('equipment_loans')
                ->whereColumn('occurrence_id', 'o.id')->whereNotNull('closed_at'))
            ->orderBy('o.starts_at')->orderBy('o.id')->limit(3)
            ->get(['g.id', 'g.snapshots->resource_label as booked_label', 'r.label',
                'o.state', 'o.starts_at', 'o.ends_at']);
    }
}
