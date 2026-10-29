<?php

use App\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $user = User::query()->where('email', 'test@example.com')->firstOrFail();

    $this->assertAuthenticatedAs($user);
    $response->assertRedirect(route('dashboard', absolute: false));
    $this->assertSame('pending', $user->eligibility_state);
    $this->assertNull($user->email_verified_at);
    $this->assertNull($user->eligibility_confirmed_by);
    $this->assertNull($user->eligibility_confirmed_at);
    $this->assertSame('0', (string) $user->identity_revision);
    $this->assertSame('0', (string) $user->email_revision);
    $this->assertTrue($user->roles()->doesntExist());
    $this->assertTrue($user->permissions()->doesntExist());
});

test('registration cannot accept supplied privileges or identity confirmation', function () {
    $confirmer = User::factory()->create();
    $permission = Permission::create(['name' => 'eligibility.manage', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'administrator', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);

    $response = $this->post('/register', [
        'name' => 'New Requester',
        'email' => 'requester@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
        'roles' => [$role->name],
        'role_id' => $role->id,
        'permissions' => [$permission->name],
        'permission_id' => $permission->id,
        'eligibility_state' => 'confirmed',
        'eligibility_confirmed_by' => $confirmer->id,
        'eligibility_confirmed_at' => '2026-10-29 09:00:00',
        'email_verified_at' => '2026-10-29 09:00:00',
        'identity_revision' => 99,
        'email_revision' => 99,
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));
    $user = User::query()->where('email', 'requester@example.com')->firstOrFail();

    $this->assertAuthenticatedAs($user);
    $this->assertSame('pending', $user->eligibility_state);
    $this->assertNull($user->email_verified_at);
    $this->assertNull($user->eligibility_confirmed_by);
    $this->assertNull($user->eligibility_confirmed_at);
    $this->assertSame('0', (string) $user->identity_revision);
    $this->assertSame('0', (string) $user->email_revision);
    $this->assertTrue($user->roles()->doesntExist());
    $this->assertTrue($user->permissions()->doesntExist());
    $this->assertFalse($user->can($permission->name));
});
