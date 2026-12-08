<?php

use App\Models\User;
use App\Services\AffiliationService;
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

function c01CatalogActor(bool $viaRole = false): User
{
    $actor = User::factory()->create();
    $permission = Permission::findOrCreate('affiliation.manage', 'web');
    if ($viaRole) {
        $role = Role::findOrCreate('affiliation-catalog-reviewer', 'web');
        $role->givePermissionTo($permission);
        $actor->assignRole($role);
    } else {
        $actor->givePermissionTo($permission);
    }

    return $actor;
}

function c01CatalogCreateInput(array $overrides = []): array
{
    return array_replace([
        'kind' => 'organization', 'name' => 'Synthetic Computing Circle',
        'adviser_or_head_name' => 'Sample Adviser', 'reason' => 'Synthetic catalog decision DEMO-01.',
        'idempotency_key' => (string) Str::uuid(),
    ], $overrides);
}

function c01CatalogChangeInput(array $overrides = []): array
{
    return array_replace([
        'action' => 'activate', 'expected_revision' => '0',
        'reason' => 'Synthetic catalog decision DEMO-02.', 'idempotency_key' => (string) Str::uuid(),
    ], $overrides);
}

function c01CatalogFixture(array $overrides = []): string
{
    $name = $overrides['name'] ?? 'Synthetic Circle '.Str::uuid();

    return (string) DB::table('affiliations')->insertGetId(array_replace([
        'kind' => 'organization', 'name' => $name, 'normalized_name' => Str::lower(trim($name)),
        'adviser_or_head_name' => 'Sample Adviser', 'active' => false, 'revision' => 0,
    ], $overrides));
}

function c01CatalogMarkup(string $html): DOMXPath
{
    $document = new DOMDocument;
    expect($document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING))->toBeTrue();

    return new DOMXPath($document);
}

function c01CatalogStoredState(): array
{
    $state = [];
    foreach (['affiliations', 'users', 'user_affiliations', 'audit_events', 'command_receipts'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    return $state;
}

function c01CatalogMembership(User $member, string $affiliation, User $confirmer, bool $confirmed = true, bool $withdrawn = false): void
{
    DB::table('user_affiliations')->insert([
        'user_id' => $member->id, 'affiliation_id' => $affiliation,
        'confirmed_by' => $confirmed ? $confirmer->id : null,
        'confirmed_at' => $confirmed ? '2026-11-03 08:00:00.123456' : null,
        'withdrawn_at' => $withdrawn ? '2026-11-03 09:00:00.123456' : null,
    ]);
}

test('catalog reads and both writes require authentication', function () {
    $id = c01CatalogFixture();
    $before = c01CatalogStoredState();
    foreach (['affiliations.index', 'affiliations.create'] as $route) {
        $this->get(route($route))->assertRedirect(route('login'));
    }
    $this->get(route('affiliations.show', $id))->assertRedirect(route('login'));
    $this->post(route('affiliations.store'), c01CatalogCreateInput())->assertRedirect(route('login'));
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertRedirect(route('login'));
    $this->assertSame($before, c01CatalogStoredState());
});

test('unverified catalog administrators cannot read or write the catalog', function () {
    $actor = c01CatalogActor();
    $actor->forceFill(['email_verified_at' => null])->save();
    $id = c01CatalogFixture();
    $before = c01CatalogStoredState();
    $this->actingAs($actor);
    foreach (['affiliations.index', 'affiliations.create'] as $route) {
        $this->get(route($route))->assertRedirect(route('verification.notice'));
    }
    $this->get(route('affiliations.show', $id))->assertRedirect(route('verification.notice'));
    $this->post(route('affiliations.store'), c01CatalogCreateInput())->assertRedirect(route('verification.notice'));
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertRedirect(route('verification.notice'));
    $this->assertSame($before, c01CatalogStoredState());
});

test('an admin title eligibility authority and global read grants do not authorize catalog administration', function () {
    $actor = User::factory()->create();
    $actor->assignRole(Role::create(['name' => 'admin', 'guard_name' => 'web']));
    foreach (['eligibility.manage', 'audit.view-college'] as $ability) {
        $actor->givePermissionTo(Permission::create(['name' => $ability, 'guard_name' => 'web']));
    }
    $id = c01CatalogFixture(['name' => 'Private Synthetic Catalog Entry']);
    $before = c01CatalogStoredState();
    $this->actingAs($actor);
    foreach (['affiliations.index', 'affiliations.create'] as $route) {
        $this->get(route($route))->assertForbidden()->assertDontSee('Private Synthetic Catalog Entry');
    }
    $this->get(route('affiliations.index', ['q' => 'Private Synthetic']))->assertForbidden()->assertDontSee('Private Synthetic Catalog Entry');
    foreach ([$id, '999999999'] as $target) {
        $this->get(route('affiliations.show', $target))->assertForbidden()->assertDontSee('Private Synthetic Catalog Entry');
        $this->post(route('affiliations.update', $target), c01CatalogChangeInput())->assertForbidden();
    }
    $this->post(route('affiliations.store'), c01CatalogCreateInput())->assertForbidden();
    $this->assertSame($before, c01CatalogStoredState());
});

test('catalog authority rejects wrong guards noncanonical names and other model grants', function (string $fixture) {
    $actor = User::factory()->create();
    $id = c01CatalogFixture();
    $permission = Permission::create([
        'name' => $fixture === 'permission case' ? 'Affiliation.Manage' : 'affiliation.manage',
        'guard_name' => match ($fixture) {
            'permission guard' => 'api', 'guard case' => 'WEB', default => 'web',
        },
    ]);
    if (in_array($fixture, ['role guard', 'role guard case', 'role model case'], true)) {
        $role = Role::create([
            'name' => 'other-catalog-role',
            'guard_name' => match ($fixture) {
                'role guard' => 'api', 'role guard case' => 'WEB', default => 'web',
            },
        ]);
        DB::table('role_has_permissions')->insert(['role_id' => $role->id, 'permission_id' => $permission->id]);
        DB::table('model_has_roles')->insert([
            'role_id' => $role->id, 'model_id' => $actor->id,
            'model_type' => $fixture === 'role model case' ? strtolower($actor->getMorphClass()) : $actor->getMorphClass(),
        ]);
    } else {
        // Raw fixtures qualify the reader even when package APIs would reject the grant.
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission->id, 'model_id' => $actor->id,
            'model_type' => $fixture === 'model case' ? strtolower($actor->getMorphClass()) : $actor->getMorphClass(),
        ]);
    }
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.store'), c01CatalogCreateInput())->assertForbidden();
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertForbidden();
    $this->assertSame($before, c01CatalogStoredState());
})->with(['permission guard', 'guard case', 'permission case', 'model case', 'role guard', 'role guard case', 'role model case']);

