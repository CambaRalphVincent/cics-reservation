<?php

use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

afterEach(function () {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function c01MembershipActor(bool $viaRole = false): User
{
    $actor = User::factory()->create();
    $permission = Permission::findOrCreate('membership.manage', 'web');
    if ($viaRole) {
        $role = Role::findOrCreate('membership-reviewer', 'web');
        $role->givePermissionTo($permission);
        $actor->assignRole($role);
    } else {
        $actor->givePermissionTo($permission);
    }

    return $actor;
}

function c01MembershipAffiliation(array $overrides = []): string
{
    $name = $overrides['name'] ?? 'Synthetic Membership Circle '.Str::uuid();

    return (string) DB::table('affiliations')->insertGetId(array_replace([
        'kind' => 'organization', 'name' => $name, 'normalized_name' => Str::lower(trim($name)),
        'adviser_or_head_name' => 'Sample Signatory', 'active' => true, 'revision' => 0,
    ], $overrides));
}

function c01MembershipFixture(User $target, string $affiliation, array $overrides = []): string
{
    return (string) DB::table('user_affiliations')->insertGetId(array_replace([
        'user_id' => $target->id, 'affiliation_id' => $affiliation,
        'confirmed_by' => null, 'confirmed_at' => null, 'withdrawn_at' => null,
    ], $overrides));
}

function c01MembershipInput(User $target, string $affiliation, array $overrides = []): array
{
    return array_replace([
        'user_id' => (string) $target->id, 'affiliation_id' => $affiliation,
        'expected_identity_revision' => (string) ($target->identity_revision ?? '0'),
        'expected_affiliation_revision' => (string) DB::table('affiliations')->where('id', $affiliation)->value('revision'),
        'reason' => 'Reviewed synthetic membership evidence DEMO-01.',
        'idempotency_key' => (string) Str::uuid(),
    ], $overrides);
}

function c01MembershipStoredState(): array
{
    $state = [];
    foreach (['users', 'affiliations', 'user_affiliations', 'audit_events', 'command_receipts'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $state;
}

test('membership reads and writes require authentication or a verified administrator', function (bool $unverified) {
    if ($unverified) {
        $actor = c01MembershipActor();
        $actor->forceFill(['email_verified_at' => null])->save();
        $this->actingAs($actor);
    }
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $destination = route($unverified ? 'verification.notice' : 'login');
    foreach (['memberships.index', 'memberships.create'] as $route) {
        $this->get(route($route))->assertRedirect($destination);
    }
    $this->get(route('memberships.show', $id))->assertRedirect($destination);
    $this->post(route('memberships.store'), c01MembershipInput($target, $affiliation))->assertRedirect($destination);
    $this->post(route('memberships.update', $id), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))->assertRedirect($destination);
    $this->assertSame($before, c01MembershipStoredState());
})->with(['guest' => [false], 'unverified administrator' => [true]]);

test('administrative titles adjacent permissions and blanket gates do not authorize membership access', function () {
    $actor = User::factory()->create();
    $actor->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
    foreach (['eligibility.manage', 'affiliation.manage', 'audit.view-college'] as $ability) {
        $actor->givePermissionTo(Permission::create(['name' => $ability, 'guard_name' => 'web']));
    }
    Gate::before(fn () => true);
    $target = User::factory()->create(['email' => 'private-membership@example.test']);
    $affiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->actingAs($actor);
    foreach (['memberships.index', 'memberships.create'] as $route) {
        $this->get(route($route))->assertForbidden()->assertDontSee($target->email);
    }
    $this->get(route('memberships.index', ['q' => $target->name]))->assertForbidden()->assertDontSee($target->email);
    $this->get(route('memberships.create', ['account_search' => 'private-membership']))->assertForbidden()->assertDontSee($target->email);
    foreach ([$id, '999999999'] as $candidate) {
        $this->get(route('memberships.show', $candidate))->assertForbidden()->assertDontSee($target->email);
        $this->post(route('memberships.update', $candidate), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))->assertForbidden();
    }
    $this->post(route('memberships.store'), c01MembershipInput($target, $affiliation))->assertForbidden();
    $this->assertSame($before, c01MembershipStoredState());
});

test('membership grants must match exact permission guard and model identity', function (string $fixture) {
    $actor = User::factory()->create();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $permission = Permission::create([
        'name' => $fixture === 'permission case' ? 'Membership.Manage' : 'membership.manage',
        'guard_name' => match ($fixture) {
            'permission guard' => 'api', 'guard case' => 'WEB', default => 'web',
        },
    ]);
    if (in_array($fixture, ['role guard', 'role model case'], true)) {
        $role = Role::create(['name' => 'other-membership-role', 'guard_name' => $fixture === 'role guard' ? 'api' : 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id, 'model_id' => $actor->id,
            'model_type' => $fixture === 'role model case' ? strtolower($actor->getMorphClass()) : $actor->getMorphClass(),
        ]);
    } else {
        // Raw fixtures exercise the current reader even when package APIs reject a grant.
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission->id, 'model_id' => $actor->id,
            'model_type' => $fixture === 'model case' ? strtolower($actor->getMorphClass()) : $actor->getMorphClass(),
        ]);
    }
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->get(route('memberships.index'))->assertForbidden();
    $this->post(route('memberships.store'), c01MembershipInput($target, $affiliation))->assertForbidden();
    $this->assertSame($before, c01MembershipStoredState());
})->with(['permission guard', 'guard case', 'permission case', 'model case', 'role guard', 'role model case']);

test('unsupported permission configuration fails closed at HTTP and service boundaries', function (string $setting) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    config([$setting => true]);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->get(route('memberships.index'))->assertForbidden();
    try {
        app(MembershipService::class)->create($actor, c01MembershipInput($target, $affiliation));
        $this->fail('Unsupported permission configuration authorized a membership command.');
    } catch (HttpException $exception) {
        $this->assertSame(403, $exception->getStatusCode());
    }
    $this->assertSame($before, c01MembershipStoredState());
})->with(['permission.teams', 'permission.enable_wildcard_permission']);

