<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class AuditEventMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const AUDIT_MIGRATION = 'database/migrations/2026_10_10_000000_create_audit_events_table.php';

    protected function migrateFreshUsing(): array
    {
        // Qualify D21 against the existing foundations without future domain tables.
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000050_create_permission_tables.php',
            'database/migrations/2026_10_08_000100_create_affiliations_table.php',
        ]];
    }

    protected function afterRefreshingDatabase(): void
    {
        // A separate last batch makes a one-step rollback target only D21.
        $this->migrateAuditEvents();
    }

    public function test_the_audit_schema_has_the_expected_columns_and_history_keys(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'event_key', 'actor_id', 'subject_type', 'subject_id',
            'event_type', 'before', 'after', 'reason', 'recorded_at',
        ], Schema::getColumnListing('audit_events'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['event_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['subject_type', 'subject_id', 'recorded_at', 'id']));
        $this->assertTrue(Schema::hasForeignKey('audit_events', ['actor_id']));
        // A polymorphic subject reference has no single table for a database FK.
        $this->assertCount(1, Schema::getForeignKeys('audit_events'));
        $this->assertFalse(Schema::hasColumn('audit_events', 'created_at'));
        $this->assertFalse(Schema::hasColumn('audit_events', 'updated_at'));
    }

    public function test_actor_and_system_shaped_rows_preserve_json_and_microseconds(): void
    {
        $actor = $this->insertUser();
        $before = ['eligibility_state' => 'confirmed', 'identity_revision' => 7];
        $after = ['eligibility_state' => 'pending', 'identity_revision' => 8, 'labels' => ['CICS', 'café']];
        $recordedAt = '2026-10-10 09:30:00.123456';
        $id = DB::table('audit_events')->insertGetId($this->eventValues([
            'actor_id' => $actor,
            'before' => json_encode($before, JSON_THROW_ON_ERROR),
            'after' => json_encode($after, JSON_THROW_ON_ERROR),
            'reason' => 'Fictional identity change fixture.',
            'recorded_at' => $recordedAt,
        ]));
        $stored = DB::table('audit_events')->find($id);

        $this->assertSame($actor, (int) $stored->actor_id);
        // MySQL may reorder JSON object keys while retaining their values.
        $this->assertEquals($before, json_decode($stored->before, true, flags: JSON_THROW_ON_ERROR));
        $this->assertEquals($after, json_decode($stored->after, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame('Fictional identity change fixture.', $stored->reason);
        $this->assertSame($recordedAt, $stored->recorded_at);

        // SQL NULL is forbidden for snapshots; the valid JSON literal null is distinct.
        // Only a future command service can decide when a null actor is legitimate.
        $systemId = DB::table('audit_events')->insertGetId($this->eventValues([
            'event_key' => 'schema.system.1', 'before' => 'null', 'after' => 'null',
        ]));
        $system = DB::table('audit_events')->find($systemId);
        $this->assertNull($system->actor_id);
        $this->assertNull($system->reason);
        $this->assertSame('null', $system->before);
        $this->assertSame('null', $system->after);
        $this->assertDatabaseCount('audit_events', 2);
    }

    public function test_event_keys_are_unique_across_subjects_and_event_types(): void
    {
        $id = DB::table('audit_events')->insertGetId($this->eventValues());
        $original = (array) DB::table('audit_events')->find($id);

        $this->assertConstraintRejected(
            fn () => DB::table('audit_events')->insert($this->eventValues([
                'subject_type' => 'SchemaFixture\\OtherSubject', 'subject_id' => 2,
                'event_type' => 'schema.other_event',
            ])),
            'A duplicate event key was accepted for another subject and event type.',
        );

        $this->assertDatabaseCount('audit_events', 1);
        $this->assertSame($original, (array) DB::table('audit_events')->find($id));
        DB::table('audit_events')->insert($this->eventValues(['event_key' => 'schema.audit.2']));
        $this->assertDatabaseCount('audit_events', 2);
    }

    public function test_required_audit_fields_cannot_be_sql_null(): void
    {
        foreach (['event_key', 'subject_type', 'subject_id', 'event_type', 'before', 'after', 'recorded_at'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('audit_events')->insert($this->eventValues([$column => null])),
                "A SQL null {$column} was accepted.",
            );
        }

        $this->assertDatabaseCount('audit_events', 0);
    }

    public function test_actors_require_existing_users_and_referenced_users_cannot_be_deleted(): void
    {
        $actor = $this->insertUser();
        $unreferenced = $this->insertUser('unreferenced@example.test');
        $missingActor = $unreferenced + 1;

        $this->assertConstraintRejected(
            fn () => DB::table('audit_events')->insert($this->eventValues(['actor_id' => $missingActor])),
            'A nonexistent audit actor was accepted.',
        );
        $this->assertDatabaseCount('audit_events', 0);
        $id = DB::table('audit_events')->insertGetId($this->eventValues(['actor_id' => $actor]));
        $original = (array) DB::table('audit_events')->find($id);

        $this->assertConstraintRejected(
            fn () => DB::table('users')->where('id', $actor)->delete(),
            'A referenced audit actor was deleted.',
        );
        $this->assertDatabaseHas('users', ['id' => $actor]);
        $this->assertSame($original, (array) DB::table('audit_events')->find($id));
        $this->assertSame(1, DB::table('users')->where('id', $unreferenced)->delete());
        $this->assertDatabaseMissing('users', ['id' => $unreferenced]);
        $this->assertSame($original, (array) DB::table('audit_events')->find($id));
    }

    public function test_subject_history_orders_by_recorded_time_then_id_without_mixing_subjects(): void
    {
        $later = DB::table('audit_events')->insertGetId($this->eventValues([
            'event_key' => 'schema.later', 'recorded_at' => '2026-10-10 09:30:00.123457',
        ]));
        $earlier = DB::table('audit_events')->insertGetId($this->eventValues([
            'event_key' => 'schema.earlier', 'recorded_at' => '2026-10-10 09:30:00.123456',
        ]));
        $tied = DB::table('audit_events')->insertGetId($this->eventValues([
            'event_key' => 'schema.tied', 'recorded_at' => '2026-10-10 09:30:00.123456',
        ]));
        DB::table('audit_events')->insert($this->eventValues([
            'event_key' => 'schema.other-id', 'subject_id' => 2,
        ]));
        DB::table('audit_events')->insert($this->eventValues([
            'event_key' => 'schema.other-type', 'subject_type' => 'SchemaFixture\\OtherSubject',
        ]));

        $history = DB::table('audit_events')
            ->where('subject_type', 'SchemaFixture\\Identity')->where('subject_id', 1)
            ->orderBy('recorded_at')->orderBy('id')->pluck('id')
            ->map(fn ($id) => (int) $id)->all();

        $this->assertSame([$earlier, $tied, $later], $history);
        $this->assertDatabaseCount('audit_events', 5);
    }

    public function test_upgrade_rollback_and_reapply_preserve_identity_affiliations_and_grants(): void
    {
        $this->rollbackAuditEvents();
        $confirmer = $this->insertUser('confirmer@example.test');
        $borrower = $this->insertUser('borrower@example.test');
        DB::table('users')->where('id', $borrower)->update([
            'email_verified_at' => '2026-10-10 09:00:00',
            'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $confirmer,
            'eligibility_confirmed_at' => '2026-10-10 09:30:00.123456',
            'identity_revision' => 7, 'email_revision' => 2,
        ]);
        DB::table('affiliations')->insert([
            'kind' => 'organization', 'name' => 'Schema Computing Circle',
            'normalized_name' => 'schema computing circle', 'adviser_or_head_name' => 'Sample Signatory',
        ]);
        $role = DB::table('roles')->insertGetId(['name' => 'schema.role', 'guard_name' => 'web']);
        $permission = DB::table('permissions')->insertGetId(['name' => 'schema.permission', 'guard_name' => 'web']);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        DB::table('model_has_roles')->insert([
            'role_id' => $role, 'model_id' => $borrower, 'model_type' => 'SchemaFixture\\Identity',
        ]);
        DB::table('model_has_permissions')->insert([
            'permission_id' => $permission, 'model_id' => $borrower, 'model_type' => 'SchemaFixture\\Identity',
        ]);
        $before = $this->foundationRows();

        $this->migrateAuditEvents();
        $this->assertSame($before, $this->foundationRows());
        DB::table('audit_events')->insert($this->eventValues(['actor_id' => $confirmer, 'subject_id' => $borrower]));

        $this->rollbackAuditEvents();

        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertConstraintRejected(
            fn () => DB::table('users')->where('id', $confirmer)->delete(),
            'D21 rollback removed the D01 confirmation reference restriction.',
        );

        $this->migrateAuditEvents();

        $this->assertDatabaseCount('audit_events', 0);
        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('audit_events', ['event_key'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('audit_events', ['actor_id']));
    }

    public function test_a_failed_audit_insert_rolls_back_an_identity_update_in_the_same_transaction(): void
    {
        $actor = $this->insertUser();
        $values = $this->eventValues(['actor_id' => $actor, 'subject_id' => $actor]);
        DB::table('audit_events')->insert($values);
        $identityBefore = (array) DB::table('users')->find($actor);
        $auditBefore = (array) DB::table('audit_events')->first();

        // This proves storage atomicity only; it does not exercise the future AD-06 service.
        $this->assertConstraintRejected(function () use ($actor, $values): void {
            DB::transaction(function () use ($actor, $values): void {
                DB::table('users')->where('id', $actor)->update([
                    'email' => 'changed@example.test', 'identity_revision' => 1, 'email_revision' => 1,
                ]);
                DB::table('audit_events')->insert($values);
            });
        }, 'A duplicate audit event was accepted inside the identity transaction.');

        $this->assertSame($identityBefore, (array) DB::table('users')->find($actor));
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertSame($auditBefore, (array) DB::table('audit_events')->first());
    }

    public function test_mysql_storage_limits_unsigned_ids_and_json_validation(): void
    {
        $this->requireMySql();

        $table = collect(Schema::getTables())->firstWhere('name', 'audit_events');
        $this->assertNotNull($table);
        $this->assertSame('InnoDB', $table['engine']);

        foreach ([
            'id' => 'bigint unsigned', 'event_key' => 'varchar(64)', 'actor_id' => 'bigint unsigned',
            'subject_type' => 'varchar(80)', 'subject_id' => 'bigint unsigned', 'event_type' => 'varchar(80)',
            'before' => 'json', 'after' => 'json', 'reason' => 'text', 'recorded_at' => 'datetime(6)',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('audit_events', $column, fullDefinition: true));
        }

        $id = DB::table('audit_events')->insertGetId($this->eventValues());
        foreach (['event_key' => 64, 'subject_type' => 80, 'event_type' => 80] as $column => $limit) {
            $boundary = str_repeat('a', $limit);
            DB::table('audit_events')->where('id', $id)->update([$column => $boundary]);
            $this->assertSame($boundary, DB::table('audit_events')->where('id', $id)->value($column));

            try {
                DB::table('audit_events')->where('id', $id)->update([$column => str_repeat('a', $limit + 1)]);
                $this->fail("An overlong {$column} was accepted.");
            } catch (QueryException $exception) {
                $this->assertSame('22001', (string) $exception->getCode());
            }
            $this->assertSame($boundary, DB::table('audit_events')->where('id', $id)->value($column));
        }

        try {
            DB::table('audit_events')->where('id', $id)->update(['subject_id' => -1]);
            $this->fail('A negative subject id was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame('22003', (string) $exception->getCode());
        }
        $this->assertSame(1, (int) DB::table('audit_events')->where('id', $id)->value('subject_id'));

        foreach (['before', 'after'] as $column) {
            $original = DB::table('audit_events')->where('id', $id)->value($column);
            try {
                DB::table('audit_events')->where('id', $id)->update([$column => '{invalid-json']);
                $this->fail("Malformed JSON was accepted for {$column}.");
            } catch (QueryException $exception) {
                $this->assertSame('22032', (string) $exception->getCode());
                $this->assertSame(3140, (int) $exception->errorInfo[1]);
            }
            $this->assertSame($original, DB::table('audit_events')->where('id', $id)->value($column));
        }
    }

    public function test_mysql_event_key_uniqueness_follows_the_inherited_collation(): void
    {
        $this->requireMySql();

        foreach (Schema::getColumns('audit_events') as $column) {
            if (in_array($column['name'], ['event_key', 'subject_type', 'event_type', 'reason'], true)) {
                $this->assertSame('utf8mb4_unicode_ci', $column['collation']);
            }
        }
        DB::table('audit_events')->insert($this->eventValues(['event_key' => 'schema.cafe']));

        // Deliberately noncanonical fixtures describe storage comparison, not accepted service input.
        foreach (['SCHEMA.CAFE', 'schema.café', 'schema.cafe '] as $equivalent) {
            $this->assertConstraintRejected(
                fn () => DB::table('audit_events')->insert($this->eventValues(['event_key' => $equivalent])),
                'A collation-equivalent audit event key was accepted.',
            );
        }

        $this->assertDatabaseCount('audit_events', 1);
    }

    private function eventValues(array $overrides = []): array
    {
        // Fictional storage fixtures: subject allowlists and existence are service responsibilities.
        return array_replace([
            'event_key' => 'schema.audit.1', 'actor_id' => null,
            'subject_type' => 'SchemaFixture\\Identity', 'subject_id' => 1,
            'event_type' => 'schema.identity_changed',
            'before' => '{}', 'after' => '{}', 'reason' => null,
            'recorded_at' => '2026-10-10 09:30:00.123456',
        ], $overrides);
    }

    private function insertUser(string $email = 'actor@example.test'): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Schema Actor', 'email' => $email, 'password' => 'unused-schema-fixture',
        ]);
    }

    private function foundationRows(): array
    {
        $rows = [];
        foreach ([
            'users' => 'id', 'affiliations' => 'id', 'roles' => 'id', 'permissions' => 'id',
            'role_has_permissions' => 'role_id', 'model_has_roles' => 'role_id',
            'model_has_permissions' => 'permission_id',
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

    private function migrateAuditEvents(): void
    {
        $this->artisan('migrate', ['--path' => [self::AUDIT_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasTable('audit_events'));
    }

    private function rollbackAuditEvents(): void
    {
        // Laravel chooses --step globally before filtering --path; reject a silent no-op.
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::AUDIT_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', [
            '--path' => [self::AUDIT_MIGRATION], '--step' => 1,
        ])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('audit_events'));
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not reproduce MySQL widths, unsigned types, JSON validation or utf8mb4_unicode_ci comparison.');
        }
    }
}