test('unsupported permission configuration fails closed for catalog reads and service calls', function (string $setting) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture();
    config([$setting => true]);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->get(route('affiliations.index'))->assertForbidden();
    foreach (['create', 'change'] as $operation) {
        try {
            $operation === 'create'
                ? app(AffiliationService::class)->create($actor, c01CatalogCreateInput())
                : app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput());
            $this->fail('An unsupported permission configuration authorized the catalog command.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
    $this->assertSame($before, c01CatalogStoredState());
})->with(['permission.teams', 'permission.enable_wildcard_permission']);

test('direct and role grants authorize pending or withdrawn actors without granting requester eligibility', function (bool $viaRole, string $state) {
    $actor = c01CatalogActor($viaRole);
    $actor->forceFill(['eligibility_state' => $state])->save();
    $before = $actor->fresh()->getRawOriginal();
    $this->actingAs($actor)->get(route('affiliations.index'))->assertOk();
    $this->get(route('affiliations.create'))->assertOk();
    $this->post(route('affiliations.store'), c01CatalogCreateInput())
        ->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('status', 'affiliation-created');
    $this->assertSame($before, $actor->fresh()->getRawOriginal());
    $this->assertDatabaseCount('user_affiliations', 0);
})->with(['direct pending' => [false, 'pending'], 'role withdrawn' => [true, 'withdrawn']]);

test('catalog creation normalizes display boundaries and records an inactive audited identity', function (string $kind) {
    $actor = c01CatalogActor();
    $input = c01CatalogCreateInput([
        'kind' => $kind, 'name' => '  Synthetic  Computing Circle  ',
        'adviser_or_head_name' => '  Sample  Signatory  ', 'reason' => '  Synthetic decision DEMO-03.  ',
    ]);
    $this->actingAs($actor)->post(route('affiliations.store'), $input)->assertSessionHasNoErrors()->assertRedirect();
    $stored = DB::table('affiliations')->sole();
    $this->assertSame($kind, $stored->kind);
    $this->assertSame('Synthetic  Computing Circle', $stored->name);
    $this->assertSame('synthetic  computing circle', $stored->normalized_name);
    $this->assertSame('Sample  Signatory', $stored->adviser_or_head_name);
    $this->assertSame(0, (int) $stored->active);
    $this->assertSame('0', (string) $stored->revision);
    $audit = DB::table('audit_events')->sole();
    $this->assertSame((string) $actor->id, (string) $audit->actor_id);
    $this->assertSame('affiliation', $audit->subject_type);
    $this->assertSame((string) $stored->id, (string) $audit->subject_id);
    $this->assertSame('affiliation.created', $audit->event_type);
    $this->assertSame('Synthetic decision DEMO-03.', $audit->reason);
    $this->assertNull(json_decode($audit->before, true, 512, JSON_THROW_ON_ERROR));
    $after = json_decode($audit->after, true, 512, JSON_THROW_ON_ERROR);
    $this->assertSame($stored->name, $after['name']);
    $this->assertSame($stored->normalized_name, $after['normalized_name']);
    $this->assertEqualsCanonicalizing(['id', 'kind', 'name', 'normalized_name', 'adviser_or_head_name', 'active', 'revision'], array_keys($after));
    $receipt = DB::table('command_receipts')->sole();
    $this->assertSame('affiliation.catalog', $receipt->operation);
    $this->assertSame((string) $actor->id, (string) $receipt->actor_id);
    $this->assertSame($input['idempotency_key'], $receipt->idempotency_key);
    $expectedResult = [
        'affiliation_id' => (string) $stored->id, 'active' => false,
        'revision' => '0', 'event_key' => $audit->event_key,
    ];
    $storedResult = json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR);
    // MySQL JSON objects may return their keys in a different order.
    ksort($expectedResult);
    ksort($storedResult);
    $this->assertSame($expectedResult, $storedResult);
})->with(['organization', 'department']);

test('catalog updates activation and retirement advance only the catalog revision and retain event history', function () {
    $actor = c01CatalogActor();
    $created = app(AffiliationService::class)->create($actor, c01CatalogCreateInput());
    $id = $created['affiliation_id'];
    $actorBefore = $actor->fresh()->getRawOriginal();
    $createAudit = (array) DB::table('audit_events')->sole();
    $this->actingAs($actor)->post(route('affiliations.update', $id), c01CatalogChangeInput([
        'action' => 'update', 'name' => '  Revised  Circle  ', 'adviser_or_head_name' => '  Next Signatory  ',
    ]))->assertSessionHasNoErrors()->assertRedirect(route('affiliations.show', $id));
    $updated = DB::table('affiliations')->find($id);
    $this->assertSame('Revised  Circle', $updated->name);
    $this->assertSame('revised  circle', $updated->normalized_name);
    $this->assertSame('Next Signatory', $updated->adviser_or_head_name);
    $this->assertSame('organization', $updated->kind);
    $this->assertSame('1', (string) $updated->revision);
    $this->assertSame(0, (int) $updated->active);
    foreach (['activate' => [1, true], 'deactivate' => [2, false]] as $action => [$revision, $active]) {
        $this->post(route('affiliations.update', $id), c01CatalogChangeInput([
            'action' => $action, 'expected_revision' => (string) $revision,
        ]))->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('status', 'affiliation-recorded');
        $current = DB::table('affiliations')->find($id);
        $this->assertSame($active, (bool) $current->active);
        $this->assertSame((string) ($revision + 1), (string) $current->revision);
        $this->assertSame($updated->name, $current->name);
        $this->assertSame($updated->adviser_or_head_name, $current->adviser_or_head_name);
    }
    $this->assertSame($actorBefore, $actor->fresh()->getRawOriginal());
    $this->assertSame($createAudit, (array) DB::table('audit_events')->where('id', $createAudit['id'])->sole());
    $this->assertSame(['affiliation.created', 'affiliation.updated', 'affiliation.activated', 'affiliation.deactivated'], DB::table('audit_events')->orderBy('id')->pluck('event_type')->all());
    $this->assertDatabaseCount('command_receipts', 4);
});