test('direct or role authority does not depend on the administrators requester eligibility', function (bool $viaRole, string $state) {
    $actor = c01MembershipActor($viaRole);
    $actor->forceFill(['eligibility_state' => $state])->save();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $before = $actor->fresh()->getRawOriginal();
    $this->actingAs($actor)->get(route('memberships.index'))->assertOk();
    $this->get(route('memberships.create'))->assertOk();
    $this->post(route('memberships.store'), c01MembershipInput($target, $affiliation))
        ->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('status', 'membership-created');
    $this->assertSame($before, $actor->fresh()->getRawOriginal());
    $this->assertSame('pending', $target->fresh()->eligibility_state);
})->with(['direct pending' => [false, 'pending'], 'role withdrawn' => [true, 'withdrawn']]);

test('membership creation confirmation withdrawal and rejoining preserve history and unrelated authority', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->unverified()->create(['identity_revision' => 8, 'email_revision' => 3]);
    $affiliation = c01MembershipAffiliation(['revision' => 4]);
    $permission = Permission::create(['name' => 'resource.manage', 'guard_name' => 'web']);
    $target->givePermissionTo($permission);
    $role = Role::create(['name' => 'retained-member-role', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    $target->assignRole($role);
    $resource = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Synthetic Membership Room']);
    DB::table('staff_scopes')->insert([
        'user_id' => $target->id, 'resource_id' => $resource, 'capability' => 'reservation.view-assigned',
        'active' => true, 'assigned_at' => '2026-11-14 08:00:00', 'revision' => 2,
    ]);
    $identityBefore = $target->fresh()->getRawOriginal();
    $retained = [];
    foreach (['affiliations', 'staff_scopes', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
        $retained[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
    }
    $input = c01MembershipInput($target, $affiliation, ['reason' => '  Synthetic roster DEMO-02.  ']);
    $created = app(MembershipService::class)->create($actor, $input);
    $id = $created['membership_id'];
    $this->assertSame('pending', $created['state']);
    $this->assertSame('9', $created['identity_revision']);
    $this->assertSame('4', $created['affiliation_revision']);
    $this->assertFalse($created['replayed']);
    $pending = DB::table('user_affiliations')->find($id);
    $this->assertNull($pending->confirmed_by);
    $this->assertNull($pending->confirmed_at);
    $this->assertNull($pending->withdrawn_at);
    $createAudit = (array) DB::table('audit_events')->sole();
    $this->assertSame('user_affiliation', $createAudit['subject_type']);
    $this->assertSame($id, (string) $createAudit['subject_id']);
    $this->assertSame('Synthetic roster DEMO-02.', $createAudit['reason']);
    $this->assertNull(json_decode($createAudit['before'], true, 512, JSON_THROW_ON_ERROR));
    $createReceipt = (array) DB::table('command_receipts')->sole();
    $this->assertSame('membership.lifecycle', $createReceipt['operation']);
    $this->assertSame((string) $actor->id, (string) $createReceipt['actor_id']);
    $this->assertSame($input['idempotency_key'], $createReceipt['idempotency_key']);
    $this->assertSame($created['event_key'], $createAudit['event_key']);
    $this->actingAs($actor)->post(route('memberships.update', $id), c01MembershipInput($target->fresh(), $affiliation, ['action' => 'confirm']))
        ->assertSessionHasNoErrors()->assertRedirect(route('memberships.show', $id));
    $confirmed = DB::table('user_affiliations')->find($id);
    $this->assertSame((string) $actor->id, (string) $confirmed->confirmed_by);
    $this->assertNotNull($confirmed->confirmed_at);
    $this->assertNull($confirmed->withdrawn_at);
    $this->assertSame('10', (string) $target->fresh()->identity_revision);
    $this->post(route('memberships.update', $id), c01MembershipInput($target->fresh(), $affiliation, ['action' => 'withdraw']))
        ->assertSessionHasNoErrors()->assertRedirect(route('memberships.show', $id));
    $withdrawn = (array) DB::table('user_affiliations')->find($id);
    $this->assertSame($confirmed->confirmed_at, $withdrawn['confirmed_at']);
    $this->assertSame($confirmed->confirmed_by, $withdrawn['confirmed_by']);
    $this->assertNotNull($withdrawn['withdrawn_at']);
    $this->assertSame('11', (string) $target->fresh()->identity_revision);
    $rejoined = app(MembershipService::class)->create($actor, c01MembershipInput($target->fresh(), $affiliation));
    $this->assertNotSame($id, $rejoined['membership_id']);
    $this->assertSame('pending', $rejoined['state']);
    $this->assertSame('12', $rejoined['identity_revision']);
    $this->assertSame($withdrawn, (array) DB::table('user_affiliations')->find($id));
    $this->assertSame($createAudit, (array) DB::table('audit_events')->find($createAudit['id']));
    $this->assertSame($createReceipt, (array) DB::table('command_receipts')->find($createReceipt['id']));
    $identityAfter = $target->fresh()->getRawOriginal();
    foreach (['identity_revision', 'updated_at'] as $field) {
        unset($identityBefore[$field], $identityAfter[$field]);
    }
    $this->assertSame($identityBefore, $identityAfter);
    foreach ($retained as $table => $rows) {
        $this->assertEqualsCanonicalizing($rows, DB::table($table)->get()->map(fn ($row) => (array) $row)->all(), $table);
    }
    $this->assertSame(['membership.created', 'membership.confirmed', 'membership.withdrawn', 'membership.created'], DB::table('audit_events')->orderBy('id')->pluck('event_type')->all());
    $this->assertDatabaseCount('command_receipts', 4);
});

test('target email verification and all requester eligibility states remain independent of membership', function (string $state) {
    $actor = c01MembershipActor();
    $target = User::factory()->unverified()->create([
        'eligibility_state' => $state,
        'eligibility_confirmed_by' => $state === 'confirmed' ? $actor->id : null,
        'eligibility_confirmed_at' => $state === 'confirmed' ? '2026-11-14 08:00:00' : null,
    ]);
    $affiliation = c01MembershipAffiliation();
    $before = $target->fresh()->only(['email', 'email_verified_at', 'email_revision', 'eligibility_state', 'eligibility_confirmed_by', 'eligibility_confirmed_at']);
    $created = app(MembershipService::class)->create($actor, c01MembershipInput($target, $affiliation));
    $confirmed = app(MembershipService::class)->change($actor, $created['membership_id'], c01MembershipInput($target->fresh(), $affiliation, ['action' => 'confirm']));
    $this->assertSame('confirmed', $confirmed['state']);
    $this->assertSame($before, $target->fresh()->only(array_keys($before)));
})->with(['pending', 'confirmed', 'withdrawn']);

test('withdrawal works for pending and confirmed memberships in inactive affiliations', function (bool $confirmed) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation(['active' => false]);
    $id = c01MembershipFixture($target, $affiliation, [
        'confirmed_by' => $confirmed ? $actor->id : null,
        'confirmed_at' => $confirmed ? '2026-11-13 08:00:00.123456' : null,
    ]);
    $before = DB::table('user_affiliations')->find($id);
    $this->actingAs($actor)->post(route('memberships.update', $id), c01MembershipInput($target, $affiliation, ['action' => 'withdraw']))
        ->assertSessionHasNoErrors()->assertRedirect();
    $after = DB::table('user_affiliations')->find($id);
    $this->assertSame($before->confirmed_by, $after->confirmed_by);
    $this->assertSame($before->confirmed_at, $after->confirmed_at);
    $this->assertNotNull($after->withdrawn_at);
    $this->assertSame('1', (string) $target->fresh()->identity_revision);
    $this->assertSame(0, (int) DB::table('affiliations')->where('id', $affiliation)->value('active'));
})->with(['pending' => [false], 'confirmed' => [true]]);

test('creating or confirming under an inactive affiliation conflicts without writes', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation(['active' => false]);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.store'), c01MembershipInput($target, $affiliation))->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
    $id = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->post(route('memberships.update', $id), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
});

test('duplicate open pairs and fresh repeated decisions conflict without consuming keys', function (string $state) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation, [
        'confirmed_by' => $state === 'confirmed' ? $actor->id : null,
        'confirmed_at' => $state === 'confirmed' ? '2026-11-13 08:00:00' : null,
        'withdrawn_at' => $state === 'withdrawn' ? '2026-11-13 09:00:00' : null,
    ]);
    $before = c01MembershipStoredState();
    $this->actingAs($actor);
    if ($state !== 'withdrawn') {
        $this->post(route('memberships.store'), c01MembershipInput($target, $affiliation))->assertConflict();
    }
    if ($state !== 'pending') {
        $this->post(route('memberships.update', $id), c01MembershipInput($target, $affiliation, ['action' => $state === 'confirmed' ? 'confirm' : 'withdraw']))->assertConflict();
    }
    if ($state === 'withdrawn') {
        $this->post(route('memberships.update', $id), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))->assertConflict();
    }
    $this->assertSame($before, c01MembershipStoredState());
})->with(['pending', 'confirmed', 'withdrawn']);

