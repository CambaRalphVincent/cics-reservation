<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RoomDecisionAccess
{
    public const VIEW = 'reservation.view-assigned';

    public const DECIDE = 'reservation.decide-assigned';

    public function __construct(private CurrentAdministrativeAccess $permissions) {}

    // A null query means there is no current private-detail permission.
    public function viewableRooms(User $actor): ?Builder
    {
        if (! $this->permissions->hasRoomStaffPermission($actor, self::VIEW)) {
            return null;
        }

        return $this->scopes($actor, self::VIEW)->select('staff_scopes.resource_id');
    }

    public function canOpenQueue(User $actor): bool
    {
        return $this->viewableRooms($actor)?->exists() ?? false;
    }

    public function scope(User $actor, string $roomId, string $ability, bool $lock = false): ?object
    {
        if (! $this->permissions->hasRoomStaffPermission($actor, $ability, $lock)) {
            return null;
        }

        $query = $this->scopes($actor, $ability)->where('staff_scopes.resource_id', $roomId);

        // The command caller already holds the actor and room locks.
        return ($lock ? $query->sharedLock() : $query)->first(['staff_scopes.revision']);
    }

    private function scopes(User $actor, string $ability): Builder
    {
        return DB::table('staff_scopes')
            ->join('resources', 'resources.id', '=', 'staff_scopes.resource_id')
            ->where('resources.kind', 'room')
            ->where('staff_scopes.user_id', $actor->getRawOriginal('id'))
            ->where('staff_scopes.capability', $ability)
            ->where('staff_scopes.active', true);
    }
}
