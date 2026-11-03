<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\IdentityService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

// These checks need physical commits, outside Feature's wrapping RefreshDatabase transaction.
class EligibilityAdministrationTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000050_create_permission_tables.php',
            'database/migrations/2026_10_10_000000_create_audit_events_table.php',
            'database/migrations/2026_10_10_000100_create_command_receipts_table.php',
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_identity_audit_and_receipt_become_visible_at_the_outer_physical_commit(): void
    {
        [$actor, $target] = $this->actors();
        $primary = DB::connection();
        $this->assertSame(0, $primary->transactionLevel());
        $observer = DB::getDriverName() === 'mysql' ? $this->secondaryConnection() : null;

        try {
            $primary->beginTransaction();
            $result = $this->decide($actor, $target, 'confirm', '0', (string) Str::uuid());

            $this->assertFalse($result['replayed']);
            $this->assertSame(1, $primary->transactionLevel());
            $this->assertTrue($primary->getPdo()->inTransaction());
            $this->assertDatabaseHas('users', ['id' => $target->id, 'eligibility_state' => 'confirmed']);
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertDatabaseCount('command_receipts', 1);

            if ($observer !== null) {
                $this->assertSame('pending', $observer->table('users')->where('id', $target->id)->value('eligibility_state'));
                $this->assertSame(0, $observer->table('audit_events')->count());
                $this->assertSame(0, $observer->table('command_receipts')->count());
            }

            $primary->commit();

            $this->assertSame(0, $primary->transactionLevel());
            $this->assertFalse($primary->getPdo()->inTransaction());
            $this->assertSame('1', (string) $target->fresh()->identity_revision);
            $this->assertSame($result['event_key'], DB::table('audit_events')->value('event_key'));
            $this->assertDatabaseCount('command_receipts', 1);

            if ($observer !== null) {
                $this->assertSame('confirmed', $observer->table('users')->where('id', $target->id)->value('eligibility_state'));
                $this->assertSame(1, $observer->table('audit_events')->count());
                $this->assertSame(1, $observer->table('command_receipts')->count());
            }
        } finally {
            try {
                $this->rollBackRemaining($primary);
            } finally {
                if ($observer !== null) {
                    $this->closeSecondary($observer);
                }
            }
        }
    }

    public function test_outer_rollback_removes_the_decision_audit_and_receipt_and_allows_retry(): void
    {
        [$actor, $target] = $this->actors();
        $before = $target->fresh()->getRawOriginal();
        $key = (string) Str::uuid();
        $primary = DB::connection();
        $primary->beginTransaction();

        try {
            $this->decide($actor, $target, 'confirm', '0', $key);
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertDatabaseCount('command_receipts', 1);

            $primary->rollBack();

            $this->assertSame(0, $primary->transactionLevel());
            $this->assertSame($before, $target->fresh()->getRawOriginal());
            $this->assertDatabaseCount('audit_events', 0);
            $this->assertDatabaseCount('command_receipts', 0);
        } finally {
            $this->rollBackRemaining($primary);
        }

        $result = $this->decide($actor, $target, 'confirm', '0', $key);
        $this->assertFalse($result['replayed']);
        $this->assertSame('1', $result['identity_revision']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_audit_failure_rolls_back_the_decision_and_preserves_prior_history(): void
    {
        $this->assertFailedWriteRollsBack('audit_events');
    }

    public function test_receipt_failure_rolls_back_the_decision_and_its_new_audit(): void
    {
        $this->assertFailedWriteRollsBack('command_receipts');
    }

    public function test_mysql_revisions_cross_the_signed_boundary_and_stop_at_unsigned_exhaustion(): void
    {
        $this->requireMySql();
        [$actor, $target] = $this->actors();
        $target->forceFill(['identity_revision' => '9223372036854775807'])->save();

        $result = $this->decide($actor, $target, 'confirm', '9223372036854775807', (string) Str::uuid());
        $this->assertSame('9223372036854775808', $result['identity_revision']);
        $this->assertSame('9223372036854775808', (string) $target->fresh()->identity_revision);
        $receipt = json_decode(DB::table('command_receipts')->value('result'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('9223372036854775808', $receipt['identity_revision']);

        $last = User::factory()->unverified()->create(['identity_revision' => '18446744073709551614']);
        $key = (string) Str::uuid();
        $result = $this->decide($actor, $last, 'confirm', '18446744073709551614', $key);
        $this->assertSame('18446744073709551615', $result['identity_revision']);
        $before = $last->fresh()->getRawOriginal();

        $this->assertStatus(409, fn () => $this->decide($actor, $last, 'withdraw', '18446744073709551615', (string) Str::uuid()));

        $this->assertSame($before, $last->fresh()->getRawOriginal());
        $this->assertTrue($this->decide($actor, $last, 'confirm', '18446744073709551614', $key)['replayed']);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('command_receipts', 2);
    }

    public function test_mysql_commands_wait_for_both_actor_and_target_locks_and_recover_after_timeout(): void
    {
        $this->requireMySql();
        [$actor, $target] = $this->actors();
        $before = $target->fresh()->getRawOriginal();
        $primary = DB::connection();
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $blocker = $this->secondaryConnection();
        $this->assertSame(0, $primary->transactionLevel());

        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');

            foreach ([$actor, $target] as $lockedUser) {
                $blocker->beginTransaction();

                try {
                    $this->assertNotNull($blocker->table('users')->where('id', $lockedUser->id)->lockForUpdate()->first());

                    try {
                        $this->decide($actor, $target, 'confirm', '0', (string) Str::uuid());
                        $this->fail('The eligibility command passed a required user lock held by another session.');
                    } catch (QueryException $exception) {
                        $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
                        $this->assertStringContainsString('for update', strtolower($exception->getSql()));
                    }

                    $this->assertSame(0, $primary->transactionLevel());
                    $this->assertFalse($primary->getPdo()->inTransaction());
                    $this->assertSame($before, $target->fresh()->getRawOriginal());
                    $this->assertDatabaseCount('audit_events', 0);
                    $this->assertDatabaseCount('command_receipts', 0);
                } finally {
                    $this->rollBackRemaining($blocker);
                }
            }
        } finally {
            try {
                $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
            } finally {
                $this->closeSecondary($blocker);
            }
        }

        $this->assertFalse($this->decide($actor, $target, 'confirm', '0', (string) Str::uuid())['replayed']);
        $this->assertSame('1', (string) $target->fresh()->identity_revision);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_committed_same_key_is_replayed_even_from_an_older_transaction_snapshot(): void
    {
        $this->requireMySql();
        [$actor, $target] = $this->actors();
        $key = (string) Str::uuid();

        $this->withOldSnapshot($actor, $target, function (Connection $primary, Connection $competitor) use ($actor, $target, $key): void {
            $first = $this->onConnection($competitor, fn () => $this->decide($actor, $target, 'confirm', '0', $key));
            $this->assertFalse($first['replayed']);
            $this->assertSame(0, $competitor->transactionLevel());
            // Prove the ordinary reader still has the old snapshot before invoking the locking command.
            $this->assertSame(0, $primary->table('command_receipts')->count());
            $this->assertSame('0', (string) $primary->table('users')->where('id', $target->id)->value('identity_revision'));

            $replay = $this->decide($actor, $target, 'confirm', '0', $key);
            $this->assertTrue($replay['replayed']);
            $this->assertSame($first['event_key'], $replay['event_key']);
            $this->assertSame('1', $replay['identity_revision']);
            $primary->commit();
        });

        $this->assertSame('1', (string) $target->fresh()->identity_revision);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_a_competing_decision_rejects_a_different_key_using_the_old_revision(): void
    {
        $this->requireMySql();
        [$actor, $target] = $this->actors();

        $this->withOldSnapshot($actor, $target, function (Connection $primary, Connection $competitor) use ($actor, $target): void {
            $this->onConnection($competitor, fn () => $this->decide($actor, $target, 'confirm', '0', (string) Str::uuid()));
            $this->assertSame('pending', $primary->table('users')->where('id', $target->id)->value('eligibility_state'));

            $this->assertStatus(409, fn () => $this->decide($actor, $target, 'withdraw', '0', (string) Str::uuid()));
        });

        $this->assertSame('confirmed', $target->fresh()->eligibility_state);
        $this->assertSame('1', (string) $target->fresh()->identity_revision);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_a_competing_email_change_prevents_confirmation_of_the_old_identity(): void
    {
        $this->requireMySql();
        [$actor, $target] = $this->actors();

        $this->withOldSnapshot($actor, $target, function (Connection $primary, Connection $competitor) use ($actor, $target): void {
            $this->onConnection($competitor, fn () => app(IdentityService::class)->updateProfile(
                $target, $target->name, 'changed-eligibility@example.test', '0',
            ));
            $this->assertSame($target->email, $primary->table('users')->where('id', $target->id)->value('email'));

            $this->assertStatus(409, fn () => $this->decide($actor, $target, 'confirm', '0', (string) Str::uuid()));
        });

        $stored = $target->fresh();
        $this->assertSame('changed-eligibility@example.test', $stored->email);
        $this->assertSame('pending', $stored->eligibility_state);
        $this->assertNull($stored->eligibility_confirmed_by);
        $this->assertSame('1', (string) $stored->identity_revision);
        $this->assertSame('1', (string) $stored->email_revision);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 0);
    }

    public function test_mysql_revoked_authority_is_denied_despite_an_old_snapshot_and_warmed_actor(): void
    {
        $this->requireMySql();

        foreach (['direct', 'role_assignment', 'role_permission'] as $grantPath) {
            $throughRole = $grantPath !== 'direct';
            // Exercise both actor-before-target and target-before-actor identities.
            [$actor, $target] = $this->actors($throughRole, targetFirst: $throughRole);
            $actor->load('roles.permissions', 'permissions');
            $this->assertTrue($actor->can('eligibility.manage'));
            $before = $target->fresh()->getRawOriginal();

            $this->withOldSnapshot($actor, $target, function (Connection $primary, Connection $competitor) use ($actor, $target, $grantPath): void {
                $this->onConnection($competitor, function () use ($actor, $grantPath): void {
                    DB::transaction(function () use ($actor, $grantPath): void {
                        // A future assignment writer must take this user lock before changing its grants.
                        $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();

                        if ($grantPath === 'direct') {
                            $current->revokePermissionTo('eligibility.manage');
                        } elseif ($grantPath === 'role_assignment') {
                            $current->removeRole('eligibility-reviewer');
                        } else {
                            // Deliberate fixture change tests stale catalog reads, not a supported role editor.
                            $current->roles()->where('name', 'eligibility-reviewer')->firstOrFail()
                                ->revokePermissionTo('eligibility.manage');
                        }
                    });
                });

                if ($grantPath === 'role_permission') {
                    $this->assertSame(1, $primary->table('role_has_permissions')->count());
                } else {
                    $table = $grantPath === 'direct' ? 'model_has_permissions' : 'model_has_roles';
                    $this->assertSame(1, $primary->table($table)->where('model_id', $actor->id)->count());
                }

                $this->assertStatus(403, fn () => $this->decide($actor, $target, 'confirm', '0', (string) Str::uuid()));
            });

            $this->assertSame($before, $target->fresh()->getRawOriginal());
            $this->assertDatabaseCount('audit_events', 0);
            $this->assertDatabaseCount('command_receipts', 0);
        }
    }

    private function assertFailedWriteRollsBack(string $table): void
    {
        [$actor, $target] = $this->actors();
        $this->decide($actor, $target, 'confirm', '0', (string) Str::uuid());
        $before = $target->fresh()->getRawOriginal();
        $auditBefore = (array) DB::table('audit_events')->first();
        $receiptBefore = (array) DB::table('command_receipts')->first();
        $key = (string) Str::uuid();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($table, &$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, $table)) {
                $injected = true;
                throw new RuntimeException('Synthetic eligibility write failure');
            }
        });

        try {
            $this->decide($actor, $target, 'withdraw', '1', $key);
            $this->fail('The injected write failure did not escape the command.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic eligibility write failure', $exception->getMessage());
        }

        $this->assertTrue($injected);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());
        $this->assertSame($before, $target->fresh()->getRawOriginal());
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertSame($auditBefore, (array) DB::table('audit_events')->first());
        $this->assertSame($receiptBefore, (array) DB::table('command_receipts')->first());

        $result = $this->decide($actor, $target, 'withdraw', '1', $key);
        $this->assertFalse($result['replayed']);
        $this->assertSame('withdrawn', $target->fresh()->eligibility_state);
        $this->assertSame('2', $result['identity_revision']);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('command_receipts', 2);
    }

    /** @return array{User, User} */
    private function actors(bool $throughRole = false, bool $targetFirst = false): array
    {
        $permission = Permission::findOrCreate('eligibility.manage', 'web');

        if ($targetFirst) {
            $target = User::factory()->unverified()->create();
            $actor = User::factory()->create();
        } else {
            $actor = User::factory()->create();
            $target = User::factory()->unverified()->create();
        }

        if ($throughRole) {
            $role = Role::findOrCreate('eligibility-reviewer', 'web');
            $role->givePermissionTo($permission);
            $actor->assignRole($role);
        } else {
            $actor->givePermissionTo($permission);
        }

        return [$actor, $target];
    }

    private function decide(User $actor, User $target, string $decision, string $revision, string $key): array
    {
        return app(IdentityService::class)->decideEligibility(
            $actor, (string) $target->id, $decision, $revision, 'Reviewed synthetic eligibility evidence.', $key,
        );
    }

    private function assertStatus(int $status, Closure $command): void
    {
        try {
            $command();
            $this->fail('An invalid eligibility command was accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot reproduce MySQL unsigned revisions, row locks or overlapping transaction snapshots.');
        }
    }

    private function secondaryConnection(): Connection
    {
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        // Clone only the guarded disposable target. Never create a second test runner or another database.
        $connection = DB::build([...config('database.connections.mysql'), 'name' => 'eligibility_competitor']);
        $this->assertNotSame(DB::connection()->getPdo(), $connection->getPdo());

        return $connection;
    }

    private function onConnection(Connection $connection, Closure $command): mixed
    {
        $original = DB::getDefaultConnection();

        try {
            DB::setDefaultConnection($connection->getName());

            return $command();
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    private function withOldSnapshot(User $actor, User $target, Closure $interleave): void
    {
        $primary = DB::connection();
        $competitor = $this->secondaryConnection();
        $restoreIsolation = null;

        try {
            $isolation = (string) $primary->selectOne('SELECT @@SESSION.transaction_isolation AS isolation_level')->isolation_level;
            $restoreIsolation = str_replace('-', ' ', strtoupper($isolation));
            $this->assertContains($restoreIsolation, ['READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE']);
            $this->assertSame(0, $primary->transactionLevel());
            $primary->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertNotNull($primary->table('users')->where('id', $actor->id)->first());
            $this->assertNotNull($primary->table('users')->where('id', $target->id)->first());
            $primary->table('command_receipts')->count();

            // Transactions overlap deterministically; the competing command commits before our locking reads.
            // This does not simulate simultaneous blocked workers or claim every possible scheduling order.
            $interleave($primary, $competitor);
        } finally {
            try {
                $this->rollBackRemaining($primary);

                if ($restoreIsolation !== null) {
                    $primary->statement('SET SESSION TRANSACTION ISOLATION LEVEL '.$restoreIsolation);
                }
            } finally {
                $this->closeSecondary($competitor);
            }
        }
    }

    private function rollBackRemaining(Connection $connection): void
    {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    private function closeSecondary(Connection $connection): void
    {
        try {
            $this->rollBackRemaining($connection);
        } finally {
            DB::purge($connection->getName());
        }
    }
}