test('an administrator cannot create confirm or withdraw their own membership even with a used command key', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation);
    app(MembershipService::class)->create($actor, $input);
    $id = c01MembershipFixture($actor, $affiliation);
    $before = c01MembershipStoredState();
    $own = c01MembershipInput($actor, $affiliation, ['idempotency_key' => $input['idempotency_key']]);
    $this->actingAs($actor)->post(route('memberships.store'), $own)->assertForbidden();
    foreach (['confirm', 'withdraw'] as $action) {
        $this->post(route('memberships.update', $id), array_replace($own, ['action' => $action]))->assertForbidden();
    }
    $this->assertSame($before, c01MembershipStoredState());
});

test('invalid membership input fails HTTP and direct service validation without writes', function (string $field, mixed $value) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation, [$field => $value]);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.store'), $input)->assertSessionHasErrors($field);
    expect(fn () => app(MembershipService::class)->create($actor, $input))->toThrow(ValidationException::class);
    $this->assertSame($before, c01MembershipStoredState());
})->with([
    'missing user' => ['user_id', null], 'zero user' => ['user_id', '0'],
    'leading zero user' => ['user_id', '01'], 'integer user' => ['user_id', 1],
    'array affiliation' => ['affiliation_id', ['1']], 'fraction affiliation' => ['affiliation_id', '1.0'],
    'missing identity revision' => ['expected_identity_revision', null],
    'integer revision' => ['expected_identity_revision', 0], 'negative revision' => ['expected_identity_revision', '-1'],
    'leading zero catalog revision' => ['expected_affiliation_revision', '01'],
    'overlong revision' => ['expected_affiliation_revision', str_repeat('9', 21)],
    'blank reason' => ['reason', '  '], 'long reason' => ['reason', str_repeat('a', 1001)],
    'invalid key' => ['idempotency_key', 'not-a-uuid'],
    'uppercase key' => ['idempotency_key', 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA'],
    'wrong key version' => ['idempotency_key', 'aaaaaaaa-aaaa-1aaa-8aaa-aaaaaaaaaaaa'],
    'forged state' => ['state', 'confirmed'], 'forged confirmer' => ['confirmed_by', '1'],
    'forged confirmation time' => ['confirmed_at', '2026-11-13 08:00:00'],
    'forged withdrawal time' => ['withdrawn_at', '2026-11-13 09:00:00'],
    'forged identity revision' => ['identity_revision', '5'], 'forged email revision' => ['email_revision', '5'],
    'forged marker' => ['open_marker', 1], 'forged id' => ['id', '99'],
    'forged create action' => ['action', 'confirm'],
]);

test('change commands validate action reviewed identities and protected fields at both boundaries', function (string $field, mixed $value) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation);
    $input = c01MembershipInput($target, $affiliation, ['action' => 'confirm', $field => $value]);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.update', $id), $input)->assertSessionHasErrors($field);
    expect(fn () => app(MembershipService::class)->change($actor, $id, $input))->toThrow(ValidationException::class);
    $this->assertSame($before, c01MembershipStoredState());
})->with([
    'unknown action' => ['action', 'delete'], 'missing action' => ['action', null],
    'missing user' => ['user_id', null], 'missing affiliation' => ['affiliation_id', null],
    'floating revision' => ['expected_identity_revision', 0.0],
    'fraction catalog revision' => ['expected_affiliation_revision', '0.5'],
    'forged state' => ['state', 'confirmed'], 'forged confirmer' => ['confirmed_by', '1'],
]);

