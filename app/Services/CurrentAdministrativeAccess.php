<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class CurrentAdministrativeAccess
{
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
