<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CurrentAdministrativeAccess
{
    /**
     * Menu links are calculated once per HTTP request. Endpoint and command
     * authorization always read current permissions and assignments independently.
     */
    public function staffSections(User $actor): array
    {
        $key = 'cics.staff_sections.'.$actor->getRawOriginal('id');
        $attributes = request()->attributes;
        if (! $attributes->has($key)) {
            $attributes->set($key, $this->navigationSections($actor));
        }

        return $attributes->get($key);
    }

    private function navigationSections(User $actor): array
    {
        if (! $actor->hasVerifiedEmail() || config('permission.teams') || config('permission.enable_wildcard_permission')
            || ! User::query()->whereKey($actor->getRawOriginal('id'))->whereNotNull('email_verified_at')->exists()) {
            return [];
        }

        $grants = $this->navigationGrants($actor);
        if ($grants === []) {
            return [];
        }

        $view = RoomDecisionAccess::VIEW;
        $byResource = [];
        if (isset($grants[$view]) || isset($grants[EquipmentDecisionAccess::OVERDUE])) {
            $scopes = DB::table('staff_scopes as s')->join('resources as r', 'r.id', '=', 's.resource_id')
                ->where('s.user_id', $actor->getRawOriginal('id'))->where('s.active', true)
                ->whereIn('s.capability', array_keys($grants))->get(['r.kind', 's.resource_id', 's.capability']);
            foreach ($scopes as $scope) {
                if (isset($grants[$scope->capability])) {
                    $byResource[$scope->kind][$scope->resource_id][] = $scope->capability;
                }
            }
        }

        // Every capability for a link must be granted and assigned on the SAME resource.
        $assigned = static function (string $kind, string ...$required) use ($byResource): bool {
            foreach ($byResource[$kind] ?? [] as $capabilities) {
                if (array_diff($required, $capabilities) === []) {
                    return true;
                }
            }

            return false;
        };
        $equipment = static fn (string ...$required): bool => $assigned('equipment', $view, ...$required);
        $shelf = $equipment(EquipmentDecisionAccess::RECONCILE);

        return array_filter([
            'Request review' => array_filter([
                'staff.room-decisions.index' => $assigned('room', $view) ? 'Room requests' : null,
                'staff.equipment-decisions.index' => $equipment() ? 'Equipment requests' : null,
                'eligibility.index' => isset($grants['eligibility.manage']) ? 'Eligibility reviews' : null,
            ]),
            'Pickups and returns' => array_filter([
                'staff.equipment-releases.index' => $equipment(EquipmentDecisionAccess::RELEASE) ? 'Equipment pickups' : null,
                'staff.equipment-returns.index' => $equipment(EquipmentDecisionAccess::RECEIVE) ? 'Equipment returns' : null,
                'staff.equipment-no-shows.index' => $equipment(EquipmentDecisionAccess::NO_SHOW) ? 'Missed pickups' : null,
                'staff.equipment-closures.index' => $equipment(EquipmentDecisionAccess::CLOSE) ? 'Loan closures' : null,
                'staff.equipment-overdue.index' => $assigned('equipment', EquipmentDecisionAccess::OVERDUE) ? 'Overdue equipment' : null,
                'staff.equipment-missing.index' => $equipment(EquipmentDecisionAccess::CONDITION) ? 'Missing equipment' : null,
                'staff.equipment-recoveries.index' => $equipment(EquipmentDecisionAccess::RECEIVE, EquipmentDecisionAccess::CONDITION) ? 'Recovered equipment' : null,
                'staff.equipment-repairs.index' => $equipment(EquipmentDecisionAccess::CONDITION, EquipmentDecisionAccess::RECONCILE) ? 'Damaged equipment' : null,
                'staff.equipment-receipt-corrections.index' => $equipment(EquipmentDecisionAccess::CORRECT) ? 'Receipt corrections' : null,
                'staff.equipment-shortages.index' => $shelf ? 'Equipment shortages' : null,
                'staff.equipment-shelf-counts.index' => $shelf ? 'Shelf counts' : null,
            ]),
            'Administration' => array_filter([
                'rooms.index' => isset($grants['resource.manage']) ? 'Rooms' : null,
                'affiliations.index' => isset($grants['affiliation.manage']) ? 'Affiliations' : null,
                'memberships.index' => isset($grants['membership.manage']) ? 'Memberships' : null,
            ]),
        ]);
    }

    private function navigationGrants(User $actor): array
    {
        $tables = config('permission.table_names');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key');
        $id = $actor->getRawOriginal('id');
        $morph = $actor->getMorphClass();

        $direct = DB::table($tables['model_has_permissions'].' as g')
            ->join($tables['permissions'].' as p', 'p.id', '=', 'g.'.$permissionKey)
            ->where('g.'.$modelKey, $id)->where('g.model_type', $morph)->where('p.guard_name', 'web')
            ->select('p.name', 'p.guard_name', 'g.model_type')->selectRaw('? as role_guard', ['web']);
        $viaRoles = DB::table($tables['model_has_roles'].' as g')
            ->join($tables['roles'].' as r', 'r.id', '=', 'g.'.$roleKey)
            ->join($tables['role_has_permissions'].' as rp', 'rp.'.$roleKey, '=', 'r.id')
            ->join($tables['permissions'].' as p', 'p.id', '=', 'rp.'.$permissionKey)
            ->where('g.'.$modelKey, $id)->where('g.model_type', $morph)
            ->where('p.guard_name', 'web')->where('r.guard_name', 'web')
            ->select('p.name', 'p.guard_name', 'g.model_type', 'r.guard_name as role_guard');

        // SQL collations can ignore case. Use the exact names, guards and morph
        // type when building the same read-only menu for SQLite and MySQL.
        return $direct->unionAll($viaRoles)->get()
            ->filter(fn (object $grant): bool => $grant->guard_name === 'web' && $grant->role_guard === 'web' && $grant->model_type === $morph)
            ->mapWithKeys(fn (object $grant): array => [$grant->name => true])->all();
    }

    public function allows(User $actor, string $ability, bool $lock = false): bool
    {
        if (! in_array($ability, ['eligibility.manage', 'affiliation.manage', 'membership.manage', 'resource.manage'], true)) {
            return false;
        }

        return $this->hasCurrentPermission($actor, $ability, $lock);
    }

    // Staff callers must ALSO check the matching resource assignment.
    public function hasRoomStaffPermission(User $actor, string $ability, bool $lock = false): bool
    {
        if (! in_array($ability, [RoomDecisionAccess::VIEW, RoomDecisionAccess::DECIDE], true)) {
            return false;
        }

        return $this->hasCurrentPermission($actor, $ability, $lock);
    }

    public function hasEquipmentReleasePermission(User $actor, bool $lock = false): bool
    {
        return $this->hasEquipmentCustodyPermission($actor, EquipmentDecisionAccess::RELEASE, $lock);
    }

    public function hasEquipmentCustodyPermission(User $actor, string $ability, bool $lock = false): bool
    {
        if (! in_array($ability, [
            EquipmentDecisionAccess::RELEASE, EquipmentDecisionAccess::NO_SHOW, EquipmentDecisionAccess::RECEIVE,
            EquipmentDecisionAccess::CONDITION, EquipmentDecisionAccess::RECONCILE, EquipmentDecisionAccess::CORRECT, EquipmentDecisionAccess::CLOSE,
        ], true)) {
            return false;
        }

        return $this->hasCurrentPermission($actor, $ability, $lock);
    }

    public function canViewOverdueEquipment(User $actor): bool
    {
        return $this->hasCurrentPermission($actor, EquipmentDecisionAccess::OVERDUE, lock: false);
    }

    private function hasCurrentPermission(User $actor, string $ability, bool $lock): bool
    {
        // Mutations supply the already locked actor. Screens also reload identity.
        $actor = $lock ? $actor : User::query()->where('id', $actor->getRawOriginal('id'))->first();

        if ($actor === null || ! $actor->hasVerifiedEmail()
            || config('permission.teams') || config('permission.enable_wildcard_permission')) {
            return false;
        }

        $tables = config('permission.table_names');
        $permissionKey = config('permission.column_names.permission_pivot_key') ?: 'permission_id';
        $roleKey = config('permission.column_names.role_pivot_key') ?: 'role_id';
        $modelKey = config('permission.column_names.model_morph_key');
        $morph = $actor->getMorphClass();

        // Current locking reads bypass both loaded model relations and Spatie's cache.
        // Shared definition locks allow unrelated administrators to act concurrently.
        $permission = $this->read(DB::table($tables['permissions'])
            ->where('name', $ability)->where('guard_name', 'web'), $lock)
            ->first(['id', 'name', 'guard_name']);

        // MySQL's normal collation is case-insensitive; authority names are exact.
        if ($permission === null || $permission->name !== $ability || $permission->guard_name !== 'web') {
            return false;
        }

        $direct = $this->read(DB::table($tables['model_has_permissions'])
            ->where($modelKey, $actor->getRawOriginal('id'))->where('model_type', $morph)
            ->where($permissionKey, $permission->id), $lock)->get(['model_type']);

        if ($direct->contains(fn (object $grant): bool => $grant->model_type === $morph)) {
            return true;
        }

        $roleIds = $this->read(DB::table($tables['model_has_roles'])
            ->where($modelKey, $actor->getRawOriginal('id'))->where('model_type', $morph)
            ->orderBy($roleKey), $lock)->get([$roleKey, 'model_type'])
            ->filter(fn (object $grant): bool => $grant->model_type === $morph)
            ->pluck($roleKey)->all();

        if ($roleIds === []) {
            return false;
        }

        $webRoleIds = $this->read(DB::table($tables['roles'])->whereIn('id', $roleIds)
            ->where('guard_name', 'web')->orderBy('id'), $lock)->get(['id', 'guard_name'])
            ->filter(fn (object $role): bool => $role->guard_name === 'web')->pluck('id')->all();

        if ($webRoleIds === []) {
            return false;
        }

        return $this->read(DB::table($tables['role_has_permissions'])
            ->whereIn($roleKey, $webRoleIds)->where($permissionKey, $permission->id)
            ->orderBy($roleKey), $lock)->get([$roleKey])->isNotEmpty();
    }

    private function read(Builder $query, bool $lock): Builder
    {
        // Assignment writers must lock the affected user first; role definitions stay fixed.
        return $lock ? $query->sharedLock() : $query;
    }
}