test('membership reasons accept the exact boundary and unknown privilege inputs cannot change identity', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation, [
        'reason' => str_repeat('é', 1000), 'actor_id' => $target->id,
        'eligibility_state' => 'confirmed', 'roles' => ['admin'], 'permissions' => ['membership.manage'],
    ]);
    $result = app(MembershipService::class)->create($actor, $input);
    $this->assertSame('pending', $result['state']);
    $this->assertSame('pending', $target->fresh()->eligibility_state);
    $this->assertNull($target->fresh()->eligibility_confirmed_by);
    $this->assertDatabaseMissing('model_has_roles', ['model_id' => $target->id]);
    $this->assertDatabaseMissing('model_has_permissions', ['model_id' => $target->id]);
    $audit = DB::table('audit_events')->sole();
    $this->assertSame((string) $actor->id, (string) $audit->actor_id);
    $this->assertSame($input['reason'], $audit->reason);
});

test('stale identity and catalog revisions block both create and change after intervening edits', function (string $revision) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation);
    if ($revision === 'identity') {
        DB::table('users')->where('id', $target->id)->update(['identity_revision' => 2]);
    } else {
        DB::table('affiliations')->where('id', $affiliation)->update(['revision' => 2]);
    }
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.store'), $input)->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
    $id = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->post(route('memberships.update', $id), [...$input, 'action' => 'confirm'])->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
})->with(['identity', 'catalog']);

test('reviewed identities bind a command to its exact membership and never the current open pair', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $other = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $otherAffiliation = c01MembershipAffiliation();
    $old = c01MembershipFixture($target, $affiliation, ['withdrawn_at' => '2026-11-13 09:00:00']);
    $current = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.update', $old), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))->assertConflict();
    $this->post(route('memberships.update', $current), c01MembershipInput($other, $affiliation, ['action' => 'confirm']))->assertConflict();
    $this->post(route('memberships.update', $current), c01MembershipInput($target, $otherAffiliation, ['action' => 'confirm']))->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
});

test('authorized retries return historical results after later decisions and catalog retirement', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $create = c01MembershipInput($target, $affiliation, ['reason' => '  Synthetic replay evidence.  ']);
    $created = app(MembershipService::class)->create($actor, $create);
    $id = $created['membership_id'];
    $change = c01MembershipInput($target->fresh(), $affiliation, ['action' => 'confirm']);
    $confirmed = app(MembershipService::class)->change($actor, $id, $change);
    app(MembershipService::class)->change($actor, $id, c01MembershipInput($target->fresh(), $affiliation, ['action' => 'withdraw']));
    DB::table('affiliations')->where('id', $affiliation)->update(['active' => false, 'revision' => 1]);
    $before = c01MembershipStoredState();
    foreach ([
        [$created, fn () => app(MembershipService::class)->create($actor, array_replace($create, ['reason' => trim($create['reason'])]))],
        [$confirmed, fn () => app(MembershipService::class)->change($actor, $id, $change)],
    ] as [$original, $command]) {
        $expected = [...$original, 'replayed' => true];
        $replayed = $command();
        ksort($expected);
        ksort($replayed);
        $this->assertSame($expected, $replayed);
    }
    $this->actingAs($actor)->post(route('memberships.update', $id), $change)
        ->assertRedirect(route('memberships.show', $id))->assertSessionHas('status', 'membership-replayed');
    $this->get(route('memberships.show', $id))->assertOk()->assertViewHas('state', 'withdrawn');
    $this->assertSame($before, c01MembershipStoredState());
    $this->assertDatabaseCount('audit_events', 3);
    $this->assertDatabaseCount('command_receipts', 3);
});

test('a used lifecycle key binds action identities revisions and reason', function (string $field) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $other = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $otherAffiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation);
    $input = c01MembershipInput($target, $affiliation, ['action' => 'confirm']);
    app(MembershipService::class)->change($actor, $id, $input);
    $value = match ($field) {
        'action' => 'withdraw', 'user_id' => (string) $other->id, 'affiliation_id' => $otherAffiliation,
        'reason' => 'Different synthetic evidence.', default => '1',
    };
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.update', $id), array_replace($input, [$field => $value]))->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
})->with(['action', 'user_id', 'affiliation_id', 'expected_identity_revision', 'expected_affiliation_revision', 'reason']);

test('create and change cannot share a lifecycle key while independent actors can reuse its text', function () {
    $actor = c01MembershipActor();
    $otherActor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation);
    $created = app(MembershipService::class)->create($actor, $input);
    $change = c01MembershipInput($target->fresh(), $affiliation, ['action' => 'confirm', 'idempotency_key' => $input['idempotency_key']]);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.update', $created['membership_id']), $change)->assertConflict();
    $this->post(route('memberships.store'), array_replace($input, ['reason' => 'Changed create evidence.']))->assertConflict();
    $this->assertSame($before, c01MembershipStoredState());
    $this->actingAs($otherActor)->post(route('memberships.update', $created['membership_id']), $change)->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseCount('command_receipts', 2);
});