test('catalog names are unique within kind and retirement retains the current name', function () {
    $actor = c01CatalogActor();
    $input = c01CatalogCreateInput();
    $created = app(AffiliationService::class)->create($actor, $input);
    app(AffiliationService::class)->change($actor, $created['affiliation_id'], c01CatalogChangeInput());
    app(AffiliationService::class)->change($actor, $created['affiliation_id'], c01CatalogChangeInput([
        'action' => 'deactivate', 'expected_revision' => '1',
    ]));
    $before = c01CatalogStoredState();
    $duplicate = c01CatalogCreateInput(['name' => '  SYNTHETIC COMPUTING CIRCLE  ']);
    $this->actingAs($actor)->post(route('affiliations.store'), $duplicate)
        ->assertSessionHasErrors('name')->assertRedirect(route('affiliations.create'));
    $this->assertSame($before, c01CatalogStoredState());
    $this->get(route('affiliations.create'))->assertOk()->assertSee($duplicate['idempotency_key']);
    $this->post(route('affiliations.store'), c01CatalogCreateInput(['kind' => 'department']))->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseCount('affiliations', 2);
    $other = c01CatalogFixture(['name' => 'Different Circle', 'revision' => 7]);
    $before = c01CatalogStoredState();
    $rename = c01CatalogChangeInput([
        'action' => 'update', 'expected_revision' => '7', 'name' => $input['name'], 'adviser_or_head_name' => 'Other Signatory',
    ]);
    $this->post(route('affiliations.update', $other), $rename)
        ->assertSessionHasErrors('name')->assertRedirect(route('affiliations.show', $other));
    $this->assertSame($before, c01CatalogStoredState());
    $this->get(route('affiliations.show', $other))->assertOk()
        ->assertSee('value="7"', false)->assertSee($rename['idempotency_key']);
});

test('renaming releases the old name while keeping the affiliation identity and prior snapshot', function () {
    $actor = c01CatalogActor();
    $first = app(AffiliationService::class)->create($actor, c01CatalogCreateInput());
    $beforeAudit = (array) DB::table('audit_events')->sole();
    app(AffiliationService::class)->change($actor, $first['affiliation_id'], c01CatalogChangeInput([
        'action' => 'update', 'name' => 'Renamed Circle', 'adviser_or_head_name' => 'New Signatory',
    ]));
    $second = app(AffiliationService::class)->create($actor, c01CatalogCreateInput());
    $this->assertNotSame($first['affiliation_id'], $second['affiliation_id']);
    $this->assertSame('Renamed Circle', DB::table('affiliations')->where('id', $first['affiliation_id'])->value('name'));
    $this->assertSame($beforeAudit, (array) DB::table('audit_events')->where('id', $beforeAudit['id'])->sole());
});

test('invalid create input fails both HTTP and direct service validation without writes', function (string $field, mixed $value) {
    $actor = c01CatalogActor();
    $input = c01CatalogCreateInput([$field => $value]);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.store'), $input)->assertSessionHasErrors($field);
    expect(fn () => app(AffiliationService::class)->create($actor, $input))->toThrow(ValidationException::class);
    $this->assertSame($before, c01CatalogStoredState());
})->with([
    'unknown kind' => ['kind', 'committee'], 'noncanonical kind' => ['kind', 'Organization'],
    'blank name' => ['name', '  '], 'long name' => ['name', str_repeat('a', 161)],
    'blank signatory' => ['adviser_or_head_name', '  '], 'long signatory' => ['adviser_or_head_name', str_repeat('a', 161)],
    'blank reason' => ['reason', '  '], 'long reason' => ['reason', str_repeat('a', 1001)],
    'invalid key' => ['idempotency_key', 'not-a-uuid'],
    'uppercase key' => ['idempotency_key', 'AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA'],
    'wrong key version' => ['idempotency_key', 'aaaaaaaa-aaaa-1aaa-8aaa-aaaaaaaaaaaa'],
    'forged active' => ['active', true], 'forged revision' => ['revision', '5'],
    'forged normalized name' => ['normalized_name', 'forged'], 'forged id' => ['id', '99'],
    'forged action' => ['action', 'activate'], 'forged expected revision' => ['expected_revision', '0'],
]);

test('invalid change input fails both boundaries without consuming the key', function (string $field, mixed $value) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture();
    $input = c01CatalogChangeInput([
        'action' => 'update', 'name' => 'Changed Circle', 'adviser_or_head_name' => 'Changed Signatory', $field => $value,
    ]);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), $input)->assertSessionHasErrors($field);
    expect(fn () => app(AffiliationService::class)->change($actor, $id, $input))->toThrow(ValidationException::class);
    $this->assertSame($before, c01CatalogStoredState());
})->with([
    'unknown action' => ['action', 'delete'], 'missing name' => ['name', null],
    'blank signatory' => ['adviser_or_head_name', '  '], 'long reason' => ['reason', str_repeat('a', 1001)],
    'leading zero revision' => ['expected_revision', '01'], 'negative revision' => ['expected_revision', '-1'],
    'fraction revision' => ['expected_revision', '1.0'], 'integer revision' => ['expected_revision', 0],
    'overlong revision' => ['expected_revision', str_repeat('9', 21)],
    'forged kind' => ['kind', 'department'], 'forged active' => ['active', true],
    'forged revision' => ['revision', '2'], 'forged normalized name' => ['normalized_name', 'forged'],
    'forged id' => ['id', '99'],
]);

test('catalog text boundaries accept 160 characters and a 1000 character reason', function () {
    $actor = c01CatalogActor();
    $name = str_repeat('é', 160);
    $result = app(AffiliationService::class)->create($actor, c01CatalogCreateInput([
        'name' => $name, 'adviser_or_head_name' => str_repeat('b', 160), 'reason' => str_repeat('c', 1000),
    ]));
    $stored = DB::table('affiliations')->find($result['affiliation_id']);
    $this->assertSame($name, $stored->name);
    $this->assertSame($name, $stored->normalized_name);
    $this->assertSame(str_repeat('b', 160), $stored->adviser_or_head_name);
    $this->assertSame(str_repeat('c', 1000), DB::table('audit_events')->value('reason'));
});

