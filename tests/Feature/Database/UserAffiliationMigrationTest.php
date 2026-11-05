<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class UserAffiliationMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const MEMBERSHIP_MIGRATION = 'database/migrations/2026_10_12_000000_create_user_affiliations_table.php';

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000050_create_permission_tables.php',
            'database/migrations/2026_10_08_000100_create_affiliations_table.php',
            'database/migrations/2026_10_10_000000_create_audit_events_table.php',
            'database/migrations/2026_10_10_000100_create_command_receipts_table.php',
        ]];
    }

    protected function afterRefreshingDatabase(): void
    {
        // A separate last batch makes a one-step rollback target only D03.
        $this->migrateMemberships();
    }

    public function test_the_membership_schema_has_the_expected_columns_and_history_keys(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'user_id', 'affiliation_id', 'confirmed_by', 'confirmed_at', 'withdrawn_at', 'open_marker',
        ], Schema::getColumnListing('user_affiliations'));
        $this->assertTrue(Schema::hasIndex('user_affiliations', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('user_affiliations', ['user_id', 'affiliation_id', 'open_marker'], 'unique'));
        $this->assertTrue(Schema::hasIndex('user_affiliations', ['affiliation_id']));
        $this->assertTrue(Schema::hasIndex('user_affiliations', ['confirmed_by']));
        foreach (['user_id', 'affiliation_id', 'confirmed_by'] as $column) {
            $this->assertTrue(Schema::hasForeignKey('user_affiliations', [$column]));
        }
        $this->assertCount(3, Schema::getForeignKeys('user_affiliations'));
        $this->assertFalse(Schema::hasColumn('user_affiliations', 'created_at'));
        $this->assertFalse(Schema::hasColumn('user_affiliations', 'updated_at'));
        $marker = collect(Schema::getColumns('user_affiliations'))->firstWhere('name', 'open_marker');
        $this->assertTrue($marker['nullable']);
        $this->assertSame('stored', $marker['generation']['type']);
    }

    public function test_open_unconfirmed_and_confirmed_memberships_preserve_provenance_and_microseconds(): void
    {
        $member = $this->insertUser();
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $id = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $affiliation));
        $stored = DB::table('user_affiliations')->find($id);

        $this->assertSame($member, (int) $stored->user_id);
        $this->assertSame($affiliation, (int) $stored->affiliation_id);
        $this->assertNull($stored->confirmed_by);
        $this->assertNull($stored->confirmed_at);
        $this->assertNull($stored->withdrawn_at);
        $this->assertSame(1, (int) $stored->open_marker);

        DB::table('user_affiliations')->where('id', $id)->update([
            'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
        ]);
        $stored = DB::table('user_affiliations')->find($id);

        $this->assertSame($confirmer, (int) $stored->confirmed_by);
        $this->assertSame('2026-10-12 09:30:00.123456', $stored->confirmed_at);
        $this->assertNull($stored->withdrawn_at);
        $this->assertSame(1, (int) $stored->open_marker);
        // Membership storage alone does not grant requester eligibility or activate its affiliation.
        $this->assertSame('pending', DB::table('users')->where('id', $member)->value('eligibility_state'));
        $this->assertSame(0, (int) DB::table('affiliations')->where('id', $affiliation)->value('active'));
    }

    public function test_only_one_open_membership_is_allowed_per_user_and_affiliation_pair(): void
    {
        $member = $this->insertUser();
        $otherMember = $this->insertUser('other-member@example.test');
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $otherAffiliation = $this->insertAffiliation('Other Circle');
        $values = $this->membershipValues($member, $affiliation);
        $id = DB::table('user_affiliations')->insertGetId($values);
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach ([$values, array_replace($values, [
            'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
        ])] as $duplicate) {
            $this->assertConstraintRejected(
                fn () => DB::table('user_affiliations')->insert($duplicate),
                'A second open membership for the same pair was accepted.',
            );
        }
        $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));

        DB::table('user_affiliations')->insert($this->membershipValues($otherMember, $affiliation));
        DB::table('user_affiliations')->insert($this->membershipValues($member, $otherAffiliation));

        $this->assertDatabaseCount('user_affiliations', 3);
    }

    public function test_withdrawal_preserves_history_and_rejoining_uses_a_new_row(): void
    {
        $member = $this->insertUser();
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $values = $this->membershipValues($member, $affiliation, [
            'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
        ]);
        $first = DB::table('user_affiliations')->insertGetId($values);
        $withdrawnAt = '2026-10-12 10:30:00.654321';
        DB::table('user_affiliations')->where('id', $first)->update(['withdrawn_at' => $withdrawnAt]);
        $withdrawn = (array) DB::table('user_affiliations')->find($first);

        $this->assertSame($confirmer, (int) $withdrawn['confirmed_by']);
        $this->assertSame($values['confirmed_at'], $withdrawn['confirmed_at']);
        $this->assertSame($withdrawnAt, $withdrawn['withdrawn_at']);
        $this->assertNull($withdrawn['open_marker']);

        // Equal withdrawal timestamps must not collapse separate historical memberships.
        $second = DB::table('user_affiliations')->insertGetId(array_replace($values, ['withdrawn_at' => $withdrawnAt]));
        $rejoined = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $affiliation));

        $this->assertCount(3, array_unique([$first, $second, $rejoined]));
        $this->assertSame($withdrawn, (array) DB::table('user_affiliations')->find($first));
        $this->assertNull(DB::table('user_affiliations')->where('id', $second)->value('open_marker'));
        $this->assertSame(1, (int) DB::table('user_affiliations')->where('id', $rejoined)->value('open_marker'));
        $this->assertNull(DB::table('user_affiliations')->where('id', $rejoined)->value('confirmed_at'));
        $this->assertDatabaseCount('user_affiliations', 3);
    }

    public function test_conflicting_pair_updates_and_reopening_cannot_create_two_open_memberships(): void
    {
        $member = $this->insertUser();
        $otherMember = $this->insertUser('other-member@example.test');
        $affiliation = $this->insertAffiliation();
        $otherAffiliation = $this->insertAffiliation('Other Circle');
        DB::table('user_affiliations')->insert($this->membershipValues($member, $affiliation));
        $otherUserRow = DB::table('user_affiliations')->insertGetId($this->membershipValues($otherMember, $affiliation));
        $otherAffiliationRow = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $otherAffiliation));
        $closed = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $affiliation, [
            'withdrawn_at' => '2026-10-12 10:30:00.654321',
        ]));

        foreach ([
            [$otherUserRow, ['user_id' => $member]],
            [$otherAffiliationRow, ['affiliation_id' => $affiliation]],
            [$closed, ['withdrawn_at' => null]],
        ] as [$id, $change]) {
            $before = (array) DB::table('user_affiliations')->find($id);
            $this->assertConstraintRejected(
                fn () => DB::table('user_affiliations')->where('id', $id)->update($change),
                'A conflicting update created another open membership.',
            );
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }
        $this->assertDatabaseCount('user_affiliations', 4);
    }

    public function test_the_generated_marker_cannot_be_forged_by_direct_writes(): void
    {
        $member = $this->insertUser();
        $affiliation = $this->insertAffiliation();
        $values = $this->membershipValues($member, $affiliation);

        $this->assertGeneratedWriteRejected(fn () => DB::table('user_affiliations')->insert(
            array_replace($values, ['open_marker' => null]),
        ));
        $this->assertDatabaseCount('user_affiliations', 0);
        $id = DB::table('user_affiliations')->insertGetId($values);
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach ([null, 0] as $forgedMarker) {
            $this->assertGeneratedWriteRejected(
                fn () => DB::table('user_affiliations')->where('id', $id)->update(['open_marker' => $forgedMarker]),
            );
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }
    }

    public function test_required_membership_references_cannot_be_sql_null(): void
    {
        $member = $this->insertUser();
        $affiliation = $this->insertAffiliation();
        $values = $this->membershipValues($member, $affiliation);

        foreach (['user_id', 'affiliation_id'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('user_affiliations')->insert(array_replace($values, [$column => null])),
                "A SQL null {$column} was accepted on insert.",
            );
        }
        $this->assertDatabaseCount('user_affiliations', 0);
        $id = DB::table('user_affiliations')->insertGetId($values);
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach (['user_id', 'affiliation_id'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('user_affiliations')->where('id', $id)->update([$column => null]),
                "A SQL null {$column} was accepted on update.",
            );
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }
    }

    public function test_all_membership_references_require_existing_parents_on_insert_and_update(): void
    {
        $member = $this->insertUser();
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $values = $this->membershipValues($member, $affiliation, [
            'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
        ]);

        foreach (['user_id', 'affiliation_id', 'confirmed_by'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('user_affiliations')->insert(array_replace($values, [$column => 999999])),
                "A nonexistent {$column} was accepted on insert.",
            );
        }
        $this->assertDatabaseCount('user_affiliations', 0);
        $id = DB::table('user_affiliations')->insertGetId($values);
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach (['user_id', 'affiliation_id', 'confirmed_by'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('user_affiliations')->where('id', $id)->update([$column => 999999]),
                "A nonexistent {$column} was accepted on update.",
            );
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }
    }

    public function test_open_and_withdrawn_history_restrict_parent_deletion_and_identity_changes(): void
    {
        foreach (['open' => null, 'withdrawn' => '2026-10-12 10:30:00.654321'] as $state => $withdrawnAt) {
            $member = $this->insertUser("{$state}-member@example.test");
            $confirmer = $this->insertUser("{$state}-confirmer@example.test");
            $affiliation = $this->insertAffiliation("{$state} Circle");
            $id = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $affiliation, [
                'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
                'withdrawn_at' => $withdrawnAt,
            ]));
            $before = (array) DB::table('user_affiliations')->find($id);

            foreach ([['users', $member], ['users', $confirmer], ['affiliations', $affiliation]] as [$table, $parent]) {
                $parentBefore = (array) DB::table($table)->find($parent);
                $this->assertConstraintRejected(
                    fn () => DB::table($table)->where('id', $parent)->delete(),
                    "A parent referenced by {$state} membership history was deleted.",
                );
                $this->assertConstraintRejected(
                    fn () => DB::table($table)->where('id', $parent)->update(['id' => $parent + 1000]),
                    "A parent identifier referenced by {$state} membership history was changed.",
                );
                $this->assertSame($parentBefore, (array) DB::table($table)->find($parent));
                $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
            }
        }

        $unreferencedUser = $this->insertUser('unreferenced@example.test');
        $unreferencedAffiliation = $this->insertAffiliation('Unreferenced Circle');
        $this->assertSame(1, DB::table('users')->where('id', $unreferencedUser)->delete());
        $this->assertSame(1, DB::table('affiliations')->where('id', $unreferencedAffiliation)->delete());
        $this->assertDatabaseCount('user_affiliations', 2);
    }

    public function test_confirmation_actor_and_time_must_be_paired_on_insert_and_update(): void
    {
        $member = $this->insertUser();
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $values = $this->membershipValues($member, $affiliation);

        foreach ([['confirmed_by' => $confirmer], ['confirmed_at' => '2026-10-12 09:30:00.123456']] as $partial) {
            $this->assertCheckRejected(
                fn () => DB::table('user_affiliations')->insert(array_replace($values, $partial)),
                'user_affiliations_confirmation_pair_check',
            );
        }
        $this->assertDatabaseCount('user_affiliations', 0);
        $id = DB::table('user_affiliations')->insertGetId(array_replace($values, [
            'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
        ]));
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach (['confirmed_by', 'confirmed_at'] as $column) {
            $this->assertCheckRejected(
                fn () => DB::table('user_affiliations')->where('id', $id)->update([$column => null]),
                'user_affiliations_confirmation_pair_check',
            );
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }
    }

    public function test_withdrawal_cannot_precede_confirmation_but_equal_times_and_unconfirmed_withdrawal_are_allowed(): void
    {
        $member = $this->insertUser();
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $instant = '2026-10-12 09:30:00.123456';
        $earlier = '2026-10-12 09:30:00.123455';
        $values = $this->membershipValues($member, $affiliation, [
            'confirmed_by' => $confirmer, 'confirmed_at' => $instant, 'withdrawn_at' => $earlier,
        ]);

        $this->assertCheckRejected(
            fn () => DB::table('user_affiliations')->insert($values),
            'user_affiliations_time_order_check',
        );
        $this->assertDatabaseCount('user_affiliations', 0);
        $id = DB::table('user_affiliations')->insertGetId(array_replace($values, ['withdrawn_at' => $instant]));
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach ([['withdrawn_at' => $earlier], ['confirmed_at' => '2026-10-12 09:30:00.123457']] as $change) {
            $this->assertCheckRejected(
                fn () => DB::table('user_affiliations')->where('id', $id)->update($change),
                'user_affiliations_time_order_check',
            );
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }

        $unconfirmed = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $affiliation, [
            'withdrawn_at' => $instant,
        ]));
        $this->assertNull(DB::table('user_affiliations')->where('id', $unconfirmed)->value('confirmed_at'));
        $this->assertNull(DB::table('user_affiliations')->where('id', $unconfirmed)->value('open_marker'));
        $this->assertDatabaseCount('user_affiliations', 2);
    }

    public function test_upgrade_rollback_and_reapply_preserve_all_preceding_foundations(): void
    {
        $this->rollbackMemberships();
        $confirmer = $this->insertUser('confirmer@example.test');
        $member = $this->insertUser();
        DB::table('users')->where('id', $member)->update([
            'email_verified_at' => '2026-10-12 09:00:00',
            'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $confirmer,
            'eligibility_confirmed_at' => '2026-10-12 09:30:00.123456',
            'identity_revision' => 7, 'email_revision' => 2,
        ]);
        $affiliation = $this->insertAffiliation();
        $role = DB::table('roles')->insertGetId(['name' => 'schema.role', 'guard_name' => 'web']);
        $permission = DB::table('permissions')->insertGetId(['name' => 'schema.permission', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        DB::table('model_has_roles')->insert([
            'role_id' => $role, 'model_id' => $member, 'model_type' => 'SchemaFixture\\Identity',
        ]);
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission, 'model_id' => $member, 'model_type' => 'SchemaFixture\\Identity',
        ]);
        DB::table('audit_events')->insert($this->auditValues($confirmer, $member));
        DB::table('command_receipts')->insert($this->receiptValues($confirmer));
        $before = $this->foundationRows();

        $this->migrateMemberships();
        $this->assertSame($before, $this->foundationRows());
        DB::table('user_affiliations')->insert($this->membershipValues($member, $affiliation));

        $this->rollbackMemberships();

        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['event_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('command_receipts', ['actor_id', 'operation', 'idempotency_key'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('command_receipts', ['actor_id']));
        $this->assertConstraintRejected(
            fn () => DB::table('command_receipts')->insert($this->receiptValues($confirmer)),
            'D03 rollback removed the D23 unique receipt constraint.',
        );

        $this->migrateMemberships();

        $this->assertDatabaseCount('user_affiliations', 0);
        $this->assertSame($before, $this->foundationRows());
        DB::table('user_affiliations')->insert($this->membershipValues($member, $affiliation));
        $this->assertConstraintRejected(
            fn () => DB::table('user_affiliations')->insert($this->membershipValues($member, $affiliation)),
            'Reapplying D03 did not restore open-membership uniqueness.',
        );
    }

    public function test_a_duplicate_membership_rolls_back_identity_audit_and_receipt_writes_together(): void
    {
        $member = $this->insertUser();
        $affiliation = $this->insertAffiliation();
        $values = $this->membershipValues($member, $affiliation);
        DB::table('user_affiliations')->insert($values);
        DB::table('audit_events')->insert($this->auditValues($member, $member));
        DB::table('command_receipts')->insert($this->receiptValues($member));
        $before = $this->foundationRows();
        $membershipBefore = (array) DB::table('user_affiliations')->first();

        // This proves storage atomicity, not authorization, replay or membership service behavior.
        $this->assertConstraintRejected(function () use ($member, $values): void {
            DB::transaction(function () use ($member, $values): void {
                DB::table('users')->where('id', $member)->update([
                    'email' => 'changed@example.test', 'identity_revision' => 1, 'email_revision' => 1,
                ]);
                DB::table('audit_events')->insert(array_replace($this->auditValues($member, $member), [
                    'event_key' => 'schema.membership.uncommitted',
                ]));
                DB::table('command_receipts')->insert(array_replace($this->receiptValues($member), [
                    'idempotency_key' => 'schema.membership.uncommitted',
                ]));
                DB::table('user_affiliations')->insert($values);
            });
        }, 'A duplicate membership was accepted inside the transaction.');

        $this->assertSame($before, $this->foundationRows());
        $this->assertDatabaseCount('user_affiliations', 1);
        $this->assertSame($membershipBefore, (array) DB::table('user_affiliations')->first());
    }

    public function test_mysql_storage_types_generated_metadata_and_unsigned_identifiers(): void
    {
        $this->requireMySql();
        $table = collect(Schema::getTables())->firstWhere('name', 'user_affiliations');
        $this->assertNotNull($table);
        $this->assertSame('InnoDB', $table['engine']);

        foreach ([
            'id' => 'bigint unsigned', 'user_id' => 'bigint unsigned', 'affiliation_id' => 'bigint unsigned',
            'confirmed_by' => 'bigint unsigned', 'confirmed_at' => 'datetime(6)', 'withdrawn_at' => 'datetime(6)',
            'open_marker' => 'tinyint',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('user_affiliations', $column, fullDefinition: true));
        }
        $columns = collect(Schema::getColumns('user_affiliations'))->keyBy('name');
        $this->assertTrue($columns['id']['auto_increment']);
        foreach (['user_id', 'affiliation_id'] as $column) {
            $this->assertFalse($columns[$column]['nullable']);
        }
        foreach (['confirmed_by', 'confirmed_at', 'withdrawn_at', 'open_marker'] as $column) {
            $this->assertTrue($columns[$column]['nullable']);
        }
        $this->assertSame('stored', $columns['open_marker']['generation']['type']);
        $this->assertStringContainsString('withdrawn_at', $columns['open_marker']['generation']['expression']);

        $member = $this->insertUser();
        $confirmer = $this->insertUser('confirmer@example.test');
        $affiliation = $this->insertAffiliation();
        $id = DB::table('user_affiliations')->insertGetId($this->membershipValues($member, $affiliation, [
            'confirmed_by' => $confirmer, 'confirmed_at' => '2026-10-12 09:30:00.123456',
        ]));
        $before = (array) DB::table('user_affiliations')->find($id);

        foreach (['id', 'user_id', 'affiliation_id', 'confirmed_by'] as $column) {
            try {
                DB::table('user_affiliations')->where('id', $id)->update([$column => -1]);
                $this->fail("A negative {$column} was accepted.");
            } catch (QueryException $exception) {
                $this->assertSame('22003', (string) $exception->getCode());
            }
            $this->assertSame($before, (array) DB::table('user_affiliations')->find($id));
        }
    }

    private function membershipValues(int $member, int $affiliation, array $overrides = []): array
    {
        return array_replace([
            'user_id' => $member, 'affiliation_id' => $affiliation,
            'confirmed_by' => null, 'confirmed_at' => null, 'withdrawn_at' => null,
        ], $overrides);
    }

    private function insertUser(string $email = 'member@example.test'): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Schema Member', 'email' => $email, 'password' => 'unused-schema-fixture',
        ]);
    }

    private function insertAffiliation(string $name = 'Schema Computing Circle'): int
    {
        return DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => $name, 'normalized_name' => strtolower($name),
            'adviser_or_head_name' => 'Sample Signatory',
        ]);
    }

    private function auditValues(int $actor, int $subject): array
    {
        return [
            'event_key' => 'schema.membership.audit.1', 'actor_id' => $actor,
            'subject_type' => 'SchemaFixture\\Identity', 'subject_id' => $subject,
            'event_type' => 'schema.membership_changed', 'before' => '{}', 'after' => '{}',
            'reason' => null, 'recorded_at' => '2026-10-12 09:30:00.123456',
        ];
    }

    private function receiptValues(int $actor): array
    {
        return [
            'actor_id' => $actor, 'operation' => 'schema.membership_changed',
            'idempotency_key' => 'schema.membership.receipt.1', 'payload_hash' => hash('sha256', 'schema-payload'),
            'result' => '{"status":"recorded"}', 'committed_at' => '2026-10-12 09:30:00.123456',
        ];
    }

    private function foundationRows(): array
    {
        $rows = [];
        foreach ([
            'users' => 'id', 'affiliations' => 'id', 'roles' => 'id', 'permissions' => 'id',
            'role_has_permissions' => 'role_id', 'model_has_roles' => 'role_id',
            'model_has_permissions' => 'permission_id', 'audit_events' => 'id', 'command_receipts' => 'id',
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
            $this->fail("The {$constraint} check accepted an invalid membership.");
        } catch (QueryException $exception) {
            $mysql = DB::connection()->getDriverName() === 'mysql';
            $this->assertSame($mysql ? 'HY000' : '23000', (string) $exception->getCode());
            $this->assertSame($mysql ? 3819 : 19, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString($constraint, $exception->getMessage());
        }
    }

    private function assertGeneratedWriteRejected(callable $operation): void
    {
        try {
            $operation();
            $this->fail('A caller directly assigned the generated open marker.');
        } catch (QueryException $exception) {
            $this->assertSame('HY000', (string) $exception->getCode());
            $this->assertSame(DB::connection()->getDriverName() === 'mysql' ? 3105 : 1, (int) $exception->errorInfo[1]);
            $this->assertStringContainsString('generated', strtolower($exception->getMessage()));
        }
    }

    private function migrateMemberships(): void
    {
        $this->artisan('migrate', ['--path' => [self::MEMBERSHIP_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasTable('user_affiliations'));
    }

    private function rollbackMemberships(): void
    {
        // Laravel chooses --step globally before filtering --path; reject a silent no-op.
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::MEMBERSHIP_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', [
            '--path' => [self::MEMBERSHIP_MIGRATION], '--step' => 1,
        ])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('user_affiliations'));
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not reproduce MySQL unsigned identifiers, DATETIME precision declarations or MySQL storage metadata.');
        }
    }
}
