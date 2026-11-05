<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class CommandReceiptMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const RECEIPT_MIGRATION = 'database/migrations/2026_10_10_000100_create_command_receipts_table.php';

    protected function migrateFreshUsing(): array
    {
        // Qualify D23 against the existing foundations without future domain tables.
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000050_create_permission_tables.php',
            'database/migrations/2026_10_08_000100_create_affiliations_table.php',
            'database/migrations/2026_10_10_000000_create_audit_events_table.php',
        ]];
    }

    protected function afterRefreshingDatabase(): void
    {
        // A separate last batch makes a one-step rollback target only D23.
        $this->migrateCommandReceipts();
    }

    public function test_the_receipt_schema_has_the_expected_columns_and_scoped_key(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'actor_id', 'operation', 'idempotency_key', 'payload_hash', 'result', 'committed_at',
        ], Schema::getColumnListing('command_receipts'));
        $this->assertTrue(Schema::hasIndex('command_receipts', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('command_receipts', ['actor_id', 'operation', 'idempotency_key'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('command_receipts', ['actor_id']));
        $this->assertCount(1, Schema::getForeignKeys('command_receipts'));
        $this->assertFalse(Schema::hasColumn('command_receipts', 'created_at'));
        $this->assertFalse(Schema::hasColumn('command_receipts', 'updated_at'));
    }

    public function test_a_receipt_preserves_its_actor_hash_compact_result_and_microseconds(): void
    {
        $actor = $this->insertUser();
        $result = ['subject_id' => $actor, 'identity_revision' => 8, 'status' => 'recorded'];
        $values = $this->receiptValues($actor, [
            'result' => json_encode($result, JSON_THROW_ON_ERROR),
        ]);
        $id = DB::table('command_receipts')->insertGetId($values);
        $stored = DB::table('command_receipts')->find($id);

        $this->assertSame($actor, (int) $stored->actor_id);
        $this->assertSame($values['operation'], $stored->operation);
        $this->assertSame($values['idempotency_key'], $stored->idempotency_key);
        $this->assertSame($values['payload_hash'], $stored->payload_hash);
        // MySQL may reorder JSON object keys while retaining their values.
        $this->assertEquals($result, json_decode($stored->result, true, flags: JSON_THROW_ON_ERROR));
        $this->assertSame($values['committed_at'], $stored->committed_at);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_duplicate_keys_are_rejected_only_within_the_same_actor_and_operation(): void
    {
        $actor = $this->insertUser();
        $otherActor = $this->insertUser('other-actor@example.test');
        $values = $this->receiptValues($actor);
        $id = DB::table('command_receipts')->insertGetId($values);
        $original = (array) DB::table('command_receipts')->find($id);

        foreach ([$values, array_replace($values, ['payload_hash' => hash('sha256', 'different-schema-payload')])] as $duplicate) {
            $this->assertConstraintRejected(
                fn () => DB::table('command_receipts')->insert($duplicate),
                'A duplicate actor, operation and idempotency key was accepted.',
            );
        }
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertSame($original, (array) DB::table('command_receipts')->find($id));

        DB::table('command_receipts')->insert($this->receiptValues($otherActor));
        DB::table('command_receipts')->insert($this->receiptValues($actor, ['operation' => 'schema.other_operation']));

        $this->assertDatabaseCount('command_receipts', 3);
        $this->assertSame($original, (array) DB::table('command_receipts')->find($id));
    }

    public function test_case_accents_and_trailing_spaces_distinguish_idempotency_keys(): void
    {
        $actor = $this->insertUser();
        $keys = ['schema.cafe', 'SCHEMA.CAFE', 'schema.café', 'schema.cafe '];

        // Noncanonical fixtures qualify storage comparison only; service validation remains pending.
        foreach ($keys as $key) {
            $id = DB::table('command_receipts')->insertGetId($this->receiptValues($actor, ['idempotency_key' => $key]));
            $this->assertSame($key, DB::table('command_receipts')->where('id', $id)->value('idempotency_key'));
        }

        $this->assertDatabaseCount('command_receipts', count($keys));
    }

    public function test_required_receipt_fields_cannot_be_sql_null(): void
    {
        $actor = $this->insertUser();

        foreach (['actor_id', 'operation', 'idempotency_key', 'payload_hash', 'result', 'committed_at'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('command_receipts')->insert($this->receiptValues($actor, [$column => null])),
                "A SQL null {$column} was accepted.",
            );
        }

        $this->assertDatabaseCount('command_receipts', 0);
    }

    public function test_actors_require_existing_users_and_referenced_users_cannot_be_deleted(): void
    {
        $actor = $this->insertUser();
        $unreferenced = $this->insertUser('unreferenced@example.test');

        $this->assertConstraintRejected(
            fn () => DB::table('command_receipts')->insert($this->receiptValues($unreferenced + 1)),
            'A nonexistent receipt actor was accepted.',
        );
        $this->assertDatabaseCount('command_receipts', 0);
        $id = DB::table('command_receipts')->insertGetId($this->receiptValues($actor));
        $original = (array) DB::table('command_receipts')->find($id);

        $this->assertConstraintRejected(
            fn () => DB::table('users')->where('id', $actor)->delete(),
            'A referenced receipt actor was deleted.',
        );
        $this->assertDatabaseHas('users', ['id' => $actor]);
        $this->assertSame($original, (array) DB::table('command_receipts')->find($id));
        $this->assertSame(1, DB::table('users')->where('id', $unreferenced)->delete());
        $this->assertDatabaseMissing('users', ['id' => $unreferenced]);
        $this->assertSame($original, (array) DB::table('command_receipts')->find($id));
    }

    public function test_upgrade_rollback_and_reapply_preserve_identity_affiliations_grants_and_audits(): void
    {
        $this->rollbackCommandReceipts();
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
        DB::table('audit_events')->insert($this->auditValues($confirmer, $borrower));
        $before = $this->foundationRows();

        $this->migrateCommandReceipts();
        $this->assertSame($before, $this->foundationRows());
        DB::table('command_receipts')->insert($this->receiptValues($confirmer));

        $this->rollbackCommandReceipts();

        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['event_key'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('audit_events', ['actor_id']));
        $this->assertConstraintRejected(
            fn () => DB::table('audit_events')->insert($this->auditValues($confirmer, $borrower)),
            'D23 rollback removed the D21 unique event-key constraint.',
        );

        $this->migrateCommandReceipts();

        $this->assertDatabaseCount('command_receipts', 0);
        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('command_receipts', ['actor_id', 'operation', 'idempotency_key'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('command_receipts', ['actor_id']));
    }

    public function test_a_duplicate_receipt_rolls_back_identity_and_audit_writes_in_the_same_transaction(): void
    {
        $actor = $this->insertUser();
        $values = $this->receiptValues($actor);
        DB::table('command_receipts')->insert($values);
        DB::table('audit_events')->insert($this->auditValues($actor, $actor));
        $identityBefore = (array) DB::table('users')->find($actor);
        $auditBefore = (array) DB::table('audit_events')->first();
        $receiptBefore = (array) DB::table('command_receipts')->first();

        // This proves storage atomicity, not replay handling or authorization in a command service.
        $this->assertConstraintRejected(function () use ($actor, $values): void {
            DB::transaction(function () use ($actor, $values): void {
                DB::table('users')->where('id', $actor)->update([
                    'email' => 'changed@example.test', 'identity_revision' => 1, 'email_revision' => 1,
                ]);
                DB::table('audit_events')->insert(array_replace($this->auditValues($actor, $actor), [
                    'event_key' => 'schema.receipt.uncommitted',
                ]));
                DB::table('command_receipts')->insert($values);
            });
        }, 'A duplicate command receipt was accepted inside the identity transaction.');

        $this->assertSame($identityBefore, (array) DB::table('users')->find($actor));
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertSame($auditBefore, (array) DB::table('audit_events')->first());
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertSame($receiptBefore, (array) DB::table('command_receipts')->first());
    }

    public function test_mysql_storage_limits_unsigned_actor_and_json_validation(): void
    {
        $this->requireMySql();

        $table = collect(Schema::getTables())->firstWhere('name', 'command_receipts');
        $this->assertNotNull($table);
        $this->assertSame('InnoDB', $table['engine']);

        foreach ([
            'id' => 'bigint unsigned', 'actor_id' => 'bigint unsigned', 'operation' => 'varchar(80)',
            'idempotency_key' => 'varchar(128)', 'payload_hash' => 'char(64)',
            'result' => 'json', 'committed_at' => 'datetime(6)',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('command_receipts', $column, fullDefinition: true));
        }

        $actor = $this->insertUser();
        $id = DB::table('command_receipts')->insertGetId($this->receiptValues($actor));
        // CHAR(64) limits storage width; validating a canonical SHA-256 value belongs to the service.
        foreach (['operation' => 80, 'idempotency_key' => 128, 'payload_hash' => 64] as $column => $limit) {
            $boundary = str_repeat('a', $limit);
            DB::table('command_receipts')->where('id', $id)->update([$column => $boundary]);
            $this->assertSame($boundary, DB::table('command_receipts')->where('id', $id)->value($column));

            try {
                DB::table('command_receipts')->where('id', $id)->update([$column => str_repeat('a', $limit + 1)]);
                $this->fail("An overlong {$column} was accepted.");
            } catch (QueryException $exception) {
                $this->assertSame('22001', (string) $exception->getCode());
            }
            $this->assertSame($boundary, DB::table('command_receipts')->where('id', $id)->value($column));
        }

        try {
            DB::table('command_receipts')->where('id', $id)->update(['actor_id' => -1]);
            $this->fail('A negative receipt actor was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame('22003', (string) $exception->getCode());
        }
        $this->assertSame($actor, (int) DB::table('command_receipts')->where('id', $id)->value('actor_id'));

        $original = DB::table('command_receipts')->where('id', $id)->value('result');
        try {
            DB::table('command_receipts')->where('id', $id)->update(['result' => '{invalid-json']);
            $this->fail('Malformed JSON was accepted for a receipt result.');
        } catch (QueryException $exception) {
            $this->assertSame('22032', (string) $exception->getCode());
            $this->assertSame(3140, (int) $exception->errorInfo[1]);
        }
        $this->assertSame($original, DB::table('command_receipts')->where('id', $id)->value('result'));
    }

    public function test_mysql_uses_no_pad_binary_keys_and_inherited_operation_comparison(): void
    {
        $this->requireMySql();

        foreach (Schema::getColumns('command_receipts') as $column) {
            if ($column['name'] === 'idempotency_key') {
                $this->assertSame('utf8mb4_0900_bin', $column['collation']);
            } elseif (in_array($column['name'], ['operation', 'payload_hash'], true)) {
                $this->assertSame('utf8mb4_unicode_ci', $column['collation']);
            }
        }
        $padAttribute = DB::table('information_schema.COLLATIONS')
            ->where('COLLATION_NAME', 'utf8mb4_0900_bin')->value('PAD_ATTRIBUTE');
        $this->assertSame('NO PAD', $padAttribute);

        $actor = $this->insertUser();
        DB::table('command_receipts')->insert($this->receiptValues($actor, ['operation' => 'schema.cafe']));

        // Only the key has binary comparison; operations will use canonical service-owned names.
        foreach (['SCHEMA.CAFE', 'schema.café', 'schema.cafe '] as $equivalent) {
            $this->assertConstraintRejected(
                fn () => DB::table('command_receipts')->insert($this->receiptValues($actor, ['operation' => $equivalent])),
                'A collation-equivalent operation was accepted for the same actor and key.',
            );
        }

        $this->assertDatabaseCount('command_receipts', 1);
    }

    private function receiptValues(int $actor, array $overrides = []): array
    {
        // Fictional storage fixtures; payload canonicalization, result filtering and replay are service work.
        return array_replace([
            'actor_id' => $actor, 'operation' => 'schema.identity_changed',
            'idempotency_key' => 'schema.receipt.1', 'payload_hash' => hash('sha256', 'schema-payload'),
            'result' => '{"status":"recorded"}', 'committed_at' => '2026-10-10 09:30:00.123456',
        ], $overrides);
    }

    private function auditValues(int $actor, int $subject): array
    {
        return [
            'event_key' => 'schema.receipt.audit.1', 'actor_id' => $actor,
            'subject_type' => 'SchemaFixture\\Identity', 'subject_id' => $subject,
            'event_type' => 'schema.identity_changed', 'before' => '{}', 'after' => '{}',
            'reason' => null, 'recorded_at' => '2026-10-10 09:30:00.123456',
        ];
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
            'model_has_permissions' => 'permission_id', 'audit_events' => 'id',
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

    private function migrateCommandReceipts(): void
    {
        $this->artisan('migrate', ['--path' => [self::RECEIPT_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasTable('command_receipts'));
    }

    private function rollbackCommandReceipts(): void
    {
        // Laravel chooses --step globally before filtering --path; reject a silent no-op.
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::RECEIPT_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', [
            '--path' => [self::RECEIPT_MIGRATION], '--step' => 1,
        ])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('command_receipts'));
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not reproduce MySQL widths, unsigned types, native JSON validation or MySQL collation metadata.');
        }
    }
}
