<?php

namespace Tests\Feature\Database;

use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class StaffScopeMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const STAFF_SCOPE_MIGRATION = 'database/migrations/2026_10_24_000000_create_staff_scopes_table.php';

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
            'database/migrations/2026_10_17_000000_create_resources_table.php',
        ]];
    }

    protected function afterRefreshingDatabase(): void
    {
        // A separate last batch makes a one-step rollback target only D05.
        $this->migrateStaffScopes();
    }

    public function test_the_schema_has_only_the_composite_identity_and_required_storage_fields(): void
    {
        $fields = ['user_id', 'resource_id', 'capability', 'active', 'assigned_at', 'revision'];
        $this->assertEqualsCanonicalizing($fields, Schema::getColumnListing('staff_scopes'));
        $this->assertTrue(Schema::hasIndex('staff_scopes', ['user_id', 'resource_id', 'capability'], 'primary'));
        $this->assertTrue(Schema::hasIndex('staff_scopes', ['resource_id']));
        $this->assertCount(2, Schema::getIndexes('staff_scopes'));
        $foreignKeys = Schema::getForeignKeys('staff_scopes');
        $this->assertCount(2, $foreignKeys);
        foreach (['user_id' => 'users', 'resource_id' => 'resources'] as $column => $parent) {
            $foreignKey = collect($foreignKeys)->first(fn ($key) => $key['columns'] === [$column]);
            $this->assertNotNull($foreignKey);
            $this->assertSame($parent, $foreignKey['foreign_table']);
            $this->assertSame(['id'], $foreignKey['foreign_columns']);
            $this->assertSame('restrict', $foreignKey['on_delete']);
            $this->assertSame('restrict', $foreignKey['on_update']);
        }
        $columns = collect(Schema::getColumns('staff_scopes'))->keyBy('name');
        foreach ($fields as $column) {
            $this->assertFalse($columns[$column]['nullable']);
            $this->assertFalse($columns[$column]['auto_increment']);
        }
        $this->assertNull($columns['assigned_at']['default']);
        foreach (['staff_scopes', 'roles', 'permissions', 'model_has_roles', 'model_has_permissions', 'role_has_permissions'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $values = $this->scopeValues($this->insertUser(), $this->insertResource());
        DB::table('staff_scopes')->insert($values);
        $stored = $this->scopeRow($values);
        $this->assertSame(0, (int) $stored['active']);
        $this->assertSame('0', (string) $stored['revision']);
        $this->assertSame($values['assigned_at'], $stored['assigned_at']);
    }

    public function test_each_part_of_the_composite_key_distinguishes_an_assignment(): void
    {
        $user = $this->insertUser();
        $otherUser = $this->insertUser('other@example.test');
        $resource = $this->insertResource();
        $otherResource = $this->insertResource('room', 'Room B');
        foreach ([
            $this->scopeValues($user, $resource),
            $this->scopeValues($otherUser, $resource),
            $this->scopeValues($user, $otherResource),
            $this->scopeValues($user, $resource, ['capability' => 'reservation.view-assigned']),
        ] as $values) {
            DB::table('staff_scopes')->insert($values);
            $this->assertSame($values['capability'], $this->scopeRow($values)['capability']);
        }
        $this->assertDatabaseCount('staff_scopes', 4);
    }

    public function test_active_and_inactive_assignments_reserve_the_same_triple_on_insert_and_update(): void
    {
        $user = $this->insertUser();
        $resource = $this->insertResource();
        $values = $this->scopeValues($user, $resource);
        $other = $this->scopeValues($user, $resource, ['capability' => 'reservation.view-assigned']);
        DB::table('staff_scopes')->insert($values);
        DB::table('staff_scopes')->insert($other);
        $otherBefore = $this->scopeRow($other);

        foreach ([0, 1] as $active) {
            $this->scopeQuery($values)->update(['active' => $active]);
            $before = $this->scopeRow($values);
            foreach ([0, 1] as $duplicateActive) {
                $this->assertConstraintRejected(
                    fn () => DB::table('staff_scopes')->insert(array_replace($values, ['active' => $duplicateActive])),
                    'A duplicate triple was accepted because its activation state differed.',
                );
            }
            $this->assertConstraintRejected(
                fn () => $this->scopeQuery($other)->update(['capability' => $values['capability']]),
                'An update created a conflicting triple.',
            );
            $this->assertSame($before, $this->scopeRow($values));
            $this->assertSame($otherBefore, $this->scopeRow($other));
        }
        $this->assertDatabaseCount('staff_scopes', 2);
    }

    public function test_all_accepted_action_specific_capabilities_can_be_stored(): void
    {
        $user = $this->insertUser();
        $room = $this->insertResource();
        $equipment = $this->insertResource('equipment', 'Projectors');
        $shared = [
            'reservation.decide-assigned', 'reservation.view-assigned',
            'utilization.view-assigned', 'utilization.export-assigned', 'audit.view-assigned',
        ];
        $byKind = [
            [$room, array_merge($shared, ['room.observe-assigned'])],
            [$equipment, array_merge($shared, [
                'equipment.release-assigned', 'equipment.no-show-assigned',
                'equipment.receive-assigned', 'equipment.condition-assigned',
                'equipment.correct-assigned', 'equipment.close-assigned',
                'equipment.reconcile-assigned', 'overdue.view-assigned',
            ])],
        ];
        foreach ($byKind as [$resource, $capabilities]) {
            foreach ($capabilities as $capability) {
                $values = $this->scopeValues($user, $resource, ['capability' => $capability]);
                DB::table('staff_scopes')->insert($values);
                $this->assertSame($capability, $this->scopeRow($values)['capability']);
            }
        }
        $this->assertDatabaseCount('staff_scopes', 19);
        // Fixtures follow the kind matrix; cross-table kind checks belong to future services.
    }

    public function test_noncanonical_broad_and_unknown_capabilities_are_rejected_on_insert_and_update(): void
    {
        $values = $this->scopeValues($this->insertUser(), $this->insertResource());
        $vacant = array_replace($values, ['resource_id' => $this->insertResource('room', 'Room B')]);
        DB::table('staff_scopes')->insert($values);
        $before = $this->scopeRow($values);
        $invalid = [
            '', ' ', 'approval', 'custody', '*', 'reservation.*',
            'reservation.view-own', 'reservation.view-college', 'staff-scopes.manage',
            'utilization.view-college', 'utilization.export-college', 'audit.view-college',
            'letter.print-own', 'resource.manage',
            'unknown.action', 'Reservation.decide-assigned', 'RESERVATION.DECIDE-ASSIGNED',
            'reservation.decide-assigned ', ' reservation.decide-assigned',
            "reservation.decide-assigned\t", "reservation.decide-assigned\0",
            "r\u{00E9}servation.decide-assigned",
        ];
        if (DB::connection()->getDriverName() === 'sqlite') {
            $invalid[] = DB::raw("X'".bin2hex('reservation.decide-assigned')."'");
        }
        foreach ($invalid as $capability) {
            $this->assertCheckRejected(
                fn () => DB::table('staff_scopes')->insert(array_replace($vacant, ['capability' => $capability])),
                'staff_scopes_capability_check',
            );
            $this->assertCheckRejected(
                fn () => $this->scopeQuery($values)->update(['capability' => $capability]),
                'staff_scopes_capability_check',
            );
            $this->assertSame($before, $this->scopeRow($values));
        }
        $this->assertDatabaseCount('staff_scopes', 1);
    }

    public function test_every_required_field_rejects_sql_null_on_insert_and_update(): void
    {
        $values = $this->scopeValues($this->insertUser(), $this->insertResource(), ['active' => 1, 'revision' => 3]);
        foreach (array_keys($values) as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('staff_scopes')->insert(array_replace($values, [$column => null])),
                "A SQL null {$column} was accepted on insert.",
            );
        }
        $this->assertDatabaseCount('staff_scopes', 0);
        DB::table('staff_scopes')->insert($values);
        $before = $this->scopeRow($values);
        foreach (array_keys($values) as $column) {
            $this->assertConstraintRejected(
                fn () => $this->scopeQuery($values)->update([$column => null]),
                "A SQL null {$column} was accepted on update.",
            );
            $this->assertSame($before, $this->scopeRow($values));
        }
    }

    public function test_active_accepts_only_stored_boolean_values_on_insert_and_update(): void
    {
        $values = $this->scopeValues($this->insertUser(), $this->insertResource());
        $vacant = array_replace($values, ['resource_id' => $this->insertResource('room', 'Room B')]);
        DB::table('staff_scopes')->insert($values);
        foreach ([0, 1] as $active) {
            $this->scopeQuery($values)->update(['active' => $active]);
            $this->assertSame($active, (int) $this->scopeRow($values)['active']);
        }
        $invalid = [-1, 2];
        if (DB::connection()->getDriverName() === 'sqlite') {
            $invalid = array_merge($invalid, [0.5, 'true', DB::raw("X'31'")]);
        }
        $before = $this->scopeRow($values);
        foreach ($invalid as $active) {
            $this->assertCheckRejected(
                fn () => DB::table('staff_scopes')->insert(array_replace($vacant, ['active' => $active])),
                'staff_scopes_active_check',
            );
            $this->assertCheckRejected(
                fn () => $this->scopeQuery($values)->update(['active' => $active]),
                'staff_scopes_active_check',
            );
            $this->assertSame($before, $this->scopeRow($values));
        }
        $this->assertDatabaseCount('staff_scopes', 1);
    }

    public function test_revisions_preserve_large_exact_integers_and_reject_negative_or_out_of_range_values(): void
    {
        $values = $this->scopeValues($this->insertUser(), $this->insertResource());
        $vacant = array_replace($values, ['resource_id' => $this->insertResource('room', 'Room B')]);
        DB::table('staff_scopes')->insert($values);
        foreach (['0', '9007199254740993', '9223372036854775807'] as $revision) {
            $this->scopeQuery($values)->update(['revision' => $revision]);
            $this->assertSame($revision, (string) $this->scopeRow($values)['revision']);
        }
        $mysql = DB::connection()->getDriverName() === 'mysql';
        $invalid = $mysql ? ['-1', '18446744073709551616'] : ['-1', '9223372036854775808', 0.5, 'unknown', DB::raw("X'31'")];
        $before = $this->scopeRow($values);
        foreach ($invalid as $revision) {
            foreach ([
                fn () => DB::table('staff_scopes')->insert(array_replace($vacant, ['revision' => $revision])),
                fn () => $this->scopeQuery($values)->update(['revision' => $revision]),
            ] as $operation) {
                if ($mysql) {
                    $this->assertMySqlRangeRejected($operation);
                } else {
                    $this->assertCheckRejected($operation, 'staff_scopes_revision_check');
                }
                $this->assertSame($before, $this->scopeRow($values));
            }
        }
        $this->assertDatabaseCount('staff_scopes', 1);
    }

    public function test_both_references_require_existing_parents_on_insert_and_update(): void
    {
        $values = $this->scopeValues($this->insertUser(), $this->insertResource());
        foreach (['user_id', 'resource_id'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('staff_scopes')->insert(array_replace($values, [$column => 999999])),
                "A nonexistent {$column} was accepted on insert.",
            );
        }
        $this->assertDatabaseCount('staff_scopes', 0);
        DB::table('staff_scopes')->insert($values);
        $before = $this->scopeRow($values);
        foreach (['user_id', 'resource_id'] as $column) {
            $this->assertConstraintRejected(
                fn () => $this->scopeQuery($values)->update([$column => 999999]),
                "A nonexistent {$column} was accepted on update.",
            );
            $this->assertSame($before, $this->scopeRow($values));
        }
    }

    public function test_active_and_revoked_scopes_restrict_parent_deletion_and_identity_changes(): void
    {
        foreach ([0, 1] as $active) {
            $user = $this->insertUser("state-{$active}@example.test");
            $resource = $this->insertResource('room', "Room {$active}");
            $values = $this->scopeValues($user, $resource, ['active' => $active]);
            DB::table('staff_scopes')->insert($values);
            $before = $this->scopeRow($values);
            foreach ([['users', $user], ['resources', $resource]] as [$table, $parent]) {
                $parentBefore = (array) DB::table($table)->find($parent);
                $this->assertConstraintRejected(
                    fn () => DB::table($table)->where('id', $parent)->delete(),
                    'A referenced parent was deleted.',
                );
                $this->assertConstraintRejected(
                    fn () => DB::table($table)->where('id', $parent)->update(['id' => $parent + 1000]),
                    'A referenced parent identifier was changed.',
                );
                $this->assertSame($parentBefore, (array) DB::table($table)->find($parent));
                $this->assertSame($before, $this->scopeRow($values));
            }
        }
        $unreferencedUser = $this->insertUser('unreferenced@example.test');
        $unreferencedResource = $this->insertResource('room', 'Unreferenced Room');
        $this->assertSame(1, DB::table('users')->where('id', $unreferencedUser)->delete());
        $this->assertSame(1, DB::table('resources')->where('id', $unreferencedResource)->delete());
        $this->assertDatabaseCount('staff_scopes', 2);
    }

    public function test_storage_retains_one_triple_through_grant_revoke_and_reactivation(): void
    {
        $values = $this->scopeValues($this->insertUser(), $this->insertResource(), ['active' => 1, 'revision' => 0]);
        DB::table('staff_scopes')->insert($values);
        $granted = $this->scopeRow($values);
        $this->scopeQuery($values)->update(['active' => 0, 'revision' => 1]);
        $revoked = $this->scopeRow($values);
        $this->assertSame(0, (int) $revoked['active']);
        $this->assertSame('1', (string) $revoked['revision']);
        $this->assertSame($granted['assigned_at'], $revoked['assigned_at']);

        $reactivatedAt = '2026-10-24 11:00:00.654321';
        $this->scopeQuery($values)->update(['active' => 1, 'assigned_at' => $reactivatedAt, 'revision' => 2]);
        $reactivated = $this->scopeRow($values);
        $this->assertSame(1, (int) $reactivated['active']);
        $this->assertSame('2', (string) $reactivated['revision']);
        $this->assertSame($reactivatedAt, $reactivated['assigned_at']);
        foreach (['user_id', 'resource_id', 'capability'] as $column) {
            $this->assertSame($granted[$column], $reactivated[$column]);
        }
        $this->assertDatabaseCount('staff_scopes', 1);
        // Explicit writes demonstrate storage, not automatic revisions, authorization or D21 history.
    }

    public function test_resource_rename_and_retirement_preserve_active_and_revoked_assignments(): void
    {
        $user = $this->insertUser();
        $resource = $this->insertResource();
        foreach ([
            $this->scopeValues($user, $resource, ['active' => 1]),
            $this->scopeValues($user, $resource, ['capability' => 'reservation.view-assigned', 'active' => 0]),
        ] as $values) {
            DB::table('staff_scopes')->insert($values);
        }
        $before = DB::table('staff_scopes')->orderBy('capability')->get()->map(fn ($row) => (array) $row)->all();
        DB::table('resources')->where('id', $resource)->update([
            'label' => 'Renamed Room', 'retired_at' => '2026-10-24 12:00:00.123456', 'version' => 1,
        ]);
        $this->assertSame($before, DB::table('staff_scopes')->orderBy('capability')->get()->map(fn ($row) => (array) $row)->all());
        // Retirement blocks new requests later; existing obligations must still be processed.
    }

    public function test_upgrade_rollback_and_reapply_preserve_all_preceding_foundations(): void
    {
        $this->rollbackStaffScopes();
        $confirmer = $this->insertUser('confirmer@example.test');
        $member = $this->insertUser();
        DB::table('users')->where('id', $member)->update([
            'email_verified_at' => '2026-10-24 09:00:00', 'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $confirmer, 'eligibility_confirmed_at' => '2026-10-24 09:30:00.123456',
            'identity_revision' => 7, 'email_revision' => 2,
        ]);
        $affiliation = DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => 'Schema Computing Circle',
            'normalized_name' => 'schema computing circle', 'adviser_or_head_name' => 'Sample Signatory',
        ]);
        $membership = [
            'user_id' => $member, 'affiliation_id' => $affiliation, 'confirmed_by' => $confirmer,
            'confirmed_at' => '2026-10-24 09:30:00.123456',
        ];
        DB::table('user_affiliations')->insert($membership);
        $role = DB::table('roles')->insertGetId(['name' => 'schema.role', 'guard_name' => 'web']);
        $permission = DB::table('permissions')->insertGetId(['name' => 'schema.permission', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        DB::table('model_has_roles')->insert([
            'role_id' => $role, 'model_id' => $member, 'model_type' => 'SchemaFixture\\Identity',
        ]);
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission, 'model_id' => $member, 'model_type' => 'SchemaFixture\\Identity',
        ]);
        $resource = $this->insertResource('equipment', 'Projectors');
        DB::table('resources')->where('id', $resource)->update([
            'version' => 4, 'retired_at' => '2026-10-24 09:30:00.654321',
        ]);
        $scope = $this->scopeValues($member, $resource);
        DB::table('audit_events')->insert($this->auditValues($confirmer, $scope));
        DB::table('command_receipts')->insert($this->receiptValues($confirmer));
        $before = $this->foundationRows();

        $this->migrateStaffScopes();
        $this->assertSame($before, $this->foundationRows());
        DB::table('staff_scopes')->insert($scope);
        $this->rollbackStaffScopes();
        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertTrue(Schema::hasIndex('user_affiliations', ['user_id', 'affiliation_id', 'open_marker'], 'unique'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['event_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('command_receipts', ['actor_id', 'operation', 'idempotency_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('resources', ['kind', 'label'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('user_affiliations', ['affiliation_id']));
        $this->assertConstraintRejected(
            fn () => DB::table('user_affiliations')->insert($membership),
            'D05 rollback removed D03 open-membership uniqueness.',
        );
        $this->assertConstraintRejected(
            fn () => $this->insertResource('equipment', 'PROJECTORS'),
            'D05 rollback removed D04 resource-label uniqueness.',
        );

        $this->migrateStaffScopes();
        $this->assertDatabaseCount('staff_scopes', 0);
        $this->assertSame($before, $this->foundationRows());
        DB::table('staff_scopes')->insert($scope);
        $this->assertConstraintRejected(
            fn () => DB::table('staff_scopes')->insert($scope),
            'Reapplying D05 did not restore composite-key uniqueness.',
        );
    }

    public function test_a_duplicate_scope_rolls_back_scope_identity_audit_and_receipt_writes_together(): void
    {
        $actor = $this->insertUser('actor@example.test');
        $values = $this->scopeValues($this->insertUser(), $this->insertResource(), ['active' => 1]);
        DB::table('staff_scopes')->insert($values);
        DB::table('audit_events')->insert($this->auditValues($actor, $values));
        DB::table('command_receipts')->insert($this->receiptValues($actor));
        $before = $this->foundationRows();
        $scopeBefore = $this->scopeRow($values);

        // This synthetic transaction proves storage rollback, not a scope-command implementation.
        $reachedDuplicate = false;
        $this->assertConstraintRejected(function () use ($actor, $values, &$reachedDuplicate): void {
            DB::transaction(function () use ($actor, $values, &$reachedDuplicate): void {
                $this->scopeQuery($values)->update(['active' => 0, 'revision' => 1]);
                DB::table('users')->where('id', $values['user_id'])->update(['identity_revision' => 1]);
                DB::table('audit_events')->insert(array_replace($this->auditValues($actor, $values), [
                    'event_key' => 'schema.scope.uncommitted',
                ]));
                DB::table('command_receipts')->insert(array_replace($this->receiptValues($actor), [
                    'idempotency_key' => 'schema.scope.uncommitted',
                ]));
                $reachedDuplicate = true;
                DB::table('staff_scopes')->insert($values);
            });
        }, 'A duplicate scope was accepted inside the transaction.');

        $this->assertTrue($reachedDuplicate, 'An earlier write failed before the intended duplicate scope.');
        $this->assertSame($before, $this->foundationRows());
        $this->assertSame($scopeBefore, $this->scopeRow($values));
        $this->assertDatabaseCount('staff_scopes', 1);
    }

    public function test_mysql_storage_metadata_and_full_unsigned_revision_range(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot reproduce MySQL unsigned BIGINT range, InnoDB metadata or utf8mb4_0900_bin.');
        }
        $table = collect(Schema::getTables())->firstWhere('name', 'staff_scopes');
        $this->assertNotNull($table);
        $this->assertSame('InnoDB', $table['engine']);
        foreach ([
            'user_id' => 'bigint unsigned', 'resource_id' => 'bigint unsigned',
            'capability' => 'varchar(32)', 'active' => 'tinyint(1)',
            'assigned_at' => 'datetime(6)', 'revision' => 'bigint unsigned',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('staff_scopes', $column, fullDefinition: true));
        }
        $columns = collect(Schema::getColumns('staff_scopes'))->keyBy('name');
        $this->assertSame('utf8mb4_0900_bin', $columns['capability']['collation']);
        $values = $this->scopeValues($this->insertUser(), $this->insertResource(), ['revision' => '18446744073709551615']);
        DB::table('staff_scopes')->insert($values);
        $this->assertSame('18446744073709551615', (string) $this->scopeRow($values)['revision']);
        $this->scopeQuery($values)->update(['revision' => '9223372036854775808']);
        $this->assertSame('9223372036854775808', (string) $this->scopeRow($values)['revision']);
        $before = $this->scopeRow($values);
        foreach (['user_id', 'resource_id'] as $column) {
            $this->assertMySqlRangeRejected(fn () => $this->scopeQuery($values)->update([$column => -1]));
            $this->assertSame($before, $this->scopeRow($values));
        }
    }

    private function scopeValues(int $user, int $resource, array $overrides = []): array
    {
        return array_replace([
            'user_id' => $user, 'resource_id' => $resource, 'capability' => 'reservation.decide-assigned',
            'assigned_at' => '2026-10-24 09:30:00.123456',
        ], $overrides);
    }

    private function scopeQuery(array $values): Builder
    {
        return DB::table('staff_scopes')
            ->where('user_id', $values['user_id'])
            ->where('resource_id', $values['resource_id'])
            ->where('capability', $values['capability']);
    }

    private function scopeRow(array $values): array
    {
        $row = $this->scopeQuery($values)->first();
        $this->assertNotNull($row);

        return (array) $row;
    }

    private function insertUser(string $email = 'member@example.test'): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Schema Member', 'email' => $email, 'password' => 'unused-schema-fixture',
        ]);
    }

    private function insertResource(string $kind = 'room', string $label = 'Room A'): int
    {
        return DB::table('resources')->insertGetId([
            'kind' => $kind, 'label' => $label,
            'total_qty' => $kind === 'equipment' ? 3 : null,
            'unavailable_on_hand' => $kind === 'equipment' ? 1 : null,
        ]);
    }

    private function auditValues(int $actor, array $scope): array
    {
        // D21's numeric subject identifies the target user; the snapshot carries the full scope key.
        return [
            'event_key' => 'schema.scope.audit.1', 'actor_id' => $actor,
            'subject_type' => 'SchemaFixture\\Identity', 'subject_id' => $scope['user_id'],
            'event_type' => 'schema.scope_changed', 'before' => '{}',
            'after' => json_encode($scope, JSON_THROW_ON_ERROR),
            'reason' => null, 'recorded_at' => '2026-10-24 09:30:00.123456',
        ];
    }

    private function receiptValues(int $actor): array
    {
        return [
            'actor_id' => $actor, 'operation' => 'schema.scope_changed',
            'idempotency_key' => 'schema.scope.receipt.1', 'payload_hash' => hash('sha256', 'schema-payload'),
            'result' => '{"status":"recorded"}', 'committed_at' => '2026-10-24 09:30:00.123456',
        ];
    }

    private function foundationRows(): array
    {
        $rows = [];
        foreach ([
            'users' => 'id', 'affiliations' => 'id', 'roles' => 'id', 'permissions' => 'id',
            'role_has_permissions' => 'role_id', 'model_has_roles' => 'role_id',
            'model_has_permissions' => 'permission_id', 'audit_events' => 'id', 'command_receipts' => 'id',
            'user_affiliations' => 'id', 'resources' => 'id',
        ] as $table => $orderColumn) {
            $rows[$table] = DB::table($table)->orderBy($orderColumn)->get()
                ->map(fn ($row) => (array) $row)->all();
        }

        return $rows;
    }

    private function assertConstraintRejected(callable $operation, string $message): void
    {
        try {
            $operation();
            $this->fail($message);
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }
    }

    private function assertCheckRejected(callable $operation, string $constraint): void
    {
        try {
            $operation();
            $this->fail("The {$constraint} check accepted an invalid scope.");
        } catch (QueryException $exception) {
            $mysql = DB::connection()->getDriverName() === 'mysql';
            $this->assertSame($mysql ? 'HY000' : '23000', (string) $exception->getCode());
            $this->assertSame($mysql ? 3819 : 19, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString($constraint, $exception->getMessage());
        }
    }

    private function assertMySqlRangeRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('MySQL accepted a value outside the column range.');
        } catch (QueryException $exception) {
            $this->assertSame('22003', (string) $exception->getCode());
            $this->assertSame(1264, (int) $exception->errorInfo[1]);
        }
    }

    private function migrateStaffScopes(): void
    {
        $this->artisan('migrate', ['--path' => [self::STAFF_SCOPE_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasTable('staff_scopes'));
    }

    private function rollbackStaffScopes(): void
    {
        // Laravel chooses --step globally before filtering --path; reject a silent no-op.
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::STAFF_SCOPE_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', [
            '--path' => [self::STAFF_SCOPE_MIGRATION], '--step' => 1,
        ])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('staff_scopes'));
    }
}
