<?php

namespace App\Services;

use App\Models\User;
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
