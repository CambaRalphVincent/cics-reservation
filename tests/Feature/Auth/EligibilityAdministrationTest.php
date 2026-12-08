<?php

use App\Models\User;
use App\Services\IdentityService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    Notification::fake();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function c01EligibilityActor(bool $viaRole = false): User
{
    $actor = User::factory()->create();
    $permission = Permission::findOrCreate('eligibility.manage', 'web');
    if ($viaRole) {
        $role = Role::create(['name' => 'eligibility-reviewer', 'guard_name' => 'web']);
        $role->givePermissionTo($permission);
        $actor->assignRole($role);
    } else {
        $actor->givePermissionTo($permission);
    }

    return $actor;
}

function c01EligibilityInput(array $overrides = []): array
{
    return array_replace([
        'decision' => 'confirm', 'expected_identity_revision' => '0',
        'reason' => 'Reviewed synthetic faculty roster DEMO-01.',
        'idempotency_key' => (string) Str::uuid(),
    ], $overrides);
}

function c01EligibilityCommand(User $actor, User $target, array $input): array
{
    return app(IdentityService::class)->decideEligibility(
        $actor, (string) $target->id, $input['decision'], $input['expected_identity_revision'],
        $input['reason'], $input['idempotency_key'],
    );
}

function c01EligibilityStoredState(User $target): array
{
    return [
        'identity' => $target->fresh()->getRawOriginal(),
        'audit' => DB::table('audit_events')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
        'receipts' => DB::table('command_receipts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
    ];
}

test('eligibility administration requires authentication on reads and writes', function () {
    $target = User::factory()->create();
    $before = c01EligibilityStoredState($target);
    $this->get(route('eligibility.index'))->assertRedirect(route('login'));
    $this->get(route('eligibility.show', $target))->assertRedirect(route('login'));
    $this->post(route('eligibility.update', $target), c01EligibilityInput())->assertRedirect(route('login'));
    $this->assertSame($before, c01EligibilityStoredState($target));
});

test('an unverified administrator cannot read or submit eligibility decisions', function () {
    $actor = c01EligibilityActor();
    $actor->forceFill(['email_verified_at' => null])->save();
    $target = User::factory()->create();
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->get(route('eligibility.index'))->assertRedirect(route('verification.notice'));
    $this->get(route('eligibility.show', $target))->assertRedirect(route('verification.notice'));
    $this->post(route('eligibility.update', $target), c01EligibilityInput())->assertRedirect(route('verification.notice'));
    $this->assertSame($before, c01EligibilityStoredState($target));
});

test('an administrator title and global read grants do not grant eligibility administration', function () {
    $actor = User::factory()->create();
    $actor->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
    $actor->givePermissionTo(Permission::create(['name' => 'audit.view-college', 'guard_name' => 'web']));
    $target = User::factory()->create(['email' => 'private-target@example.test']);
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->get(route('eligibility.index'))->assertForbidden()->assertDontSee($target->email);
    $this->get(route('eligibility.index', ['state' => 'all', 'q' => 'private-target']))
        ->assertForbidden()->assertDontSee($target->email);
    $this->get(route('eligibility.show', $target))->assertForbidden()->assertDontSee($target->email);
    $this->post(route('eligibility.update', $target), c01EligibilityInput())->assertForbidden();
    $this->get(route('eligibility.show', ['user' => '999999999']))->assertForbidden();
    $this->post(route('eligibility.update', ['user' => '999999999']), c01EligibilityInput())->assertForbidden();
    $this->assertSame($before, c01EligibilityStoredState($target));
});

test('wrong guard noncanonical permission and wrong model grants cannot authorize decisions', function (string $fixture) {
    $actor = User::factory()->create();
    $target = User::factory()->create();
    $permission = Permission::create([
        'name' => $fixture === 'permission case' ? 'Eligibility.Manage' : 'eligibility.manage',
        'guard_name' => match ($fixture) {
            'wrong guard' => 'api', 'guard case' => 'WEB', default => 'web',
        },
    ]);
    if ($fixture === 'role guard') {
        $role = Role::create(['name' => 'other-guard-reviewer', 'guard_name' => 'api']);
        DB::table('role_has_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
        DB::table('model_has_roles')->insert(['role_id' => $role->id, 'model_id' => $actor->id, 'model_type' => $actor->getMorphClass()]);
    } else {
        // Raw fixtures exercise checks that package assignment APIs would reject earlier.
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission->id, 'model_id' => $actor->id,
            'model_type' => $fixture === 'model case' ? strtolower($actor->getMorphClass()) : $actor->getMorphClass(),
        ]);
    }
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->post(route('eligibility.update', $target), c01EligibilityInput())->assertForbidden();
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with(['wrong guard', 'guard case', 'permission case', 'model case', 'role guard']);

test('an independent administrator changes only eligibility and records actor subject reason and receipt', function (string $state, string $decision) {
    $actor = c01EligibilityActor();
    $priorConfirmer = User::factory()->create();
    $target = User::factory()->unverified()->create([
        'eligibility_state' => $state, 'identity_revision' => 7, 'email_revision' => 2,
        'eligibility_confirmed_by' => $state === 'confirmed' ? $priorConfirmer->id : null,
        'eligibility_confirmed_at' => $state === 'confirmed' ? '2026-10-30 08:00:00.123456' : null,
    ]);
    $before = $target->fresh()->getRawOriginal();
    $actorBefore = $actor->fresh()->getRawOriginal();
    $input = c01EligibilityInput(['decision' => $decision, 'expected_identity_revision' => '7', 'reason' => '  Synthetic decision DEMO-02.  ']);
    $this->actingAs($actor)->post(route('eligibility.update', $target), $input)
        ->assertSessionHasNoErrors()->assertRedirect(route('eligibility.show', $target))
        ->assertSessionHas('status', 'eligibility-recorded');
    $stored = $target->fresh();
    $expectedState = $decision === 'confirm' ? 'confirmed' : 'withdrawn';
    $this->assertSame($expectedState, $stored->eligibility_state);
    $this->assertSame('8', (string) $stored->identity_revision);
    foreach (['name', 'email', 'email_verified_at', 'password', 'remember_token', 'email_revision'] as $field) {
        $this->assertSame($before[$field], $stored->getRawOriginal($field), $field);
    }
    $this->assertSame($actorBefore, $actor->fresh()->getRawOriginal());
    if ($decision === 'confirm') {
        $this->assertSame((string) $actor->id, (string) $stored->eligibility_confirmed_by);
        $this->assertNotNull($stored->eligibility_confirmed_at);
    } else {
        $this->assertNull($stored->eligibility_confirmed_by);
        $this->assertNull($stored->eligibility_confirmed_at);
    }
    $event = DB::table('audit_events')->sole();
    $this->assertSame((string) $actor->id, (string) $event->actor_id);
    $this->assertSame('user', $event->subject_type);
    $this->assertSame((string) $target->id, (string) $event->subject_id);
    $this->assertSame('user.eligibility_'.$expectedState, $event->event_type);
    $this->assertSame('Synthetic decision DEMO-02.', $event->reason);
    $eventBefore = json_decode($event->before, true, flags: JSON_THROW_ON_ERROR);
    $eventAfter = json_decode($event->after, true, flags: JSON_THROW_ON_ERROR);
    $this->assertSame($state, $eventBefore['eligibility_state']);
    $this->assertSame($expectedState, $eventAfter['eligibility_state']);
    $this->assertSame('8', $eventAfter['identity_revision']);
    $receipt = DB::table('command_receipts')->sole();
    $result = json_decode($receipt->result, true, flags: JSON_THROW_ON_ERROR);
    $this->assertSame((string) $actor->id, (string) $receipt->actor_id);
    $this->assertSame($input['idempotency_key'], $receipt->idempotency_key);
    $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $receipt->payload_hash);
    $this->assertSame((string) $target->id, $result['target_id']);
    $this->assertSame($expectedState, $result['eligibility_state']);
    $this->assertSame('8', $result['identity_revision']);
    $this->assertSame($event->event_key, $result['event_key']);
    foreach (['password', 'remember_token', 'verification_url', 'signature', 'roles'] as $field) {
        $this->assertArrayNotHasKey($field, $eventBefore);
        $this->assertArrayNotHasKey($field, $eventAfter);
    }
    foreach (['name', 'email', 'reason', 'password', 'verification_url'] as $field) {
        $this->assertArrayNotHasKey($field, $result);
    }
    Notification::assertNothingSent();
})->with([
    'pending confirmation' => ['pending', 'confirm'], 'withdrawn confirmation' => ['withdrawn', 'confirm'],
    'pending withdrawal' => ['pending', 'withdraw'], 'confirmed withdrawal' => ['confirmed', 'withdraw'],
]);

test('a current web role authorizes a withdrawn administrator without requiring requester affiliation', function () {
    $actor = c01EligibilityActor(viaRole: true);
    $actor->forceFill(['eligibility_state' => 'withdrawn'])->save();
    $target = User::factory()->unverified()->create();
    $this->actingAs($actor)->post(route('eligibility.update', $target), c01EligibilityInput())
        ->assertSessionHasNoErrors()->assertRedirect(route('eligibility.show', $target));
    $this->assertSame('confirmed', $target->fresh()->eligibility_state);
    $this->assertFalse($target->fresh()->hasVerifiedEmail());
    $this->assertSame('withdrawn', $actor->fresh()->eligibility_state);
    $this->assertDatabaseCount('user_affiliations', 0);
});

test('an administrator cannot confirm or withdraw their own eligibility', function (string $decision) {
    $actor = c01EligibilityActor();
    $before = c01EligibilityStoredState($actor);
    $this->actingAs($actor)->post(route('eligibility.update', $actor), c01EligibilityInput(['decision' => $decision]))->assertForbidden();
    $this->assertSame($before, c01EligibilityStoredState($actor));
})->with(['confirm', 'withdraw']);

test('a new key cannot replace same-state confirmation provenance or repeat withdrawal', function (string $decision) {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    c01EligibilityCommand($actor, $target, c01EligibilityInput(['decision' => $decision]));
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->post(route('eligibility.update', $target), c01EligibilityInput([
        'decision' => $decision, 'expected_identity_revision' => '1',
    ]))->assertConflict();
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with(['confirm', 'withdraw']);

test('revoked authority denies warmed readers and both new commands and completed retries', function (string $grant, bool $replay) {
    $actor = c01EligibilityActor(viaRole: $grant !== 'direct');
    $target = User::factory()->create();
    $input = c01EligibilityInput();
    $actor->load('roles.permissions', 'permissions');
    $this->assertTrue($actor->can('eligibility.manage'));
    if ($replay) {
        c01EligibilityCommand($actor, $target, $input);
    }
    // Completed fixture revocations deliberately leave loaded relations and package caches warm.
    // Physical overlapping transactions are qualified in the separate transaction suite.
    match ($grant) {
        'direct' => DB::table('model_has_permissions')->where('model_id', $actor->id)->delete(),
        'role' => DB::table('model_has_roles')->where('model_id', $actor->id)->delete(),
        'role permission' => DB::table('role_has_permissions')->where('role_id', $actor->roles->sole()->id)->delete(),
    };
    $this->assertTrue($actor->can('eligibility.manage'));
    $before = c01EligibilityStoredState($target);
    try {
        c01EligibilityCommand($actor, $target, $input);
        $this->fail('The command trusted a revoked grant retained in the actor or permission cache.');
    } catch (HttpException $exception) {
        $this->assertSame(403, $exception->getStatusCode());
    }
    $this->assertSame($before, c01EligibilityStoredState($target));
    $this->actingAs($actor)->get(route('eligibility.index'))->assertForbidden();
    $this->get(route('eligibility.show', $target))->assertForbidden();
    $this->post(route('eligibility.update', $target), $input)->assertForbidden();
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with([
    'direct new' => ['direct', false], 'direct replay' => ['direct', true],
    'role new' => ['role', false], 'role replay' => ['role', true],
    'role permission new' => ['role permission', false], 'role permission replay' => ['role permission', true],
]);

test('invalid decision input leaves identity audit and receipts unchanged', function (string $field, mixed $value) {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->from(route('eligibility.show', $target))
        ->post(route('eligibility.update', $target), c01EligibilityInput([$field => $value]))
        ->assertSessionHasErrors($field)->assertRedirect(route('eligibility.show', $target));
    $this->get(route('eligibility.show', $target))->assertOk();
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with([
    'missing decision' => ['decision', null], 'unknown decision' => ['decision', 'approve'],
    'array decision' => ['decision', ['confirm']], 'missing reason' => ['reason', null],
    'blank reason' => ['reason', '   '], 'long reason' => ['reason', str_repeat('x', 1001)],
    'array reason' => ['reason', ['Synthetic evidence']],
    'missing revision' => ['expected_identity_revision', null],
    'integer revision' => ['expected_identity_revision', 0],
    'leading zero' => ['expected_identity_revision', '00'],
    'negative revision' => ['expected_identity_revision', '-1'],
    'fraction revision' => ['expected_identity_revision', '0.0'],
    'exponent revision' => ['expected_identity_revision', '0e0'],
    'array revision' => ['expected_identity_revision', ['0']],
    'long revision' => ['expected_identity_revision', '184467440737095516150'],
    'missing key' => ['idempotency_key', null], 'invalid key' => ['idempotency_key', 'not-a-uuid'],
    'uppercase key' => ['idempotency_key', 'ABCDEFAB-1234-4567-89AB-ABCDEFABCDEF'],
    'wrong UUID version' => ['idempotency_key', '00000000-0000-7000-8000-000000000001'],
    'array key' => ['idempotency_key', ['00000000-0000-4000-8000-000000000001']],
]);

test('the service validates canonical command input independently of HTTP requests', function (string $field, string $value) {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $input = c01EligibilityInput([$field => $value]);
    $before = c01EligibilityStoredState($target);
    expect(fn () => app(IdentityService::class)->decideEligibility(
        $actor, $field === 'target_id' ? $value : (string) $target->id,
        $input['decision'], $input['expected_identity_revision'], $input['reason'], $input['idempotency_key'],
    ))->toThrow(ValidationException::class);
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with([
    ['decision', 'approve'], ['expected_identity_revision', '00'], ['reason', '   '],
    ['idempotency_key', 'invalid'], ['target_id', '01'], ['target_id', '0'],
]);

test('forged actor provenance identity and privilege fields do not alter the permitted decision', function () {
    $actor = c01EligibilityActor();
    $other = User::factory()->create();
    $otherBefore = $other->fresh()->getRawOriginal();
    $target = User::factory()->unverified()->create();
    $input = c01EligibilityInput([
        'actor_id' => $other->id, 'target_id' => $other->id, 'model_type' => 'OtherModel',
        'eligibility_confirmed_by' => $other->id, 'eligibility_confirmed_at' => '2000-01-01 00:00:00',
        'eligibility_state' => 'withdrawn', 'identity_revision' => 99, 'email_revision' => 99,
        'email_verified_at' => '2000-01-01 00:00:00', 'email' => 'forged@example.test',
        'roles' => ['admin'], 'permissions' => ['eligibility.manage'], 'password' => 'forged-secret',
    ]);
    $this->actingAs($actor)->post(route('eligibility.update', $target), $input)->assertSessionHasNoErrors()->assertRedirect();
    $stored = $target->fresh();
    $this->assertSame('confirmed', $stored->eligibility_state);
    $this->assertSame((string) $actor->id, (string) $stored->eligibility_confirmed_by);
    $this->assertNotSame('2000-01-01 00:00:00', $stored->eligibility_confirmed_at);
    $this->assertSame('1', (string) $stored->identity_revision);
    $this->assertSame('0', (string) $stored->email_revision);
    $this->assertNull($stored->email_verified_at);
    $this->assertSame($target->email, $stored->email);
    $this->assertTrue($stored->roles()->doesntExist());
    $this->assertTrue($stored->permissions()->doesntExist());
    $this->assertSame($otherBefore, $other->fresh()->getRawOriginal());
    $this->assertStringNotContainsString('forged-secret', DB::table('audit_events')->sole()->after);
    $this->assertStringNotContainsString('forged-secret', DB::table('command_receipts')->sole()->result);
});

test('profile verification and administrative changes invalidate an earlier eligibility decision form', function (string $change) {
    $actor = c01EligibilityActor();
    $target = User::factory()->unverified()->create(['identity_revision' => 7]);
    $service = app(IdentityService::class);
    match ($change) {
        'name' => $service->updateProfile($target, 'Changed Name', $target->email, '7'),
        'email' => $service->updateProfile($target, $target->name, 'changed@example.test', '7'),
        'verification' => $service->verifyEmail($target, sha1($target->email), '0'),
        'decision' => c01EligibilityCommand($actor, $target, c01EligibilityInput(['expected_identity_revision' => '7'])),
    };
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->post(route('eligibility.update', $target), c01EligibilityInput(['expected_identity_revision' => '7']))->assertConflict();
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with(['name', 'email', 'verification', 'decision']);

test('incoherent stored eligibility is rejected without silent repair', function (string $fixture) {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $target->forceFill(match ($fixture) {
        'unknown state' => ['eligibility_state' => 'approved'],
        'missing provenance' => ['eligibility_state' => 'confirmed'],
        'pending provenance' => ['eligibility_confirmed_by' => $actor->id],
        'self confirmer' => ['eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $target->id, 'eligibility_confirmed_at' => '2026-10-30 08:00:00'],
    })->save();
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->post(route('eligibility.update', $target), c01EligibilityInput(['decision' => 'withdraw']))->assertConflict();
    $this->assertSame($before, c01EligibilityStoredState($target));
})->with(['unknown state', 'missing provenance', 'pending provenance', 'self confirmer']);

test('eligibility revisions preserve exact large integers and refuse exhaustion', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create(['identity_revision' => '9007199254740993']);
    $result = c01EligibilityCommand($actor, $target, c01EligibilityInput(['expected_identity_revision' => '9007199254740993']));
    $this->assertSame('9007199254740994', $result['identity_revision']);
    $this->assertSame('9007199254740994', (string) $target->fresh()->identity_revision);
    $maximum = DB::getDriverName() === 'sqlite' ? '9223372036854775807' : '18446744073709551615';
    $target->forceFill(['identity_revision' => $maximum])->save();
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->post(route('eligibility.update', $target), c01EligibilityInput([
        'decision' => 'withdraw', 'expected_identity_revision' => $maximum,
    ]))->assertConflict();
    $this->assertSame($before, c01EligibilityStoredState($target));
});

test('a matching committed retry precedes stale revision checks and has exactly one effect', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $input = c01EligibilityInput(['reason' => '  Synthetic roster DEMO-03.  ']);
    $first = c01EligibilityCommand($actor, $target, $input);
    $before = c01EligibilityStoredState($target);
    $input['reason'] = trim($input['reason']);
    $replay = c01EligibilityCommand($actor, $target, $input);
    $this->assertFalse($first['replayed']);
    $this->assertTrue($replay['replayed']);
    // MySQL may normalize JSON object key order; the result contract preserves keys and exact values.
    $expected = array_replace($first, ['replayed' => true]);
    ksort($expected);
    ksort($replay);
    $this->assertSame($expected, $replay);
    $this->assertSame($before, c01EligibilityStoredState($target));
    $this->assertDatabaseCount('audit_events', 1);
    $this->assertDatabaseCount('command_receipts', 1);
});

test('a committed key cannot be reused with a changed target decision revision or reason', function (string $field) {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $other = User::factory()->create();
    $input = c01EligibilityInput();
    c01EligibilityCommand($actor, $target, $input);
    $before = c01EligibilityStoredState($target);
    $otherBefore = $other->fresh()->getRawOriginal();
    $changed = array_replace($input, match ($field) {
        'decision' => ['decision' => 'withdraw'], 'revision' => ['expected_identity_revision' => '1'],
        'reason' => ['reason' => 'Different synthetic evidence.'], 'target' => [],
    });
    $this->actingAs($actor)->post(route('eligibility.update', $field === 'target' ? $other : $target), $changed)->assertConflict();
    $this->assertSame($before, c01EligibilityStoredState($target));
    $this->assertSame($otherBefore, $other->fresh()->getRawOriginal());
})->with(['target', 'decision', 'revision', 'reason']);

test('the same key belongs to its authenticated actor and failed validation does not consume it', function () {
    $actor = c01EligibilityActor();
    $otherActor = c01EligibilityActor();
    $target = User::factory()->create();
    $otherTarget = User::factory()->create();
    $input = c01EligibilityInput(['reason' => str_repeat('x', 1000)]);
    $this->actingAs($actor)->post(route('eligibility.update', $target), array_replace($input, ['reason' => '']))->assertSessionHasErrors('reason');
    $this->assertDatabaseCount('command_receipts', 0);
    $this->post(route('eligibility.update', $target), $input)->assertSessionHasNoErrors()->assertRedirect();
    $this->actingAs($otherActor)->post(route('eligibility.update', $otherTarget), $input)->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseCount('command_receipts', 2);
    $this->assertDatabaseCount('audit_events', 2);
    $this->assertSame('confirmed', $target->fresh()->eligibility_state);
    $this->assertSame('confirmed', $otherTarget->fresh()->eligibility_state);
});

test('a historical confirmation replay never restores eligibility after a later email change', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $input = c01EligibilityInput();
    c01EligibilityCommand($actor, $target, $input);
    app(IdentityService::class)->updateProfile($target, $target->name, 'changed@example.test', '1');
    $before = c01EligibilityStoredState($target);
    $this->actingAs($actor)->post(route('eligibility.update', $target), $input)
        ->assertRedirect(route('eligibility.show', $target))->assertSessionHas('status', 'eligibility-replayed');
    $this->assertSame($before, c01EligibilityStoredState($target));
    $this->assertSame('pending', $target->fresh()->eligibility_state);
    $this->assertNull($target->fresh()->eligibility_confirmed_by);
    $this->assertNull($target->fresh()->email_verified_at);
});

test('real eligibility decisions and signed verification can complete in either order', function (bool $confirmFirst) {
    $actor = c01EligibilityActor();
    $target = User::factory()->unverified()->create();
    $this->actingAs($target)->post(route('verification.send'))->assertRedirect();
    $url = null;
    Notification::assertSentTo($target, VerifyEmail::class, function (VerifyEmail $notification, array $channels, User $recipient) use (&$url) {
        $url = $notification->toMail($recipient)->actionUrl;

        return $channels === ['mail'];
    });
    $this->assertIsString($url);
    if ($confirmFirst) {
        c01EligibilityCommand($actor, $target, c01EligibilityInput());
    }
    $this->actingAs($target)->get($url)->assertRedirect();
    if (! $confirmFirst) {
        c01EligibilityCommand($actor, $target, c01EligibilityInput(['expected_identity_revision' => '1']));
    }
    $stored = $target->fresh();
    $this->assertTrue($stored->hasVerifiedEmail());
    $this->assertSame('confirmed', $stored->eligibility_state);
    $this->assertSame('2', (string) $stored->identity_revision);
    $this->assertSame('0', (string) $stored->email_revision);
    $this->assertDatabaseCount('audit_events', 2);
    $this->assertDatabaseCount('command_receipts', 1);
    app(IdentityService::class)->updateProfile($target, $target->name, 'next@example.test', '2');
    $this->assertSame('pending', $target->fresh()->eligibility_state);
    $this->assertNull($target->fresh()->email_verified_at);
    $this->assertNull($target->fresh()->eligibility_confirmed_by);
    $this->actingAs($target)->get($url)->assertForbidden();
})->with(['confirmation first' => [true], 'verification first' => [false]]);

test('withdrawal preserves memberships grants scopes prior history and implemented owner account access', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    c01EligibilityCommand($actor, $target, c01EligibilityInput());
    $affiliation = DB::table('affiliations')->insertGetId([
        'kind' => 'organization', 'name' => 'Synthetic Computing Circle', 'normalized_name' => 'synthetic computing circle',
        'adviser_or_head_name' => 'Sample Adviser', 'active' => true,
    ]);
    foreach ([null, '2026-10-29 12:00:00'] as $withdrawnAt) {
        DB::table('user_affiliations')->insert([
            'user_id' => $target->id, 'affiliation_id' => $affiliation, 'confirmed_by' => $actor->id,
            'confirmed_at' => '2026-10-29 08:00:00', 'withdrawn_at' => $withdrawnAt,
        ]);
    }
    $resource = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Eligibility Fixture Room']);
    foreach (['reservation.view-assigned' => true, 'room.observe-assigned' => false] as $capability => $active) {
        DB::table('staff_scopes')->insert([
            'user_id' => $target->id, 'resource_id' => $resource, 'capability' => $capability,
            'active' => $active, 'assigned_at' => '2026-10-29 08:00:00', 'revision' => 2,
        ]);
    }
    $permission = Permission::create(['name' => 'resource.manage', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'retained-staff', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    $target->assignRole($role);
    $target->givePermissionTo($permission);
    $retainedTables = ['user_affiliations', 'staff_scopes', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'];
    $rowsBefore = [];
    foreach ($retainedTables as $table) {
        $rowsBefore[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
    }
    $auditBefore = (array) DB::table('audit_events')->sole();
    $receiptBefore = (array) DB::table('command_receipts')->sole();
    c01EligibilityCommand($actor, $target, c01EligibilityInput(['decision' => 'withdraw', 'expected_identity_revision' => '1']));
    foreach ($retainedTables as $table) {
        $this->assertEqualsCanonicalizing($rowsBefore[$table], DB::table($table)->get()->map(fn ($row) => (array) $row)->all(), $table);
    }
    $this->assertSame($auditBefore, (array) DB::table('audit_events')->where('id', $auditBefore['id'])->sole());
    $this->assertSame($receiptBefore, (array) DB::table('command_receipts')->where('id', $receiptBefore['id'])->sole());
    $this->actingAs($target->fresh())->get('/profile')->assertOk();
    $this->get('/dashboard')->assertOk()->assertSeeText('Staff tools')->assertDontSeeText('Your reservations');
    $this->get(route('reservations.index'))->assertOk()->assertViewHas('canStartRequest', false);
    $beforeDelete = c01EligibilityStoredState($target);
    $this->delete('/profile', ['password' => 'password'])->assertForbidden();
    $this->assertSame($beforeDelete, c01EligibilityStoredState($target));
    $this->post('/logout')->assertRedirect('/');
    $this->assertGuest();
    // Reservation history/cancellation await their own workflow; this qualifies existing account routes only.
});

test('eligibility search filters matching names and emails by requester status and readiness', function () {
    $actor = c01EligibilityActor();
    $actor->update(['email' => 'admin+campus@example.test']);
    $ready = User::factory()->create(['name' => 'Campus Coordinator']);
    $unverified = User::factory()->unverified()->create(['email' => 'unverified+campus@example.test']);
    $confirmed = User::factory()->create([
        'email' => 'confirmed+campus@example.test', 'eligibility_state' => 'confirmed',
        'eligibility_confirmed_by' => $actor->id, 'eligibility_confirmed_at' => now(),
    ]);
    $withdrawn = User::factory()->create(['email' => 'withdrawn+campus@example.test', 'eligibility_state' => 'withdrawn']);
    User::factory()->create(['name' => 'Other account', 'email' => 'other@example.test']);

    $search = ['q' => 'aMpUs'];
    $this->actingAs($actor)->get(route('eligibility.index', $search))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->modelKeys() === [$actor->id, $ready->id, $unverified->id]);
    $this->get(route('eligibility.index', [...$search, 'state' => 'all']))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->modelKeys() === [$actor->id, $ready->id, $unverified->id, $confirmed->id, $withdrawn->id]);
    $this->get(route('eligibility.index', [...$search, 'state' => 'ready']))->assertOk()
        ->assertSeeText($ready->email)->assertDontSeeText($unverified->email)
        ->assertViewHas('users', fn ($users) => $users->modelKeys() === [$ready->id]);
});

test('eligibility search matches literal punctuation and exact email addresses and validates the query', function () {
    $actor = c01EligibilityActor();
    $match = User::factory()->create(['name' => 'Circle! 50% coordinator', 'email' => 'team_officer@example.test']);
    User::factory()->create(['name' => 'Circle 500 coordinator', 'email' => 'teamxofficer@example.test']);
    $this->actingAs($actor);

    foreach (['50%', 'team_off', 'circle!'] as $search) {
        $this->get(route('eligibility.index', ['q' => $search]))->assertOk()
            ->assertSeeText($match->email)->assertViewHas('users', fn ($users) => $users->modelKeys() === [$match->id]);
    }
    User::factory()->create(['email' => 'otherteam_officer@example.test']);
    $this->get(route('eligibility.index', ['q' => strtoupper($match->email)]))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->modelKeys() === [$match->id]);
    $this->get(route('eligibility.index', ['q' => str_repeat('x', 255)]))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->isEmpty());
    foreach ([['invalid'], str_repeat('x', 256)] as $search) {
        $this->get(route('eligibility.index', ['q' => $search]))->assertUnprocessable();
    }
});

test('eligibility search keeps the filtered page through review and decision redirects', function () {
    $actor = c01EligibilityActor();
    User::factory()->count(20)->create(['name' => 'Outreach officer']);
    $target = User::factory()->create(['name' => 'Synthetic coordinator', 'email' => 'last+outreach@example.test']);
    User::factory()->create(['name' => 'Other account', 'email' => 'other@example.test']);
    $filters = ['state' => 'all', 'q' => 'uTrEaCh'];

    $this->actingAs($actor);
    $first = $this->get(route('eligibility.index', $filters))->assertOk()->assertDontSeeText($target->email);
    $next = $first->viewData('users')->nextPageUrl();
    $this->assertNotNull($next);
    $first->assertSee($next);
    parse_str(parse_url($next, PHP_URL_QUERY), $context);
    $this->assertSame($filters['q'], $context['q'] ?? null);
    $this->assertSame($filters['state'], $context['state'] ?? null);
    $this->assertNotEmpty($context['cursor'] ?? null);
    $second = $this->get($next)->assertOk()->assertSeeText($target->email)
        ->assertViewHas('users', fn ($users) => $users->modelKeys() === [$target->id]);

    $attribute = function ($page, string $path): string {
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $value = (new DOMXPath($document))->evaluate('string('.$path.')');
        $this->assertNotSame('', $value);

        return $value;
    };
    $assertDestination = function (string $url, string $route) use ($context) {
        $this->assertSame($route, strtok($url, '?'));
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
        $this->assertEquals($context, $query);
    };

    $detailRoute = route('eligibility.show', $target);
    $show = $attribute($second, '//main//a[starts-with(@href, "'.$detailRoute.'?")]/@href');
    $assertDestination($show, $detailRoute);
    $detail = $this->get($show)->assertOk();
    $back = $attribute($detail, '//main//a[starts-with(@href, "'.route('eligibility.index').'?")]/@href');
    $assertDestination($back, route('eligibility.index'));
    $this->get($back)->assertOk()->assertSeeText($target->email);

    $action = $attribute($detail, '//main//form[@method="post"]/@action');
    $assertDestination($action, route('eligibility.update', $target));
    $input = c01EligibilityInput();
    $invalid = $this->post($action, [...$input, 'reason' => ''])->assertSessionHasErrors('reason')->assertRedirect();
    $assertDestination($invalid->headers->get('Location'), $detailRoute);
    $this->get($invalid->headers->get('Location'))->assertOk()->assertSee($input['idempotency_key']);
    $saved = $this->post($action, $input)->assertSessionHasNoErrors()->assertRedirect();
    $assertDestination($saved->headers->get('Location'), $detailRoute);
    $this->get(route('eligibility.show', $target))->assertOk()->assertSee(route('eligibility.index', ['state' => 'confirmed']));
});

test('authorized forms escape identity text generate a key and bound listing size', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create(['name' => '<script>alert("fixture")</script>', 'identity_revision' => 7]);
    User::factory()->count(24)->create();
    $index = $this->actingAs($actor)->get(route('eligibility.index'))->assertOk();
    $index->assertSee('cursor=', false)->assertViewHas('users', fn ($users) => $users->count() === 20 && $users->hasMorePages());
    $response = $this->get(route('eligibility.show', $target))->assertOk()
        ->assertSee(e($target->name), false)->assertDontSee($target->name, false)
        ->assertSee('name="expected_identity_revision"', false)->assertSee('value="7"', false);
    $this->assertMatchesRegularExpression('/name="idempotency_key"[^>]*value="[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}"/', $response->getContent());
    $this->get(route('eligibility.show', ['user' => '999999999']))->assertNotFound();
    $this->post(route('eligibility.update', ['user' => '999999999']), c01EligibilityInput())->assertNotFound();
    $this->assertDatabaseCount('audit_events', 0);
    $this->assertDatabaseCount('command_receipts', 0);
});

test('validation redisplay retains the reviewed revision and key until an explicit fresh review', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create(['identity_revision' => 7]);
    $input = c01EligibilityInput(['expected_identity_revision' => '7', 'reason' => '']);
    $this->actingAs($actor)->post(route('eligibility.update', $target), $input)->assertSessionHasErrors('reason');
    app(IdentityService::class)->updateProfile($target, 'Newly Saved Name', $target->email, '7');
    $this->get(route('eligibility.show', $target))->assertOk()
        ->assertSee('value="7"', false)->assertSee('value="'.$input['idempotency_key'].'"', false);
    $this->get(route('eligibility.show', $target).'?fresh=1')->assertOk()
        ->assertSee('value="8"', false)->assertDontSee('value="'.$input['idempotency_key'].'"', false);
});

test('an invalid form for one target never supplies another targets decision key or revision', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create(['identity_revision' => 7]);
    $other = User::factory()->create(['identity_revision' => 12]);
    $input = c01EligibilityInput(['expected_identity_revision' => '7', 'reason' => '']);
    $this->actingAs($actor)->post(route('eligibility.update', $target), $input)->assertSessionHasErrors('reason');
    $this->get(route('eligibility.show', $other))->assertOk()
        ->assertSee('value="12"', false)->assertDontSee('value="'.$input['idempotency_key'].'"', false);
});

test('eligibility writes are throttled per actor including repeated successful receipts', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $input = c01EligibilityInput();
    $this->actingAs($actor);
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->post(route('eligibility.update', $target), $input)->assertSessionHasNoErrors()->assertRedirect();
    }
    $before = c01EligibilityStoredState($target);
    $this->post(route('eligibility.update', $target), $input)->assertTooManyRequests();
    $this->assertSame($before, c01EligibilityStoredState($target));
    $this->assertDatabaseCount('audit_events', 1);
    $this->assertDatabaseCount('command_receipts', 1);
    $otherActor = c01EligibilityActor();
    $otherTarget = User::factory()->create();
    $this->actingAs($otherActor)->post(route('eligibility.update', $otherTarget), c01EligibilityInput())->assertSessionHasNoErrors()->assertRedirect();
});

test('the service rejects a previously verified actor whose current identity is unverified', function () {
    $actor = c01EligibilityActor();
    $target = User::factory()->create();
    $this->assertTrue($actor->hasVerifiedEmail());
    $this->assertTrue($actor->can('eligibility.manage'));
    DB::table('users')->where('id', $actor->id)->update(['email_verified_at' => null]);
    $before = c01EligibilityStoredState($target);

    try {
        c01EligibilityCommand($actor, $target, c01EligibilityInput());
        $this->fail('The service trusted an earlier verified actor instead of current identity.');
    } catch (HttpException $exception) {
        $this->assertSame(403, $exception->getStatusCode());
    }
    $this->assertSame($before, c01EligibilityStoredState($target));
});