test('a new key with no effective catalog change conflicts instead of writing history', function (string $action) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['name' => 'Unchanged Circle', 'active' => $action === 'activate']);
    $input = c01CatalogChangeInput(['action' => $action]);
    if ($action === 'update') {
        $input += ['name' => '  Unchanged Circle  ', 'adviser_or_head_name' => '  Sample Adviser  '];
    }
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), $input)->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
})->with(['update', 'activate', 'deactivate']);

test('a stale revision remains stale after catalog values change away and back', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['name' => 'Original Circle']);
    app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput([
        'action' => 'update', 'name' => 'Temporary Circle', 'adviser_or_head_name' => 'Sample Adviser',
    ]));
    app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput([
        'action' => 'update', 'expected_revision' => '1', 'name' => 'Original Circle', 'adviser_or_head_name' => 'Sample Adviser',
    ]));
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
    $this->assertSame('2', (string) DB::table('affiliations')->where('id', $id)->value('revision'));
});

test('catalog revisions preserve exact large integers and reject exhaustion without consuming a new key', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['revision' => '9007199254740993']);
    $result = app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput(['expected_revision' => '9007199254740993']));
    $this->assertSame('9007199254740994', $result['revision']);
    $this->assertSame('9007199254740994', (string) DB::table('affiliations')->where('id', $id)->value('revision'));
    $maximum = DB::getDriverName() === 'sqlite' ? '9223372036854775807' : '18446744073709551615';
    DB::table('affiliations')->where('id', $id)->update(['revision' => $maximum]);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), c01CatalogChangeInput([
        'action' => 'deactivate', 'expected_revision' => $maximum,
    ]))->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
});

test('normalized create retry returns the one inactive identity and historical receipt', function () {
    $actor = c01CatalogActor();
    $input = c01CatalogCreateInput(['name' => '  Synthetic Computing Circle  ', 'reason' => '  Synthetic decision.  ']);
    $first = app(AffiliationService::class)->create($actor, $input);
    $this->assertFalse($first['replayed']);
    $before = c01CatalogStoredState();
    $replayed = app(AffiliationService::class)->create($actor, array_replace($input, ['name' => trim($input['name']), 'reason' => trim($input['reason'])]));
    $expectedReplay = [...$first, 'replayed' => true];
    ksort($expectedReplay);
    ksort($replayed);
    $this->assertSame($expectedReplay, $replayed);
    $this->assertSame($before, c01CatalogStoredState());
    $this->assertDatabaseCount('affiliations', 1);
});

test('a matching change retry precedes stale revision and never restores the former state', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture();
    $input = c01CatalogChangeInput();
    $first = app(AffiliationService::class)->change($actor, $id, $input);
    app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput(['action' => 'deactivate', 'expected_revision' => '1']));
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), $input)
        ->assertRedirect(route('affiliations.show', $id))->assertSessionHas('status', 'affiliation-replayed');
    $replayed = app(AffiliationService::class)->change($actor, $id, $input);
    $expectedReplay = [...$first, 'replayed' => true];
    ksort($expectedReplay);
    ksort($replayed);
    $this->assertSame($expectedReplay, $replayed);
    $this->assertSame($before, c01CatalogStoredState());
    $this->assertSame(0, (int) DB::table('affiliations')->where('id', $id)->value('active'));
});

test('a used change key cannot alter target action revision reason or update fields', function (string $field) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture();
    $other = c01CatalogFixture();
    $input = c01CatalogChangeInput(['action' => 'update', 'name' => 'Revised Circle', 'adviser_or_head_name' => 'Revised Signatory']);
    app(AffiliationService::class)->change($actor, $id, $input);
    $target = $field === 'target' ? $other : $id;
    $retry = array_replace($input, match ($field) {
        'action' => ['action' => 'activate'], 'expected_revision' => ['expected_revision' => '1'],
        'reason' => ['reason' => 'A changed reason.'], 'name' => ['name' => 'A different name'],
        'adviser_or_head_name' => ['adviser_or_head_name' => 'Different Signatory'], default => [],
    });
    if ($field === 'action') {
        unset($retry['name'], $retry['adviser_or_head_name']);
    }
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $target), $retry)->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
})->with(['target', 'action', 'expected_revision', 'reason', 'name', 'adviser_or_head_name']);

test('create and change share one operation namespace without key reuse and actors retain independent keys', function () {
    $actor = c01CatalogActor();
    $otherActor = c01CatalogActor();
    $input = c01CatalogCreateInput();
    $created = app(AffiliationService::class)->create($actor, $input);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $created['affiliation_id']), c01CatalogChangeInput(['idempotency_key' => $input['idempotency_key']]))->assertConflict();
    $this->post(route('affiliations.store'), array_replace($input, ['name' => 'Changed Payload Circle']))->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
    $this->actingAs($otherActor)->post(route('affiliations.store'), array_replace($input, ['name' => 'Other Actor Circle']))->assertSessionHasNoErrors()->assertRedirect();
    $this->assertDatabaseCount('command_receipts', 2);
});

