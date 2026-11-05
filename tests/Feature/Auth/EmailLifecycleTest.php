<?php

use App\Models\User;
use App\Services\IdentityService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;

beforeEach(function () {
    Notification::fake();
});

test('a changed email resets only the current identity checks for each eligibility state', function (string $state) {
    $confirmer = User::factory()->create();
    $user = User::factory()->create([
        'email' => 'old@example.test',
        'eligibility_state' => $state,
        'eligibility_confirmed_by' => $state === 'confirmed' ? $confirmer->id : null,
        'eligibility_confirmed_at' => $state === 'confirmed' ? '2026-10-30 08:00:00.123456' : null,
        'identity_revision' => 7,
        'email_revision' => 2,
    ]);

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name,
        'email' => 'new@example.test',
        'expected_identity_revision' => '7',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $stored = $user->fresh();
    $this->assertSame('new@example.test', $stored->email);
    $this->assertNull($stored->email_verified_at);
    $this->assertSame($state === 'confirmed' ? 'pending' : $state, $stored->eligibility_state);
    $this->assertNull($stored->eligibility_confirmed_by);
    $this->assertNull($stored->eligibility_confirmed_at);
    $this->assertSame('8', (string) $stored->identity_revision);
    $this->assertSame('3', (string) $stored->email_revision);
    Notification::assertSentToTimes($stored, VerifyEmail::class, 1);
    $event = DB::table('audit_events')->sole();
    $this->assertSame('user.email_changed', $event->event_type);
    $this->assertSame((string) $user->id, (string) $event->actor_id);
    $this->assertSame((string) $user->id, (string) $event->subject_id);
    $before = json_decode($event->before, true, flags: JSON_THROW_ON_ERROR);
    $after = json_decode($event->after, true, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('old@example.test', $before['email']);
    $this->assertSame($state, $before['eligibility_state']);
    $this->assertSame('new@example.test', $after['email']);
    $this->assertSame($stored->eligibility_state, $after['eligibility_state']);
    foreach (['password', 'remember_token', 'verification_url', 'signature'] as $secret) {
        $this->assertArrayNotHasKey($secret, $before);
        $this->assertArrayNotHasKey($secret, $after);
    }
    $this->assertDatabaseCount('command_receipts', 0);
})->with(['pending', 'confirmed', 'withdrawn']);

test('unchanged normalized email preserves confirmation while name edits advance only identity revision', function (bool $changeName) {
    $confirmer = User::factory()->create();
    $user = User::factory()->create([
        'name' => 'Original Name', 'email' => 'same@example.test',
        'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $confirmer->id,
        'eligibility_confirmed_at' => '2026-10-30 08:00:00.123456',
        'identity_revision' => 7, 'email_revision' => 2,
    ]);
    $before = $user->fresh()->getRawOriginal();

    $this->actingAs($user)->patch('/profile', [
        'name' => $changeName ? 'Updated Name' : $user->name,
        'email' => '  same@example.test  ',
        'expected_identity_revision' => '7',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $stored = $user->fresh();
    foreach (['email', 'email_verified_at', 'eligibility_state', 'eligibility_confirmed_by', 'eligibility_confirmed_at', 'email_revision'] as $field) {
        $this->assertSame($before[$field], $stored->getRawOriginal($field), $field);
    }
    $this->assertSame($changeName ? '8' : '7', (string) $stored->identity_revision);
    $this->assertSame($changeName ? 'Updated Name' : 'Original Name', $stored->name);
    $this->assertDatabaseCount('audit_events', $changeName ? 1 : 0);
    if ($changeName) {
        $this->assertSame('user.profile_updated', DB::table('audit_events')->sole()->event_type);
    } else {
        $this->assertSame($before, $stored->getRawOriginal());
    }
    Notification::assertNothingSent();
})->with(['no change' => [false], 'name only' => [true]]);

test('profile editing cannot accept supplied privileges verification or eligibility', function () {
    $user = User::factory()->unverified()->create(['identity_revision' => 3, 'email_revision' => 1]);
    $confirmer = User::factory()->create();

    $this->actingAs($user)->patch('/profile', [
        'name' => 'Changed Name', 'email' => $user->email, 'expected_identity_revision' => '3',
        'email_verified_at' => now()->toDateTimeString(), 'eligibility_state' => 'confirmed',
        'eligibility_confirmed_by' => $confirmer->id, 'eligibility_confirmed_at' => now()->toDateTimeString(),
        'identity_revision' => 99, 'email_revision' => 99, 'roles' => ['administrator'],
        'permissions' => ['eligibility.manage'], 'id' => $confirmer->id,
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $stored = $user->fresh();
    $this->assertSame('Changed Name', $stored->name);
    $this->assertSame('pending', $stored->eligibility_state);
    $this->assertNull($stored->email_verified_at);
    $this->assertNull($stored->eligibility_confirmed_by);
    $this->assertNull($stored->eligibility_confirmed_at);
    $this->assertSame('4', (string) $stored->identity_revision);
    $this->assertSame('1', (string) $stored->email_revision);
    $this->assertTrue($stored->roles()->doesntExist());
    $this->assertTrue($stored->permissions()->doesntExist());
    $this->assertNotSame('Changed Name', $confirmer->fresh()->name);
    Notification::assertNothingSent();
});

test('profile edits reject stale identity revisions without overwriting a separately saved identity', function () {
    $user = User::factory()->create(['identity_revision' => 3, 'email_revision' => 1]);
    $this->actingAs($user);
    DB::table('users')->where('id', $user->id)->update([
        'name' => 'Separately Saved Name', 'email' => 'separately-saved@example.test',
        'email_verified_at' => null, 'identity_revision' => 4, 'email_revision' => 2,
    ]);
    $before = $user->fresh()->getRawOriginal();

    $this->patch('/profile', [
        'name' => 'Stale Name', 'email' => $user->email, 'expected_identity_revision' => '3',
    ])->assertConflict();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
});

test('profile expected revisions must be canonical exact decimal strings', function (mixed $revision) {
    $user = User::factory()->create(['identity_revision' => 3]);
    $before = $user->fresh()->getRawOriginal();

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test', 'expected_identity_revision' => $revision,
    ])->assertSessionHasErrors('expected_identity_revision');

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
})->with([
    'missing' => [null],
    'leading zero' => ['03'],
    'negative' => ['-3'],
    'fraction' => ['3.0'],
    'exponent' => ['3e0'],
    'array' => [['3']],
    'too long' => ['184467440737095516150'],
]);

test('invalid and duplicate profile emails leave identity and audit unchanged', function (string $email) {
    User::factory()->create(['email' => 'taken@example.test']);
    $user = User::factory()->create(['identity_revision' => 3]);
    $before = $user->fresh()->getRawOriginal();

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => $email, 'expected_identity_revision' => '3',
    ])->assertSessionHasErrors('email');

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
})->with(['taken@example.test', 'not-an-email', 'MixedCase@example.test']);

test('email changes preserve memberships active and revoked scopes grants and prior audit history', function () {
    $confirmer = User::factory()->create();
    $user = User::factory()->create([
        'identity_revision' => 4, 'email_revision' => 1, 'eligibility_state' => 'confirmed',
        'eligibility_confirmed_by' => $confirmer->id, 'eligibility_confirmed_at' => '2026-10-30 08:00:00',
    ]);
    $unrelated = User::factory()->create();
    $unrelatedBefore = $unrelated->fresh()->getRawOriginal();
    $affiliation = DB::table('affiliations')->insertGetId([
        'kind' => 'organization', 'name' => 'Synthetic Computing Circle',
        'normalized_name' => 'synthetic computing circle', 'adviser_or_head_name' => 'Sample Adviser', 'active' => true,
    ]);
    foreach ([null, '2026-10-29 12:00:00'] as $withdrawnAt) {
        DB::table('user_affiliations')->insert([
            'user_id' => $user->id, 'affiliation_id' => $affiliation,
            'confirmed_by' => $confirmer->id, 'confirmed_at' => '2026-10-29 08:00:00', 'withdrawn_at' => $withdrawnAt,
        ]);
    }
    $resource = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'AD06 Fixture Room']);
    foreach (['reservation.view-assigned' => true, 'room.observe-assigned' => false] as $capability => $active) {
        DB::table('staff_scopes')->insert([
            'user_id' => $user->id, 'resource_id' => $resource, 'capability' => $capability,
            'active' => $active, 'assigned_at' => '2026-10-29 08:00:00', 'revision' => 2,
        ]);
    }
    $permission = Permission::create(['name' => 'eligibility.manage', 'guard_name' => 'web']);
    $rolePermission = Permission::create(['name' => 'resource.manage', 'guard_name' => 'web']);
    $role = Role::create(['name' => 'ad06.fixture', 'guard_name' => 'web']);
    $role->givePermissionTo($rolePermission);
    $user->assignRole($role);
    $user->givePermissionTo($permission);
    DB::table('audit_events')->insert([
        'actor_id' => $confirmer->id, 'subject_type' => 'user', 'subject_id' => $user->id,
        'event_key' => 'ad06.prior.fixture', 'event_type' => 'fixture.eligibility_confirmed',
        'before' => 'null', 'after' => '{"eligibility_state":"confirmed"}', 'recorded_at' => '2026-10-29 08:00:00',
    ]);
    $membershipsBefore = DB::table('user_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $scopesBefore = DB::table('staff_scopes')->orderBy('capability')->get()->map(fn ($row) => (array) $row)->all();
    $auditBefore = (array) DB::table('audit_events')->sole();

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test', 'expected_identity_revision' => '4',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $this->assertSame($membershipsBefore, DB::table('user_affiliations')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all());
    $this->assertSame($scopesBefore, DB::table('staff_scopes')->orderBy('capability')->get()->map(fn ($row) => (array) $row)->all());
    $this->assertSame($auditBefore, (array) DB::table('audit_events')->where('event_key', 'ad06.prior.fixture')->sole());
    $this->assertSame($unrelatedBefore, $unrelated->fresh()->getRawOriginal());
    $stored = $user->fresh();
    $this->assertTrue($stored->can('eligibility.manage'));
    $this->assertTrue($stored->can('resource.manage'));
    $this->assertSame([$role->id], $stored->roles()->get()->modelKeys());
    $this->assertSame([$permission->id], $stored->permissions()->get()->modelKeys());
    $this->assertDatabaseCount('audit_events', 2);
});

