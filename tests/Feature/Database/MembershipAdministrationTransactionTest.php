<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\AffiliationService;
use App\Services\MembershipService;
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

// Physical commits and independent sessions must run outside RefreshDatabase's wrapper.
class MembershipAdministrationTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000050_create_permission_tables.php',
            'database/migrations/2026_10_08_000100_create_affiliations_table.php',
            'database/migrations/2026_10_10_000000_create_audit_events_table.php',
            'database/migrations/2026_10_10_000100_create_command_receipts_table.php',
            'database/migrations/2026_10_12_000000_create_user_affiliations_table.php',
            'database/migrations/2026_11_03_000000_add_revision_to_affiliations_table.php',
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_each_lifecycle_write_becomes_visible_with_its_identity_revision_audit_and_receipt_at_outer_commit(): void
    {
        foreach (['create', 'confirm', 'withdraw'] as $action) {
            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
            $primary = DB::connection();
            $this->assertSame(0, $primary->transactionLevel());
            $before = $this->state($primary);
            $observer = DB::getDriverName() === 'mysql' ? $this->secondaryConnection() : null;

            try {
                $primary->beginTransaction();
                $result = $this->execute($actor, $membership, $action, $input);
                $this->assertFalse($result['replayed']);
                $this->assertSame('1', $result['identity_revision']);
                $this->assertSame('0', $result['affiliation_revision']);
                $this->assertSame(1, $primary->transactionLevel());
                $this->assertTrue($primary->getPdo()->inTransaction());
                $this->assertRecorded($result, $action, $input['idempotency_key']);
                $after = $this->state($primary);
                $this->assertSame($before['affiliations'], $after['affiliations']);

                if ($observer !== null) {
                    $this->assertSame($before, $this->state($observer));
                }

                $primary->commit();
                $this->assertSame(0, $primary->transactionLevel());
                $this->assertFalse($primary->getPdo()->inTransaction());
                $this->assertSame($after, $this->state($primary));
                $this->assertSame('1', (string) $target->fresh()->identity_revision);

                if ($observer !== null) {
                    $this->assertSame($after, $this->state($observer));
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
    }

    public function test_outer_rollback_restores_each_lifecycle_write_and_allows_the_same_command_to_retry(): void
    {
        foreach (['create', 'confirm', 'withdraw'] as $action) {
            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
            $primary = DB::connection();
            $before = $this->state($primary);
            $primary->beginTransaction();

            try {
                $result = $this->execute($actor, $membership, $action, $input);
                $this->assertRecorded($result, $action, $input['idempotency_key']);
                $primary->rollBack();
                $this->assertSame(0, $primary->transactionLevel());
                $this->assertFalse($primary->getPdo()->inTransaction());
                $this->assertSame($before, $this->state($primary));
            } finally {
                $this->rollBackRemaining($primary);
            }

            $retry = $this->execute($actor, $membership, $action, $input);
            $this->assertFalse($retry['replayed']);
            $this->assertSame('1', $retry['identity_revision']);
            $this->assertRecorded($retry, $action, $input['idempotency_key']);
            $this->assertDatabaseCount('audit_events', count($before['audit_events']) + 1);
            $this->assertDatabaseCount('command_receipts', count($before['command_receipts']) + 1);
        }
    }

    public function test_audit_failure_rolls_back_creation_and_preserves_prior_history(): void
    {
        $this->assertFailedWriteRollsBack('audit_events', 'create');
    }

    public function test_receipt_failure_rolls_back_creation_and_its_new_audit(): void
    {
        $this->assertFailedWriteRollsBack('command_receipts', 'create');
    }

    public function test_audit_failure_rolls_back_confirmation_and_preserves_prior_history(): void
    {
        $this->assertFailedWriteRollsBack('audit_events', 'confirm');
    }

    public function test_receipt_failure_rolls_back_confirmation_and_its_new_audit(): void
    {
        $this->assertFailedWriteRollsBack('command_receipts', 'confirm');
    }

    public function test_audit_failure_rolls_back_withdrawal_and_preserves_confirmation_provenance(): void
    {
        $this->assertFailedWriteRollsBack('audit_events', 'withdraw');
    }

    public function test_receipt_failure_rolls_back_withdrawal_and_its_new_audit(): void
    {
        $this->assertFailedWriteRollsBack('command_receipts', 'withdraw');
    }

    public function test_mysql_identity_revisions_remain_exact_across_the_signed_boundary_and_stop_at_exhaustion(): void
    {
        $this->requireMySql();

        foreach (['create', 'confirm', 'withdraw'] as $action) {
            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
            DB::table('users')->where('id', $target->id)->update(['identity_revision' => '9223372036854775807']);
            $input['expected_identity_revision'] = '9223372036854775807';
            $result = $this->execute($actor, $membership, $action, $input);
            $this->assertSame('9223372036854775808', $result['identity_revision']);
            $this->assertSame('9223372036854775808', (string) $target->fresh()->identity_revision);
            $this->assertRecorded($result, $action, $input['idempotency_key']);

            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
            DB::table('users')->where('id', $target->id)->update(['identity_revision' => '18446744073709551615']);
            $input['expected_identity_revision'] = '18446744073709551615';
            $before = $this->state(DB::connection());
            $this->assertStatus(409, fn () => $this->execute($actor, $membership, $action, $input));
            $this->assertSame($before, $this->state(DB::connection()));

            DB::table('users')->where('id', $target->id)->update(['identity_revision' => '18446744073709551614']);
            $input['expected_identity_revision'] = '18446744073709551614';
            $last = $this->execute($actor, $membership, $action, $input);
            $this->assertSame('18446744073709551615', $last['identity_revision']);
            $this->assertSame('18446744073709551615', (string) $target->fresh()->identity_revision);
            $this->assertRecorded($last, $action, $input['idempotency_key']);
            $replay = $this->execute($actor, $membership, $action, $input);
            $this->assertReplay($last, $replay);
        }
    }

    public function test_mysql_commands_wait_for_actor_target_catalog_and_membership_locks_and_recover(): void
    {
        $this->requireMySql();
        [$actor, $target, $affiliation, $membership, $input] = $this->commandContext('confirm', targetFirst: true);
        $primary = DB::connection();
        $before = $this->state($primary);
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $blocker = $this->secondaryConnection();

        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');

            foreach ([['users', $actor->id], ['users', $target->id], ['affiliations', $affiliation], ['user_affiliations', $membership]] as [$table, $id]) {
                $blocker->beginTransaction();

                try {
                    $this->assertNotNull($blocker->table($table)->where('id', $id)->lockForUpdate()->first());

                    try {
                        $this->execute($actor, $membership, 'confirm', $input);
                        $this->fail('A membership command passed a required lock held by another session.');
                    } catch (QueryException $exception) {
                        $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
                        $this->assertStringContainsString($table, $exception->getSql());
                    }

                    $this->assertSame(0, $primary->transactionLevel());
                    $this->assertFalse($primary->getPdo()->inTransaction());
                    $this->assertSame($before, $this->state($primary));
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

        $result = $this->execute($actor, $membership, 'confirm', $input);
        $this->assertFalse($result['replayed']);
        $this->assertRecorded($result, 'confirm', $input['idempotency_key']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_unsigned_parent_and_membership_ids_remain_exact_through_screens_lifecycle_audit_and_replay(): void
    {
        $this->requireMySql();
        [$actor, $target, $affiliation] = $this->commandContext('create');
        $targetId = '9223372036854775808';
        $affiliationId = '9223372036854775809';
        $historyId = '9223372036854775810';
        $membershipId = '9223372036854775811';
        // Move unreferenced fixture parents before adding any membership FK rows.
        DB::table('users')->where('id', $target->id)->update(['id' => $targetId]);
        DB::table('affiliations')->where('id', $affiliation)->update(['id' => $affiliationId]);
        $target = User::query()->whereKey($targetId)->firstOrFail();
        $target->setKeyType('string');
        DB::table('user_affiliations')->insert([
            'id' => $historyId, 'user_id' => $targetId, 'affiliation_id' => $affiliationId,
            'confirmed_by' => null, 'confirmed_at' => null,
            'withdrawn_at' => now()->subMinute()->format('Y-m-d H:i:s.u'),
        ]);
        $this->withoutVite();
        $this->actingAs($actor)->get(route('memberships.create', [
            'user_id' => $targetId, 'affiliation_id' => $affiliationId,
        ]))->assertOk()
            ->assertViewHas('target', fn (User $selected): bool => $selected->id === $targetId)
            ->assertViewHas('users', fn ($users): bool => $users->getCollection()->contains(fn (User $user): bool => $user->id === $targetId))
            ->assertViewHas('canCreate', true)
            ->assertSee('name="user_id" value="'.$targetId.'"', false)
            ->assertSee('name="affiliation_id" value="'.$affiliationId.'"', false);
        $commands = [];

        foreach (['create', 'confirm', 'withdraw'] as $revision => $action) {
            $input = $this->input($target, $affiliationId, (string) $revision);
            $result = $this->execute($actor, $action === 'create' ? null : $membershipId, $action, $input);
            $this->assertSame($membershipId, $result['membership_id']);
            $this->assertSame($targetId, $result['user_id']);
            $this->assertSame($affiliationId, $result['affiliation_id']);
            $this->assertSame((string) ($revision + 1), $result['identity_revision']);
            $this->assertRecorded($result, $action, $input['idempotency_key']);
            $event = DB::table('audit_events')->where('event_key', $result['event_key'])->first();
            $this->assertSame($membershipId, (string) $event->subject_id);
            $snapshot = json_decode($event->after, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($membershipId, $snapshot['id']);
            $this->assertSame($targetId, $snapshot['user_id']);
            $this->assertSame($affiliationId, $snapshot['affiliation_id']);
            $commands[] = [$action, $input, $result];

            $review = $this->get(route('memberships.show', ['membership' => $membershipId]))
                ->assertOk()
                ->assertViewHas('target', fn (User $selected): bool => $selected->id === $targetId);

            if ($action === 'withdraw') {
                $review->assertSee('href="'.e(route('memberships.create', [
                    'user_id' => $targetId, 'affiliation_id' => $affiliationId, 'fresh' => 1,
                ])).'"', false);
            } else {
                $review->assertSee('name="user_id" value="'.$targetId.'"', false)
                    ->assertSee('name="affiliation_id" value="'.$affiliationId.'"', false)
                    ->assertSee('action="'.e(route('memberships.update', ['membership' => $membershipId])).'"', false);
            }

            $this->get(route('memberships.index', ['state' => $result['state']]))
                ->assertOk()
                ->assertSee('href="'.e(route('memberships.show', ['membership' => $membershipId])).'"', false);
        }

        foreach ($commands as [$action, $input, $result]) {
            $this->assertReplay($result, $this->execute($actor, $action === 'create' ? null : $membershipId, $action, $input));
        }

        $this->assertSame('3', (string) DB::table('users')->where('id', $targetId)->value('identity_revision'));
        $this->assertDatabaseCount('user_affiliations', 2);
        $this->assertDatabaseCount('audit_events', 3);
        $this->assertDatabaseCount('command_receipts', 3);
    }

    public function test_mysql_each_matching_receipt_replays_from_an_older_transaction_snapshot(): void
    {
        $this->requireMySql();

        foreach (['create', 'confirm', 'withdraw'] as $action) {
            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
            $count = DB::table('command_receipts')->count();

            $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($actor, $target, $membership, $input, $action, $count): void {
                $first = $this->onConnection($competitor, fn () => $this->execute($actor, $membership, $action, $input));
                $this->assertSame(0, $competitor->transactionLevel());
                $this->assertSame('0', (string) $primary->table('users')->where('id', $target->id)->value('identity_revision'));
                $this->assertSame($count, $primary->table('command_receipts')->count());
                $replay = $this->execute($actor, $membership, $action, $input);
                $this->assertReplay($first, $replay);
                $primary->commit();
            });

            $this->assertDatabaseCount('audit_events', $count + 1);
            $this->assertDatabaseCount('command_receipts', $count + 1);
        }
    }

    public function test_mysql_a_competing_open_membership_is_seen_beyond_an_older_empty_snapshot(): void
    {
        $this->requireMySql();
        [$actor, $target, $affiliation, $membership, $input] = $this->commandContext('create');

        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($actor, $input): void {
            $first = $this->onConnection($competitor, fn () => $this->execute($actor, null, 'create', $input));
            $this->assertSame(0, $primary->table('user_affiliations')->count());
            $competing = [...$input, 'expected_identity_revision' => $first['identity_revision'], 'idempotency_key' => (string) Str::uuid()];
            // A fresh identity token isolates the existing-open-pair check from revision rejection.
            $this->assertStatus(409, fn () => $this->execute($actor, null, 'create', $competing));
        });

        $this->assertDatabaseCount('user_affiliations', 1);
        $this->assertSame('1', (string) $target->fresh()->identity_revision);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_current_catalog_deactivation_blocks_creation_and_confirmation_despite_an_old_snapshot(): void
    {
        $this->requireMySql();

        foreach (['create', 'confirm'] as $action) {
            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
            $actor->givePermissionTo(Permission::findOrCreate('affiliation.manage', 'web'));
            $before = $this->state(DB::connection());

            $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($actor, $affiliation, $membership, $input, $action): void {
                $this->onConnection($competitor, fn () => $this->catalogChange($actor, $affiliation, 'deactivate', '0'));
                $this->assertSame(1, (int) $primary->table('affiliations')->where('id', $affiliation)->value('active'));
                $this->assertStatus(409, fn () => $this->execute($actor, $membership, $action, $input));
                $this->assertStatus(409, fn () => $this->execute($actor, $membership, $action, [...$input, 'expected_affiliation_revision' => '1']));
            });

            $after = $this->state(DB::connection());
            $this->assertSame($before['users'], $after['users']);
            $this->assertSame($before['user_affiliations'], $after['user_affiliations']);
            $this->assertDatabaseCount('audit_events', count($before['audit_events']) + 1);
            $this->assertDatabaseCount('command_receipts', count($before['command_receipts']) + 1);
        }
    }

    public function test_mysql_current_withdrawal_and_rejoin_prevent_an_old_form_from_confirming_the_replacement(): void
    {
        $this->requireMySql();
        [$actor, $target, $affiliation, $membership, $input] = $this->commandContext('confirm');
        $replacement = null;

        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($actor, $membership, $input, &$replacement): void {
            $this->onConnection($competitor, fn () => $this->execute($actor, $membership, 'withdraw', [
                ...$input, 'idempotency_key' => (string) Str::uuid(),
            ]));
            $replacement = $this->onConnection($competitor, fn () => $this->execute($actor, null, 'create', [
                ...$input, 'expected_identity_revision' => '1', 'idempotency_key' => (string) Str::uuid(),
            ]));
            $this->assertNull($primary->table('user_affiliations')->where('id', $membership)->value('withdrawn_at'));
            $this->assertStatus(409, fn () => $this->execute($actor, $membership, 'confirm', $input));
            $this->assertStatus(409, fn () => $this->execute($actor, $membership, 'confirm', [
                ...$input, 'expected_identity_revision' => '2', 'idempotency_key' => (string) Str::uuid(),
            ]));
        });

        $this->assertNotNull($replacement);
        $this->assertNotSame($membership, $replacement['membership_id']);
        $this->assertNotNull(DB::table('user_affiliations')->where('id', $membership)->value('withdrawn_at'));
        $new = DB::table('user_affiliations')->find($replacement['membership_id']);
        $this->assertNull($new->confirmed_at);
        $this->assertNull($new->withdrawn_at);
        $this->assertSame('2', (string) $target->fresh()->identity_revision);
        $this->assertDatabaseCount('user_affiliations', 2);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('command_receipts', 2);
    }

    public function test_mysql_revoked_authority_or_verification_blocks_new_commands_and_replay_despite_warmed_state(): void
    {
        $this->requireMySql();

        foreach (['direct', 'role_assignment', 'role_permission', 'email_verification'] as $grantPath) {
            [$actor, $target, $affiliation, $membership, $input] = $this->commandContext('create', throughRole: str_starts_with($grantPath, 'role'));
            $created = $this->execute($actor, null, 'create', $input);
            $actor->load('permissions', 'roles.permissions');
            $this->assertTrue($actor->can('membership.manage'));
            $before = $this->state(DB::connection());

            $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($actor, $created, $input, $grantPath): void {
                $this->onConnection($competitor, function () use ($actor, $grantPath): void {
                    DB::transaction(function () use ($actor, $grantPath): void {
                        $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();

                        if ($grantPath === 'direct') {
                            $current->revokePermissionTo('membership.manage');
                        } elseif ($grantPath === 'role_assignment') {
                            $current->removeRole('membership-reviewer');
                        } elseif ($grantPath === 'role_permission') {
                            // A fixture for fresh permission reads, not a runtime role editor.
                            $current->roles()->where('name', 'membership-reviewer')->firstOrFail()->revokePermissionTo('membership.manage');
                        } else {
                            $current->forceFill(['email_verified_at' => null])->save();
                        }
                    });
                });

                $this->assertNotNull($primary->table('users')->where('id', $actor->id)->value('email_verified_at'));
                $this->assertStatus(403, fn () => $this->execute($actor, null, 'create', $input));
                $this->assertStatus(403, fn () => $this->execute($actor, $created['membership_id'], 'confirm', [
                    ...$input, 'expected_identity_revision' => '1', 'idempotency_key' => (string) Str::uuid(),
                ]));
            });

            $after = $this->state(DB::connection());
            foreach (['user_affiliations', 'affiliations', 'audit_events', 'command_receipts'] as $table) {
                $this->assertSame($before[$table], $after[$table]);
            }
            $this->assertSame('1', (string) $target->fresh()->identity_revision);
        }
    }

    public function test_mysql_a_new_membership_confirmation_blocks_own_catalog_activation_and_replay_from_an_old_snapshot(): void
    {
        $this->requireMySql();
        [$manager, $catalogActor, $affiliation] = $this->commandContext('create');
        $permission = Permission::findOrCreate('affiliation.manage', 'web');
        $manager->givePermissionTo($permission);
        $catalogActor->forceFill(['email_verified_at' => now()])->save();
        $catalogActor->givePermissionTo($permission);
        DB::table('affiliations')->where('id', $affiliation)->update(['active' => false]);
        $key = (string) Str::uuid();
        $this->catalogChange($catalogActor, $affiliation, 'activate', '0', $key);
        $this->catalogChange($manager, $affiliation, 'deactivate', '1');

        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($manager, $catalogActor, $affiliation, $key): void {
            $this->onConnection($competitor, function () use ($manager, $catalogActor, $affiliation): void {
                $this->catalogChange($manager, $affiliation, 'activate', '2');
                $input = $this->input($catalogActor, $affiliation, '0', '3');
                $created = $this->execute($manager, null, 'create', $input);
                $this->execute($manager, $created['membership_id'], 'confirm', [
                    ...$input, 'expected_identity_revision' => '1', 'idempotency_key' => (string) Str::uuid(),
                ]);
                $this->catalogChange($manager, $affiliation, 'deactivate', '3');
            });

            $this->assertSame(0, $primary->table('user_affiliations')->count());
            $this->assertSame('2', (string) $primary->table('affiliations')->where('id', $affiliation)->value('revision'));
            $this->assertStatus(403, fn () => $this->catalogChange($catalogActor, $affiliation, 'activate', '4'));
            $this->assertStatus(403, fn () => $this->catalogChange($catalogActor, $affiliation, 'activate', '0', $key));
        });

        $this->assertSame(0, (int) DB::table('affiliations')->where('id', $affiliation)->value('active'));
        $this->assertSame('4', (string) DB::table('affiliations')->where('id', $affiliation)->value('revision'));
        $this->assertSame('2', (string) $catalogActor->fresh()->identity_revision);
        $this->assertDatabaseCount('user_affiliations', 1);
        $this->assertDatabaseCount('audit_events', 6);
        $this->assertDatabaseCount('command_receipts', 6);
    }

    private function assertFailedWriteRollsBack(string $table, string $action): void
    {
        [$actor, $target, $affiliation, $membership, $input] = $this->commandContext($action);
        $priorInput = $this->input(User::factory()->create(), $affiliation);
        $prior = $this->execute($actor, null, 'create', $priorInput);
        $this->execute($actor, $prior['membership_id'], 'withdraw', [
            ...$priorInput, 'expected_identity_revision' => '1', 'idempotency_key' => (string) Str::uuid(),
        ]);
        $primary = DB::connection();
        $before = $this->state($primary);
        $injected = false;
        $primary->beforeExecuting(function (string $sql) use ($table, &$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, $table)) {
                $injected = true;
                throw new RuntimeException('Synthetic membership write failure');
            }
        });

        try {
            $this->execute($actor, $membership, $action, $input);
            $this->fail('The injected write failure did not escape the command.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic membership write failure', $exception->getMessage());
        }

        $this->assertTrue($injected);
        $this->assertSame(0, $primary->transactionLevel());
        $this->assertFalse($primary->getPdo()->inTransaction());
        $this->assertSame($before, $this->state($primary));
        $retry = $this->execute($actor, $membership, $action, $input);
        $this->assertFalse($retry['replayed']);
        $this->assertSame('1', $retry['identity_revision']);
        $this->assertRecorded($retry, $action, $input['idempotency_key']);
        $this->assertDatabaseCount('audit_events', 3);
        $this->assertDatabaseCount('command_receipts', 3);

        if ($action === 'withdraw') {
            $previous = collect($before['user_affiliations'])->firstWhere('id', $membership);
            $current = DB::table('user_affiliations')->find($membership);
            $this->assertSame((string) $previous['confirmed_by'], (string) $current->confirmed_by);
            $this->assertSame($previous['confirmed_at'], $current->confirmed_at);
            $this->assertNotNull($current->withdrawn_at);
        }
    }

    /** @return array{User, User, string, ?string, array} */
    private function commandContext(string $action, bool $throughRole = false, bool $targetFirst = false): array
    {
        $target = $targetFirst ? User::factory()->unverified()->create() : null;
        $actor = User::factory()->create();
        $target ??= User::factory()->unverified()->create();
        $permission = Permission::findOrCreate('membership.manage', 'web');

        if ($throughRole) {
            $role = Role::findOrCreate('membership-reviewer', 'web');
            $role->givePermissionTo($permission);
            $actor->assignRole($role);
        } else {
            $actor->givePermissionTo($permission);
        }

        $name = 'Synthetic Circle '.Str::uuid();
        $affiliation = (string) DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => $name, 'normalized_name' => strtolower($name),
            'adviser_or_head_name' => 'Synthetic Adviser', 'active' => true,
        ]);
        $membership = $action === 'create' ? null : (string) DB::table('user_affiliations')->insertGetId([
            'user_id' => $target->id, 'affiliation_id' => $affiliation,
            'confirmed_by' => $action === 'withdraw' ? $actor->id : null,
            'confirmed_at' => $action === 'withdraw' ? now()->subMinute()->format('Y-m-d H:i:s.u') : null,
            'withdrawn_at' => null,
        ]);

        return [$actor, $target, $affiliation, $membership, $this->input($target, $affiliation)];
    }

    private function input(User $target, string $affiliation, string $identityRevision = '0', string $affiliationRevision = '0'): array
    {
        return [
            'user_id' => (string) $target->id, 'affiliation_id' => $affiliation,
            'expected_identity_revision' => $identityRevision, 'expected_affiliation_revision' => $affiliationRevision,
            'reason' => 'Reviewed synthetic membership evidence.', 'idempotency_key' => (string) Str::uuid(),
        ];
    }

    private function execute(User $actor, ?string $membership, string $action, array $input): array
    {
        return $action === 'create'
            ? app(MembershipService::class)->create($actor, $input)
            : app(MembershipService::class)->change($actor, $membership, [...$input, 'action' => $action]);
    }

    private function catalogChange(User $actor, string $affiliation, string $action, string $revision, ?string $key = null): array
    {
        return app(AffiliationService::class)->change($actor, $affiliation, [
            'action' => $action, 'expected_revision' => $revision,
            'reason' => 'Reviewed synthetic catalog evidence.', 'idempotency_key' => $key ?? (string) Str::uuid(),
        ]);
    }

    private function assertRecorded(array $result, string $action, string $key): void
    {
        $state = ['create' => 'pending', 'confirm' => 'confirmed', 'withdraw' => 'withdrawn'][$action];
        $event = ['create' => 'created', 'confirm' => 'confirmed', 'withdraw' => 'withdrawn'][$action];
        $this->assertSame($state, $result['state']);
        $membership = DB::table('user_affiliations')->find($result['membership_id']);
        $this->assertNotNull($membership);
        $this->assertSame($result['user_id'], (string) $membership->user_id);
        $this->assertSame($result['affiliation_id'], (string) $membership->affiliation_id);
        $this->assertSame($state, $membership->withdrawn_at !== null ? 'withdrawn' : ($membership->confirmed_by !== null ? 'confirmed' : 'pending'));
        $this->assertDatabaseHas('audit_events', [
            'event_key' => $result['event_key'], 'subject_type' => 'user_affiliation',
            'subject_id' => $result['membership_id'], 'event_type' => 'membership.'.$event,
        ]);
        $receipt = DB::table('command_receipts')->where('operation', 'membership.lifecycle')->where('idempotency_key', $key)->first();
        $this->assertNotNull($receipt);
        $stored = json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR);
        foreach (['membership_id', 'user_id', 'affiliation_id', 'state', 'identity_revision', 'affiliation_revision', 'event_key'] as $field) {
            $this->assertSame($result[$field], $stored[$field]);
        }
    }

    private function assertReplay(array $first, array $replay): void
    {
        $this->assertCount(count($first), $replay);
        // MySQL may reorder stored JSON object keys; compare exact field values instead.
        foreach ([...$first, 'replayed' => true] as $field => $value) {
            $this->assertSame($value, $replay[$field]);
        }
    }

    private function state(Connection $connection): array
    {
        $state = [];
        foreach (['users', 'affiliations', 'user_affiliations', 'audit_events', 'command_receipts'] as $table) {
            $state[$table] = $connection->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }

        return $state;
    }

    private function assertStatus(int $status, Closure $command): void
    {
        try {
            $command();
            $this->fail('An invalid membership or related catalog command was accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot reproduce MySQL unsigned BIGINT revisions, row-lock waits or overlapping transaction snapshots.');
        }
    }

    private function secondaryConnection(): Connection
    {
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        // Clone only the guarded disposable target; this never launches another test runner.
        $connection = DB::build([...config('database.connections.mysql'), 'name' => 'membership_competitor']);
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

    private function withOldSnapshot(Closure $interleave): void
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
            $this->state($primary);
            // The other session commits before locking reads: bounded old-snapshot evidence,
            // not coverage of every simultaneous blocked-worker interleaving or throughput.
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
