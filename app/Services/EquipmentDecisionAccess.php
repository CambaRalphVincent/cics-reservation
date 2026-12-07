<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class EquipmentDecisionAccess
{
    public const RELEASE = 'equipment.release-assigned';

    public const NO_SHOW = 'equipment.no-show-assigned';

    public const RECEIVE = 'equipment.receive-assigned';

    public const CONDITION = 'equipment.condition-assigned';

    public const RECONCILE = 'equipment.reconcile-assigned';

    public const CORRECT = 'equipment.correct-assigned';

    public const CLOSE = 'equipment.close-assigned';

    public const OVERDUE = 'overdue.view-assigned';

    public function __construct(private CurrentAdministrativeAccess $permissions) {}

    // A null query means there is no current private-detail permission.
    public function viewablePools(User $actor): ?Builder
    {
        if (! $this->permissions->hasRoomStaffPermission($actor, RoomDecisionAccess::VIEW)) {
            return null;
        }

        return $this->scopes($actor, RoomDecisionAccess::VIEW)->select('staff_scopes.resource_id');
    }

    public function canOpenQueue(User $actor): bool
    {
        return $this->viewablePools($actor)?->exists() ?? false;
    }

    public function releasablePools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::RELEASE);
    }

    public function assignedPickupOccurrences(User $actor, Builder $pools): Builder
    {
        return DB::table('reservation_occurrences as o')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->join('resources as pool', 'pool.id', '=', 'g.resource_id')
            ->leftJoin('equipment_loans as loan', 'loan.occurrence_id', '=', 'o.id')
            ->leftJoin('equipment_no_shows as missed', 'missed.occurrence_id', '=', 'o.id')
            ->whereIn('g.resource_id', $pools)->where('g.requester_id', '<>', $actor->getRawOriginal('id'))
            ->where('g.decision_state', 'approved')->where('o.state', 'approved')
            ->whereNotExists(fn (Builder $other) => $other->select('id')->from('reservation_occurrences as other')
                ->whereColumn('other.group_id', 'o.group_id')->whereColumn('other.id', '<>', 'o.id'))
            ->select('o.id as id', 'o.starts_at', 'o.ends_at', 'g.public_reference', 'g.requested_qty', 'pool.label');
    }

    public function pickupQueue(User $actor, Builder $pools, string $window, CarbonImmutable $now): Builder
    {
        $query = $this->assignedPickupOccurrences($actor, $pools)
            ->whereNull('loan.id')->whereNull('missed.occurrence_id');
        $stamp = RoomBookingPolicy::stamp($now);
        if ($window === 'all') {
            return $query->where('o.ends_at', '>', $stamp);
        }

        // A pickup closes at the earliest of grace expiry, scheduled return, or that day's desk close.
        $rules = EquipmentBookingPolicy::rules();
        $local = $now->setTimezone($rules['timezone']);
        $deskClose = $local->setTimeFromTimeString($rules['handoff_close']);
        $closedDaysEnd = RoomBookingPolicy::stamp($local->lt($deskClose) ? $local->startOfDay() : $local->addDay()->startOfDay());
        $graceBoundary = RoomBookingPolicy::stamp($now->subMinutes(EquipmentBookingPolicy::PICKUP_GRACE_MINUTES));
        $closed = static fn (Builder $period) => $period->where('o.starts_at', '<=', $graceBoundary)
            ->orWhere('o.ends_at', '<=', $stamp)->orWhere('o.starts_at', '<', $closedDaysEnd);
        if ($window === 'closed') {
            return $query->where($closed);
        }

        if (! $local->isWeekday() || $local->format('H:i') < $rules['handoff_open'] || $local->gte($deskClose)) {
            return $query->whereRaw('1 = 0');
        }

        // A later exception replaces its predecessor only within the same applicable term and pool.
        $calendar = static fn (string $alias) => DB::table("calendar_exceptions as {$alias}")->select("{$alias}.id")
            ->whereColumn("{$alias}.term_id", 'g.term_id')
            ->where(fn (Builder $scope) => $scope->whereNull("{$alias}.resource_id")->orWhereColumn("{$alias}.resource_id", 'g.resource_id'));
        $closures = $calendar('closure')->whereIn('closure.kind', ['holiday', 'closure'])
            ->where('closure.starts_at', '<=', $stamp)->where('closure.ends_at', '>', $stamp)
            ->whereNotExists($calendar('replacement')->whereColumn('replacement.supersedes_id', 'closure.id'));

        return $query->where('o.starts_at', '<=', $stamp)->whereNot($closed)->whereNotExists($closures);
    }

    public function noShowPools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::NO_SHOW);
    }

    public function receivablePools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::RECEIVE);
    }

    public function conditionPools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::CONDITION, self::RECONCILE);
    }

    public function missingPools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::CONDITION);
    }

    public function recoverablePools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::RECEIVE, self::CONDITION);
    }

    public function correctablePools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::CORRECT);
    }

    public function closablePools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::CLOSE);
    }

    public function shortagePools(User $actor): ?Builder
    {
        return $this->custodyPools($actor, self::RECONCILE);
    }

    public function overduePools(User $actor): ?Builder
    {
        if (! $this->permissions->canViewOverdueEquipment($actor)) {
            return null;
        }

        return $this->scopes($actor, self::OVERDUE)->select('staff_scopes.resource_id');
    }

    private function custodyPools(User $actor, string $ability, ?string $alsoRequired = null): ?Builder
    {
        $viewable = $this->viewablePools($actor);
        if ($viewable === null || ! $this->permissions->hasEquipmentCustodyPermission($actor, $ability)) {
            return null;
        }

        $pools = $this->scopes($actor, $ability)->whereIn('staff_scopes.resource_id', $viewable)
            ->select('staff_scopes.resource_id');
        if ($alsoRequired === null) {
            return $pools;
        }
        if (! $this->permissions->hasEquipmentCustodyPermission($actor, $alsoRequired)) {
            return null;
        }

        return $pools->whereIn('staff_scopes.resource_id', $this->scopes($actor, $alsoRequired)->select('staff_scopes.resource_id'));
    }

    public function scope(User $actor, string $poolId, string $ability, bool $lock = false): ?object
    {
        $permitted = match ($ability) {
            self::RELEASE, self::NO_SHOW, self::RECEIVE, self::CONDITION, self::RECONCILE, self::CORRECT, self::CLOSE => $this->permissions->hasEquipmentCustodyPermission($actor, $ability, $lock),
            default => $this->permissions->hasRoomStaffPermission($actor, $ability, $lock),
        };
        if (! $permitted) {
            return null;
        }

        $query = $this->scopes($actor, $ability)->where('staff_scopes.resource_id', $poolId);

        // The command caller already holds the actor and pool locks.
        return ($lock ? $query->sharedLock() : $query)->first(['staff_scopes.revision', 'resources.version as resource_version']);
    }

    private function scopes(User $actor, string $ability): Builder
    {
        return DB::table('staff_scopes')
            ->join('resources', 'resources.id', '=', 'staff_scopes.resource_id')
            ->where('resources.kind', 'equipment')
            ->where('staff_scopes.user_id', $actor->getRawOriginal('id'))
            ->where('staff_scopes.capability', $ability)
            ->where('staff_scopes.active', true);
    }
}
