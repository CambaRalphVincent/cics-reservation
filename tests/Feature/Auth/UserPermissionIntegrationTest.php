<?php

use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Exceptions\GuardDoesNotMatch;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

test('a new user has no implicit roles or permissions', function () {
    $permission = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    Role::create(['name' => 'integration-reader', 'guard_name' => 'web'])
        ->givePermissionTo($permission);
    $user = User::factory()->create();

    expect($user->roles)->toBeEmpty()
        ->and($user->permissions)->toBeEmpty()
        ->and($user->getAllPermissions())->toBeEmpty()
        ->and($user->can('integration.read'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('integration.unknown'))->toBeFalse();

    $this->assertDatabaseCount('model_has_roles', 0);
    $this->assertDatabaseCount('model_has_permissions', 0);
});

test('a direct web permission authorizes only its assigned user and ability', function () {
    $permission = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    Permission::create(['name' => 'integration.write', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $user->givePermissionTo($permission);

    $this->actingAs($user);

    expect($user->can('integration.read'))->toBeTrue()
        ->and(Gate::allows('integration.read'))->toBeTrue()
        ->and($user->can('integration.write'))->toBeFalse()
        ->and(Gate::allows('integration.unknown'))->toBeFalse();

    $this->actingAs($other);

    expect($other->can('integration.read'))->toBeFalse()
        ->and(Gate::allows('integration.read'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('integration.read'))->toBeTrue();
});

test('a web role supplies only its assigned permissions', function () {
    $permission = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    Permission::create(['name' => 'integration.write', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'integration-reader', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $user->assignRole($role);

    expect($user->fresh()->hasRole('integration-reader'))->toBeTrue()
        ->and($user->permissions)->toBeEmpty()
        ->and($user->can('integration.read'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('integration.read'))->toBeTrue()
        ->and($user->can('integration.write'))->toBeFalse()
        ->and($user->can('integration.unknown'))->toBeFalse()
        ->and($other->can('integration.read'))->toBeFalse();
});

test('a mixed role assignment rejects another guard without changing existing roles', function () {
    $user = User::factory()->create();
    $existing = Role::create(['name' => 'integration-existing', 'guard_name' => 'web']);
    $valid = Role::create(['name' => 'integration-reader', 'guard_name' => 'web']);
    $invalid = Role::create(['name' => 'integration-reader', 'guard_name' => 'integration-other']);
    $user->assignRole($existing);

    expect(fn () => $user->assignRole($valid, $invalid))->toThrow(GuardDoesNotMatch::class);

    expect($user->fresh()->roles->modelKeys())->toBe([$existing->getKey()]);
    $this->assertDatabaseCount('model_has_roles', 1);
});

test('mixed permission assignments reject another guard without changing user or role grants', function () {
    $user = User::factory()->create();
    $role = Role::create(['name' => 'integration-reader', 'guard_name' => 'web']);
    $existing = Permission::create(['name' => 'integration.keep', 'guard_name' => 'web']);
    $valid = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    $invalid = Permission::create(['name' => 'integration.read', 'guard_name' => 'integration-other']);
    $user->givePermissionTo($existing);
    $role->givePermissionTo($existing);

    expect(fn () => $user->givePermissionTo($valid, $invalid))->toThrow(GuardDoesNotMatch::class);
    expect(fn () => $role->givePermissionTo($valid, $invalid))->toThrow(GuardDoesNotMatch::class);

    expect($user->fresh()->permissions->modelKeys())->toBe([$existing->getKey()])
        ->and($role->fresh()->permissions->modelKeys())->toBe([$existing->getKey()])
        ->and($user->can('integration.keep'))->toBeTrue()
        ->and($user->can('integration.read'))->toBeFalse();
    $this->assertDatabaseCount('model_has_permissions', 1);
    $this->assertDatabaseCount('role_has_permissions', 1);
});

test('revoking a direct permission denies a refreshed reader and preserves unrelated grants', function () {
    $read = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    $write = Permission::create(['name' => 'integration.write', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $user->givePermissionTo($read, $write);
    $other->givePermissionTo($read);
    $user->load('roles', 'permissions');

    expect($user->can('integration.read'))->toBeTrue();

    $user->fresh()->revokePermissionTo($read);
    $user->refresh();

    expect($user->can('integration.read'))->toBeFalse()
        ->and(Gate::forUser($user->fresh())->allows('integration.read'))->toBeFalse()
        ->and($user->can('integration.write'))->toBeTrue()
        ->and($other->fresh()->can('integration.read'))->toBeTrue();
});

test('removing a role denies a refreshed reader without revoking other grants', function () {
    $read = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    $write = Permission::create(['name' => 'integration.write', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'integration-reader', 'guard_name' => 'web']);
    $role->givePermissionTo($read);
    $user = User::factory()->create();
    $other = User::factory()->create();
    $user->assignRole($role);
    $other->assignRole($role);
    $user->givePermissionTo($write);
    $user->load('roles.permissions', 'permissions');

    expect($user->can('integration.read'))->toBeTrue();

    $user->fresh()->removeRole($role);
    $user->refresh();

    expect($user->hasRole('integration-reader'))->toBeFalse()
        ->and($user->can('integration.read'))->toBeFalse()
        ->and(Gate::forUser($user->fresh())->allows('integration.read'))->toBeFalse()
        ->and($user->can('integration.write'))->toBeTrue()
        ->and($other->fresh()->can('integration.read'))->toBeTrue();
});

test('revoking a role permission denies refreshed users while preserving other authority', function () {
    $read = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    $write = Permission::create(['name' => 'integration.write', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'integration-reader', 'guard_name' => 'web']);
    $role->givePermissionTo($read, $write);
    $user = User::factory()->create();
    $directUser = User::factory()->create();
    $user->assignRole($role);
    $directUser->givePermissionTo($read);
    $user->load('roles.permissions', 'permissions');

    expect($user->can('integration.read'))->toBeTrue();

    $role->fresh()->revokePermissionTo($read);
    // A previously loaded model is not a substitute for current authorization state.
    $user->refresh();

    expect($user->hasRole('integration-reader'))->toBeTrue()
        ->and($user->can('integration.read'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('integration.read'))->toBeFalse()
        ->and($user->can('integration.write'))->toBeTrue()
        ->and($directUser->fresh()->can('integration.read'))->toBeTrue();
});

test('an admin-named role has no implicit permission bypass', function () {
    $permission = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    Permission::create(['name' => 'integration.write', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'admin', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->assignRole($role);

    expect($user->hasRole('admin'))->toBeTrue()
        ->and($user->can('integration.read'))->toBeFalse()
        ->and(Gate::forUser($user)->allows('integration.unknown'))->toBeFalse();

    $role->givePermissionTo($permission);
    $user->refresh();

    expect($user->can('integration.read'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('integration.write'))->toBeFalse();
});

test('a granted permission does not bypass a distinct synthetic gate action', function () {
    $permission = Permission::create(['name' => 'integration.read', 'guard_name' => 'web']);
    $user = User::factory()->create();
    $user->givePermissionTo($permission);
    $actionWasChecked = false;

    // This fixture qualifies Gate composition, not a resource policy or scope rule.
    Gate::define('integrationScopedRead', function (User $actor) use (&$actionWasChecked): bool {
        $actionWasChecked = $actor->hasPermissionTo('integration.read');

        return false;
    });

    expect($user->can('integration.read'))->toBeTrue()
        ->and(Gate::forUser($user)->allows('integrationScopedRead'))->toBeFalse()
        ->and($actionWasChecked)->toBeTrue();
});
