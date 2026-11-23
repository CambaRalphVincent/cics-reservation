<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class EquipmentDecisionAccess
{
    public const RELEASE = 'equipment.release-assigned';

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
        $viewable = $this->viewablePools($actor);
        if ($viewable === null || ! $this->permissions->hasEquipmentReleasePermission($actor)) {
            return null;
        }

        return $this->scopes($actor, self::RELEASE)->whereIn('staff_scopes.resource_id', $viewable)
            ->select('staff_scopes.resource_id');
    }

    public function scope(User $actor, string $poolId, string $ability, bool $lock = false): ?object
    {
        $permitted = $ability === self::RELEASE
            ? $this->permissions->hasEquipmentReleasePermission($actor, $lock)
            : $this->permissions->hasRoomStaffPermission($actor, $ability, $lock);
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