test('a failed email change audit rolls back every identity field and sends no notification', function () {
    $confirmer = User::factory()->create();
    $user = User::factory()->create([
        'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $confirmer->id,
        'eligibility_confirmed_at' => '2026-10-30 08:00:00', 'identity_revision' => 7, 'email_revision' => 2,
    ]);
    $before = $user->fresh()->getRawOriginal();
    $failAudit = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failAudit): void {
        if ($failAudit && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
            $failAudit = false;
            throw new RuntimeException('AD06 profile audit failure');
        }
    });
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->patch('/profile', [
        'name' => 'Changed Name', 'email' => 'changed@example.test', 'expected_identity_revision' => '7',
    ]))->toThrow(RuntimeException::class, 'AD06 profile audit failure');

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
});

test('email notifications wait for the enclosing application transaction and disappear on rollback', function (bool $commit) {
    $user = User::factory()->create(['identity_revision' => 3, 'email_revision' => 1]);
    $before = $user->fresh()->getRawOriginal();
    // RefreshDatabase owns an outer test transaction; this checks application callback ordering only.
    DB::beginTransaction();
    try {
        $this->actingAs($user)->patch('/profile', [
            'name' => $user->name, 'email' => 'changed@example.test', 'expected_identity_revision' => '3',
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');
        Notification::assertNothingSent();
    } catch (Throwable $exception) {
        DB::rollBack();
        throw $exception;
    }

    if ($commit) {
        DB::commit();
        Notification::assertSentToTimes($user, VerifyEmail::class, 1);
        $this->assertSame('changed@example.test', $user->fresh()->email);
        $this->assertDatabaseCount('audit_events', 1);
    } else {
        DB::rollBack();
        $this->assertSame($before, $user->fresh()->getRawOriginal());
        $this->assertDatabaseCount('audit_events', 0);
        Notification::assertNothingSent();
    }
})->with(['commit' => [true], 'rollback' => [false]]);

test('postcommit transport failure preserves the changed identity and offers a resend', function () {
    $user = User::factory()->create(['identity_revision' => 3, 'email_revision' => 1]);
    Notification::shouldReceive('send')->once()->andThrow(new TransportException('Synthetic unavailable transport'));

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test', 'expected_identity_revision' => '3',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile')->assertSessionHas('verification_delivery_failed', true);

    $stored = $user->fresh();
    $this->assertSame('changed@example.test', $stored->email);
    $this->assertNull($stored->email_verified_at);
    $this->assertSame('4', (string) $stored->identity_revision);
    $this->assertSame('2', (string) $stored->email_revision);
    $this->assertDatabaseCount('audit_events', 1);
    $this->assertAuthenticatedAs($stored);

    Notification::fake();
    $this->actingAs($stored)->post(route('verification.send'))->assertRedirect();
    Notification::assertSentToTimes($stored, VerifyEmail::class, 1);
    $this->assertSame('4', (string) $stored->fresh()->identity_revision);
    $this->assertDatabaseCount('audit_events', 1);
});

test('identity and email revisions retain integers beyond floating point precision', function () {
    $user = User::factory()->create([
        'identity_revision' => '9007199254740993', 'email_revision' => '9007199254740993',
    ]);

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test', 'expected_identity_revision' => '9007199254740993',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $stored = $user->fresh();
    $this->assertSame('9007199254740994', (string) $stored->identity_revision);
    $this->assertSame('9007199254740994', (string) $stored->email_revision);
    $event = DB::table('audit_events')->sole();
    $before = json_decode($event->before, true, flags: JSON_THROW_ON_ERROR);
    $after = json_decode($event->after, true, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('9007199254740993', (string) $before['identity_revision']);
    $this->assertSame('9007199254740994', (string) $after['identity_revision']);
});

test('profile changes are throttled before another identity write or notification', function () {
    $user = User::factory()->create();
    $this->actingAs($user);
    for ($revision = 0; $revision < 6; $revision++) {
        $this->patch('/profile', [
            'name' => $user->name, 'email' => 'change'.$revision.'@example.test', 'expected_identity_revision' => (string) $revision,
        ])->assertSessionHasNoErrors()->assertRedirect('/profile');
    }
    $before = $user->fresh()->getRawOriginal();

    $this->patch('/profile', [
        'name' => $user->name, 'email' => 'throttled@example.test', 'expected_identity_revision' => '6',
    ])->assertTooManyRequests();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 6);
    Notification::assertSentToTimes($user, VerifyEmail::class, 6);
});

test('exhausted identity or email revisions reject profile changes without partial writes', function (string $field) {
    $maximum = DB::connection()->getDriverName() === 'sqlite'
        ? '9223372036854775807' : '18446744073709551615';
    $user = User::factory()->create(['identity_revision' => 3, 'email_revision' => 1, $field => $maximum]);
    $before = $user->fresh()->getRawOriginal();

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test',
        'expected_identity_revision' => (string) $user->fresh()->identity_revision,
    ])->assertConflict();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
})->with(['identity_revision', 'email_revision']);

