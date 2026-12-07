<?php

use App\Models\User;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Notification::fake();
});

function ad06SignedVerificationUrl(User $user, array $overrides = []): string
{
    $user = $user->fresh();

    return URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), array_replace([
        'id' => $user->id,
        'hash' => sha1($user->email),
        'email_revision' => (string) $user->email_revision,
    ], $overrides));
}

test('the email verification notice shows the current address and available account actions', function () {
    $user = User::factory()->unverified()->create(['eligibility_state' => 'pending']);

    $this->actingAs($user)->get(route('verification.notice'))->assertOk()
        ->assertSeeText('Check your email')->assertSeeText($user->email)
        ->assertSeeText('Pending approval')
        ->assertSee(route('verification.send'))->assertSee(route('profile.edit'))->assertSee(route('logout'))
        ->assertDontSeeText('A new verification link has been sent');
});

test('a verification delivery failure takes precedence over an earlier sent notice', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->withSession(['verification_delivery_failed' => true, 'status' => 'verification-link-sent'])
        ->get(route('verification.notice'))->assertOk()
        ->assertSeeText('Resend your verification email')
        ->assertSeeText('Your account was saved, but the verification email could not be sent.')
        ->assertSeeText('Resend verification email')->assertDontSeeText('A new verification link has been sent');
});

test('email can be verified', function () {
    $user = User::factory()->unverified()->create(['identity_revision' => 7, 'email_revision' => 3]);
    Event::fake([Verified::class]);

    $this->actingAs($user)->post(route('verification.send'))->assertRedirect()
        ->assertSessionHas('status', 'verification-link-sent');
    $this->get(route('verification.notice'))->assertOk()->assertSeeText('A new verification link has been sent to your current email address.');
    $verificationUrl = null;
    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification, array $channels, User $recipient) use (&$verificationUrl) {
        $verificationUrl = $notification->toMail($recipient)->actionUrl;

        return $channels === ['mail'];
    });
    $this->assertIsString($verificationUrl);
    parse_str(parse_url($verificationUrl, PHP_URL_QUERY), $query);
    $this->assertSame('3', $query['email_revision']);

    $this->get($verificationUrl)->assertRedirect(route('dashboard', absolute: false).'?verified=1');

    $stored = $user->fresh();
    $this->assertTrue($stored->hasVerifiedEmail());
    $this->assertSame('8', (string) $stored->identity_revision);
    $this->assertSame('3', (string) $stored->email_revision);
    $this->assertSame('pending', $stored->eligibility_state);
    $this->assertNull($stored->eligibility_confirmed_by);
    $this->assertNull($stored->eligibility_confirmed_at);
    Event::assertDispatchedTimes(Verified::class, 1);
    $this->assertDatabaseHas('audit_events', [
        'actor_id' => $user->id, 'subject_id' => $user->id, 'event_type' => 'user.email_verified',
    ]);
    $this->assertDatabaseCount('audit_events', 1);
    $this->assertDatabaseCount('command_receipts', 0);
});

test('email is not verified with invalid hash', function () {
    $user = User::factory()->unverified()->create();
    $before = $user->fresh()->getRawOriginal();

    $this->actingAs($user)->get(ad06SignedVerificationUrl($user, ['hash' => sha1('wrong-email')]))
        ->assertForbidden();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
});

test('unverified accounts cannot enter verified routes but can correct their profile and logout', function () {
    $user = User::factory()->unverified()->create();

    $this->actingAs($user)->get('/dashboard')->assertRedirect(route('verification.notice'));
    $this->getJson('/dashboard')->assertForbidden();
    $this->get('/profile')->assertOk();
    $this->post('/logout')->assertRedirect('/');
    $this->assertGuest();
});

test('a verified pending account can view its dashboard without gaining eligibility', function () {
    $user = User::factory()->create(['eligibility_state' => 'pending']);

    $this->actingAs($user)->get('/dashboard')->assertOk()
        ->assertSeeTextInOrder(['Your reservations', 'Personal booking access', 'Pending approval', 'Your email is verified.'])
        ->assertSee(route('availability.rooms'))->assertSee(route('availability.equipment'));

    $this->assertSame('pending', $user->fresh()->eligibility_state);
});

