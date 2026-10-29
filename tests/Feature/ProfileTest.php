<?php

use App\Models\User;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response
        ->assertOk()
        ->assertSeeText('Self-service account deletion is unavailable.')
        ->assertDontSee('name="_method" value="delete"', false)
        ->assertDontSee('confirm-user-deletion', false);
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('self-service deletion is denied without changing the account or session', function (array $payload) {
    $user = User::factory()->create([
        'identity_revision' => 4,
        'email_revision' => 2,
    ]);
    $rolePermission = Permission::create(['name' => 'eligibility.manage', 'guard_name' => 'web']);
    $directPermission = Permission::create(['name' => 'resource.manage', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'profile.fixture', 'guard_name' => 'web']);
    $role->givePermissionTo($rolePermission);
    $user->assignRole($role);
    $user->givePermissionTo($directPermission);
    $this->assertTrue($user->can($rolePermission->name));
    $this->assertTrue($user->can($directPermission->name));

    $before = $user->fresh()->getRawOriginal();
    $token = Str::random(40);

    $response = $this
        ->actingAs($user)
        ->withSession(['_token' => $token, 'ad07_marker' => 'preserved'])
        ->delete('/profile', $payload);

    $response
        ->assertForbidden()
        ->assertSessionHasNoErrors()
        ->assertSessionHas('_token', $token)
        ->assertSessionHas('ad07_marker', 'preserved');

    $this->assertAuthenticatedAs($user);
    $stored = $user->fresh();
    $this->assertNotNull($stored);
    $this->assertSame($before, $stored->getRawOriginal());
    $this->assertSame([$role->id], $stored->roles()->get()->modelKeys());
    $this->assertSame([$directPermission->id], $stored->permissions()->get()->modelKeys());
    $this->assertTrue($stored->can($rolePermission->name));
    $this->assertTrue($stored->can($directPermission->name));
})->with([
    'correct password' => [['password' => 'password']],
    'wrong password' => [['password' => 'wrong-password']],
    'missing password' => [[]],
]);

test('a referenced confirmer cannot delete their account or lose the confirmation record', function () {
    $confirmer = User::factory()->create();
    $requester = User::factory()->create([
        'eligibility_state' => 'confirmed',
        'eligibility_confirmed_by' => $confirmer->id,
        'eligibility_confirmed_at' => '2026-10-10 09:00:00.123456',
        'identity_revision' => 3,
        'email_revision' => 1,
    ]);
    $confirmerBefore = $confirmer->fresh()->getRawOriginal();
    $requesterBefore = $requester->fresh()->getRawOriginal();

    $response = $this
        ->actingAs($confirmer)
        ->delete('/profile', [
            'password' => 'password',
        ]);

    $response
        ->assertForbidden()
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($confirmer);
    $storedConfirmer = $confirmer->fresh();
    $storedRequester = $requester->fresh();
    $this->assertNotNull($storedConfirmer);
    $this->assertNotNull($storedRequester);
    $this->assertSame($confirmerBefore, $storedConfirmer->getRawOriginal());
    $this->assertSame($requesterBefore, $storedRequester->getRawOriginal());
});

test('a guest cannot delete an account', function () {
    $user = User::factory()->create();
    $before = $user->fresh()->getRawOriginal();

    $this->delete('/profile', ['password' => 'password'])
        ->assertRedirect(route('login'));

    $this->assertGuest();
    $stored = $user->fresh();
    $this->assertNotNull($stored);
    $this->assertSame($before, $stored->getRawOriginal());
});