test('revoked current authority denies warm readers fresh writes and completed retries', function (string $grantPath) {
    $actor = c01MembershipActor($grantPath !== 'direct');
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $create = c01MembershipInput($target, $affiliation);
    $created = app(MembershipService::class)->create($actor, $create);
    $id = $created['membership_id'];
    $change = c01MembershipInput($target->fresh(), $affiliation, ['action' => 'confirm']);
    app(MembershipService::class)->change($actor, $id, $change);
    $actor->load('roles.permissions', 'permissions');
    $this->assertTrue($actor->can('membership.manage'));
    // Bypass package invalidation deliberately: readers must consult current authority.
    match ($grantPath) {
        'direct' => DB::table('model_has_permissions')->where('model_id', $actor->id)->delete(),
        'role' => DB::table('model_has_roles')->where('model_id', $actor->id)->delete(),
        'role permission' => DB::table('role_has_permissions')->delete(),
    };
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->get(route('memberships.index'))->assertForbidden();
    $this->get(route('memberships.show', $id))->assertForbidden();
    $this->post(route('memberships.store'), $create)->assertForbidden();
    $this->post(route('memberships.update', $id), $change)->assertForbidden();
    foreach ([
        fn () => app(MembershipService::class)->create($actor, $create),
        fn () => app(MembershipService::class)->change($actor, $id, $change),
        fn () => app(MembershipService::class)->change($actor, $id, c01MembershipInput($target->fresh(), $affiliation, ['action' => 'withdraw'])),
    ] as $command) {
        try {
            $command();
            $this->fail('A membership command trusted revoked cached authority.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
    $this->assertSame($before, c01MembershipStoredState());
})->with(['direct', 'role', 'role permission']);

test('service authorization rechecks current email verification before accepting a completed retry', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation);
    app(MembershipService::class)->create($actor, $input);
    $this->assertTrue($actor->hasVerifiedEmail());
    DB::table('users')->where('id', $actor->id)->update(['email_verified_at' => null]);
    $before = c01MembershipStoredState();
    try {
        app(MembershipService::class)->create($actor, $input);
        $this->fail('A retry trusted stale email verification.');
    } catch (HttpException $exception) {
        $this->assertSame(403, $exception->getStatusCode());
    }
    $this->assertSame($before, c01MembershipStoredState());
});

test('adding a membership keeps duplicate names distinct through account selection and review', function () {
    $actor = c01MembershipActor();
    $name = 'Demo Officer';
    $first = User::factory()->create(['name' => $name, 'email' => 'officer@example.test']);
    $second = User::factory()->create(['name' => $name, 'email' => 'officer+demo@example.test']);
    $affiliation = c01MembershipAffiliation(['name' => 'Demo Club']);
    $selection = ['user_id' => (string) $second->id, 'affiliation_id' => $affiliation];

    $this->actingAs($actor)->get(route('memberships.create'))->assertOk()
        ->assertSeeText($first->email)->assertSeeText($second->email)->assertDontSeeText('Add pending membership');
    $this->get(route('memberships.create', ['user_id' => $second->id]))->assertOk()
        ->assertSeeText($second->email)->assertDontSeeText($first->email)
        ->assertSeeText('Demo Club')->assertDontSeeText('Add pending membership');
    $this->get(route('memberships.create', $selection))->assertOk()
        ->assertSeeText($second->email)->assertDontSeeText($first->email)->assertSeeText('Demo Club')
        ->assertSee(route('memberships.create', ['affiliation_id' => $affiliation, 'fresh' => 1]))
        ->assertSee(route('memberships.create', ['user_id' => $second->id, 'fresh' => 1]))
        ->assertSeeText('Add pending membership');
    $this->assertDatabaseCount('user_affiliations', 0);
});

test('membership list search matches literal account and affiliation names within each status', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create(['name' => 'Demo 50% Officer!']);
    $club = c01MembershipAffiliation(['name' => 'Media_Circle']);
    $other = User::factory()->create(['name' => 'Demo 500 Officer']);
    $otherClub = c01MembershipAffiliation(['name' => 'MediaXCircle']);
    $confirmed = ['confirmed_by' => $actor->id, 'confirmed_at' => '2026-11-13 08:00:00'];
    $withdrawnId = c01MembershipFixture($target, $club, [...$confirmed, 'withdrawn_at' => '2026-11-14 08:00:00']);
    $pendingId = c01MembershipFixture($target, $club);
    $confirmedId = c01MembershipFixture($other, $club, $confirmed);
    c01MembershipFixture($other, $otherClub);

    $this->actingAs($actor);
    foreach (['mO 50%', 'FiCeR!', 'eDiA_cI'] as $q) {
        $this->get(route('memberships.index', ['q' => $q]))->assertOk()->assertSeeText($target->email)
            ->assertViewHas('memberships', fn ($rows) => $rows->count() === 1 && (string) $rows->first()->id === $pendingId);
    }
    foreach (['confirmed' => $confirmedId, 'withdrawn' => $withdrawnId] as $state => $id) {
        $this->get(route('memberships.index', ['state' => $state, 'q' => 'eDiA_cI']))->assertOk()
            ->assertViewHas('memberships', fn ($rows) => $rows->count() === 1 && (string) $rows->first()->id === $id);
    }
    $this->get(route('memberships.index', ['q' => str_repeat('z', 255)]))->assertOk()
        ->assertViewHas('memberships', fn ($rows) => $rows->isEmpty());
});