test('verification requires the authenticated owner of the signed link', function () {
    $user = User::factory()->unverified()->create();
    $other = User::factory()->unverified()->create();
    $url = ad06SignedVerificationUrl($user);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($other)->get($url)->assertForbidden();

    $this->assertFalse($user->fresh()->hasVerifiedEmail());
    $this->assertFalse($other->fresh()->hasVerifiedEmail());
    $this->assertDatabaseCount('audit_events', 0);
});

test('verification rejects missing malformed and stale signed email revisions', function (mixed $revision) {
    $user = User::factory()->unverified()->create(['email_revision' => 2]);
    $before = $user->fresh()->getRawOriginal();
    $url = ad06SignedVerificationUrl($user, ['email_revision' => $revision]);

    $this->actingAs($user)->get($url)->assertForbidden();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
})->with([
    'missing' => [null],
    'old revision' => ['1'],
    'leading zero' => ['02'],
    'negative' => ['-2'],
    'fraction' => ['2.0'],
    'exponent' => ['2e0'],
    'array' => [['2']],
    'out of unsigned range' => ['18446744073709551616'],
]);

test('verification rejects tampered and expired signatures without state changes', function () {
    $user = User::factory()->unverified()->create(['email_revision' => 2]);
    $before = $user->fresh()->getRawOriginal();
    $url = ad06SignedVerificationUrl($user);

    $this->actingAs($user)->get(str_replace('email_revision=2', 'email_revision=3', $url))->assertForbidden();
    $this->travel(61)->minutes();
    $this->get($url)->assertForbidden();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
});

test('a valid current verification replay has no additional identity or audit effect', function () {
    $user = User::factory()->unverified()->create(['identity_revision' => 4, 'email_revision' => 2]);
    $url = ad06SignedVerificationUrl($user);
    Event::fake([Verified::class]);

    $this->actingAs($user)->get($url)->assertRedirect();
    $before = $user->fresh()->getRawOriginal();
    $auditBefore = (array) DB::table('audit_events')->sole();
    $this->get($url)->assertRedirect();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertSame($auditBefore, (array) DB::table('audit_events')->sole());
    Event::assertDispatchedTimes(Verified::class, 1);
});

