<?php

namespace Tests\Feature\Database;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

// DDL tests run outside Pest's Feature-wide RefreshDatabase transactions.
class ResourceMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const RESOURCE_MIGRATION = 'database/migrations/2026_10_17_000000_create_resources_table.php';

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
        ]];
    }

    protected function afterRefreshingDatabase(): void
    {
        // A separate last batch makes a one-step rollback target only D04.
        $this->migrateResources();
    }

    public function test_the_resource_schema_has_the_expected_columns_keys_and_defaults(): void
    {
        $this->assertEqualsCanonicalizing([
            'id', 'kind', 'label', 'total_qty', 'unavailable_on_hand', 'retired_at', 'version',
        ], Schema::getColumnListing('resources'));
        $this->assertTrue(Schema::hasIndex('resources', ['id'], 'primary'));
        $this->assertTrue(Schema::hasIndex('resources', ['kind', 'label'], 'unique'));
        $this->assertCount(0, Schema::getForeignKeys('resources'));

        $room = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Room A']);
        $equipment = DB::table('resources')->insertGetId($this->resourceValues('equipment', 'Projectors'));
        $this->assertNotSame($room, $equipment);
        foreach ([$room, $equipment] as $id) {
            $stored = DB::table('resources')->find($id);
            $this->assertNull($stored->retired_at);
            $this->assertSame(0, (int) $stored->version);
        }
        $storedRoom = DB::table('resources')->find($room);
        $this->assertNull($storedRoom->total_qty);
        $this->assertNull($storedRoom->unavailable_on_hand);
        $storedEquipment = DB::table('resources')->find($equipment);
        $this->assertSame(3, (int) $storedEquipment->total_qty);
        $this->assertSame(1, (int) $storedEquipment->unavailable_on_hand);
    }

    public function test_labels_are_unique_within_kind_ignoring_ascii_case_on_insert_and_update(): void
    {
        DB::table('resources')->insert($this->resourceValues('room', 'Studio'));
        DB::table('resources')->insert($this->resourceValues('equipment', 'Studio'));
        $other = DB::table('resources')->insertGetId($this->resourceValues('room', 'Room B'));
        $before = (array) DB::table('resources')->find($other);

        foreach (['Studio', 'STUDIO', 'studio'] as $label) {
            $this->assertConstraintRejected(
                fn () => DB::table('resources')->insert($this->resourceValues('room', $label)),
                'A duplicate room label was accepted.',
            );
            $this->assertConstraintRejected(
                fn () => DB::table('resources')->where('id', $other)->update(['label' => $label]),
                'A conflicting room rename was accepted.',
            );
            $this->assertSame($before, (array) DB::table('resources')->find($other));
        }
        $this->assertDatabaseCount('resources', 3);
    }

    public function test_retirement_reserves_the_label_and_reactivation_keeps_the_same_resource(): void
    {
        $values = $this->resourceValues('equipment', 'Projectors', ['version' => 4]);
        $id = DB::table('resources')->insertGetId($values);
        $before = (array) DB::table('resources')->find($id);
        $retiredAt = '2026-10-17 09:30:00.123456';
        DB::table('resources')->where('id', $id)->update(['retired_at' => $retiredAt]);
        $retired = (array) DB::table('resources')->find($id);
        $this->assertSame(array_replace($before, ['retired_at' => $retiredAt]), $retired);

        foreach ([null, $retiredAt] as $duplicateRetirement) {
            $this->assertConstraintRejected(
                fn () => DB::table('resources')->insert(array_replace($values, [
                    'label' => 'PROJECTORS', 'retired_at' => $duplicateRetirement,
                ])),
                'Retirement released a resource label for a second row.',
            );
        }
        $other = DB::table('resources')->insertGetId($this->resourceValues('equipment', 'Microphones'));
        $otherBefore = (array) DB::table('resources')->find($other);
        $this->assertConstraintRejected(
            fn () => DB::table('resources')->where('id', $other)->update(['label' => 'projectors']),
            'A rename took a retired resource label.',
        );
        $this->assertSame($otherBefore, (array) DB::table('resources')->find($other));
        $this->assertSame($retired, (array) DB::table('resources')->find($id));

        DB::table('resources')->where('id', $id)->update(['retired_at' => null]);
        $this->assertSame($before, (array) DB::table('resources')->find($id));
        $this->assertDatabaseCount('resources', 2);
    }

    public function test_renaming_keeps_identity_and_releases_the_former_label(): void
    {
        $id = DB::table('resources')->insertGetId($this->resourceValues('equipment', 'Projectors', [
            'total_qty' => 0, 'unavailable_on_hand' => 2, 'version' => 7,
            'retired_at' => '2026-10-17 09:30:00.123456',
        ]));
        $before = (array) DB::table('resources')->find($id);
        DB::table('resources')->where('id', $id)->update(['label' => 'Portable Projectors']);
        $this->assertSame(array_replace($before, ['label' => 'Portable Projectors']), (array) DB::table('resources')->find($id));

        $replacement = DB::table('resources')->insertGetId($this->resourceValues('equipment', 'PROJECTORS'));
        $this->assertNotSame($id, $replacement);
        $this->assertDatabaseCount('resources', 2);
        // Audited renaming and saved request snapshots belong to later services and reservation storage.
    }

    public function test_required_resource_fields_cannot_be_sql_null(): void
    {
        $values = $this->resourceValues('room', 'Room A', ['version' => 0]);
        foreach (['kind', 'label', 'version'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('resources')->insert(array_replace($values, [$column => null])),
                "A SQL null {$column} was accepted on insert.",
            );
        }
        $this->assertDatabaseCount('resources', 0);
        $id = DB::table('resources')->insertGetId($values);
        $before = (array) DB::table('resources')->find($id);
        foreach (['kind', 'label', 'version'] as $column) {
            $this->assertConstraintRejected(
                fn () => DB::table('resources')->where('id', $id)->update([$column => null]),
                "A SQL null {$column} was accepted on update.",
            );
            $this->assertSame($before, (array) DB::table('resources')->find($id));
        }
    }

    public function test_kind_accepts_only_the_two_exact_canonical_values(): void
    {
        $id = DB::table('resources')->insertGetId($this->resourceValues());
        $before = (array) DB::table('resources')->find($id);
        // Invalid kinds violate both checks; engines need not report them in the same order.
        foreach (['', 'Room', 'ROOM', 'Equipment', 'software', 'room ', ' room'] as $kind) {
            $this->assertCheckRejected(
                fn () => DB::table('resources')->insert($this->resourceValues($kind, 'Other Room')),
                ['resources_kind_check', 'resources_quantity_shape_check'],
            );
            $this->assertCheckRejected(
                fn () => DB::table('resources')->where('id', $id)->update(['kind' => $kind]),
                ['resources_kind_check', 'resources_quantity_shape_check'],
            );
            $this->assertSame($before, (array) DB::table('resources')->find($id));
        }
        // Preventing a valid kind change is a future catalog-service rule, not this enum constraint.
    }

    public function test_noncanonical_label_spacing_and_sqlite_blob_labels_are_rejected(): void
    {
        $id = DB::table('resources')->insertGetId($this->resourceValues());
        $before = (array) DB::table('resources')->find($id);
        $labels = ['', ' ', ' Invalid Label', 'Invalid Label ', 'Invalid  Label'];
        foreach ([
            "\0", "\t", "\n", "\v", "\f", "\r", "\u{0085}", "\u{00A0}", "\u{1680}",
            "\u{2000}", "\u{2001}", "\u{2002}", "\u{2003}", "\u{2004}", "\u{2005}",
            "\u{2006}", "\u{2007}", "\u{2008}", "\u{2009}", "\u{200A}", "\u{2028}",
            "\u{2029}", "\u{202F}", "\u{205F}", "\u{3000}",
        ] as $separator) {
            $labels[] = "Invalid{$separator}Label";
        }
        if (DB::connection()->getDriverName() === 'sqlite') {
            // A BLOB containing "Room A" would otherwise bypass NOCASE text uniqueness.
            $labels[] = DB::raw("X'526f6f6d2041'");
        }
        foreach ($labels as $label) {
            $this->assertCheckRejected(
                fn () => DB::table('resources')->insert($this->resourceValues('room', $label)),
                'resources_label_check',
            );
            $this->assertCheckRejected(
                fn () => DB::table('resources')->where('id', $id)->update(['label' => $label]),
                'resources_label_check',
            );
            $this->assertSame($before, (array) DB::table('resources')->find($id));
        }
        $this->assertDatabaseCount('resources', 1);
    }

    public function test_label_length_boundaries_preserve_readable_spelling(): void
    {
        foreach (['A', 'AV Cart-2 (HDMI)', str_repeat("\u{00E9}", 120)] as $label) {
            $id = DB::table('resources')->insertGetId($this->resourceValues('room', $label));
            $this->assertSame($label, DB::table('resources')->where('id', $id)->value('label'));
        }
        $id = DB::table('resources')->insertGetId($this->resourceValues());
        $before = (array) DB::table('resources')->find($id);
        foreach ([str_repeat('A', 121), str_repeat("\u{00E9}", 121)] as $label) {
            $this->assertLabelLengthRejected(
                fn () => DB::table('resources')->insert($this->resourceValues('room', $label)),
            );
            $this->assertLabelLengthRejected(
                fn () => DB::table('resources')->where('id', $id)->update(['label' => $label]),
            );
            $this->assertSame($before, (array) DB::table('resources')->find($id));
        }
        $this->assertDatabaseCount('resources', 4);
    }

    public function test_room_and_equipment_quantities_have_distinct_required_shapes(): void
    {
        foreach (['room', 'equipment'] as $kind) {
            $values = $this->resourceValues($kind, 'Shape Fixture');
            $invalidChanges = $kind === 'room'
                ? [['total_qty' => 0], ['unavailable_on_hand' => 0], ['total_qty' => 1, 'unavailable_on_hand' => 1]]
                : [['total_qty' => null], ['unavailable_on_hand' => null], ['total_qty' => null, 'unavailable_on_hand' => null], ['total_qty' => -1], ['unavailable_on_hand' => -1]];
            if ($kind === 'equipment' && DB::connection()->getDriverName() === 'sqlite') {
                foreach (['total_qty', 'unavailable_on_hand'] as $column) {
                    foreach ([1.5, 'unknown', 2147483648] as $invalid) {
                        $invalidChanges[] = [$column => $invalid];
                    }
                }
            }
            $id = DB::table('resources')->insertGetId($values);
            $before = (array) DB::table('resources')->find($id);
            foreach ($invalidChanges as $change) {
                $this->assertCheckRejected(
                    fn () => DB::table('resources')->insert(array_replace($values, ['label' => 'Invalid Shape'], $change)),
                    'resources_quantity_shape_check',
                );
                $this->assertCheckRejected(
                    fn () => DB::table('resources')->where('id', $id)->update($change),
                    'resources_quantity_shape_check',
                );
                $this->assertSame($before, (array) DB::table('resources')->find($id));
            }
        }
        $this->assertCheckRejected(
            fn () => DB::table('resources')->insert(['kind' => 'equipment', 'label' => 'Missing Counts']),
            'resources_quantity_shape_check',
        );
        $this->assertDatabaseCount('resources', 2);
    }

    public function test_zero_stock_and_truthful_shortages_are_valid_equipment_storage(): void
    {
        foreach ([[0, 0], [0, 2], [1, 3], [2147483647, 2147483647]] as $index => [$total, $unavailable]) {
            $id = DB::table('resources')->insertGetId($this->resourceValues('equipment', "Pool {$index}", [
                'total_qty' => $total, 'unavailable_on_hand' => $unavailable,
            ]));
            $stored = DB::table('resources')->find($id);
            $this->assertSame($total, (int) $stored->total_qty);
            $this->assertSame($unavailable, (int) $stored->unavailable_on_hand);
        }
        // Operation-specific inventory guards must not conceal a truthful shortage during reconciliation.
        $this->assertDatabaseCount('resources', 4);
    }

    public function test_version_is_a_nonnegative_signed_int_with_an_explicit_upper_bound(): void
    {
        $id = DB::table('resources')->insertGetId($this->resourceValues('room', 'Room A', ['version' => 2147483647]));
        $before = (array) DB::table('resources')->find($id);
        $this->assertSame(2147483647, (int) $before['version']);
        $invalidVersions = [-1];
        if (DB::connection()->getDriverName() === 'sqlite') {
            $invalidVersions = [-1, 1.5, 'unknown', 2147483648];
        }
        foreach ($invalidVersions as $version) {
            $this->assertCheckRejected(
                fn () => DB::table('resources')->insert($this->resourceValues('room', 'Other Room', ['version' => $version])),
                'resources_version_check',
            );
            $this->assertCheckRejected(
                fn () => DB::table('resources')->where('id', $id)->update(['version' => $version]),
                'resources_version_check',
            );
            $this->assertSame($before, (array) DB::table('resources')->find($id));
        }
    }

    public function test_upgrade_rollback_and_reapply_preserve_all_preceding_foundations(): void
    {
        $this->rollbackResources();
        $confirmer = $this->insertUser('confirmer@example.test');
        $member = $this->insertUser();
        DB::table('users')->where('id', $member)->update([
            'email_verified_at' => '2026-10-17 09:00:00', 'eligibility_state' => 'confirmed',
            'eligibility_confirmed_by' => $confirmer, 'eligibility_confirmed_at' => '2026-10-17 09:30:00.123456',
            'identity_revision' => 7, 'email_revision' => 2,
        ]);
        $affiliation = DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => 'Schema Computing Circle',
            'normalized_name' => 'schema computing circle', 'adviser_or_head_name' => 'Sample Signatory',
        ]);
        $membership = [
            'user_id' => $member, 'affiliation_id' => $affiliation, 'confirmed_by' => $confirmer,
            'confirmed_at' => '2026-10-17 09:30:00.123456',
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
        DB::table('audit_events')->insert($this->auditValues($confirmer, $member));
        DB::table('command_receipts')->insert($this->receiptValues($confirmer));
        $before = $this->foundationRows();

        $this->migrateResources();
        $this->assertSame($before, $this->foundationRows());
        DB::table('resources')->insert($this->resourceValues());
        $this->rollbackResources();
        $this->assertSame($before, $this->foundationRows());
        $this->assertTrue(Schema::hasIndex('users', ['eligibility_state', 'id']));
        $this->assertTrue(Schema::hasIndex('affiliations', ['kind', 'normalized_name'], 'unique'));
        $this->assertTrue(Schema::hasIndex('audit_events', ['event_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('command_receipts', ['actor_id', 'operation', 'idempotency_key'], 'unique'));
        $this->assertTrue(Schema::hasIndex('user_affiliations', ['user_id', 'affiliation_id', 'open_marker'], 'unique'));
        $this->assertTrue(Schema::hasForeignKey('user_affiliations', ['affiliation_id']));
        $this->assertConstraintRejected(
            fn () => DB::table('user_affiliations')->insert($membership),
            'D04 rollback removed D03 open-membership uniqueness.',
        );

        $this->migrateResources();
        $this->assertDatabaseCount('resources', 0);
        $this->assertSame($before, $this->foundationRows());
        DB::table('resources')->insert($this->resourceValues());
        $this->assertConstraintRejected(
            fn () => DB::table('resources')->insert($this->resourceValues()),
            'Reapplying D04 did not restore resource-label uniqueness.',
        );
    }

    public function test_a_duplicate_resource_rolls_back_resource_audit_and_receipt_writes_together(): void
    {
        $actor = $this->insertUser();
        $values = $this->resourceValues('equipment', 'Projectors');
        $resource = DB::table('resources')->insertGetId($values);
        DB::table('audit_events')->insert($this->auditValues($actor, $resource));
        DB::table('command_receipts')->insert($this->receiptValues($actor));
        $before = $this->foundationRows();
        $resourceBefore = (array) DB::table('resources')->find($resource);

        // Storage atomicity does not implement authorization, replay or an audited catalog command.
        $this->assertConstraintRejected(function () use ($actor, $resource, $values): void {
            DB::transaction(function () use ($actor, $resource, $values): void {
                DB::table('resources')->where('id', $resource)->update(['total_qty' => 4, 'version' => 1]);
                DB::table('audit_events')->insert(array_replace($this->auditValues($actor, $resource), [
                    'event_key' => 'schema.resource.uncommitted',
                ]));
                DB::table('command_receipts')->insert(array_replace($this->receiptValues($actor), [
                    'idempotency_key' => 'schema.resource.uncommitted',
                ]));
                DB::table('resources')->insert($values);
            });
        }, 'A duplicate resource was accepted inside the transaction.');

        $this->assertSame($before, $this->foundationRows());
        $this->assertDatabaseCount('resources', 1);
        $this->assertSame($resourceBefore, (array) DB::table('resources')->find($resource));
    }

    public function test_mysql_storage_metadata_unsigned_ids_and_int_limits(): void
    {
        $this->requireMySql();
        $table = collect(Schema::getTables())->firstWhere('name', 'resources');
        $this->assertNotNull($table);
        $this->assertSame('InnoDB', $table['engine']);
        foreach ([
            'id' => 'bigint unsigned', 'kind' => 'varchar(16)', 'label' => 'varchar(120)',
            'total_qty' => 'int', 'unavailable_on_hand' => 'int', 'retired_at' => 'datetime(6)', 'version' => 'int',
        ] as $column => $type) {
            $this->assertSame($type, Schema::getColumnType('resources', $column, fullDefinition: true));
        }
        $columns = collect(Schema::getColumns('resources'))->keyBy('name');
        $this->assertTrue($columns['id']['auto_increment']);
        $this->assertSame('utf8mb4_0900_bin', $columns['kind']['collation']);
        $this->assertSame('utf8mb4_0900_as_ci', $columns['label']['collation']);
        foreach (['kind', 'label', 'version'] as $column) {
            $this->assertFalse($columns[$column]['nullable']);
        }
        foreach (['total_qty', 'unavailable_on_hand', 'retired_at'] as $column) {
            $this->assertTrue($columns[$column]['nullable']);
        }
        $id = DB::table('resources')->insertGetId($this->resourceValues('equipment', 'Projectors'));
        $before = (array) DB::table('resources')->find($id);
        foreach (['id' => -1, 'total_qty' => 2147483648, 'unavailable_on_hand' => 2147483648, 'version' => 2147483648] as $column => $invalid) {
            foreach (['insert', 'update'] as $operation) {
                try {
                    if ($operation === 'insert') {
                        DB::table('resources')->insert($this->resourceValues('equipment', 'Invalid Limits', [$column => $invalid]));
                    } else {
                        DB::table('resources')->where('id', $id)->update([$column => $invalid]);
                    }
                    $this->fail("An out-of-range {$column} was accepted on {$operation}.");
                } catch (QueryException $exception) {
                    $this->assertSame('22003', (string) $exception->getCode());
                    $this->assertSame(1264, (int) $exception->errorInfo[1]);
                }
                $this->assertSame($before, (array) DB::table('resources')->find($id));
            }
        }
        $this->assertDatabaseCount('resources', 1);
    }

    public function test_mysql_labels_ignore_unicode_case_but_keep_accent_distinctions(): void
    {
        $this->requireMySql();
        $accented = 'Caf'."\u{00E9}";
        $uppercase = 'CAF'."\u{00C9}";
        $id = DB::table('resources')->insertGetId($this->resourceValues('room', $accented));
        $plain = DB::table('resources')->insertGetId($this->resourceValues('room', 'Cafe'));
        $this->assertNotSame($id, $plain);
        $this->assertConstraintRejected(
            fn () => DB::table('resources')->insert($this->resourceValues('room', $uppercase)),
            'Unicode case differences created a duplicate room label.',
        );
        $before = (array) DB::table('resources')->find($plain);
        $this->assertConstraintRejected(
            fn () => DB::table('resources')->where('id', $plain)->update(['label' => $uppercase]),
            'Unicode case differences permitted a conflicting rename.',
        );
        $this->assertSame($before, (array) DB::table('resources')->find($plain));
        $this->assertSame($accented, DB::table('resources')->where('id', $id)->value('label'));
        $this->assertDatabaseCount('resources', 2);
    }

    private function resourceValues(string $kind = 'room', mixed $label = 'Room A', array $overrides = []): array
    {
        return array_replace([
            'kind' => $kind, 'label' => $label,
            'total_qty' => $kind === 'equipment' ? 3 : null,
            'unavailable_on_hand' => $kind === 'equipment' ? 1 : null,
        ], $overrides);
    }

    private function insertUser(string $email = 'member@example.test'): int
    {
        return DB::table('users')->insertGetId([
            'name' => 'Schema Member', 'email' => $email, 'password' => 'unused-schema-fixture',
        ]);
    }

    private function auditValues(int $actor, int $subject): array
    {
        return [
            'event_key' => 'schema.resource.audit.1', 'actor_id' => $actor,
            'subject_type' => 'SchemaFixture\\Resource', 'subject_id' => $subject,
            'event_type' => 'schema.resource_changed', 'before' => '{}', 'after' => '{}',
            'reason' => null, 'recorded_at' => '2026-10-17 09:30:00.123456',
        ];
    }

    private function receiptValues(int $actor): array
    {
        return [
            'actor_id' => $actor, 'operation' => 'schema.resource_changed',
            'idempotency_key' => 'schema.resource.receipt.1', 'payload_hash' => hash('sha256', 'schema-payload'),
            'result' => '{"status":"recorded"}', 'committed_at' => '2026-10-17 09:30:00.123456',
        ];
    }

    private function foundationRows(): array
    {
        $rows = [];
        foreach ([
            'users' => 'id', 'affiliations' => 'id', 'roles' => 'id', 'permissions' => 'id',
            'role_has_permissions' => 'role_id', 'model_has_roles' => 'role_id',
            'model_has_permissions' => 'permission_id', 'audit_events' => 'id', 'command_receipts' => 'id',
            'user_affiliations' => 'id',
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

    private function assertCheckRejected(callable $operation, string|array $constraint): void
    {
        $constraints = (array) $constraint;

        try {
            $operation();
            $this->fail('The '.implode(' or ', $constraints).' check accepted an invalid resource.');
        } catch (QueryException $exception) {
            $mysql = DB::connection()->getDriverName() === 'mysql';
            $this->assertSame($mysql ? 'HY000' : '23000', (string) $exception->getCode());
            $this->assertSame($mysql ? 3819 : 19, (int) $exception->errorInfo[1]);
            $matchingConstraints = array_filter(
                $constraints,
                fn (string $name): bool => str_contains($exception->getMessage(), $name),
            );
            $this->assertNotEmpty($matchingConstraints, 'The write failed a different CHECK constraint.');
        }
    }

    private function assertLabelLengthRejected(callable $operation): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->assertCheckRejected($operation, 'resources_label_check');

            return;
        }
        try {
            $operation();
            $this->fail('An overlong resource label was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame('22001', (string) $exception->getCode());
            $this->assertSame(1406, (int) $exception->errorInfo[1]);
        }
    }

    private function migrateResources(): void
    {
        $this->artisan('migrate', ['--path' => [self::RESOURCE_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasTable('resources'));
    }

    private function rollbackResources(): void
    {
        // Laravel chooses --step globally before filtering --path; reject a silent no-op.
        $latest = DB::table('migrations')->orderByDesc('batch')->orderByDesc('migration')->value('migration');
        $this->assertSame(pathinfo(self::RESOURCE_MIGRATION, PATHINFO_FILENAME), $latest);
        $this->artisan('migrate:rollback', [
            '--path' => [self::RESOURCE_MIGRATION], '--step' => 1,
        ])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('resources'));
    }

    private function requireMySql(): void
    {
        if (DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite does not reproduce MySQL unsigned identifiers, storage metadata or Unicode case comparison in utf8mb4_0900_as_ci.');
        }
    }
}