test('membership list search returns to the filtered page independently of the history cursor', function () {
    $actor = c01MembershipActor();
    $club = c01MembershipAffiliation(['name' => 'Outreach Team']);
    $confirmed = ['confirmed_by' => $actor->id, 'confirmed_at' => '2026-11-13 08:00:00'];
    for ($i = 0; $i < 20; $i++) {
        c01MembershipFixture(User::factory()->create(), $club, $confirmed);
    }
    $target = User::factory()->create(['name' => 'Outreach Coordinator']);
    $lab = c01MembershipAffiliation(['name' => 'Media Lab']);
    for ($i = 0; $i < 20; $i++) {
        c01MembershipFixture($target, $lab, ['withdrawn_at' => '2026-11-12 08:00:00']);
    }
    $id = c01MembershipFixture($target, $lab, $confirmed);
    c01MembershipFixture(User::factory()->create(['name' => 'Other member']), $lab, $confirmed);
    $filters = ['state' => 'confirmed', 'q' => 'uTrEaCh'];

    $first = $this->actingAs($actor)->get(route('memberships.index', $filters))->assertOk()->assertDontSeeText($target->email);
    $next = $first->viewData('memberships')->nextPageUrl();
    $this->assertNotNull($next);
    $first->assertSee($next);
    $second = $this->get($next)->assertOk()->assertSeeText($target->email)
        ->assertViewHas('memberships', fn ($rows) => $rows->count() === 1 && (string) $rows->first()->id === $id);
    $listCursor = $first->viewData('memberships')->nextCursor()->encode();
    $formContext = ['list_state' => 'confirmed', 'q' => $filters['q'], 'list_cursor' => $listCursor];

    $attribute = function ($page, string $path): string {
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $url = (new DOMXPath($document))->evaluate('string('.$path.')');
        $this->assertNotSame('', $url);

        return $url;
    };
    $assertUrl = function (string $url, string $route, array $expected) {
        $this->assertSame($route, strtok($url, '?'));
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $params);
        $this->assertEquals($expected, $params);
    };
    $assertUrl($next, route('memberships.index'), [...$filters, 'cursor' => $listCursor]);
    $detailRoute = route('memberships.show', $id);
    $show = $attribute($second, '//main//a[starts-with(@href, "'.$detailRoute.'?")]/@href');
    $assertUrl($show, $detailRoute, $formContext);
    $detail = $this->get($show)->assertOk();
    $history = $detail->viewData('history');
    $historyNext = $history->nextPageUrl();
    $this->assertNotNull($historyNext);
    $detail->assertSee($historyNext);
    $historyCursor = $history->nextCursor()->encode();
    $this->assertNotSame($listCursor, $historyCursor);
    $assertUrl($historyNext, $detailRoute, [...$formContext, 'cursor' => $historyCursor]);
    $historyPage = $this->get($historyNext)->assertOk()
        ->assertViewHas('history', fn ($rows) => $rows->count() === 1 && (string) $rows->first()->id === $id);

    $createRoute = route('memberships.create');
    $create = $attribute($second, '//main//a[starts-with(@href, "'.$createRoute.'?")]/@href');
    $assertUrl($create, $createRoute, $formContext);
    foreach ([$historyPage, $this->get($create)->assertOk()] as $form) {
        $back = $attribute($form, '//main//a[starts-with(@href, "'.route('memberships.index').'?")]/@href');
        $assertUrl($back, route('memberships.index'), [...$filters, 'cursor' => $listCursor]);
        $this->get($back)->assertOk()->assertSeeText($target->email);
    }

    $action = $attribute($detail, '//main//form[@method="post"]/@action');
    $assertUrl($action, route('memberships.update', $id), $formContext);
    $saved = $this->post($action, c01MembershipInput($target, $lab, ['action' => 'withdraw']))
        ->assertRedirect()->assertSessionHasNoErrors();
    $assertUrl($saved->headers->get('Location'), $detailRoute, $formContext);
});

test('membership account search finds users beyond the first page and preserves the selected affiliation', function () {
    $actor = c01MembershipActor();
    $affiliation = c01MembershipAffiliation(['name' => 'Demo Robotics Club']);
    User::factory()->count(20)->create(['name' => 'Demo Outreach Officer']);
    $last = User::factory()->create(['name' => 'Demo Outreach Officer', 'email' => 'officer+rehearsal@directory.example.test']);
    User::factory()->create(['name' => 'Different Member', 'email' => 'different@directory.example.test']);

    $this->actingAs($actor)->get(route('memberships.create', ['account_search' => ' ']))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->count() === 20 && $users->hasMorePages())
        ->assertDontSeeText($last->email);

    $this->get(route('memberships.create', ['account_search' => '+REHEARSAL@directory']))->assertOk()
        ->assertSeeText($last->email)
        ->assertViewHas('users', fn ($users) => $users->pluck('email')->all() === [$last->email]);
    $query = ['account_search' => 'oUtReAcH', 'affiliation_id' => $affiliation];
    $first = $this->get(route('memberships.create', $query))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->count() === 20 && $users->hasMorePages())
        ->assertDontSeeText($last->email);
    $next = $this->get($first->viewData('users')->nextPageUrl())->assertOk()
        ->assertSeeText($last->email)->assertSeeText('Demo Robotics Club')
        ->assertViewHas('users', fn ($users) => $users->pluck('email')->all() === [$last->email]);

    $document = new DOMDocument;
    $this->assertTrue($document->loadHTML($next->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
    $xpath = new DOMXPath($document);
    $select = $xpath->evaluate('string(//main//a[contains(., "'.$last->email.'")]/@href)');
    $this->assertNotSame('', $select);
    $this->get($select)->assertOk()
        ->assertViewHas('userId', (string) $last->id)->assertViewHas('affiliationId', $affiliation)
        ->assertSeeText($last->email)->assertSeeText('Demo Robotics Club')->assertSeeText('Add pending membership');
    $this->assertDatabaseCount('user_affiliations', 0);
});

test('membership account search matches literal punctuation in names and email addresses', function () {
    $actor = c01MembershipActor();
    $match = User::factory()->create(['name' => 'Demo 50% Club', 'email' => 'club_list@example.test']);
    $other = User::factory()->create(['name' => 'Demo 500 Club', 'email' => 'clubxlist@example.test']);
    $this->actingAs($actor);

    foreach (['50%', 'club_list'] as $search) {
        $this->get(route('memberships.create', ['account_search' => $search]))->assertOk()
            ->assertSeeText($match->email)->assertDontSeeText($other->email);
    }
    $this->get(route('memberships.create', ['account_search' => str_repeat('z', 255)]))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->isEmpty());
});

test('membership review shows confirmation and withdrawal in Manila time in the details and retained history', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $confirmedUtc = '2026-12-07 08:24:12.017059';
    $withdrawnUtc = '2026-12-07 16:05:17.750000';
    $old = c01MembershipFixture($target, $affiliation, [
        'confirmed_by' => $actor->id, 'confirmed_at' => $confirmedUtc, 'withdrawn_at' => $withdrawnUtc,
    ]);
    $pending = c01MembershipFixture($target, $affiliation);
    $confirmedLocal = 'December 7, 2026 at 4:24 PM';
    $withdrawnLocal = 'December 8, 2026 at 12:05 AM';

    $this->actingAs($actor)->get(route('memberships.show', $old))->assertOk()
        ->assertSeeText('Confirmed at (Manila)')->assertSeeText('Withdrawn at (Manila)')
        ->assertSeeTextInOrder([$confirmedLocal, $withdrawnLocal, 'Membership history', $confirmedLocal, $withdrawnLocal])
        ->assertDontSeeText($confirmedUtc)->assertDontSeeText($withdrawnUtc);
    $this->get(route('memberships.show', $pending))->assertOk()
        ->assertSeeTextInOrder(['Not confirmed', 'Not withdrawn', 'Membership history', $confirmedLocal, $withdrawnLocal]);
});

