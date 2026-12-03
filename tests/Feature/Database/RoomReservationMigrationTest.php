<?php

namespace Tests\Feature\Database;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class RoomReservationMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const CONTEXT = 'database/migrations/2026_11_17_000000_create_booking_context_tables.php';

    private const RESERVATIONS = 'database/migrations/2026_11_17_000100_create_room_reservation_tables.php';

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
            'database/migrations/2026_10_24_000000_create_staff_scopes_table.php',
            'database/migrations/2026_11_03_000000_add_revision_to_affiliations_table.php',
        ]];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->migrateBooking();
    }

    public function test_configuration_requires_one_settings_row_and_an_active_import_from_the_same_term(): void
    {
        $fixture = $this->fixture();
        $settings = (array) DB::table('system_settings')->find(1);
        $this->assertSame('0', (string) $settings['config_revision']);
        $this->assertSame('0', (string) $settings['calendar_revision']);
        $this->assertSame('0', (string) DB::table('terms')->where('id', $fixture['term'])->value('revision'));
        $this->assertSame([(string) $fixture['room']], json_decode(DB::table('schedule_imports')->where('id', $fixture['import'])->value('reviewed_room_ids'), true, flags: JSON_THROW_ON_ERROR));

        $anotherTerm = DB::table('terms')->insertGetId($this->termValues('Other synthetic term'));
        $anotherImport = DB::table('schedule_imports')->insertGetId($this->importValues($anotherTerm, $fixture['staff']));
        foreach ([
            fn () => DB::table('system_settings')->insert(array_replace($settings, ['id' => 2])),
            fn () => DB::table('system_settings')->where('id', 1)->update(['config_revision' => -1]),
            fn () => DB::table('system_settings')->where('id', 1)->update(['calendar_revision' => -1]),
            fn () => DB::table('terms')->where('id', $fixture['term'])->update(['revision' => -1]),
            fn () => DB::table('terms')->where('id', $fixture['term'])->update(['active_import_id' => $anotherImport]),
            fn () => DB::table('terms')->insert($this->termValues(overrides: ['ends_at' => '2026-01-01 00:00:00.000000'])),
            fn () => DB::table('schedule_imports')->insert($this->importValues($fixture['term'], $fixture['staff'], ['state' => 'active', 'validated_at' => null])),
            fn () => DB::table('schedule_imports')->insert($this->importValues($fixture['term'], $fixture['staff'], ['state' => 'ACTIVE'])),
            fn () => DB::table('schedule_imports')->insert($this->importValues($fixture['term'], $fixture['staff'], ['reviewed_room_ids' => null])),
            fn () => DB::table('schedule_imports')->insert($this->importValues($fixture['term'], $fixture['staff'], ['reviewed_room_ids' => 'not JSON'])),
        ] as $write) {
            $this->assertIntegrityRejected($write);
        }

        $this->assertSame($settings, (array) DB::table('system_settings')->find(1));
        $this->assertSame((string) $fixture['import'], (string) DB::table('terms')->where('id', $fixture['term'])->value('active_import_id'));
        $this->assertDatabaseCount('system_settings', 1);
    }

    public function test_class_intervals_and_claim_slots_reject_off_grid_seconds_and_subseconds(): void
    {
        $fixture = $this->fixture();
        $group = $this->group($fixture);
        $occurrence = $this->occurrence($group);
        $class = [
            'import_id' => $fixture['import'], 'resource_id' => $fixture['room'],
            'starts_at' => '2026-11-23 01:00:00.000000', 'ends_at' => '2026-11-23 02:00:00.000000',
        ];
        $claim = ['resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 01:00:00.000000', 'occurrence_id' => $occurrence];
        foreach (['2026-11-23 01:10:00.000000', '2026-11-23 01:00:01.000000', '2026-11-23 01:00:00.000001'] as $invalid) {
            $this->assertIntegrityRejected(fn () => DB::table('class_blocks')->insert(array_replace($class, ['starts_at' => $invalid])));
            $this->assertIntegrityRejected(fn () => DB::table('class_blocks')->insert(array_replace($class, ['ends_at' => $invalid])));
            $this->assertIntegrityRejected(fn () => DB::table('room_claims')->insert(array_replace($claim, ['slot_start' => $invalid])));
        }
        $this->assertIntegrityRejected(fn () => DB::table('class_blocks')->insert(array_replace($class, ['ends_at' => $class['starts_at']])));
        DB::table('class_blocks')->insert($class);
        $this->assertIntegrityRejected(fn () => DB::table('class_blocks')->insert($class));
        DB::table('room_claims')->insert($claim);
        DB::table('room_claims')->insert(array_replace($claim, ['slot_start' => '2026-11-23 01:30:00.000000']));
        $this->assertDatabaseCount('class_blocks', 1);
        $this->assertDatabaseCount('room_claims', 2);
    }

    public function test_room_claim_uniqueness_and_exactly_one_source_preserve_the_winner(): void
    {
        $fixture = $this->fixture();
        $first = $this->occurrence($this->group($fixture));
        $second = $this->occurrence($this->group($fixture));
        $class = DB::table('class_blocks')->insertGetId([
            'import_id' => $fixture['import'], 'resource_id' => $fixture['room'],
            'starts_at' => '2026-11-23 02:00:00.000000', 'ends_at' => '2026-11-23 03:00:00.000000',
        ]);
        $claim = [
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 01:00:00.000000',
            'occurrence_id' => $first, 'pending_expires_at' => '2026-11-23 01:00:00.000000',
        ];
        DB::table('room_claims')->insert($claim);
        $before = (array) DB::table('room_claims')->first();
        $this->assertIntegrityRejected(fn () => DB::table('room_claims')->insert(array_replace($claim, ['occurrence_id' => $second])));
        $this->assertIntegrityRejected(fn () => DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 02:00:00.000000',
        ]));
        $this->assertIntegrityRejected(fn () => DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 02:00:00.000000', 'occurrence_id' => $first, 'class_block_id' => $class,
        ]));
        $this->assertIntegrityRejected(fn () => DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 02:00:00.000000', 'class_block_id' => $class,
            'pending_expires_at' => '2026-11-23 02:00:00.000000',
        ]));
        $this->assertSame($before, (array) DB::table('room_claims')->first());
        DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 02:00:00.000000', 'class_block_id' => $class,
        ]);
        $this->assertDatabaseCount('room_claims', 2);
    }

    public function test_reservation_storage_rejects_invalid_state_quantity_revision_and_duplicate_references(): void
    {
        $fixture = $this->fixture();
        $id = $this->group($fixture);
        $values = (array) DB::table('reservation_groups')->find($id);
        unset($values['id']);
        $this->assertIntegrityRejected(fn () => DB::table('reservation_groups')->insert($values));
        foreach ([
            ['requested_qty' => 0], ['requested_qty' => -1], ['version' => -1],
            ['decision_state' => 'PENDING'], ['decision_state' => 'released'],
            ['submitted_at' => $values['fixed_expiry']], ['pending_reminder_at' => $values['fixed_expiry']],
        ] as $change) {
            $this->assertIntegrityRejected(fn () => DB::table('reservation_groups')->where('id', $id)->update($change));
        }
        $this->assertSame($values, array_diff_key((array) DB::table('reservation_groups')->find($id), ['id' => true]));
        $this->assertDatabaseCount('reservation_groups', 1);
    }

    public function test_occurrences_retain_unique_sequence_valid_intervals_and_exclusion_shape(): void
    {
        $fixture = $this->fixture();
        $group = $this->group($fixture);
        $id = $this->occurrence($group);
        $values = (array) DB::table('reservation_occurrences')->find($id);
        unset($values['id']);
        $this->assertIntegrityRejected(fn () => DB::table('reservation_occurrences')->insert($values));
        foreach ([
            ['sequence' => 0], ['sequence' => 9], ['ends_at' => $values['starts_at']],
            ['state' => 'PENDING'], ['state' => 'excluded'], ['exclusion_reason' => 'Unexpected reason'],
        ] as $change) {
            $this->assertIntegrityRejected(fn () => DB::table('reservation_occurrences')->where('id', $id)->update($change));
        }
        DB::table('reservation_occurrences')->insert(array_replace($values, ['sequence' => 2, 'state' => 'excluded', 'exclusion_reason' => 'Synthetic exam exclusion']));
        $this->assertDatabaseCount('reservation_occurrences', 2);
        $this->assertSame($values, array_diff_key((array) DB::table('reservation_occurrences')->find($id), ['id' => true]));
    }

    public function test_outbox_deduplicates_exact_logical_keys_and_binds_an_occurrence_to_its_group(): void
    {
        $fixture = $this->fixture();
        $group = $this->group($fixture);
        $occurrence = $this->occurrence($group);
        $otherOccurrence = $this->occurrence($this->group($fixture));
        $values = [
            'recipient_id' => $fixture['requester'], 'group_id' => $group, 'occurrence_id' => $occurrence,
            'kind' => 'reservation.submitted', 'logical_key' => 'reservation.sample', 'payload' => '{}',
            'due_at' => '2026-11-17 00:00:00.000000',
        ];
        $id = DB::table('notification_outbox')->insertGetId($values);
        $before = (array) DB::table('notification_outbox')->find($id);
        $this->assertSame('pending', $before['delivery_state']);
        $this->assertSame('0', (string) $before['attempts']);
        $this->assertNull($before['claimed_at']);
        $this->assertNull($before['delivered_at']);
        $this->assertNull($before['last_error']);
        $this->assertIntegrityRejected(fn () => DB::table('notification_outbox')->insert($values));
        $this->assertIntegrityRejected(fn () => DB::table('notification_outbox')->insert(array_replace($values, ['logical_key' => 'another', 'occurrence_id' => $otherOccurrence])));
        $this->assertIntegrityRejected(fn () => DB::table('notification_outbox')->where('id', $id)->update(['attempts' => -1]));
        $this->assertIntegrityRejected(fn () => DB::table('notification_outbox')->where('id', $id)->update(['delivery_state' => 'SENT']));
        $this->assertSame($before, (array) DB::table('notification_outbox')->find($id));
        DB::table('notification_outbox')->insert(array_replace($values, ['logical_key' => 'Reservation.sample']));
        DB::table('notification_outbox')->insert(array_replace($values, ['logical_key' => 'reservation.sample ']));
        $this->assertDatabaseCount('notification_outbox', 3);
    }

    public function test_parent_history_cannot_be_deleted_or_rekeyed_while_bookings_reference_it(): void
    {
        $fixture = $this->fixture();
        $group = $this->group($fixture);
        $occurrence = $this->occurrence($group);
        DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 01:00:00.000000', 'occurrence_id' => $occurrence,
        ]);
        foreach ([
            ['users', $fixture['requester']], ['user_affiliations', $fixture['membership']],
            ['resources', $fixture['room']], ['terms', $fixture['term']],
            ['policy_versions', $fixture['policy']], ['schedule_imports', $fixture['import']],
            ['reservation_groups', $group], ['reservation_occurrences', $occurrence],
        ] as [$table, $id]) {
            $before = (array) DB::table($table)->find($id);
            $this->assertIntegrityRejected(fn () => DB::table($table)->where('id', $id)->delete());
            $this->assertIntegrityRejected(fn () => DB::table($table)->where('id', $id)->update(['id' => 900001]));
            $this->assertSame($before, (array) DB::table($table)->find($id));
        }
    }

    public function test_failed_claim_insert_rolls_back_group_occurrence_audit_receipt_and_outbox(): void
    {
        $fixture = $this->fixture();
        $winner = $this->group($fixture);
        $winnerOccurrence = $this->occurrence($winner);
        DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 01:00:00.000000', 'occurrence_id' => $winnerOccurrence,
        ]);
        $tables = ['reservation_groups', 'reservation_occurrences', 'room_claims', 'audit_events', 'command_receipts', 'notification_outbox'];
        $before = $this->rows($tables);
        $this->assertIntegrityRejected(function () use ($fixture): void {
            DB::transaction(function () use ($fixture): void {
                $loser = $this->group($fixture);
                $occurrence = $this->occurrence($loser);
                $audit = DB::table('audit_events')->insertGetId([
                    'event_key' => (string) Str::uuid(), 'actor_id' => $fixture['requester'],
                    'subject_type' => 'reservation_group', 'subject_id' => $loser, 'event_type' => 'schema.submitted',
                    'before' => 'null', 'after' => '{}', 'recorded_at' => '2026-11-17 00:00:00.000000',
                ]);
                DB::table('command_receipts')->insert([
                    'actor_id' => $fixture['requester'], 'operation' => 'schema.reservation', 'idempotency_key' => (string) Str::uuid(),
                    'payload_hash' => hash('sha256', 'synthetic'), 'result' => '{}', 'committed_at' => '2026-11-17 00:00:00.000000',
                ]);
                DB::table('notification_outbox')->insert([
                    'recipient_id' => $fixture['requester'], 'audit_event_id' => $audit, 'group_id' => $loser,
                    'kind' => 'schema.submitted', 'logical_key' => (string) Str::uuid(), 'payload' => '{}', 'due_at' => '2026-11-17 00:00:00.000000',
                ]);
                DB::table('room_claims')->insert([
                    'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 01:00:00.000000', 'occurrence_id' => $occurrence,
                ]);
            });
        });
        $this->assertSame($before, $this->rows($tables));
    }

    public function test_rollback_and_reapply_preserve_earlier_foundations_but_do_not_restore_booking_history(): void
    {
        $fixture = $this->fixture();
        $group = $this->group($fixture);
        $occurrence = $this->occurrence($group);
        DB::table('room_claims')->insert([
            'resource_id' => $fixture['room'], 'slot_start' => '2026-11-23 01:00:00.000000', 'occurrence_id' => $occurrence,
        ]);
        $exception = DB::table('calendar_exceptions')->insertGetId([
            'term_id' => $fixture['term'], 'kind' => 'holiday', 'starts_at' => '2026-11-25 16:00:00.000000',
            'ends_at' => '2026-11-26 16:00:00.000000', 'reason' => 'Synthetic baseline.',
        ]);
        DB::table('calendar_exceptions')->insert([
            'term_id' => $fixture['term'], 'kind' => 'holiday', 'starts_at' => '2026-11-26 16:00:00.000000',
            'ends_at' => '2026-11-27 16:00:00.000000', 'reason' => 'Synthetic correction.', 'supersedes_id' => $exception,
        ]);
        DB::table('staff_scopes')->insert([
            'user_id' => $fixture['staff'], 'resource_id' => $fixture['room'], 'capability' => 'reservation.decide-assigned',
            'active' => true, 'assigned_at' => '2026-11-17 00:00:00.000000',
        ]);
        DB::table('audit_events')->insert([
            'event_key' => 'schema.prior', 'actor_id' => $fixture['staff'], 'subject_type' => 'resource',
            'subject_id' => $fixture['room'], 'event_type' => 'schema.prior', 'before' => '{}', 'after' => '{}',
            'recorded_at' => '2026-11-17 00:00:00.000000',
        ]);
        DB::table('command_receipts')->insert([
            'actor_id' => $fixture['staff'], 'operation' => 'schema.prior', 'idempotency_key' => 'schema.prior',
            'payload_hash' => hash('sha256', 'prior'), 'result' => '{}', 'committed_at' => '2026-11-17 00:00:00.000000',
        ]);
        $foundation = ['users', 'affiliations', 'user_affiliations', 'resources', 'staff_scopes', 'audit_events', 'command_receipts'];
        $before = $this->rows($foundation);
        $this->artisan('migrate:rollback', ['--path' => [self::CONTEXT, self::RESERVATIONS], '--step' => 2])->assertExitCode(0);
        foreach (['terms', 'policy_versions', 'system_settings', 'calendar_exceptions', 'schedule_imports', 'class_blocks', 'reservation_groups', 'reservation_occurrences', 'room_claims', 'notification_outbox'] as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->assertSame($before, $this->rows($foundation));
        $this->migrateBooking();
        $this->assertSame($before, $this->rows($foundation));
        $this->assertDatabaseCount('reservation_groups', 0);
        $this->assertDatabaseCount('system_settings', 0);
        $this->assertDatabaseCount('terms', 0);
    }

    public function test_mysql_context_revisions_preserve_unsigned_bigint_values(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite stores signed integers; native unsigned BIGINT is a MySQL contract.');
        }
        $fixture = $this->fixture();
        foreach (['9007199254740993', '9223372036854775808', '18446744073709551615'] as $value) {
            DB::table('terms')->where('id', $fixture['term'])->update(['revision' => $value]);
            DB::table('system_settings')->where('id', 1)->update(['config_revision' => $value, 'calendar_revision' => $value]);
            $this->assertSame($value, (string) DB::table('terms')->where('id', $fixture['term'])->value('revision'));
            $this->assertSame($value, (string) DB::table('system_settings')->where('id', 1)->value('config_revision'));
            $this->assertSame($value, (string) DB::table('system_settings')->where('id', 1)->value('calendar_revision'));
        }
    }

    private function fixture(): array
    {
        $requester = User::factory()->create()->id;
        $staff = User::factory()->create()->id;
        $affiliation = DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => 'Synthetic Circle', 'normalized_name' => 'synthetic circle',
            'adviser_or_head_name' => 'Synthetic Adviser', 'active' => true,
        ]);
        $membership = DB::table('user_affiliations')->insertGetId([
            'user_id' => $requester, 'affiliation_id' => $affiliation, 'confirmed_by' => $staff,
            'confirmed_at' => '2026-11-16 00:00:00.000000',
        ]);
        $room = DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Synthetic Room']);
        $term = DB::table('terms')->insertGetId($this->termValues());
        $policy = DB::table('policy_versions')->insertGetId([
            'code' => 'schema.synthetic', 'rules' => '{}', 'created_by' => $staff, 'created_at' => '2026-11-16 00:00:00.000000',
        ]);
        $import = DB::table('schedule_imports')->insertGetId($this->importValues($term, $staff, ['reviewed_room_ids' => json_encode([(string) $room], JSON_THROW_ON_ERROR)]));
        DB::table('terms')->where('id', $term)->update(['active_import_id' => $import]);
        DB::table('system_settings')->insert(['id' => 1, 'active_term_id' => $term, 'active_policy_version_id' => $policy]);

        return compact('requester', 'staff', 'affiliation', 'membership', 'room', 'term', 'policy', 'import');
    }

    private function termValues(string $name = 'Synthetic term', array $overrides = []): array
    {
        return array_replace(['name' => $name, 'starts_at' => '2026-10-01 00:00:00.000000', 'ends_at' => '2027-01-01 00:00:00.000000'], $overrides);
    }

    private function importValues(int $term, int $staff, array $overrides = []): array
    {
        return array_replace([
            'term_id' => $term, 'uploaded_by' => $staff, 'checksum' => hash('sha256', 'synthetic reviewed empty timetable'),
            'storage_key' => 'synthetic/schema/empty-timetable', 'state' => 'active', 'validated_at' => '2026-11-16 00:00:00.000000',
            'reviewed_room_ids' => '[]',
        ], $overrides);
    }

    private function group(array $fixture): int
    {
        return DB::table('reservation_groups')->insertGetId([
            'public_reference' => (string) Str::uuid(), 'requester_id' => $fixture['requester'],
            'user_affiliation_id' => $fixture['membership'], 'resource_id' => $fixture['room'],
            'term_id' => $fixture['term'], 'policy_version_id' => $fixture['policy'], 'requested_qty' => 1,
            'purpose' => 'Synthetic schema fixture', 'snapshots' => '{}', 'decision_state' => 'pending',
            'fixed_expiry' => '2026-11-23 01:00:00.000000', 'pending_reminder_at' => '2026-11-19 01:00:00.000000',
            'submitted_at' => '2026-11-17 00:00:00.000000',
        ]);
    }

    private function occurrence(int $group): int
    {
        return DB::table('reservation_occurrences')->insertGetId([
            'group_id' => $group, 'sequence' => 1, 'starts_at' => '2026-11-23 01:00:00.000000',
            'ends_at' => '2026-11-23 02:00:00.000000', 'state' => 'pending',
        ]);
    }

    private function rows(array $tables): array
    {
        $result = [];
        foreach ($tables as $table) {
            $query = DB::table($table);
            if ($table === 'staff_scopes') {
                $query->orderBy('user_id')->orderBy('resource_id')->orderBy('capability');
            } elseif ($table === 'room_claims') {
                $query->orderBy('resource_id')->orderBy('slot_start');
            } else {
                $query->orderBy('id');
            }
            $result[$table] = $query->get()->map(fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private function assertIntegrityRejected(callable $write): void
    {
        try {
            $write();
            $this->fail('An invalid stored relationship or value was accepted.');
        } catch (QueryException $exception) {
            // CHECK, duplicate-key, FK, unsigned-range, null and JSON violations. A SQL syntax
            // error must never count as a passing integrity rejection.
            // MySQL reports FK violations as either 1216/1217 or 1451/1452.
            $allowed = DB::getDriverName() === 'mysql' ? [3819, 1062, 1216, 1217, 1451, 1452, 1264, 1048, 3140] : [19];
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $allowed, $exception->getMessage());
        }
    }

    private function migrateBooking(): void
    {
        $this->artisan('migrate', ['--path' => [self::CONTEXT, self::RESERVATIONS]])->assertExitCode(0);
    }
}