test('raw grant revocation denies warmed readers and both new commands and completed retries', function (string $grantPath) {
    $actor = c01CatalogActor($grantPath !== 'direct');
    $create = c01CatalogCreateInput();
    $created = app(AffiliationService::class)->create($actor, $create);
    $id = $created['affiliation_id'];
    $change = c01CatalogChangeInput();
    app(AffiliationService::class)->change($actor, $id, $change);
    $actor->load('roles.permissions', 'permissions');
    $this->assertTrue($actor->can('affiliation.manage'));
    // Intentionally bypass package cache invalidation to exercise current authority reads.
    match ($grantPath) {
        'direct' => DB::table('model_has_permissions')->where('model_id', $actor->id)->delete(),
        'role' => DB::table('model_has_roles')->where('model_id', $actor->id)->delete(),
        'role permission' => DB::table('role_has_permissions')->delete(),
    };
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->get(route('affiliations.index'))->assertForbidden();
    $this->get(route('affiliations.show', $id))->assertForbidden();
    $this->post(route('affiliations.store'), c01CatalogCreateInput(['name' => 'New Circle']))->assertForbidden();
    $this->post(route('affiliations.store'), $create)->assertForbidden();
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput(['action' => 'deactivate', 'expected_revision' => '1']))->assertForbidden();
    $this->post(route('affiliations.update', $id), $change)->assertForbidden();
    foreach ([
        'new create' => fn () => app(AffiliationService::class)->create($actor, c01CatalogCreateInput(['name' => 'New Service Circle'])),
        'create retry' => fn () => app(AffiliationService::class)->create($actor, $create),
        'new change' => fn () => app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput(['action' => 'deactivate', 'expected_revision' => '1'])),
        'change retry' => fn () => app(AffiliationService::class)->change($actor, $id, $change),
    ] as $operation => $command) {
        try {
            $command();
            $this->fail('The service accepted '.$operation.' after current authority was revoked.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode(), $operation);
        }
        $this->assertSame($before, c01CatalogStoredState(), $operation);
    }
})->with(['direct', 'role', 'role permission']);

test('the service rechecks current email verification instead of trusting the actor instance', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture();
    $this->assertTrue($actor->hasVerifiedEmail());
    $this->assertTrue($actor->can('affiliation.manage'));
    DB::table('users')->where('id', $actor->id)->update(['email_verified_at' => null]);
    $before = c01CatalogStoredState();
    foreach (['create', 'change'] as $operation) {
        try {
            $operation === 'create'
                ? app(AffiliationService::class)->create($actor, c01CatalogCreateInput())
                : app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput());
            $this->fail('The catalog service trusted an earlier verified actor.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }
    }
    $this->assertSame($before, c01CatalogStoredState());
});

test('a confirmed open membership blocks activation but not edits or retirement', function () {
    $actor = c01CatalogActor();
    $confirmer = c01CatalogActor();
    $id = c01CatalogFixture();
    c01CatalogMembership($actor, $id, $confirmer);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->get(route('affiliations.show', $id))->assertOk()
        ->assertSeeText('Another authorized administrator must activate it.')->assertDontSee('value="activate"', false);
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertForbidden();
    $this->assertSame($before, c01CatalogStoredState());
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput([
        'action' => 'update', 'name' => 'Edited Own Circle', 'adviser_or_head_name' => 'Next Signatory',
    ]))->assertSessionHasNoErrors()->assertRedirect();
    app(AffiliationService::class)->change($confirmer, $id, c01CatalogChangeInput(['expected_revision' => '1']));
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput(['action' => 'deactivate', 'expected_revision' => '2']))->assertSessionHasNoErrors()->assertRedirect();
    $this->assertSame($before['user_affiliations'], c01CatalogStoredState()['user_affiliations']);
    $this->assertSame($before['users'], c01CatalogStoredState()['users']);
});

test('unconfirmed or withdrawn own memberships do not block activation', function (bool $confirmed, bool $withdrawn) {
    $actor = c01CatalogActor();
    $confirmer = User::factory()->create();
    $id = c01CatalogFixture();
    c01CatalogMembership($actor, $id, $confirmer, $confirmed, $withdrawn);
    $before = DB::table('user_affiliations')->get()->map(fn ($row) => (array) $row)->all();
    $this->actingAs($actor)->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertSessionHasNoErrors()->assertRedirect();
    $this->assertSame(1, (int) DB::table('affiliations')->where('id', $id)->value('active'));
    $this->assertSame($before, DB::table('user_affiliations')->get()->map(fn ($row) => (array) $row)->all());
})->with(['unconfirmed open' => [false, false], 'confirmed withdrawn' => [true, true], 'unconfirmed withdrawn' => [false, true]]);

test('activation replay rechecks a new own membership and never reactivates retired state', function () {
    $actor = c01CatalogActor();
    $other = c01CatalogActor();
    $id = c01CatalogFixture();
    $input = c01CatalogChangeInput();
    app(AffiliationService::class)->change($actor, $id, $input);
    app(AffiliationService::class)->change($other, $id, c01CatalogChangeInput(['action' => 'deactivate', 'expected_revision' => '1']));
    c01CatalogMembership($actor, $id, $other);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), $input)->assertForbidden();
    $this->assertSame($before, c01CatalogStoredState());
    DB::table('user_affiliations')->update(['withdrawn_at' => '2026-11-03 10:00:00.123456']);
    $before = c01CatalogStoredState();
    $this->post(route('affiliations.update', $id), $input)->assertRedirect()->assertSessionHas('status', 'affiliation-replayed');
    $this->assertSame($before, c01CatalogStoredState());
    $this->assertSame(0, (int) DB::table('affiliations')->where('id', $id)->value('active'));
});

test('catalog commands preserve users memberships grants scopes and earlier evidence', function () {
    $actor = c01CatalogActor();
    $member = User::factory()->create(['identity_revision' => 9, 'email_revision' => 2]);
    $id = c01CatalogFixture();
    c01CatalogMembership($member, $id, $actor);
    c01CatalogMembership($member, $id, $actor, true, true);
    $resource = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Synthetic Catalog Room']);
    DB::table('staff_scopes')->insert([
        'user_id' => $member->id, 'resource_id' => $resource, 'capability' => 'reservation.view-assigned',
        'active' => true, 'assigned_at' => '2026-11-03 08:00:00', 'revision' => 3,
    ]);
    $permission = Permission::create(['name' => 'resource.manage', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'retained-catalog-member-role', 'guard_name' => 'web']);
    $role->givePermissionTo($permission);
    $member->assignRole($role);
    $member->givePermissionTo($permission);
    $retained = [];
    foreach (['users', 'user_affiliations', 'staff_scopes', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
        $retained[$table] = DB::table($table)->get()->map(fn ($row) => (array) $row)->all();
    }
    app(AffiliationService::class)->create($actor, c01CatalogCreateInput([
        'actor_id' => $member->id, 'eligibility_state' => 'confirmed', 'user_id' => $member->id,
        'confirmed_by' => $actor->id, 'roles' => ['admin'], 'permissions' => ['eligibility.manage'],
    ]));
    $audit = (array) DB::table('audit_events')->sole();
    $receipt = (array) DB::table('command_receipts')->sole();
    $this->assertSame((string) $actor->id, (string) $audit['actor_id']);
    app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput());
    app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput(['action' => 'deactivate', 'expected_revision' => '1']));
    foreach ($retained as $table => $rows) {
        $this->assertEqualsCanonicalizing($rows, DB::table($table)->get()->map(fn ($row) => (array) $row)->all(), $table);
    }
    $this->assertSame($audit, (array) DB::table('audit_events')->where('id', $audit['id'])->sole());
    $this->assertSame($receipt, (array) DB::table('command_receipts')->where('id', $receipt['id'])->sole());
});

