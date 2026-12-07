<?php

use App\Models\User;
use App\Services\IdentityService;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;

test('registration screen can be rendered', function () {
    $this->withoutVite();

    $response = $this->get('/register')->assertOk()->assertSeeText('CICS Laan');

    $document = new DOMDocument;
    $this->assertTrue($document->loadHTML($response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
    $xpath = new DOMXPath($document);
    $this->assertSame('Create an account', $xpath->evaluate('normalize-space(//h1)'));
    $form = $xpath->query('//form[@action="'.route('register').'"]')->item(0);
    $this->assertInstanceOf(DOMElement::class, $form);
    $this->assertSame('POST', strtoupper($form->getAttribute('method')));

    $this->assertSame(1, $xpath->query('.//input[@name="_token" and @type="hidden"]', $form)->length);
    $this->assertSame('Full name', $xpath->evaluate('normalize-space(.//label[@for="name"])', $form));
    $fields = ['name' => ['text', 'name'], 'email' => ['email', 'email'], 'password' => ['password', 'new-password']];
    foreach ($fields as $name => [$type, $autocomplete]) {
        $selector = './/input[@name="'.$name.'" and @type="'.$type.'" and @required and @autocomplete="'.$autocomplete.'"]';
        $this->assertSame(1, $xpath->query($selector, $form)->length, $name);
    }

    $this->assertSame(0, $xpath->query('.//input[@name="password_confirmation"]', $form)->length);
    $this->assertSame('8', $xpath->evaluate('string(.//input[@name="password"]/@minlength)', $form));
    $descriptions = $xpath->evaluate('normalize-space(.//input[@name="password"]/@aria-describedby)', $form);
    $this->assertContains('password-hint', explode(' ', $descriptions));
    $this->assertNotSame('', $xpath->evaluate('normalize-space(.//*[@id="password-hint"])', $form));
    $this->assertSame(1, $xpath->query('.//button[@type="button" and @aria-controls="password"]', $form)->length);
    $this->assertSame(1, $xpath->query('//main//a[@href="'.route('login').'"]')->length);
});

test('new users can register with one password entry', function () {
    Notification::fake();
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
    ]);

    $user = User::query()->where('email', 'test@example.com')->firstOrFail();

    $this->assertAuthenticatedAs($user);
    $response->assertRedirect(route('verification.notice'));
    $this->assertSame('pending', $user->eligibility_state);
    $this->assertNull($user->email_verified_at);
    $this->assertNull($user->eligibility_confirmed_by);
    $this->assertNull($user->eligibility_confirmed_at);
    $this->assertSame('0', (string) $user->identity_revision);
    $this->assertSame('0', (string) $user->email_revision);
    $this->assertTrue($user->roles()->doesntExist());
    $this->assertTrue($user->permissions()->doesntExist());
    Notification::assertSentTo($user, VerifyEmail::class, function (VerifyEmail $notification, array $channels, User $notifiable): bool {
        parse_str(parse_url($notification->toMail($notifiable)->actionUrl, PHP_URL_QUERY), $query);

        return $channels === ['mail'] && $query['email_revision'] === '0';
    });
    $audit = DB::table('audit_events')->where('event_type', 'user.registered')->sole();
    $this->assertSame((string) $user->id, (string) $audit->actor_id);
    $this->assertSame((string) $user->id, (string) $audit->subject_id);
    $this->assertNull(json_decode($audit->before, true, flags: JSON_THROW_ON_ERROR));
    $snapshot = json_decode($audit->after, true, flags: JSON_THROW_ON_ERROR);
    $this->assertArrayNotHasKey('password', $snapshot);
    $this->assertArrayNotHasKey('remember_token', $snapshot);
    $this->assertSame('pending', $snapshot['eligibility_state']);
    $this->get('/dashboard')->assertRedirect(route('verification.notice'));
});

test('invalid registration passwords create no account or verification email', function (array $passwordFields) {
    Notification::fake();

    $this->from(route('register'))->post(route('register'), [
        'name' => 'Test Requester',
        'email' => 'requester@example.test',
        ...$passwordFields,
    ])->assertRedirect(route('register'))->assertSessionHasErrors(['password']);

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
    Notification::assertNothingSent();
})->with([
    'seven characters without confirmation' => [['password' => '1234567']],
    'different supplied confirmation' => [['password' => 'password', 'password_confirmation' => 'different']],
    'empty supplied confirmation' => [['password' => 'password', 'password_confirmation' => '']],
]);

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
        ->assertRedirect(route('verification.notice'));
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

test('registration delivery failure preserves the account session and a resend path', function () {
    Mail::extend('ad06-registration-failure', fn () => new class extends AbstractTransport
    {
        protected function doSend(SentMessage $message): void
        {
            throw new TransportException('Synthetic delivery failure.');
        }

        public function __toString(): string
        {
            return 'ad06-registration-failure';
        }
    });
    config(['mail.default' => 'ad06-registration-failure', 'mail.mailers.ad06-registration-failure' => [
        'transport' => 'ad06-registration-failure',
    ]]);

    $this->post('/register', [
        'name' => 'Retry Requester',
        'email' => 'retry@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('verification.notice'))
        ->assertSessionHas('verification_delivery_failed', true);

    $user = User::query()->where('email', 'retry@example.com')->sole();
    $this->assertAuthenticatedAs($user);
    $this->assertNull($user->email_verified_at);
    $this->assertSame('pending', $user->eligibility_state);
    $this->assertSame(1, DB::table('audit_events')->count());
    $this->get(route('verification.notice'))->assertOk()
        ->assertSeeText('Your account was saved, but the verification email could not be sent.');

    Notification::fake();
    $this->post(route('verification.send'))->assertRedirect()
        ->assertSessionHas('status', 'verification-link-sent');
    Notification::assertSentTo($user, VerifyEmail::class);
    $this->assertSame(1, DB::table('audit_events')->count());
});

test('registration limits repeated attempts before creating more accounts or mail', function () {
    Notification::fake();

    for ($attempt = 0; $attempt < 6; $attempt++) {
        $this->postJson('/register', [])->assertUnprocessable();
    }

    $this->postJson('/register', [
        'name' => 'Limited Requester',
        'email' => 'limited@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertTooManyRequests();

    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
});

test('an email collision at registration storage preserves the existing account and audit', function () {
    Notification::fake();
    $identity = app(IdentityService::class);
    $user = $identity->register('First Requester', 'collision@example.com', 'password');
    $before = $user->fresh()->getRawOriginal();
    $auditBefore = (array) DB::table('audit_events')->sole();

    expect(fn () => $identity->register('Second Requester', 'collision@example.com', 'other-password'))
        ->toThrow(ValidationException::class);

    $this->assertDatabaseCount('users', 1);
    $this->assertSame($before, $user->fresh()->getRawOriginal());
    $this->assertSame($auditBefore, (array) DB::table('audit_events')->sole());
    Notification::assertNothingSent();
});

test('registration audit failure leaves no account login or verification notification', function () {
    Notification::fake();
    $failAudit = true;
    DB::connection()->beforeExecuting(function (string $sql) use (&$failAudit): void {
        if ($failAudit && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
            $failAudit = false;
            throw new RuntimeException('AD06 registration audit failure');
        }
    });
    $this->withoutExceptionHandling();

    expect(fn () => $this->post('/register', [
        'name' => 'Failed Requester',
        'email' => 'failed@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]))->toThrow(RuntimeException::class, 'AD06 registration audit failure');

    $this->assertGuest();
    $this->assertDatabaseCount('users', 0);
    $this->assertDatabaseCount('audit_events', 0);
    Notification::assertNothingSent();
});