test('membership pages escape names and bound the pending queue selectors and retained history', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create(['name' => '<script>alert("member")</script>']);
    $affiliation = c01MembershipAffiliation(['name' => '<img src=x onerror=alert(1)>']);
    $id = c01MembershipFixture($target, $affiliation);
    for ($index = 0; $index < 22; $index++) {
        c01MembershipFixture(User::factory()->create(), c01MembershipAffiliation());
        c01MembershipFixture($target, $affiliation, ['withdrawn_at' => '2026-11-13 09:00:00']);
    }
    $confirmedTarget = User::factory()->create(['name' => 'Confirmed Queue Example']);
    c01MembershipFixture($confirmedTarget, $affiliation, ['confirmed_by' => $actor->id, 'confirmed_at' => '2026-11-13 08:00:00']);
    $retired = c01MembershipAffiliation(['name' => 'Inactive Selector Example', 'active' => false]);
    $response = $this->actingAs($actor)->get(route('memberships.index'))->assertOk();
    $response->assertViewHas('memberships', fn ($memberships) => $memberships->count() === 20 && $memberships->hasMorePages())
        ->assertSee('cursor=', false)->assertDontSee('Confirmed Queue Example');
    $firstPage = $response->viewData('memberships');
    $next = $this->get($firstPage->nextPageUrl())->assertOk()
        ->assertViewHas('memberships', fn ($memberships) => $memberships->count() === 3 && ! $memberships->hasMorePages());
    $this->assertSame([], array_intersect($firstPage->pluck('id')->all(), $next->viewData('memberships')->pluck('id')->all()));
    $this->get(route('memberships.index', ['state' => 'confirmed']))->assertOk()->assertSee('Confirmed Queue Example');
    $this->get(route('memberships.index', ['state' => 'withdrawn']))->assertOk()
        ->assertViewHas('memberships', fn ($memberships) => $memberships->count() === 20);
    $this->get(route('memberships.create'))->assertOk()
        ->assertViewHas('users', fn ($users) => $users->count() === 20 && $users->hasMorePages())
        ->assertViewHas('affiliations', fn ($affiliations) => $affiliations->count() === 20 && $affiliations->hasMorePages())
        ->assertDontSee('Inactive Selector Example');
    $this->get(route('memberships.create', ['user_id' => (string) $target->id, 'affiliation_id' => $retired]))
        ->assertOk()->assertViewHas('canCreate', false);
    $this->get(route('memberships.show', $id))->assertOk()
        ->assertViewHas('history', fn ($history) => $history->count() === 20 && $history->hasMorePages())
        ->assertSee(e($target->name), false)->assertDontSee($target->name, false)
        ->assertSee(e('<img src=x onerror=alert(1)>'), false)->assertDontSee('<img src=x onerror=alert(1)>', false);
    $this->assertDatabaseCount('audit_events', 0);
});

test('membership query boundaries reject unsupported states and array selectors without writes', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->actingAs($actor);
    foreach (['unknown', ['pending']] as $state) {
        $this->get(route('memberships.index', ['state' => $state]))->assertUnprocessable();
    }
    foreach (['user_id', 'affiliation_id'] as $field) {
        $this->get(route('memberships.create', [$field => ['1']]))->assertUnprocessable();
    }
    foreach ([['invalid'], str_repeat('z', 256)] as $search) {
        $this->get(route('memberships.index', ['q' => $search]))->assertUnprocessable();
        $this->get(route('memberships.create', ['account_search' => $search]))->assertUnprocessable();
    }
    $this->get(route('memberships.index', ['cursor' => ['invalid']]))->assertUnprocessable();
    foreach (['not-a-cursor', base64_encode('{"id":1.5,"_pointsToNextItems":true}'), str_repeat('a', 513)] as $cursor) {
        $this->get(route('memberships.index', ['cursor' => $cursor]))->assertUnprocessable();
    }
    $this->get(route('memberships.show', ['membership' => $id, 'cursor' => ['invalid']]))->assertUnprocessable();
    foreach (['users_cursor', 'affiliations_cursor'] as $field) {
        $this->get(route('memberships.create', [$field => ['invalid']]))->assertUnprocessable();
    }
    $this->assertSame($before, c01MembershipStoredState());
});

test('incoherent requester eligibility or confirmation provenance is rejected without repair', function (string $fixture) {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $target->forceFill(match ($fixture) {
        'unknown state' => ['eligibility_state' => 'unknown'],
        'missing confirmation' => ['eligibility_state' => 'confirmed'],
        'self confirmation' => [
            'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $target->id,
            'eligibility_confirmed_at' => '2026-11-13 08:00:00',
        ],
    })->save();
    $input = c01MembershipInput($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->post(route('memberships.store'), $input)->assertConflict();
    try {
        app(MembershipService::class)->create($actor, $input);
        $this->fail('Incoherent requester confirmation was silently accepted or repaired.');
    } catch (HttpException $exception) {
        $this->assertSame(409, $exception->getStatusCode());
    }
    $this->assertSame($before, c01MembershipStoredState());
})->with(['unknown state', 'missing confirmation', 'self confirmation']);

test('missing membership parents and malformed route identities never create evidence', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $before = c01MembershipStoredState();
    $this->actingAs($actor);
    foreach (['user_id', 'affiliation_id'] as $field) {
        $this->post(route('memberships.store'), c01MembershipInput($target, $affiliation, [$field => '999999999']))->assertNotFound();
    }
    $this->get(route('memberships.show', '999999999'))->assertNotFound();
    $this->post(route('memberships.update', '999999999'), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))->assertNotFound();
    foreach (['01', 'not-an-id'] as $id) {
        $this->get(route('memberships.show', $id))->assertNotFound();
        expect(fn () => app(MembershipService::class)->change($actor, $id, c01MembershipInput($target, $affiliation, ['action' => 'confirm'])))
            ->toThrow(ValidationException::class);
    }
    $this->assertSame($before, c01MembershipStoredState());
});

