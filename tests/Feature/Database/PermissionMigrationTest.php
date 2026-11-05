<?php

namespace Tests\Feature\Database;

use Illuminate\Cache\ArrayStore;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class PermissionMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const PERMISSION_MIGRATION = 'database/migrations/2026_10_08_000050_create_permission_tables.php';

    private const TABLE_COLUMNS = [
        'permissions' => ['id', 'name', 'guard_name', 'created_at', 'updated_at'],
        'roles' => ['id', 'name', 'guard_name', 'created_at', 'updated_at'],
        'model_has_permissions' => ['permission_id', 'model_type', 'model_id'],
        'model_has_roles' => ['role_id', 'model_type', 'model_id'],
        'role_has_permissions' => ['permission_id', 'role_id'],
    ];

    protected function migrateFreshUsing(): array
    {
        return ['--path' => [
            'database/migrations/0001_01_01_000000_create_users_table.php',
            'database/migrations/2026_10_08_000000_add_identity_eligibility_fields_to_users_table.php',
            'database/migrations/2026_10_08_000100_create_affiliations_table.php',
        ]];
    }

    protected function afterRefreshingDatabase(): void
    {
        // A separate last batch lets rollback target this component despite D02's later filename.
        $this->migratePermissions();
    }

    public function test_the_configured_non_team_schema_has_the_expected_keys(): void
    {
        $this->assertInstanceOf(ArrayStore::class, Cache::store()->getStore());
        $this->assertSame(Cache::store()->getStore(), app(PermissionRegistrar::class)->getCacheStore());
        $this->assertFalse(config('permission.teams'));
        $this->assertFalse(config('permission.testing'));
        $this->assertSame('model_id', config('permission.column_names.model_morph_key'));
        $this->assertSame('role_id', config('permission.column_names.role_pivot_key') ?? 'role_id');
        $this->assertSame('permission_id', config('permission.column_names.permission_pivot_key') ?? 'permission_id');

        foreach (self::TABLE_COLUMNS as $table => $columns) {
            $this->assertSame($table, config("permission.table_names.{$table}"));
            $this->assertEqualsCanonicalizing($columns, Schema::getColumnListing($table));
            $this->assertFalse(Schema::hasColumn($table, 'team_id'));
        }

        foreach (['roles', 'permissions'] as $table) {
            $this->assertTrue(Schema::hasIndex($table, ['id'], 'primary'));
            $this->assertTrue(Schema::hasIndex($table, ['name', 'guard_name'], 'unique'));
        }

        foreach (['model_has_roles' => 'role_id', 'model_has_permissions' => 'permission_id'] as $table => $parent) {
            $this->assertTrue(Schema::hasIndex($table, [$parent, 'model_id', 'model_type'], 'primary'));
            $this->assertTrue(Schema::hasIndex($table, ['model_id', 'model_type']));
            // Polymorphic model references cannot be constrained to the users table.
            $this->assertCount(1, Schema::getForeignKeys($table));
            $this->assertTrue(Schema::hasForeignKey($table, [$parent]));
        }

        $this->assertTrue(Schema::hasIndex('role_has_permissions', ['permission_id', 'role_id'], 'primary'));
        $this->assertCount(2, Schema::getForeignKeys('role_has_permissions'));
    }

    public function test_names_are_unique_within_each_guard(): void
    {
        foreach (['roles', 'permissions'] as $table) {
            $this->insertNamed($table, 'schema.fixture', 'web');
            // This fictional guard qualifies the schema; CICS Laan still plans only web.
            $this->insertNamed($table, 'schema.fixture', 'schema-fixture');

            $this->assertConstraintRejected(
                fn () => $this->insertNamed($table, 'schema.fixture', 'web'),
                "A duplicate name and guard was accepted in {$table}.",
            );

            $this->assertDatabaseCount($table, 2);
        }
    }

    public function test_pivots_reject_duplicates_and_distinguish_polymorphic_models(): void
    {
        $role = $this->insertNamed('roles');
        $permission = $this->insertNamed('permissions');

        foreach ([
            'model_has_roles' => ['role_id' => $role],
            'model_has_permissions' => ['permission_id' => $permission],
        ] as $table => $parent) {
            $original = $parent + ['model_id' => 10, 'model_type' => 'SchemaFixture\\Borrower'];
            DB::table($table)->insert($original);
            DB::table($table)->insert(array_replace($original, ['model_id' => 11]));
            DB::table($table)->insert(array_replace($original, ['model_type' => 'SchemaFixture\\OtherModel']));

            $this->assertConstraintRejected(
                fn () => DB::table($table)->insert($original),
                "A duplicate polymorphic link was accepted in {$table}.",
            );

            $this->assertDatabaseCount($table, 3);
        }

        $original = ['role_id' => $role, 'permission_id' => $permission];
        DB::table('role_has_permissions')->insert($original);
        DB::table('role_has_permissions')->insert(['role_id' => $this->insertNamed('roles', 'another-role'), 'permission_id' => $permission]);
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $this->insertNamed('permissions', 'another-permission')]);

        $this->assertConstraintRejected(
            fn () => DB::table('role_has_permissions')->insert($original),
            'A duplicate role-permission link was accepted.',
        );

        $this->assertDatabaseCount('role_has_permissions', 3);
    }

    public function test_each_role_and_permission_reference_requires_an_existing_parent(): void
    {
        $role = $this->insertNamed('roles');
        $permission = $this->insertNamed('permissions');
        $model = ['model_id' => 10, 'model_type' => 'SchemaFixture\\Borrower'];

        foreach ([
            ['model_has_roles', ['role_id' => $role + 1] + $model],
            ['model_has_permissions', ['permission_id' => $permission + 1] + $model],
            ['role_has_permissions', ['role_id' => $role + 1, 'permission_id' => $permission]],
            ['role_has_permissions', ['role_id' => $role, 'permission_id' => $permission + 1]],
        ] as [$table, $values]) {
            $this->assertConstraintRejected(
                fn () => DB::table($table)->insert($values),
                "A nonexistent parent was accepted in {$table}.",
            );
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_deleting_a_role_removes_only_its_links(): void
    {
        $removedRole = $this->insertNamed('roles', 'removed-role');
        $retainedRole = $this->insertNamed('roles', 'retained-role');
        $permission = $this->insertNamed('permissions');
        $model = ['model_id' => 10, 'model_type' => 'SchemaFixture\\Borrower'];

        foreach ([$removedRole, $retainedRole] as $role) {
            DB::table('model_has_roles')->insert(['role_id' => $role] + $model);
            DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('model_has_permissions')->insert(['permission_id' => $permission] + $model);

        DB::table('roles')->where('id', $removedRole)->delete();

        $this->assertDatabaseCount('roles', 1);
        $this->assertDatabaseHas('roles', ['id' => $retainedRole]);
        $this->assertDatabaseCount('permissions', 1);
        $this->assertDatabaseHas('permissions', ['id' => $permission]);
        $this->assertDatabaseCount('model_has_roles', 1);
        $this->assertDatabaseHas('model_has_roles', ['role_id' => $retainedRole] + $model);
        $this->assertDatabaseCount('role_has_permissions', 1);
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $retainedRole, 'permission_id' => $permission]);
        $this->assertDatabaseCount('model_has_permissions', 1);
        $this->assertDatabaseHas('model_has_permissions', ['permission_id' => $permission] + $model);
    }

    public function test_deleting_a_permission_removes_only_its_links(): void
    {
        $role = $this->insertNamed('roles');
        $removedPermission = $this->insertNamed('permissions', 'removed-permission');
        $retainedPermission = $this->insertNamed('permissions', 'retained-permission');
        $model = ['model_id' => 10, 'model_type' => 'SchemaFixture\\Borrower'];

        foreach ([$removedPermission, $retainedPermission] as $permission) {
            DB::table('model_has_permissions')->insert(['permission_id' => $permission] + $model);
            DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        }
        DB::table('model_has_roles')->insert(['role_id' => $role] + $model);

        DB::table('permissions')->where('id', $removedPermission)->delete();

        $this->assertDatabaseCount('permissions', 1);
        $this->assertDatabaseHas('permissions', ['id' => $retainedPermission]);
        $this->assertDatabaseCount('roles', 1);
        $this->assertDatabaseHas('roles', ['id' => $role]);
        $this->assertDatabaseCount('model_has_permissions', 1);
        $this->assertDatabaseHas('model_has_permissions', ['permission_id' => $retainedPermission] + $model);
        $this->assertDatabaseCount('role_has_permissions', 1);
        $this->assertDatabaseHas('role_has_permissions', ['role_id' => $role, 'permission_id' => $retainedPermission]);
        $this->assertDatabaseCount('model_has_roles', 1);
        $this->assertDatabaseHas('model_has_roles', ['role_id' => $role] + $model);
    }

    public function test_upgrade_rollback_and_reapply_preserve_foundations_and_clear_only_the_permission_cache_on_up(): void
    {
        $this->rollbackPermissions();
        $confirmer = DB::table('users')->insertGetId([
            'name' => 'Schema Confirmer', 'email' => 'confirmer@example.test', 'password' => 'unused-schema-fixture',
        ]);
        $borrower = DB::table('users')->insertGetId([
            'name' => 'Schema Borrower', 'email' => 'borrower@example.test', 'password' => 'unused-schema-fixture',
            'email_verified_at' => '2026-10-09 09:00:00',
            'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $confirmer,
            'eligibility_confirmed_at' => '2026-10-09 09:30:00.123456',
            'identity_revision' => 7, 'email_revision' => 2,
        ]);
        $affiliation = DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => 'Schema Computing Circle',
            'normalized_name' => 'schema computing circle', 'adviser_or_head_name' => 'Sample Signatory',
        ]);
        $identityBefore = (array) DB::table('users')->find($borrower);
        $affiliationBefore = (array) DB::table('affiliations')->find($affiliation);
        $cache = Cache::store('array');
        $cacheKey = config('permission.cache.key');
        $unrelatedKey = 'permission-migration.unrelated-fixture';
        $this->assertNotSame($unrelatedKey, $cacheKey);
        $cache->forever($cacheKey, 'stale-before-up');
        $cache->forever($unrelatedKey, 'keep');

        $this->migratePermissions();
        $this->assertFalse($cache->has($cacheKey));
        $this->assertSame('keep', $cache->get($unrelatedKey));
        $this->assertSame($identityBefore, (array) DB::table('users')->find($borrower));
        $this->assertSame($affiliationBefore, (array) DB::table('affiliations')->find($affiliation));
        $role = $this->insertNamed('roles');
        $permission = $this->insertNamed('permissions');
        DB::table('role_has_permissions')->insert(['role_id' => $role, 'permission_id' => $permission]);
        DB::table('model_has_roles')->insert(['role_id' => $role, 'model_id' => $borrower, 'model_type' => 'SchemaFixture\\Borrower']);
        DB::table('model_has_permissions')->insert(['permission_id' => $permission, 'model_id' => $borrower, 'model_type' => 'SchemaFixture\\Borrower']);
        $cache->forever($cacheKey, 'stale-before-down');

        $this->rollbackPermissions();

        // Upstream down() drops grant data but does not invalidate the permission cache.
        $this->assertSame('stale-before-down', $cache->get($cacheKey));
        $this->assertSame('keep', $cache->get($unrelatedKey));
        $this->assertSame($identityBefore, (array) DB::table('users')->find($borrower));
        $this->assertSame($affiliationBefore, (array) DB::table('affiliations')->find($affiliation));
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertConstraintRejected(
            fn () => DB::table('users')->where('id', $confirmer)->delete(),
            'Permission rollback removed the D01 confirmation reference restriction.',
        );

        $this->migratePermissions();

        foreach (array_keys(self::TABLE_COLUMNS) as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertFalse($cache->has($cacheKey));
        $this->assertSame('keep', $cache->get($unrelatedKey));
        $this->assertSame($identityBefore, (array) DB::table('users')->find($borrower));
        $this->assertSame($affiliationBefore, (array) DB::table('affiliations')->find($affiliation));
    }

    public function test_mysql_storage_types_and_name_collation_match_the_selected_database(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not reproduce MySQL widths, unsigned types or utf8mb4_unicode_ci comparison.');
        }

        foreach (self::TABLE_COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                if ($column === 'id' || str_ends_with($column, '_id')) {
                    $this->assertSame('bigint unsigned', Schema::getColumnType($table, $column, fullDefinition: true));
                }
            }
            foreach (Schema::getColumns($table) as $column) {
                if (in_array($column['name'], ['name', 'guard_name', 'model_type'], true)) {
                    $this->assertSame('varchar(255)', Schema::getColumnType($table, $column['name'], fullDefinition: true));
                    $this->assertSame('utf8mb4_unicode_ci', $column['collation']);
                }
            }
        }

        foreach (['roles', 'permissions'] as $table) {
            $boundary = str_repeat('a', 255);
            $id = $this->insertNamed($table, $boundary);
            $this->assertSame($boundary, DB::table($table)->where('id', $id)->value('name'));

            try {
                DB::table($table)->where('id', $id)->update(['name' => str_repeat('a', 256)]);
                $this->fail("An overlong name was accepted in {$table}.");
            } catch (QueryException $exception) {
                $this->assertSame('22001', (string) $exception->getCode());
            }
            $this->assertSame($boundary, DB::table($table)->where('id', $id)->value('name'));
            $this->insertNamed($table, 'schema cafe');

            foreach (['SCHEMA CAFE', 'schema café', 'schema cafe '] as $equivalent) {
                $this->assertConstraintRejected(
                    fn () => $this->insertNamed($table, $equivalent),
                    "A collation-equivalent name was accepted in {$table}.",
                );
            }
            $this->assertDatabaseCount($table, 2);
        }
    }

    private function insertNamed(string $table, string $name = 'schema.fixture', string $guard = 'web'): int
    {
        return DB::table($table)->insertGetId(['name' => $name, 'guard_name' => $guard]);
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

    private function migratePermissions(): void
    {
        $this->artisan('migrate', ['--path' => [self::PERMISSION_MIGRATION]])->assertExitCode(0);

        foreach (array_keys(self::TABLE_COLUMNS) as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }
    }

    private function rollbackPermissions(): void
    {
        // Laravel selects --step globally before filtering --path; refuse a silent no-op.
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::PERMISSION_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', [
            '--path' => [self::PERMISSION_MIGRATION], '--step' => 1,
        ])->assertExitCode(0);

        foreach (array_keys(self::TABLE_COLUMNS) as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
    }
}