test('affiliation catalog search matches literal names and advisers within the selected status', function () {
    c01CatalogFixture(['name' => 'Design 50% Guild!', 'adviser_or_head_name' => 'Nora_Cruz']);
    c01CatalogFixture(['name' => 'Design 500 Guild', 'adviser_or_head_name' => 'NoraXCruz']);
    c01CatalogFixture(['kind' => 'department', 'name' => 'Media Studies', 'adviser_or_head_name' => 'Nora_Cruz', 'active' => true]);
    $this->actingAs(c01CatalogActor());

    foreach (['eSiGn 50%', 'GuIlD!', 'oRa_cR'] as $search) {
        $this->get(route('affiliations.index', ['q' => $search]))->assertOk()
            ->assertSeeText('Design 50% Guild!')
            ->assertViewHas('affiliations', fn ($rows) => $rows->pluck('name')->all() === ['Design 50% Guild!']);
    }
    $this->get(route('affiliations.index', ['state' => 'active', 'q' => 'oRa_cR']))->assertOk()
        ->assertSeeText('Media Studies')
        ->assertViewHas('affiliations', fn ($rows) => $rows->pluck('name')->all() === ['Media Studies']);
    $this->get(route('affiliations.index', ['q' => str_repeat('z', 255)]))->assertOk()
        ->assertViewHas('affiliations', fn ($rows) => $rows->isEmpty());
    foreach ([['invalid'], str_repeat('z', 256)] as $search) {
        $this->get(route('affiliations.index', ['q' => $search]))->assertUnprocessable();
    }
});

test('affiliation catalog search keeps the filtered page through forms and their redirects', function (bool $creating) {
    for ($i = 1; $i <= 20; $i++) {
        c01CatalogFixture(['name' => "Outreach group {$i}", 'active' => true]);
    }
    $id = c01CatalogFixture(['name' => 'Media Society', 'adviser_or_head_name' => 'Outreach Adviser', 'active' => true]);
    c01CatalogFixture(['name' => 'Unrelated active group', 'active' => true]);
    c01CatalogFixture(['name' => 'Inactive outreach group']);

    $filters = ['state' => 'active', 'q' => 'uTrEaCh'];
    $first = $this->actingAs(c01CatalogActor())->get(route('affiliations.index', $filters))->assertOk()->assertDontSeeText('Media Society');
    $next = $first->viewData('affiliations')->nextPageUrl();
    $this->assertNotNull($next);
    $first->assertSee($next);
    parse_str(parse_url($next, PHP_URL_QUERY), $context);
    $this->assertSame($filters['state'], $context['state'] ?? null);
    $this->assertSame($filters['q'], $context['q'] ?? null);
    $this->assertNotEmpty($context['cursor'] ?? null);
    $second = $this->get($next)->assertOk()->assertSeeText('Media Society')
        ->assertViewHas('affiliations', fn ($rows) => $rows->pluck('name')->all() === ['Media Society']);

    $assertDestination = function (string $url, string $route) use ($context) {
        $this->assertSame($route, strtok($url, '?'));
        parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
        $this->assertEquals($context, $query);
    };
    $linkTo = static fn (DOMXPath $page, string $route): string => $page->evaluate('string(//main//a[starts-with(@href, "'.$route.'?")]/@href)');
    $formRoute = $creating ? route('affiliations.create') : route('affiliations.show', $id);
    $list = c01CatalogMarkup($second->getContent());
    $open = $linkTo($list, $formRoute);
    $assertDestination($open, $formRoute);
    $form = c01CatalogMarkup($this->get($open)->assertOk()->getContent());
    $back = $linkTo($form, route('affiliations.index'));
    $assertDestination($back, route('affiliations.index'));
    $this->get($back)->assertOk()->assertSeeText('Media Society');

    $postRoute = $creating ? route('affiliations.store') : route('affiliations.update', $id);
    $forms = $form->query('//main//form[@method="post"]/@action');
    $this->assertGreaterThan(0, $forms->length);
    foreach ($forms as $action) {
        $assertDestination($action->value, $postRoute);
    }
    $action = $forms->item(0)->value;
    $input = $creating ? c01CatalogCreateInput() : c01CatalogChangeInput(['action' => 'deactivate']);
    $invalid = $this->post($action, [...$input, 'reason' => ''])->assertSessionHasErrors('reason')->assertRedirect();
    $assertDestination($invalid->headers->get('Location'), $formRoute);
    $this->get($invalid->headers->get('Location'))->assertOk();
    $saved = $this->post($action, $input)->assertSessionHasNoErrors()->assertRedirect();
    $savedId = $creating ? DB::table('affiliations')->where('name', $input['name'])->soleValue('id') : $id;
    $detail = $saved->headers->get('Location');
    $assertDestination($detail, route('affiliations.show', $savedId));
    $savedForm = c01CatalogMarkup($this->get($detail)->assertOk()->getContent());
    $assertDestination($linkTo($savedForm, route('affiliations.index')), route('affiliations.index'));
})->with(['create' => [true], 'change status' => [false]]);

