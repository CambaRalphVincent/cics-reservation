<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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

    public static function requestsInState(Builder $resources, string $state, CarbonImmutable $now, string $search = ''): Builder
    {
        $query = DB::table('reservation_groups')->whereIn('resource_id', $resources);
        $stamp = RoomBookingPolicy::stamp($now);
        if ($state === 'expired') {
            $query->where(fn ($q) => $q->where('decision_state', 'expired')
                ->orWhere(fn ($q) => $q->where('decision_state', 'pending')->where('fixed_expiry', '<=', $stamp)));
        } elseif ($state !== 'all') {
            $query->where('decision_state', $state);
            if ($state === 'pending') {
                $query->where('fixed_expiry', '>', $stamp);
            }
        }

        if (Str::isUuid($search)) {
            $query->where('public_reference', strtolower($search));
        } elseif ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $grammar = $query->getGrammar();
            $resource = $grammar->wrap('snapshots->resource_label');
            $requester = $grammar->wrap('snapshots->requester_name');
            $query->whereRaw("(LOWER($resource) LIKE LOWER(?) ESCAPE '!' OR LOWER($requester) LIKE LOWER(?) ESCAPE '!')",
                [$pattern, $pattern]);
        }

        return $query;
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