test('validation redisplay retains reviewed revisions key and action until explicit fresh review', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create(['identity_revision' => 7]);
    $affiliation = c01MembershipAffiliation(['revision' => 4]);
    $id = c01MembershipFixture($target, $affiliation);
    $input = c01MembershipInput($target, $affiliation, ['action' => 'confirm', 'reason' => '']);
    $this->actingAs($actor)->post(route('memberships.update', $id), $input)->assertSessionHasErrors('reason');
    app(MembershipService::class)->change($actor, $id, c01MembershipInput($target, $affiliation, ['action' => 'confirm']));
    DB::table('affiliations')->where('id', $affiliation)->update(['revision' => 5]);
    $this->get(route('memberships.show', $id))->assertOk()
        ->assertViewHas('expectedIdentityRevision', '7')->assertViewHas('expectedAffiliationRevision', '4')
        ->assertViewHas('idempotencyKey', $input['idempotency_key'])->assertViewHas('action', 'confirm')
        ->assertViewHas('staleForm', true)->assertViewHas('canConfirm', false)->assertViewHas('canWithdraw', false);
    $this->get(route('memberships.show', $id))->assertOk()
        ->assertViewHas('expectedIdentityRevision', '7')->assertViewHas('expectedAffiliationRevision', '4')
        ->assertViewHas('idempotencyKey', $input['idempotency_key'])->assertViewHas('action', 'confirm')
        ->assertViewHas('staleForm', true)->assertViewHas('canConfirm', false)->assertViewHas('canWithdraw', false);
    $this->get(route('memberships.show', ['membership' => $id, 'fresh' => '1']))->assertOk()
        ->assertViewHas('expectedIdentityRevision', '8')->assertViewHas('expectedAffiliationRevision', '5')
        ->assertViewHas('idempotencyKey', fn ($key) => $key !== $input['idempotency_key'])
        ->assertViewHas('staleForm', false)->assertViewHas('canWithdraw', true);
});

test('failed create reviews stay bound to the selected pair and refresh only explicitly', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create(['identity_revision' => 7]);
    $other = User::factory()->create(['identity_revision' => 12]);
    $affiliation = c01MembershipAffiliation(['revision' => 4]);
    $input = c01MembershipInput($target, $affiliation, ['reason' => '']);
    $url = route('memberships.create', ['user_id' => (string) $target->id, 'affiliation_id' => $affiliation]);
    $this->actingAs($actor)->post(route('memberships.store'), $input)->assertSessionHasErrors('reason')->assertRedirect($url);
    DB::table('users')->where('id', $target->id)->update(['identity_revision' => 8]);
    $this->get($url)->assertOk()->assertViewHas('expectedIdentityRevision', '7')
        ->assertViewHas('idempotencyKey', $input['idempotency_key'])->assertViewHas('staleForm', true)->assertViewHas('canCreate', false);
    $this->get($url)->assertOk()->assertViewHas('expectedIdentityRevision', '7')
        ->assertViewHas('idempotencyKey', $input['idempotency_key'])->assertViewHas('staleForm', true)->assertViewHas('canCreate', false);
    $this->post(route('memberships.store'), $input)->assertSessionHasErrors('reason');
    $this->get(route('memberships.create', ['user_id' => (string) $other->id, 'affiliation_id' => $affiliation]))
        ->assertOk()->assertViewHas('expectedIdentityRevision', '12')->assertViewHas('useOldInput', false)
        ->assertViewHas('idempotencyKey', fn ($key) => $key !== $input['idempotency_key']);
    $this->post(route('memberships.store'), $input)->assertSessionHasErrors('reason');
    $this->get($url.'&fresh=1')->assertOk()->assertViewHas('expectedIdentityRevision', '8')
        ->assertViewHas('useOldInput', false)->assertViewHas('canCreate', true)
        ->assertViewHas('idempotencyKey', fn ($key) => $key !== $input['idempotency_key']);
});

test('failed decisions never carry a reviewed key to another membership or a create screen', function () {
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $first = c01MembershipFixture($target, $affiliation);
    $other = c01MembershipFixture($target, c01MembershipAffiliation());
    $input = c01MembershipInput($target, $affiliation, ['action' => 'confirm', 'reason' => '']);
    $this->actingAs($actor)->post(route('memberships.update', $first), $input)->assertSessionHasErrors('reason');
    $this->get(route('memberships.show', $other))->assertOk()->assertViewHas('useOldInput', false)
        ->assertViewHas('idempotencyKey', fn ($key) => $key !== $input['idempotency_key']);
    $this->post(route('memberships.update', $first), $input)->assertSessionHasErrors('reason');
    $this->get(route('memberships.create'))->assertOk()->assertViewHas('useOldInput', false)
        ->assertViewHas('idempotencyKey', fn ($key) => $key !== $input['idempotency_key']);
});

test('membership writes count successful retries toward a per actor limit', function () {
    $this->freezeTime();
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $input = c01MembershipInput($target, $affiliation);
    $this->actingAs($actor);
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->post(route('memberships.store'), $input)->assertSessionHasNoErrors()->assertRedirect();
    }
    $before = c01MembershipStoredState();
    $this->post(route('memberships.store'), $input)->assertTooManyRequests();
    $this->assertSame($before, c01MembershipStoredState());
    $this->assertDatabaseCount('user_affiliations', 1);
    $this->assertDatabaseCount('audit_events', 1);
    $this->assertDatabaseCount('command_receipts', 1);
    $this->actingAs(c01MembershipActor())->post(route('memberships.store'), c01MembershipInput(User::factory()->create(), $affiliation))
        ->assertSessionHasNoErrors()->assertRedirect();
});

test('membership reads have a separate per actor limit and no destructive endpoint', function () {
    $this->freezeTime();
    $actor = c01MembershipActor();
    $target = User::factory()->create();
    $affiliation = c01MembershipAffiliation();
    $id = c01MembershipFixture($target, $affiliation);
    $before = c01MembershipStoredState();
    $this->actingAs($actor)->delete(route('memberships.show', $id))->assertStatus(405);
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->get(route('memberships.index'))->assertOk();
    }
    $this->get(route('memberships.index'))->assertTooManyRequests();
    $this->assertSame($before, c01MembershipStoredState());
    $this->post(route('memberships.update', $id), c01MembershipInput($target, $affiliation, ['action' => 'confirm']))
        ->assertSessionHasNoErrors()->assertRedirect();
});
