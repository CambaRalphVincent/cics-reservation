<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\AffiliationService;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

// Physical commit and two-session checks run outside Feature's RefreshDatabase wrapper.
class AffiliationCatalogTransactionTest extends TestCase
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

    public function test_catalog_revision_audit_and_receipt_become_visible_at_the_outer_physical_commit(): void
    {
        [$actor, $id] = $this->context();
        $this->seedMembershipHistory($id, $actor);
        $memberships = $this->rows('user_affiliations');
        $users = $this->rows('users');
        $primary = DB::connection();
        $this->assertSame(0, $primary->transactionLevel());
        $observer = DB::getDriverName() === 'mysql' ? $this->secondaryConnection() : null;

        try {
            $primary->beginTransaction();
            $result = $this->change($actor, $id, 'activate', '0', (string) Str::uuid());

            $this->assertFalse($result['replayed']);
            $this->assertSame(1, $primary->transactionLevel());
            $this->assertTrue($primary->getPdo()->inTransaction());
            $this->assertSame('1', (string) DB::table('affiliations')->where('id', $id)->value('revision'));
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertDatabaseCount('command_receipts', 1);

            if ($observer !== null) {
                $this->assertSame(0, (int) $observer->table('affiliations')->where('id', $id)->value('active'));
                $this->assertSame('0', (string) $observer->table('affiliations')->where('id', $id)->value('revision'));
                $this->assertSame(0, $observer->table('audit_events')->count());
                $this->assertSame(0, $observer->table('command_receipts')->count());
            }

            $primary->commit();

            $this->assertSame(0, $primary->transactionLevel());
            $this->assertFalse($primary->getPdo()->inTransaction());
            $this->assertSame(1, (int) DB::table('affiliations')->where('id', $id)->value('active'));
            $this->assertSame($result['event_key'], DB::table('audit_events')->value('event_key'));
            $this->assertSame($memberships, $this->rows('user_affiliations'));
            $this->assertSame($users, $this->rows('users'));

            if ($observer !== null) {
                $this->assertSame(1, (int) $observer->table('affiliations')->where('id', $id)->value('active'));
                $this->assertSame('1', (string) $observer->table('affiliations')->where('id', $id)->value('revision'));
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

    public function test_outer_rollback_removes_the_catalog_change_audit_and_receipt_and_allows_retry(): void
    {
        [$actor, $id] = $this->context();
        $before = $this->catalogRow($id);
        $key = (string) Str::uuid();
        $primary = DB::connection();
        $primary->beginTransaction();

        try {
            $this->change($actor, $id, 'update', '0', $key);
            $this->assertDatabaseCount('audit_events', 1);
            $this->assertDatabaseCount('command_receipts', 1);
            $primary->rollBack();

            $this->assertSame(0, $primary->transactionLevel());
            $this->assertSame($before, $this->catalogRow($id));
            $this->assertDatabaseCount('audit_events', 0);
            $this->assertDatabaseCount('command_receipts', 0);
        } finally {
            $this->rollBackRemaining($primary);
        }

        $result = $this->change($actor, $id, 'update', '0', $key);
        $this->assertFalse($result['replayed']);
        $this->assertSame('1', $result['revision']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_audit_failure_rolls_back_catalog_edits_and_preserves_prior_history(): void
    {
        $this->assertFailedWriteRollsBack('audit_events', creating: false);
    }

    public function test_receipt_failure_rolls_back_catalog_edits_and_their_new_audit(): void
    {
        $this->assertFailedWriteRollsBack('command_receipts', creating: false);
    }

    public function test_audit_failure_rolls_back_catalog_creation_and_allows_the_same_key_to_retry(): void
    {
        $this->assertFailedWriteRollsBack('audit_events', creating: true);
    }

    public function test_receipt_failure_rolls_back_catalog_creation_and_its_new_audit(): void
    {
        $this->assertFailedWriteRollsBack('command_receipts', creating: true);
    }

    public function test_mysql_revisions_cross_the_signed_boundary_and_stop_at_unsigned_exhaustion(): void
    {
        $this->requireMySql();
        [$actor, $id] = $this->context();
        DB::table('affiliations')->where('id', $id)->update(['revision' => '9223372036854775807']);
        $result = $this->change($actor, $id, 'activate', '9223372036854775807', (string) Str::uuid());
        $this->assertSame('9223372036854775808', $result['revision']);
        $this->assertSame('9223372036854775808', (string) $this->catalogRow($id)['revision']);
        $receipt = json_decode(DB::table('command_receipts')->value('result'), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('9223372036854775808', $receipt['revision']);

        $last = $this->insertAffiliation('Unsigned Boundary Circle', ['revision' => '18446744073709551614']);
        $key = (string) Str::uuid();
        $result = $this->change($actor, $last, 'activate', '18446744073709551614', $key);
        $this->assertSame('18446744073709551615', $result['revision']);
        $before = $this->catalogRow($last);
        $this->assertStatus(409, fn () => $this->change($actor, $last, 'deactivate', '18446744073709551615', (string) Str::uuid()));
        $this->assertSame($before, $this->catalogRow($last));
        $this->assertTrue($this->change($actor, $last, 'activate', '18446744073709551614', $key)['replayed']);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('command_receipts', 2);
    }

    public function test_mysql_commands_wait_for_actor_catalog_and_own_membership_locks(): void
    {
        $this->requireMySql();
        [$actor, $id] = $this->context();
        $confirmer = User::factory()->create();
        $membership = $this->insertMembership($actor, $id, $confirmer);
        $before = $this->catalogRow($id);
        $memberships = $this->rows('user_affiliations');
        $primary = DB::connection();
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $blocker = $this->secondaryConnection();
        $this->assertSame(0, $primary->transactionLevel());

        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');

            foreach (['users' => $actor->id, 'affiliations' => $id, 'user_affiliations' => $membership] as $table => $lockedId) {
                $blocker->beginTransaction();

                try {
                    $this->assertNotNull($blocker->table($table)->where('id', $lockedId)->lockForUpdate()->first());

                    try {
                        $this->change($actor, $id, 'activate', '0', (string) Str::uuid());
                        $this->fail('Activation passed a required lock held by another session.');
                    } catch (QueryException $exception) {
                        $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
                        $this->assertStringContainsString($table, $exception->getSql());
                    }

                    $this->assertSame(0, $primary->transactionLevel());
                    $this->assertFalse($primary->getPdo()->inTransaction());
                    $this->assertSame($before, $this->catalogRow($id));
                    $this->assertSame($memberships, $this->rows('user_affiliations'));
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

        $this->assertStatus(403, fn () => $this->change($actor, $id, 'activate', '0', (string) Str::uuid()));
        // A synthetic withdrawal fixture permits a later catalog action; no membership command is implemented here.
        DB::table('user_affiliations')->where('id', $membership)->update(['withdrawn_at' => '2026-11-03 10:00:00.123456']);
        $withdrawn = $this->rows('user_affiliations');
        $this->assertFalse($this->change($actor, $id, 'activate', '0', (string) Str::uuid())['replayed']);
        $this->assertSame($withdrawn, $this->rows('user_affiliations'));
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_catalog_creation_replays_a_matching_receipt_from_an_older_snapshot(): void
    {
        $this->requireMySql();
        [$actor, $anchor] = $this->context();
        $input = $this->createInput('New Snapshot Circle');
        $users = $this->rows('users');
        $memberships = $this->rows('user_affiliations');
        $first = null;

        $this->withOldSnapshot($actor, $anchor, function (Connection $primary, Connection $competitor) use ($actor, $input, &$first): void {
            $first = $this->onConnection($competitor, fn () => app(AffiliationService::class)->create($actor, $input));
            $this->assertFalse($first['replayed']);
            $this->assertSame(0, $competitor->transactionLevel());
            $this->assertSame(0, $primary->table('command_receipts')->count());
            $this->assertSame(0, $primary->table('affiliations')->where('normalized_name', 'new snapshot circle')->count());

            $replay = app(AffiliationService::class)->create($actor, $input);
            $expected = array_replace($first, ['replayed' => true]);
            ksort($expected);
            ksort($replay);
            $this->assertSame($expected, $replay);
            $primary->commit();
        });

        $this->assertNotNull($first);
        $this->assertSame('0', (string) $this->catalogRow($first['affiliation_id'])['revision']);
        $this->assertSame(0, (int) $this->catalogRow($first['affiliation_id'])['active']);
        $this->assertDatabaseCount('affiliations', 2);
        $this->assertSame(1, DB::table('affiliations')->where('normalized_name', 'new snapshot circle')->count());
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertSame($first['event_key'], DB::table('audit_events')->value('event_key'));
        $this->assertSame($users, $this->rows('users'));
        $this->assertSame($memberships, $this->rows('user_affiliations'));
    }

    public function test_mysql_competing_catalog_creation_reserves_the_name_beyond_an_older_snapshot(): void
    {
        $this->requireMySql();
        [$actor, $anchor] = $this->context();
        $winner = $this->actor();
        $input = $this->createInput('Contended Snapshot Circle');
        $winnerInput = $this->createInput('Contended Snapshot Circle');
        $users = $this->rows('users');
        $memberships = $this->rows('user_affiliations');
        $first = null;

        $this->withOldSnapshot($actor, $anchor, function (Connection $primary, Connection $competitor) use ($actor, $winner, $input, $winnerInput, &$first): void {
            $first = $this->onConnection($competitor, fn () => app(AffiliationService::class)->create($winner, $winnerInput));
            $this->assertFalse($first['replayed']);
            $this->assertSame(0, $competitor->transactionLevel());
            $this->assertSame(0, $primary->table('command_receipts')->count());
            $this->assertSame(0, $primary->table('affiliations')->where('normalized_name', 'contended snapshot circle')->count());

            try {
                app(AffiliationService::class)->create($actor, $input);
                $this->fail('A competing create reused the catalog name from an older snapshot.');
            } catch (ValidationException $exception) {
                $this->assertSame(['name'], array_keys($exception->errors()));
            }
        });

        $this->assertNotNull($first);
        $this->assertSame('Contended Snapshot Circle', $this->catalogRow($first['affiliation_id'])['name']);
        $this->assertSame('0', (string) $this->catalogRow($first['affiliation_id'])['revision']);
        $this->assertDatabaseCount('affiliations', 2);
        $this->assertSame(1, DB::table('affiliations')->where('normalized_name', 'contended snapshot circle')->count());
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertSame($first['event_key'], DB::table('audit_events')->value('event_key'));
        $this->assertSame($winner->id, (int) DB::table('command_receipts')->value('actor_id'));
        $this->assertSame($users, $this->rows('users'));
        $this->assertSame($memberships, $this->rows('user_affiliations'));
    }

    public function test_mysql_matching_receipt_replays_from_an_older_transaction_snapshot(): void
    {
        $this->requireMySql();
        [$actor, $id] = $this->context();
        $key = (string) Str::uuid();

        $this->withOldSnapshot($actor, $id, function (Connection $primary, Connection $competitor) use ($actor, $id, $key): void {
            $first = $this->onConnection($competitor, fn () => $this->change($actor, $id, 'activate', '0', $key));
            $this->assertFalse($first['replayed']);
            $this->assertSame(0, $competitor->transactionLevel());
            $this->assertSame(0, $primary->table('command_receipts')->count());
            $this->assertSame('0', (string) $primary->table('affiliations')->where('id', $id)->value('revision'));

            $replay = $this->change($actor, $id, 'activate', '0', $key);
            $this->assertTrue($replay['replayed']);
            $this->assertSame($first['event_key'], $replay['event_key']);
            $this->assertSame('1', $replay['revision']);
            $primary->commit();
        });

        $this->assertSame('1', (string) $this->catalogRow($id)['revision']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_a_competing_catalog_edit_rejects_a_different_key_with_the_old_revision(): void
    {
        $this->requireMySql();
        [$actor, $id] = $this->context();

        $this->withOldSnapshot($actor, $id, function (Connection $primary, Connection $competitor) use ($actor, $id): void {
            $this->onConnection($competitor, fn () => $this->change($actor, $id, 'update', '0', (string) Str::uuid()));
            $this->assertSame('Demonstration Computing Circle', $primary->table('affiliations')->where('id', $id)->value('name'));
            $this->assertStatus(409, fn () => $this->change($actor, $id, 'activate', '0', (string) Str::uuid()));
        });

        $this->assertSame('Updated Computing Circle', $this->catalogRow($id)['name']);
        $this->assertSame('1', (string) $this->catalogRow($id)['revision']);
        $this->assertSame(0, (int) $this->catalogRow($id)['active']);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_current_own_membership_blocks_activation_and_replay_despite_an_old_snapshot(): void
    {
        $this->requireMySql();

        foreach ([false, true] as $replaying) {
            [$actor, $id] = $this->context(name: $replaying ? 'Replay Circle' : 'Fresh Circle');
            $confirmer = $this->actor();
            $key = (string) Str::uuid();

            if ($replaying) {
                $this->change($actor, $id, 'activate', '0', $key);
                $this->change($confirmer, $id, 'deactivate', '1', (string) Str::uuid());
            }

            $before = $this->catalogRow($id);
            $audits = $this->rows('audit_events');
            $receipts = $this->rows('command_receipts');

            $this->withOldSnapshot($actor, $id, function (Connection $primary, Connection $competitor) use ($actor, $id, $confirmer, $key): void {
                $this->assertSame(0, $primary->table('user_affiliations')->where('user_id', $actor->id)->count());
                $this->onConnection($competitor, function () use ($actor, $id, $confirmer): void {
                    DB::transaction(function () use ($actor, $id, $confirmer): void {
                        // Fixture follows the future membership writer's user-then-affiliation order.
                        DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
                        DB::table('affiliations')->where('id', $id)->lockForUpdate()->first();
                        $this->insertMembership($actor, $id, $confirmer);
                        DB::table('users')->where('id', $actor->id)->update(['identity_revision' => 1]);
                    });
                });
                $this->assertSame(0, $primary->table('user_affiliations')->where('user_id', $actor->id)->count());
                $this->assertStatus(403, fn () => $this->change($actor, $id, 'activate', '0', $key));
            });

            $this->assertSame($before, $this->catalogRow($id));
            $this->assertSame($audits, $this->rows('audit_events'));
            $this->assertSame($receipts, $this->rows('command_receipts'));
            $this->assertSame(1, DB::table('user_affiliations')->where('user_id', $actor->id)->whereNull('withdrawn_at')->count());
        }
    }

    public function test_mysql_revoked_current_authority_is_denied_despite_an_old_snapshot_and_warmed_actor(): void
    {
        $this->requireMySql();

        foreach (['direct', 'role_assignment', 'role_permission'] as $grantPath) {
            [$actor, $id] = $this->context(throughRole: $grantPath !== 'direct', name: 'Grant '.$grantPath);
            $actor->load('roles.permissions', 'permissions');
            $this->assertTrue($actor->can('affiliation.manage'));
            $before = $this->catalogRow($id);

            $this->withOldSnapshot($actor, $id, function (Connection $primary, Connection $competitor) use ($actor, $id, $grantPath): void {
                $this->onConnection($competitor, function () use ($actor, $grantPath): void {
                    DB::transaction(function () use ($actor, $grantPath): void {
                        $current = User::query()->whereKey($actor->id)->lockForUpdate()->firstOrFail();

                        if ($grantPath === 'direct') {
                            $current->revokePermissionTo('affiliation.manage');
                        } elseif ($grantPath === 'role_assignment') {
                            $current->removeRole('affiliation-reviewer');
                        } else {
                            // Fixture tests fresh catalog reads, not a supported runtime role editor.
                            $current->roles()->where('name', 'affiliation-reviewer')->firstOrFail()
                                ->revokePermissionTo('affiliation.manage');
                        }
                    });
                });

                if ($grantPath === 'role_permission') {
                    $this->assertSame(1, $primary->table('role_has_permissions')->count());
                } else {
                    $table = $grantPath === 'direct' ? 'model_has_permissions' : 'model_has_roles';
                    $this->assertSame(1, $primary->table($table)->where('model_id', $actor->id)->count());
                }

                $this->assertStatus(403, fn () => $this->change($actor, $id, 'activate', '0', (string) Str::uuid()));
            });

            $this->assertSame($before, $this->catalogRow($id));
            $this->assertDatabaseCount('audit_events', 0);
            $this->assertDatabaseCount('command_receipts', 0);
        }
    }

    public function test_mysql_collation_equivalent_names_reject_create_and_update_without_partial_writes(): void
    {
        $this->requireMySql();
        [$actor, $id] = $this->context();
        $reserved = $this->insertAffiliation('Cafe Circle');

        // Deliberately noncanonical legacy keys distinguish database collation from input normalization.
        foreach (['CAFE CIRCLE', 'café circle', 'cafe circle '] as $storedKey) {
            DB::table('affiliations')->where('id', $reserved)->update(['normalized_name' => $storedKey]);
            $before = $this->rows('affiliations');

            foreach ([
                fn () => app(AffiliationService::class)->create($actor, $this->createInput('Cafe Circle')),
                fn () => $this->change($actor, $id, 'update', '0', (string) Str::uuid(), 'Cafe Circle'),
            ] as $write) {
                try {
                    $write();
                    $this->fail('A MySQL collation-equivalent name was accepted.');
                } catch (ValidationException $exception) {
                    $this->assertArrayHasKey('name', $exception->errors());
                }

                $this->assertSame($before, $this->rows('affiliations'));
                $this->assertDatabaseCount('audit_events', 0);
                $this->assertDatabaseCount('command_receipts', 0);
                $this->assertSame(0, DB::transactionLevel());
            }
        }
    }

    private function assertFailedWriteRollsBack(string $table, bool $creating): void
    {
        $actor = $this->actor();
        $prior = app(AffiliationService::class)->create($actor, $this->createInput('Prior Circle'));
        $id = $prior['affiliation_id'];
        $this->seedMembershipHistory($id, $actor);
        $before = [];

        foreach (['affiliations', 'users', 'user_affiliations', 'audit_events', 'command_receipts'] as $name) {
            $before[$name] = $this->rows($name);
        }

        $key = (string) Str::uuid();
        $input = $this->createInput('Fresh Circle', $key);
        $write = $creating
            ? fn () => app(AffiliationService::class)->create($actor, $input)
            : fn () => $this->change($actor, $id, 'update', '0', $key);
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($table, &$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, $table)) {
                $injected = true;
                throw new RuntimeException('Synthetic affiliation write failure');
            }
        });

        try {
            $write();
            $this->fail('The injected write failure did not escape the command.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic affiliation write failure', $exception->getMessage());
        }

        $this->assertTrue($injected);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertFalse(DB::connection()->getPdo()->inTransaction());

        foreach ($before as $name => $rows) {
            $this->assertSame($rows, $this->rows($name));
        }

        $result = $write();
        $this->assertFalse($result['replayed']);
        $this->assertSame($creating ? '0' : '1', $result['revision']);
        $this->assertDatabaseCount('affiliations', $creating ? 2 : 1);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('command_receipts', 2);
        $this->assertSame($before['users'], $this->rows('users'));
        $this->assertSame($before['user_affiliations'], $this->rows('user_affiliations'));
    }

    /** @return array{User, string} */
    private function context(bool $throughRole = false, string $name = 'Demonstration Computing Circle'): array
    {
        return [$this->actor($throughRole), $this->insertAffiliation($name)];
    }

    private function actor(bool $throughRole = false): User
    {
        $permission = Permission::findOrCreate('affiliation.manage', 'web');
        $actor = User::factory()->create();

        if ($throughRole) {
            $role = Role::findOrCreate('affiliation-reviewer', 'web');
            $role->givePermissionTo($permission);
            $actor->assignRole($role);
        } else {
            $actor->givePermissionTo($permission);
        }

        return $actor;
    }

    private function insertAffiliation(string $name, array $overrides = []): string
    {
        return (string) DB::table('affiliations')->insertGetId(array_replace([
            'kind' => 'organization', 'name' => $name, 'normalized_name' => strtolower($name),
            'adviser_or_head_name' => 'Synthetic Signatory', 'active' => false,
        ], $overrides));
    }

    private function createInput(string $name, ?string $key = null): array
    {
        return [
            'kind' => 'organization', 'name' => $name, 'adviser_or_head_name' => 'Synthetic Signatory',
            'reason' => 'Reviewed synthetic catalog details.', 'idempotency_key' => $key ?? (string) Str::uuid(),
        ];
    }

    private function change(User $actor, string $id, string $action, string $revision, string $key, string $name = 'Updated Computing Circle'): array
    {
        $input = [
            'action' => $action, 'expected_revision' => $revision,
            'reason' => 'Reviewed synthetic catalog details.', 'idempotency_key' => $key,
        ];

        if ($action === 'update') {
            $input += ['name' => $name, 'adviser_or_head_name' => 'Updated Synthetic Signatory'];
        }

        return app(AffiliationService::class)->change($actor, $id, $input);
    }

    private function seedMembershipHistory(string $id, User $confirmer): void
    {
        $member = User::factory()->create();
        $this->insertMembership($member, $id, $confirmer);
        DB::table('user_affiliations')->insert([
            'user_id' => $member->id, 'affiliation_id' => $id, 'confirmed_by' => $confirmer->id,
            'confirmed_at' => '2026-11-01 09:00:00.123456', 'withdrawn_at' => '2026-11-02 09:00:00.123456',
        ]);
        DB::table('user_affiliations')->insert([
            'user_id' => User::factory()->create()->id, 'affiliation_id' => $id,
            'confirmed_by' => null, 'confirmed_at' => null, 'withdrawn_at' => null,
        ]);
    }

    private function insertMembership(User $member, string $id, User $confirmer): int
    {
        return DB::table('user_affiliations')->insertGetId([
            'user_id' => $member->id, 'affiliation_id' => $id, 'confirmed_by' => $confirmer->id,
            'confirmed_at' => '2026-11-03 09:00:00.123456', 'withdrawn_at' => null,
        ]);
    }

    private function catalogRow(string $id): array
    {
        $row = DB::table('affiliations')->find($id);
        $this->assertNotNull($row);

        return (array) $row;
    }

    private function rows(string $table): array
    {
        return DB::table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }

    private function assertStatus(int $status, Closure $write): void
    {
        try {
            $write();
            $this->fail('An invalid affiliation command was accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot reproduce MySQL unsigned revisions, collation, row locks or overlapping snapshots.');
        }
    }

    private function secondaryConnection(): Connection
    {
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        // Clone only the guarded disposable target, without another database or test runner.
        $connection = DB::build([...config('database.connections.mysql'), 'name' => 'affiliation_competitor']);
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

    private function withOldSnapshot(User $actor, string $id, Closure $interleave): void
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
            $this->assertNotNull($primary->table('affiliations')->where('id', $id)->first());
            $primary->table('command_receipts')->count();

            // The competitor commits before our locking reads. This is bounded overlapping-snapshot
            // evidence, not a simulation of every simultaneous blocked-worker interleaving.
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
