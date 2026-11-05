<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\IdentityService;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

// Physical transaction checks must not use Feature's wrapping RefreshDatabase transaction.
class EmailLifecycleTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_10_000000_create_audit_events_table.php',
        ]];
    }

    public function test_registration_notification_waits_for_the_outer_physical_commit(): void
    {
        Notification::fake();
        $eventLevels = [];
        Event::listen(Registered::class, function () use (&$eventLevels): void {
            $eventLevels[] = DB::transactionLevel();
        });
        $this->assertSame(0, DB::transactionLevel());

        DB::beginTransaction();

        try {
            $this->post('/register', $this->registrationInput())
                ->assertSessionHasNoErrors()
                ->assertRedirect();

            $user = User::query()->where('email', 'transaction@example.test')->firstOrFail();
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertSame(1, DB::transactionLevel());
            $this->assertSame([], $eventLevels);
            Notification::assertNothingSent();

            DB::commit();

            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame([0], $eventLevels);
            Notification::assertSentTo($user, VerifyEmail::class);
            $this->assertAuthenticatedAs($user);
            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'email' => 'transaction@example.test',
                'eligibility_state' => 'pending',
                'email_verified_at' => null,
            ]);
            $this->assertDatabaseCount('audit_events', 1);
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    public function test_outer_registration_rollback_suppresses_the_event_and_notification(): void
    {
        Notification::fake();
        $registered = false;
        Event::listen(Registered::class, function () use (&$registered): void {
            $registered = true;
        });

        DB::beginTransaction();

        try {
            $this->post('/register', $this->registrationInput())
                ->assertSessionHasNoErrors()
                ->assertRedirect();

            $this->assertDatabaseCount('users', 1);
            $this->assertDatabaseCount('audit_events', 1);
            Notification::assertNothingSent();
            $this->assertGuest();
            $this->assertFalse($registered);

            DB::rollBack();

            $this->assertSame(0, DB::transactionLevel());
            $this->assertDatabaseCount('users', 0);
            $this->assertDatabaseCount('audit_events', 0);
            $this->assertFalse($registered);
            $this->assertGuest();
            Notification::assertNothingSent();
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    public function test_verification_event_observes_committed_identity_and_audit(): void
    {
        $user = User::factory()->unverified()->create();
        $observed = [];
        Event::listen(Verified::class, function (Verified $event) use (&$observed): void {
            $observed[] = [
                'transaction_level' => DB::transactionLevel(),
                'pdo_transaction' => DB::connection()->getPdo()->inTransaction(),
                'verified' => $event->user->fresh()->hasVerifiedEmail(),
                'identity_revision' => (string) $event->user->fresh()->identity_revision,
                'audit_count' => DB::table('audit_events')->count(),
            ];
        });

        DB::beginTransaction();

        try {
            app(IdentityService::class)->verifyEmail($user, sha1($user->email), '0');

            $this->assertTrue($user->fresh()->hasVerifiedEmail());
            $this->assertSame([], $observed);
            $this->assertDatabaseCount('audit_events', 1);

            DB::commit();

            $this->assertSame([[
                'transaction_level' => 0,
                'pdo_transaction' => false,
                'verified' => true,
                'identity_revision' => '1',
                'audit_count' => 1,
            ]], $observed);
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    public function test_outer_verification_rollback_preserves_identity_and_suppresses_the_event(): void
    {
        $user = User::factory()->unverified()->create();
        $before = $user->fresh()->getRawOriginal();
        Event::fake([Verified::class]);

        DB::beginTransaction();

        try {
            app(IdentityService::class)->verifyEmail($user, sha1($user->email), '0');

            $this->assertTrue($user->fresh()->hasVerifiedEmail());
            $this->assertDatabaseCount('audit_events', 1);
            Event::assertNotDispatched(Verified::class);

            DB::rollBack();

            $this->assertSame($before, $user->fresh()->getRawOriginal());
            $this->assertDatabaseCount('audit_events', 0);
            Event::assertNotDispatched(Verified::class);
        } finally {
            while (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    public function test_mysql_identity_writers_wait_for_the_user_lock_and_roll_back_on_timeout(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot reproduce MySQL row locks and lock-wait timeouts.');
        }

        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        $primary = DB::connection();
        $this->assertSame(0, $primary->transactionLevel());
        $user = User::factory()->unverified()->create();
        $before = $user->fresh()->getRawOriginal();
        $originalTimeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;

        // Copy only the already-guarded target; this is a second session, not another test database.
        $blocker = DB::build([...config('database.connections.mysql'), 'name' => 'ad06_lock_blocker']);

        try {
            $this->assertNotSame($primary->getPdo(), $blocker->getPdo());
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $blocker->beginTransaction();
            $this->assertNotNull($blocker->table('users')->where('id', $user->id)->lockForUpdate()->first());

            $service = app(IdentityService::class);
            foreach ([
                fn () => $service->updateProfile($user, 'Changed Name', 'changed@example.test', '0'),
                fn () => $service->verifyEmail($user, sha1($user->email), '0'),
            ] as $command) {
                try {
                    $command();
                    $this->fail('The identity command passed a user-row lock held by another session.');
                } catch (QueryException $exception) {
                    $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
                    $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                }

                $this->assertSame(0, $primary->transactionLevel());
                $this->assertSame($before, $user->fresh()->getRawOriginal());
                $this->assertDatabaseCount('audit_events', 0);
            }
        } finally {
            try {
                while ($blocker->transactionLevel() > 0) {
                    $blocker->rollBack();
                }
            } finally {
                try {
                    $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$originalTimeout);
                } finally {
                    DB::purge($blocker->getName());
                }
            }
        }

        // The timeout did not corrupt the connection or leave a partial revision/audit write.
        $stored = app(IdentityService::class)->verifyEmail($user, sha1($user->email), '0');
        $this->assertTrue($stored->hasVerifiedEmail());
        $this->assertSame('1', (string) $stored->identity_revision);
        $this->assertSame('0', (string) $stored->email_revision);
        $this->assertDatabaseCount('audit_events', 1);
    }

    private function registrationInput(): array
    {
        return [
            'name' => 'Transaction Requester',
            'email' => 'transaction@example.test',
            'password' => 'password',
            'password_confirmation' => 'password',
        ];
    }
}