test('catalog pages escape display text bound listings and expose only supported filters', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['name' => '<script>alert("catalog")</script>', 'adviser_or_head_name' => '<img src=x onerror=alert(1)>']);
    for ($index = 0; $index < 24; $index++) {
        c01CatalogFixture();
    }
    c01CatalogFixture(['name' => 'Only Active Circle', 'active' => true]);
    $response = $this->actingAs($actor)->get(route('affiliations.index'))->assertOk();
    $response->assertSee('cursor=', false)->assertViewHas('affiliations', fn ($affiliations) => $affiliations->count() === 20 && $affiliations->hasMorePages());
    $response->assertDontSee('Only Active Circle');
    $this->get(route('affiliations.index', ['state' => 'active']))->assertOk()->assertSee('Only Active Circle');
    $this->get(route('affiliations.index', ['state' => 'unknown']))->assertUnprocessable();
    $this->get(route('affiliations.index', ['state' => ['inactive']]))->assertUnprocessable();
    $this->get(route('affiliations.show', $id))->assertOk()
        ->assertSee(e('<script>alert("catalog")</script>'), false)->assertDontSee('<script>alert("catalog")</script>', false)
        ->assertSee(e('<img src=x onerror=alert(1)>'), false)->assertDontSee('<img src=x onerror=alert(1)>', false);
    $this->get(route('affiliations.show', '999999999'))->assertNotFound();
    $this->post(route('affiliations.update', '999999999'), c01CatalogChangeInput())->assertNotFound();
    $this->assertDatabaseCount('audit_events', 0);
});

test('saved affiliation confirmation names the created record and stays on its own detail page', function () {
    $input = c01CatalogCreateInput();
    $created = $this->actingAs(c01CatalogActor())->post(route('affiliations.store'), $input);
    $id = (string) DB::table('affiliations')->sole()->id;
    $show = route('affiliations.show', $id);
    $created->assertRedirect($show)->assertSessionHas('status', 'affiliation-created')
        ->assertSessionHas('affiliation_status_target', fn ($target) => $target === $id);
    $cookie = config('session.cookie');
    $page = $this->withCookie($cookie, $created->getCookie($cookie)->getValue())->get($show)->assertOk();
    $markup = c01CatalogMarkup($page->getContent());
    $this->assertSame($input['name'], $markup->evaluate('normalize-space(//main//h1)'));
    $this->assertStringContainsString($input['name'].' was created.', $markup->evaluate('normalize-space(//main//*[@role="status"])'));
    $this->assertCount(1, $markup->query('//details[not(@open)][.//input[@name="action" and @value="update"]]'));
    $this->assertCount(1, $markup->query('//details[@open][.//input[@name="action" and @value="activate"]]'));

    $this->post(route('affiliations.store'), $input)->assertRedirect($show)
        ->assertSessionHas('status', 'affiliation-replayed')->assertSessionHas('affiliation_status_target', $id);
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertRedirect($show)
        ->assertSessionHas('status', 'affiliation-recorded')->assertSessionHas('affiliation_status_target', $id);
    $other = $this->get(route('affiliations.show', c01CatalogFixture()))->assertOk();
    $this->assertCount(0, c01CatalogMarkup($other->getContent())->query('//main//*[@role="status"]'));
});

test('saved affiliation opens the failed action and retains its own reason and key', function (string $action) {
    $id = c01CatalogFixture(['active' => true]);
    $show = route('affiliations.show', $id);
    $statePanel = '//details[.//input[@name="action" and @value="deactivate"]]';
    $editPanel = '//details[.//input[@name="action" and @value="update"]]';
    $page = $this->actingAs(c01CatalogActor())->get($show)->assertOk();
    $markup = c01CatalogMarkup($page->getContent());
    $this->assertCount(1, $markup->query($statePanel.'[not(@open)]'));
    $this->assertCount(1, $markup->query($editPanel.'[not(@open)]'));

    $input = c01CatalogChangeInput(['action' => $action, 'name' => 'Draft affiliation name']);
    $failure = $this->post(route('affiliations.update', $id), $input)->assertRedirect($show)
        ->assertSessionHasErrors($action === 'update' ? 'adviser_or_head_name' : 'name');
    $cookie = config('session.cookie');
    $page = $this->withCookie($cookie, $failure->getCookie($cookie)->getValue())->get($show)->assertOk();
    $markup = c01CatalogMarkup($page->getContent());
    $failed = $action === 'update' ? $editPanel : $statePanel;
    $other = $action === 'update' ? $statePanel : $editPanel;
    $this->assertCount(1, $markup->query($failed.'[@open]'));
    $this->assertCount(1, $markup->query($other.'[not(@open)]'));
    $this->assertSame($input['reason'], $markup->evaluate('string('.$failed.'//textarea[@name="reason"])'));
    $this->assertSame($input['idempotency_key'], $markup->evaluate('string('.$failed.'//input[@name="idempotency_key"]/@value)'));
    $this->assertNotSame($input['idempotency_key'], $markup->evaluate('string('.$other.'//input[@name="idempotency_key"]/@value)'));
    $fresh = $this->get(route('affiliations.show', ['affiliation' => $id, 'fresh' => 1, 'edit' => 1]))->assertOk();
    $this->assertCount(1, c01CatalogMarkup($fresh->getContent())->query($editPanel.'[@open]'));
})->with(['update', 'deactivate']);

test('validation redisplay retains the reviewed revision and activation key until a fresh review', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['revision' => 7]);
    $input = c01CatalogChangeInput(['expected_revision' => '7', 'reason' => '']);
    $this->actingAs($actor)->post(route('affiliations.update', $id), $input)->assertSessionHasErrors('reason');
    app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput(['expected_revision' => '7']));
    $this->get(route('affiliations.show', $id))->assertOk()
        ->assertSee('value="7"', false)->assertSee('value="'.$input['idempotency_key'].'"', false)
        ->assertSee('value="activate"', false);
    $this->get(route('affiliations.show', $id).'?fresh=1')->assertOk()
        ->assertSee('value="8"', false)->assertDontSee('value="'.$input['idempotency_key'].'"', false)
        ->assertSee('value="deactivate"', false);
});