test('returning to an earlier address never revives its old verification link', function () {
    $user = User::factory()->unverified()->create([
        'email' => 'first@example.test', 'identity_revision' => 5, 'email_revision' => 3,
    ]);
    $oldUrl = ad06SignedVerificationUrl($user);

    $this->actingAs($user)->patch('/profile', [
        'name' => $user->name, 'email' => 'second@example.test', 'expected_identity_revision' => '5',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');
    $this->patch('/profile', [
        'name' => $user->name, 'email' => 'first@example.test', 'expected_identity_revision' => '6',
    ])->assertSessionHasNoErrors()->assertRedirect('/profile');

    $this->get($oldUrl)->assertForbidden();
    $this->assertFalse($user->fresh()->hasVerifiedEmail());
    $this->assertSame('5', (string) $user->fresh()->email_revision);
    $this->assertDatabaseCount('audit_events', 2);

    $this->get(ad06SignedVerificationUrl($user->fresh()))->assertRedirect();
    $this->assertTrue($user->fresh()->hasVerifiedEmail());
    $this->assertSame('8', (string) $user->fresh()->identity_revision);
    $this->assertDatabaseCount('audit_events', 3);
});

test('verification reloads identity instead of trusting an already loaded authenticated user', function () {
    $user = User::factory()->unverified()->create(['identity_revision' => 3, 'email_revision' => 1]);
    $url = ad06SignedVerificationUrl($user);
    $this->actingAs($user);
    // A separately completed identity write is a stale-reader fixture, not a concurrency proof.
    DB::table('users')->where('id', $user->id)->update([
        'email' => 'new-current@example.test', 'identity_revision' => 4, 'email_revision' => 2,
    ]);
    $before = $user->fresh()->getRawOriginal();

    $this->get($url)->assertForbidden();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
});

test('verification preserves independent eligibility state and does not use identity revision as link freshness', function (string $state) {
    $confirmer = User::factory()->create();
    $user = User::factory()->unverified()->create(['identity_revision' => 3, 'email_revision' => 1]);
    $url = ad06SignedVerificationUrl($user);
    // These are fixtures for a prior independent decision, not implementation of administration.
    DB::table('users')->where('id', $user->id)->update([
        'eligibility_state' => $state,
        'eligibility_confirmed_by' => $state === 'confirmed' ? $confirmer->id : null,
        'eligibility_confirmed_at' => $state === 'confirmed' ? '2026-10-30 09:00:00.123456' : null,
        'identity_revision' => 4,
    ]);
    $before = $user->fresh();

    $this->actingAs($before)->get(route('verification.notice'))->assertOk()->assertSeeText(match ($state) {
        'pending' => 'Pending approval',
        'confirmed' => 'An administrator has confirmed your requester eligibility.',
        'withdrawn' => 'Your requester eligibility was withdrawn. New reservations are unavailable.',
    });
    $this->get($url)->assertRedirect();

    $stored = $user->fresh();
    $this->assertTrue($stored->hasVerifiedEmail());
    $this->assertSame('5', (string) $stored->identity_revision);
    $this->assertSame('1', (string) $stored->email_revision);
    $this->assertSame($state, $stored->eligibility_state);
    $this->assertSame($before->eligibility_confirmed_by, $stored->eligibility_confirmed_by);
    $this->assertSame($before->getRawOriginal('eligibility_confirmed_at'), $stored->getRawOriginal('eligibility_confirmed_at'));
})->with(['pending', 'confirmed', 'withdrawn']);

test('an audit failure rolls back verification and suppresses its verified event', function () {
    $user = User::factory()->unverified()->create(['identity_revision' => 5, 'email_revision' => 2]);
    $before = $user->fresh()->getRawOriginal();
    Event::fake([Verified::class]);
    $failAudit = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failAudit): void {
        if ($failAudit && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
            $failAudit = false;
            throw new RuntimeException('AD06 verification audit failure');
        }
    });
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->get(ad06SignedVerificationUrl($user)))
        ->toThrow(RuntimeException::class, 'AD06 verification audit failure');

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Event::assertNotDispatched(Verified::class);
});

test('verification resends remain throttled and verified accounts receive no new message', function () {
    $user = User::factory()->unverified()->create();
    $this->actingAs($user);

    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->post(route('verification.send'))->assertRedirect();
    }
    $this->post(route('verification.send'))->assertTooManyRequests();
    Notification::assertSentToTimes($user, VerifyEmail::class, 6);

    $verified = User::factory()->create();
    $this->actingAs($verified)->post(route('verification.send'))->assertRedirect();
    Notification::assertNotSentTo($verified, VerifyEmail::class);
});

test('verification rejects an exhausted identity revision but permits an already verified current replay', function () {
    Event::fake([Verified::class]);
    $maximum = DB::connection()->getDriverName() === 'sqlite'
        ? '9223372036854775807' : '18446744073709551615';
    $user = User::factory()->unverified()->create(['identity_revision' => $maximum, 'email_revision' => 1]);
    $before = $user->fresh()->getRawOriginal();
    $url = ad06SignedVerificationUrl($user);

    $this->actingAs($user)->get($url)->assertConflict();

    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    DB::table('users')->where('id', $user->id)->update(['email_verified_at' => '2026-10-30 08:00:00']);
    $verifiedBefore = $user->fresh()->getRawOriginal();
    $this->get($url)->assertRedirect();
    $this->assertSame($verifiedBefore, $user->fresh()->getRawOriginal());
    $this->assertDatabaseCount('audit_events', 0);
    Event::assertNotDispatched(Verified::class);
});
