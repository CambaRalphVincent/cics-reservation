<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class AffiliationMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const ORIGINAL_MIGRATION = 'database/migrations/0001_01_01_000000_create_users_table.php';

    private const IDENTITY_MIGRATION = 'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php';

    private const AFFILIATION_MIGRATION = 'database/migrations/2026_10_08_000100_create_affiliations_table.php';

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            self::ORIGINAL_MIGRATION,
            self::IDENTITY_MIGRATION,
            self::AFFILIATION_MIGRATION,
        ]];
    }

    public function test_both_kinds_can_share_a_name_and_start_inactive(): void
    {
        foreach (['organization', 'department'] as $kind) {
            $values = $this->affiliationValues(['kind' => $kind]);
            $id = DB::table('affiliations')->insertGetId($values);
            $stored = DB::table('affiliations')->find($id);

            $this->assertSame($values, (array) DB::table('affiliations')->where('id', $id)->first(array_keys($values)));
            $this->assertSame($id, (int) $stored->id);
            $this->assertSame(0, (int) $stored->active);
        }
    }

    public function test_a_normalized_name_is_unique_within_its_kind(): void
    {
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        DB::table('affiliations')->insert($this->affiliationValues());

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');

        DB::table('affiliations')->insert($this->affiliationValues(['name' => 'Another display label']));
    }

    public function test_deactivation_preserves_identity_and_keeps_the_name_reserved(): void
    {
        $id = DB::table('affiliations')->insertGetId($this->affiliationValues(['active' => true]));
        $before = (array) DB::table('affiliations')->find($id);
        unset($before['active']);

        DB::table('affiliations')->where('id', $id)->update(['active' => false]);

        $this->assertSame($before, (array) DB::table('affiliations')->where('id', $id)->first(array_keys($before)));
        $this->assertSame(0, (int) DB::table('affiliations')->where('id', $id)->value('active'));

        $this->expectException(QueryException::class);
        $this->expectExceptionCode('23000');

        DB::table('affiliations')->insert($this->affiliationValues(['active' => true]));
    }

    public function test_required_affiliation_fields_cannot_be_null(): void
    {
        foreach (['kind', 'name', 'normalized_name', 'adviser_or_head_name', 'active'] as $column) {
            try {
                DB::table('affiliations')->insert($this->affiliationValues([$column => null]));
                $this->fail("A null {$column} was accepted.");
            } catch (QueryException $exception) {
                $this->assertSame('23000', (string) $exception->getCode());
            }
        }

        $this->assertDatabaseCount('affiliations', 0);
    }

    public function test_a_conflicting_rename_is_rejected_without_changing_the_record(): void
    {
        DB::table('affiliations')->insert($this->affiliationValues());
        $id = DB::table('affiliations')->insertGetId($this->affiliationValues([
            'name' => 'Demonstration Science Circle',
            'normalized_name' => 'demonstration science circle',
        ]));
        $before = (array) DB::table('affiliations')->find($id);

        try {
            DB::table('affiliations')->where('id', $id)->update([
                'name' => 'Demonstration Computing Circle',
                'normalized_name' => 'demonstration computing circle',
            ]);
            $this->fail('A conflicting normalized-name update was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }

        $this->assertSame($before, (array) DB::table('affiliations')->find($id));
    }

    public function test_upgrade_rollback_and_reapply_preserve_existing_user_identity(): void
    {
        $this->rollbackAffiliationMigration();
        $confirmer = User::factory()->create();
        $user = User::factory()->create();
        DB::table('users')->where('id', $user->id)->update([
            'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $confirmer->id,
            'eligibility_confirmed_at' => '2026-10-08 09:30:00.123456',
            'identity_revision' => 7,
            'email_revision' => 2,
        ]);
        $before = (array) DB::table('users')->find($user->id);

        $this->artisan('migrate', ['--path' => [self::AFFILIATION_MIGRATION]])->assertExitCode(0);
        DB::table('affiliations')->insert($this->affiliationValues());
        $this->assertSame($before, (array) DB::table('users')->find($user->id));

        $this->rollbackAffiliationMigration();

        $this->assertFalse(Schema::hasTable('affiliations'));
        $this->assertSame($before, (array) DB::table('users')->find($user->id));
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));

        try {
            DB::table('users')->where('id', $confirmer->id)->delete();
            $this->fail('D02 rollback removed the D01 confirmation reference restriction.');
        } catch (QueryException $exception) {
            $this->assertSame('23000', (string) $exception->getCode());
        }
        $this->assertDatabaseHas('users', ['id' => $confirmer->id]);

        $this->artisan('migrate', ['--path' => [self::AFFILIATION_MIGRATION]])->assertExitCode(0);
        $this->assertDatabaseCount('affiliations', 0);
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertSame($before, (array) DB::table('users')->find($user->id));
    }

    public function test_mysql_column_types_collation_and_text_length_boundaries(): void
    {
        $this->requireMySql();

        foreach ([
            'id' => 'bigint unsigned',
            'kind' => 'varchar(16)',
            'name' => 'varchar(160)',
            'normalized_name' => 'varchar(160)',
            'adviser_or_head_name' => 'varchar(160)',
            'active' => 'tinyint(1)',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('affiliations', $column, fullDefinition: true));
        }
        foreach (Schema::getColumns('affiliations') as $column) {
            if (in_array($column['name'], ['kind', 'name', 'normalized_name', 'adviser_or_head_name'], true)) {
                $this->assertSame('utf8mb4_unicode_ci', $column['collation']);
            }
        }

        $boundary = str_repeat('a', 160);
        $id = DB::table('affiliations')->insertGetId($this->affiliationValues([
            'name' => $boundary,
            'normalized_name' => $boundary,
            'adviser_or_head_name' => $boundary,
        ]));
        foreach (['name', 'normalized_name', 'adviser_or_head_name'] as $column) {
            $this->assertSame($boundary, DB::table('affiliations')->where('id', $id)->value($column));

            try {
                DB::table('affiliations')->where('id', $id)->update([$column => str_repeat('a', 161)]);
                $this->fail("An overlong {$column} was accepted.");
            } catch (QueryException $exception) {
                $this->assertSame('22001', (string) $exception->getCode());
            }

            $this->assertSame($boundary, DB::table('affiliations')->where('id', $id)->value($column));
        }
    }

    public function test_mysql_unique_names_follow_the_existing_collation(): void
    {
        $this->requireMySql();
        DB::table('affiliations')->insert($this->affiliationValues([
            'name' => 'Demonstration Cafe Circle',
            'normalized_name' => 'demonstration cafe circle',
        ]));

        // These deliberately noncanonical fixtures qualify database comparison only.
        foreach (['DEMONSTRATION CAFE CIRCLE', 'demonstration café circle', 'demonstration cafe circle '] as $key) {
            try {
                DB::table('affiliations')->insert($this->affiliationValues(['normalized_name' => $key]));
                $this->fail('A collation-equivalent affiliation name was accepted.');
            } catch (QueryException $exception) {
                $this->assertSame('23000', (string) $exception->getCode());
            }
        }

        $this->assertDatabaseCount('affiliations', 1);
    }

    private function affiliationValues(array $overrides = []): array
    {
        // Fictional, already-normalized values; no normalization service exists yet.
        return array_replace([
            'kind' => 'organization',
            'name' => 'Demonstration Computing Circle',
            'normalized_name' => 'demonstration computing circle',
            'adviser_or_head_name' => 'Sample Signatory',
        ], $overrides);
    }

    private function rollbackAffiliationMigration(): void
    {
        $this->artisan('migrate:rollback', [
            '--path' => [self::AFFILIATION_MIGRATION],
            '--step' => 1,
        ])->assertExitCode(0);
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not reproduce MySQL storage limits or utf8mb4_unicode_ci comparison.');
        }
    }
}