test('validation input and keys stay bound to their catalog target or the create form', function () {
    $actor = c01CatalogActor();
    $first = c01CatalogFixture(['revision' => 7]);
    $other = c01CatalogFixture(['revision' => 12]);
    $input = c01CatalogChangeInput(['expected_revision' => '7', 'reason' => '']);
    $this->actingAs($actor)->post(route('affiliations.update', $first), $input)->assertSessionHasErrors('reason');
    $this->get(route('affiliations.show', $other))->assertOk()->assertSee('value="12"', false)->assertDontSee($input['idempotency_key']);
    $this->post(route('affiliations.update', $first), $input)->assertSessionHasErrors('reason');
    $this->get(route('affiliations.create'))->assertOk()->assertDontSee($input['idempotency_key']);
    $create = c01CatalogCreateInput(['name' => '']);
    $this->post(route('affiliations.store'), $create)->assertSessionHasErrors('name');
    $this->get(route('affiliations.create'))->assertOk()->assertSee('value="'.$create['idempotency_key'].'"', false);
    $this->post(route('affiliations.store'), $create)->assertSessionHasErrors('name');
    $this->get(route('affiliations.show', $other))->assertOk()->assertDontSee($create['idempotency_key']);
});

test('derived normalized length validation retains the original form key and revision', function (bool $create) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['revision' => 7]);
    // Unicode lowercase expands U+0130 to i plus combining dot, exceeding the storage field.
    $name = str_repeat("\u{0130}", 160);
    $this->assertSame(160, mb_strlen($name, 'UTF-8'));
    $this->assertGreaterThan(160, mb_strlen(Str::lower($name), 'UTF-8'));
    $input = $create
        ? c01CatalogCreateInput(['name' => $name])
        : c01CatalogChangeInput(['action' => 'update', 'expected_revision' => '7', 'name' => $name, 'adviser_or_head_name' => 'Sample Adviser']);
    $before = c01CatalogStoredState();
    $destination = $create ? route('affiliations.create') : route('affiliations.show', $id);
    $this->actingAs($actor)->post($create ? route('affiliations.store') : route('affiliations.update', $id), $input)
        ->assertSessionHasErrors('name')->assertRedirect($destination);
    $this->assertSame($before, c01CatalogStoredState());
    $response = $this->get($destination)->assertOk()->assertSee('value="'.$input['idempotency_key'].'"', false);
    if ($create === false) {
        $response->assertSee('value="7"', false);
    }
})->with(['create' => [true], 'change' => [false]]);

test('catalog writes count successful retries toward the per actor limit', function () {
    $actor = c01CatalogActor();
    $input = c01CatalogCreateInput();
    $this->actingAs($actor);
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->post(route('affiliations.store'), $input)->assertSessionHasNoErrors()->assertRedirect();
    }
    $before = c01CatalogStoredState();
    $this->post(route('affiliations.store'), $input)->assertTooManyRequests();
    $this->assertSame($before, c01CatalogStoredState());
    $this->assertDatabaseCount('affiliations', 1);
    $this->assertDatabaseCount('audit_events', 1);
    $other = c01CatalogActor();
    $this->actingAs($other)->post(route('affiliations.store'), c01CatalogCreateInput(['name' => 'Independent Actor Circle']))->assertSessionHasNoErrors()->assertRedirect();
});

test('catalog reads have a separate bounded per actor limit', function () {
    $actor = c01CatalogActor();
    $this->actingAs($actor);
    for ($attempt = 0; $attempt < 60; $attempt++) {
        $this->get(route('affiliations.index'))->assertOk();
    }
    $before = c01CatalogStoredState();
    $this->get(route('affiliations.index'))->assertTooManyRequests();
    $this->assertSame($before, c01CatalogStoredState());
    $this->post(route('affiliations.store'), c01CatalogCreateInput())->assertSessionHasNoErrors()->assertRedirect();
});

test('catalog administration exposes no deletion or merge endpoint', function () {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture();
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->delete(route('affiliations.show', $id))->assertStatus(405);
    $this->post('/admin/affiliations/'.$id.'/merge', ['target_id' => $id])->assertNotFound();
    $this->assertSame($before, c01CatalogStoredState());
});

test('a blanket gate allow does not replace exact catalog authority', function () {
    $actor = User::factory()->create();
    $id = c01CatalogFixture();
    Gate::before(fn () => true);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->get(route('affiliations.index'))->assertForbidden();
    $this->post(route('affiliations.store'), c01CatalogCreateInput())->assertForbidden();
    $this->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertForbidden();
    $this->assertSame($before, c01CatalogStoredState());
});

test('state changes cannot carry detail edits', function (string $action) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture(['active' => $action === 'deactivate']);
    $input = c01CatalogChangeInput(['action' => $action, 'name' => 'Smuggled Name', 'adviser_or_head_name' => 'Smuggled Signatory']);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), $input)->assertSessionHasErrors(['name', 'adviser_or_head_name']);
    expect(fn () => app(AffiliationService::class)->change($actor, $id, $input))->toThrow(ValidationException::class);
    $this->assertSame($before, c01CatalogStoredState());
})->with(['activate', 'deactivate']);

test('incoherent stored catalog data is rejected without a silent repair', function (string $field, mixed $value) {
    $actor = c01CatalogActor();
    $id = c01CatalogFixture([$field => $value]);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.update', $id), c01CatalogChangeInput())->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
})->with([
    'unknown kind' => ['kind', 'committee'], 'blank display name' => ['name', ' '],
    'blank signatory' => ['adviser_or_head_name', ' '], 'wrong normalized name' => ['normalized_name', 'WRONG'],
    'nonboolean active' => ['active', 2],
]);

test('a used create key binds every catalog field and reason', function (string $field, string $value) {
    $actor = c01CatalogActor();
    $input = c01CatalogCreateInput();
    app(AffiliationService::class)->create($actor, $input);
    $before = c01CatalogStoredState();
    $this->actingAs($actor)->post(route('affiliations.store'), array_replace($input, [$field => $value]))->assertConflict();
    $this->assertSame($before, c01CatalogStoredState());
})->with([
    'kind' => ['kind', 'department'], 'name' => ['name', 'Other Circle'],
    'signatory' => ['adviser_or_head_name', 'Other Signatory'], 'reason' => ['reason', 'Another synthetic reason.'],
]);

test('direct catalog calls reject noncanonical target identities', function (string $id) {
    $actor = c01CatalogActor();
    c01CatalogFixture();
    $before = c01CatalogStoredState();
    expect(fn () => app(AffiliationService::class)->change($actor, $id, c01CatalogChangeInput()))->toThrow(ValidationException::class);
    $this->assertSame($before, c01CatalogStoredState());
})->with(['0', '01', '-1', '1.0', 'not-an-id', '999999999999999999999']);