test('profile commands reject incoherent stored eligibility rather than silently repairing it', function (string $shape) {
    $confirmer = User::factory()->create();
    $user = User::factory()->create(['identity_revision' => 3]);
    $invalid = match ($shape) {
        'unknown state' => ['eligibility_state' => 'unknown'],
        'confirmation missing actor' => ['eligibility_state' => 'confirmed', 'eligibility_confirmed_at' => '2026-10-30 08:00:00'],
        'pending with provenance' => ['eligibility_confirmed_by' => $confirmer->id, 'eligibility_confirmed_at' => '2026-10-30 08:00:00'],
        'self confirmation' => ['eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $user->id, 'eligibility_confirmed_at' => '2026-10-30 08:00:00'],
    };
    // D01 leaves these application invariants to the identity service.
    DB::table('users')->where('id', $user->id)->update($invalid);
    $before = $user->fresh()->getRawOriginal();

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test', 'expected_identity_revision' => '3',
    ])->assertConflict();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
})->with(['unknown state', 'confirmation missing actor', 'pending with provenance', 'self confirmation']);

test('mysql profile revisions increment exactly across the signed PHP integer boundary', function () {
    if (DB::connection()->getDriverName() !== 'mysql') {
        $this->markTestSkipped('SQLite INTEGER cannot store revisions above the signed 64-bit range.');
    }
    $user = User::factory()->create([
        'identity_revision' => '9223372036854775807', 'email_revision' => '9223372036854775807',
    ]);

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'changed@example.test',
        'expected_identity_revision' => '9223372036854775807',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $stored = $user->fresh();
    $this->assertSame('9223372036854775808', (string) $stored->identity_revision);
    $this->assertSame('9223372036854775808', (string) $stored->email_revision);
    $after = json_decode(DB::table('audit_events')->sole()->after, true, flags: JSON_THROW_ON_ERROR);
    $this->assertSame('9223372036854775808', $after['identity_revision']);
    $this->assertSame('9223372036854775808', $after['email_revision']);
});

test('a duplicate email at the service write boundary becomes validation failure with no partial identity effects', function () {
    $owner = User::factory()->create(['email' => 'already-owned@example.test']);
    $user = User::factory()->create(['identity_revision' => 3, 'email_revision' => 1]);
    $ownerBefore = $owner->fresh()->getRawOriginal();
    $before = $user->fresh()->getRawOriginal();

    // Bypass HTTP preflight to exercise the storage collision that can occur after validation.
    expect(fn () => app(IdentityService::class)->updateProfile($user, 'Changed Name', $owner->email, '3'))
        ->toThrow(ValidationException::class);

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertSame($ownerBefore, $owner->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
});

test('a guest cannot change an account through the profile endpoint', function () {
    $user = User::factory()->create();
    $before = $user->fresh()->getRawOriginal();

    $this->patch('/profile', [
        'name' => 'Changed Name', 'email' => 'changed@example.test', 'expected_identity_revision' => '0',
    ])->assertRedirect(route('login'));

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
});
