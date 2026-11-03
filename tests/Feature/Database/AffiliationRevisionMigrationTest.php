<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL checks need physical migrations, outside the Feature-wide wrapping transaction.
class AffiliationRevisionMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const REVISION_MIGRATION = 'database/migrations/2026_11_03_000000_add_revision_to_affiliations_table.php';

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000100_create_affiliations_table.php',
            'database/migrations/2026_10_10_000000_create_audit_events_table.php',
            'database/migrations/2026_10_10_000100_create_command_receipts_table.php',
            'database/migrations/2026_10_12_000000_create_user_affiliations_table.php',
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Keep the additive migration last so one-step rollback cannot target D03.
        $this->migrateRevision();
    }

    public function test_revision_defaults_to_zero_and_rejects_sql_null_on_insert_and_update(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'kind', 'name', 'normalized_name', 'adviser_or_head_name', 'active', 'revision',
        ], Schema::getColumnListing('affiliations'));
        $column = collect(Schema::getColumns('affiliations'))->firstWhere('name', 'revision');
        $this->assertNotNull($column);
        $this->assertFalse($column['nullable']);
        $this->assertSame('0', (string) $column['default']);
        $id = DB::table('affiliations')->insertGetId($this->values());
        $before = (array) DB::table('affiliations')->find($id);
        $this->assertSame('0', (string) $before['revision']);
        $this->assertSame(0, (int) $before['active']);

        foreach ([
            fn () => DB::table('affiliations')->insert($this->values('Other Circle', ['revision' => null])),
            fn () => DB::table('affiliations')->where('id', $id)->update(['revision' => null]),
        ] as $write) {
            $this->assertIntegrityRejected($write);
            $this->assertSame($before, (array) DB::table('affiliations')->find($id));
            $this->assertDatabaseCount('affiliations', 1);
        }
    }

    public function test_revision_preserves_large_exact_integers_and_rejects_invalid_stored_values(): void
    {
        $id = DB::table('affiliations')->insertGetId($this->values());

        foreach (['0', '9007199254740993', '9223372036854775807'] as $revision) {
            DB::table('affiliations')->where('id', $id)->update(['revision' => $revision]);
            $this->assertSame($revision, (string) DB::table('affiliations')->where('id', $id)->value('revision'));
        }

        $mysql = DB::getDriverName() === 'mysql';
        $invalid = $mysql
            ? ['-1', '18446744073709551616']
            : ['-1', '9223372036854775808', 0.5, 'unknown', DB::raw("X'31'")];
        $before = (array) DB::table('affiliations')->find($id);

        foreach ($invalid as $revision) {
            foreach ([
                fn () => DB::table('affiliations')->insert($this->values('Other Circle', ['revision' => $revision])),
                fn () => DB::table('affiliations')->where('id', $id)->update(['revision' => $revision]),
            ] as $write) {
                try {
                    $write();
                    $this->fail('An invalid stored revision was accepted.');
                } catch (QueryException $exception) {
                    $this->assertSame($mysql ? '22003' : '23000', (string) $exception->getCode());
                    $this->assertSame($mysql ? 1264 : 19, (int) ($exception->errorInfo[1] ?? 0));

                    if (! $mysql) {
                        $this->assertStringContainsString('affiliations_revision_check', $exception->getMessage());
                    }
                }

                $this->assertSame($before, (array) DB::table('affiliations')->find($id));
                $this->assertDatabaseCount('affiliations', 1);
            }
        }
    }

    public function test_upgrade_rollback_and_reapply_preserve_catalog_memberships_and_prior_history(): void
    {
        $this->rollbackRevision();
        $member = User::factory()->create(['identity_revision' => 7, 'email_revision' => 2]);
        $confirmer = User::factory()->create();
        $organization = DB::table('affiliations')->insertGetId($this->values(overrides: ['active' => true]));
        $department = DB::table('affiliations')->insertGetId($this->values('Other Circle', ['kind' => 'department']));
        $membership = [
            'user_id' => $member->id, 'affiliation_id' => $organization,
            'confirmed_by' => $confirmer->id, 'confirmed_at' => '2026-11-01 09:00:00.123456',
            'withdrawn_at' => null,
        ];
        DB::table('user_affiliations')->insert($membership);
        DB::table('user_affiliations')->insert(array_replace($membership, ['withdrawn_at' => '2026-11-02 09:00:00.123456']));
        DB::table('user_affiliations')->insert([
            'user_id' => $member->id, 'affiliation_id' => $department,
            'confirmed_by' => null, 'confirmed_at' => null, 'withdrawn_at' => null,
        ]);
        DB::table('audit_events')->insert([
            'event_key' => 'schema.affiliation.prior', 'actor_id' => $confirmer->id,
            'subject_type' => 'SchemaFixture\\Affiliation', 'subject_id' => $organization,
            'event_type' => 'schema.affiliation_recorded', 'before' => '{}', 'after' => '{}',
            'reason' => 'Synthetic prior history.', 'recorded_at' => '2026-11-02 09:00:00.123456',
        ]);
        DB::table('command_receipts')->insert([
            'actor_id' => $confirmer->id, 'operation' => 'schema.affiliation_recorded',
            'idempotency_key' => 'schema.affiliation.prior', 'payload_hash' => hash('sha256', 'synthetic-prior'),
            'result' => '{}', 'committed_at' => '2026-11-02 09:00:00.123456',
        ]);
        $before = $this->foundationRows();
        $columns = Schema::getColumns('affiliations');
        $indexes = Schema::getIndexes('affiliations');

        $this->migrateRevision();
        $this->assertSame($before, $this->foundationRows());
        $this->assertSame(['0', '0'], DB::table('affiliations')->orderBy('id')->pluck('revision')->map(fn ($value) => (string) $value)->all());
        $this->assertSame($columns, array_values(array_filter(Schema::getColumns('affiliations'), fn ($column) => $column['name'] !== 'revision')));
        $this->assertSame($indexes, Schema::getIndexes('affiliations'));
        DB::table('affiliations')->where('id', $organization)->update(['revision' => '9007199254740993']);

        $this->rollbackRevision();
        $this->assertSame($before, $this->foundationRows());
        $this->assertSame($columns, Schema::getColumns('affiliations'));
        $this->assertSame($indexes, Schema::getIndexes('affiliations'));
        $this->assertIntegrityRejected(fn () => DB::table('affiliations')->where('id', $organization)->delete());
        $this->assertIntegrityRejected(fn () => DB::table('affiliations')->insert($this->values()));
        $this->assertIntegrityRejected(fn () => DB::table('user_affiliations')->insert($membership));
        $this->assertSame($before, $this->foundationRows());

        $this->migrateRevision();
        $this->assertSame($before, $this->foundationRows());
        // A down/up cycle retains records, not the removed revision lineage.
        $this->assertSame(['0', '0'], DB::table('affiliations')->orderBy('id')->pluck('revision')->map(fn ($value) => (string) $value)->all());
        $this->assertSame($indexes, Schema::getIndexes('affiliations'));
    }

    public function test_mysql_revision_retains_the_full_unsigned_bigint_range(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot store the MySQL unsigned BIGINT range.');
        }

        $this->assertSame('bigint unsigned', Schema::getColumnType('affiliations', 'revision', fullDefinition: true));
        $id = DB::table('affiliations')->insertGetId($this->values(overrides: ['revision' => '18446744073709551615']));
        $this->assertSame('18446744073709551615', (string) DB::table('affiliations')->where('id', $id)->value('revision'));
        DB::table('affiliations')->where('id', $id)->update(['revision' => '9223372036854775808']);
        $this->assertSame('9223372036854775808', (string) DB::table('affiliations')->where('id', $id)->value('revision'));
    }

    private function values(string $name = 'Demonstration Computing Circle', array $overrides = []): array
    {
        return array_replace([
            'kind' => 'organization', 'name' => $name, 'normalized_name' => strtolower($name),
            'adviser_or_head_name' => 'Synthetic Signatory',
        ], $overrides);
    }

    private function foundationRows(): array
    {
        $rows = [];

        foreach (['users', 'affiliations', 'user_affiliations', 'audit_events', 'command_receipts'] as $table) {
            $rows[$table] = DB::table($table)->orderBy('id')->get()->map(function ($row) use ($table): array {
                $values = (array) $row;

                if ($table === 'affiliations') {
                    unset($values['revision']);
                }

                return $values;
            })->all();
        }

        return $rows;
    }

    private function assertIntegrityRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('A preserved integrity constraint accepted an invalid write.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }
    }

    private function migrateRevision(): void
    {
        $this->artisan('migrate', ['--path' => [self::REVISION_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasColumn('affiliations', 'revision'));
    }

    private function rollbackRevision(): void
    {
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::REVISION_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', ['--path' => [self::REVISION_MIGRATION], '--step' => 1])->assertExitCode(0);
        $this->assertFalse(Schema::hasColumn('affiliations', 'revision'));
    }
}
