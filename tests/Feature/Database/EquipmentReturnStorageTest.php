<?php

namespace Tests\Feature\Database;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Rooms;
use Tests\TestCase;

class EquipmentReturnStorageTest extends TestCase
{
    use DatabaseMigrations;

    private const MISSING_RECOVERY_MIGRATION = 'database/migrations/2026_12_03_000000_create_equipment_missing_recoveries_table.php';

    private const RESOLUTION_MIGRATIONS = [
        'database/migrations/2026_11_27_000000_create_condition_events_table.php',
        'database/migrations/2026_11_27_000100_extend_inventory_events_for_damage_resolution.php',
    ];

    private const MIGRATIONS = [
        'database/migrations/2026_11_26_000000_create_condition_issues_table.php',
        'database/migrations/2026_11_26_000100_create_inventory_events_table.php',
        ...self::RESOLUTION_MIGRATIONS,
        self::MISSING_RECOVERY_MIGRATION,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_a_damage_issue_must_identify_a_positive_quantity_and_its_receipt_on_the_same_loan(): void
    {
        [$issue] = $this->returnRows();
        foreach ([
            ['opened_qty' => 0], ['kind' => 'missing'], ['loan_id' => null], ['receipt_id' => 0],
            ['loan_id' => 0], ['opened_by' => 0], ['resource_id' => 0],
        ] as $invalid) {
            $this->assertRejected(fn () => DB::table('condition_issues')->insert([...$issue, ...$invalid]));
        }

        DB::table('condition_issues')->insert($issue);
        $this->assertRejected(fn () => DB::table('condition_issues')->insert($issue));
        $this->assertRejected(fn () => DB::table('custody_receipts')->where('id', $issue['receipt_id'])->delete());
        $this->assertDatabaseCount('condition_issues', 1);
    }

    public function test_a_damaged_return_increases_unavailable_stock_only_once_per_receipt_and_command(): void
    {
        [, $event] = $this->returnRows();
        foreach ([
            ['total_delta' => 1], ['unavailable_delta' => 0], ['unavailable_delta' => -1],
            ['reason' => '   '], ['actor_id' => 0], ['receipt_id' => 0], ['command_id' => 0],
        ] as $invalid) {
            $this->assertRejected(fn () => DB::table('inventory_events')->insert([...$event, ...$invalid]));
        }
        DB::table('inventory_events')->insert($event);
        $this->assertRejected(fn () => DB::table('inventory_events')->insert($event));
        $this->assertRejected(fn () => DB::table('custody_receipts')->where('id', $event['receipt_id'])->delete());
        $this->assertDatabaseCount('inventory_events', 1);
    }

    public function test_return_storage_can_be_rolled_back_and_reapplied_with_a_prior_loan_and_receipt(): void
    {
        [$issue, $event] = $this->returnRows();
        $batch = DB::table('migrations')->where('migration', pathinfo(self::MIGRATIONS[0], PATHINFO_FILENAME))->soleValue('batch');
        $this->artisan('migrate:rollback', ['--path' => self::MIGRATIONS, '--batch' => $batch])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('condition_issues'));
        $this->assertFalse(Schema::hasTable('inventory_events'));
        $this->artisan('migrate', ['--path' => self::MIGRATIONS])->assertExitCode(0);
        $this->assertDatabaseHas('equipment_loans', ['id' => $issue['loan_id']]);
        $this->assertDatabaseHas('custody_receipts', ['id' => $issue['receipt_id'], 'command_id' => $event['command_id']]);
        $this->assertDatabaseCount('condition_issues', 0);
        $this->assertDatabaseCount('inventory_events', 0);
    }

    public function test_upgrading_a_populated_receipt_ledger_and_reversing_the_upgrade_preserve_its_ids_and_rows(): void
    {
        [$issue, $event] = $this->returnRows();
        $issueId = DB::table('condition_issues')->insertGetId($issue);
        $eventId = DB::table('inventory_events')->insertGetId($event);
        $path = self::RESOLUTION_MIGRATIONS;
        $batch = DB::table('migrations')->where('migration', pathinfo($path[0], PATHINFO_FILENAME))->soleValue('batch');
        $this->artisan('migrate:rollback', ['--path' => $path, '--batch' => $batch])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('condition_events'));
        $this->assertFalse(Schema::hasColumn('inventory_events', 'condition_event_id'));
        $this->assertDatabaseHas('condition_issues', ['id' => $issueId, ...$issue]);
        $this->assertDatabaseHas('inventory_events', ['id' => $eventId, ...$event]);
        $this->assertFalse(collect(Schema::getColumns('inventory_events'))->firstWhere('name', 'receipt_id')['nullable']);
        $this->assertTrue(Schema::hasIndex('inventory_events', ['receipt_id'], 'unique'));
        $this->assertRejected(fn () => DB::table('inventory_events')->where('id', $eventId)->update(['receipt_id' => 0]));

        $this->artisan('migrate', ['--path' => $path])->assertExitCode(0);
        $this->assertTrue(collect(Schema::getColumns('inventory_events'))->firstWhere('name', 'receipt_id')['nullable']);
        $this->assertDatabaseHas('inventory_events', ['id' => $eventId, ...$event, 'condition_event_id' => null]);
        $this->assertDatabaseCount('condition_events', 0);
    }

    public function test_inventory_restoration_requires_one_documented_resolution_per_effect_and_preserves_its_evidence(): void
    {
        // Roll the synthetic evidence back after exercising the production rollback guards.
        DB::beginTransaction();
        try {
            [$issue, $damage] = $this->returnRows();
            $issueId = DB::table('condition_issues')->insertGetId($issue);
            DB::table('inventory_events')->insert($damage);
            $time = $damage['recorded_at'];
            $actor = $damage['actor_id'];
            $resolution = [
                'issue_id' => $issueId, 'action' => 'repair', 'resolved_delta' => 1, 'actor_id' => $actor,
                'observed_at' => $time, 'recorded_at' => $time, 'evidence_ref' => 'INSPECTION-24', 'reason' => 'Passed inspection.',
            ];
            foreach ([
                ['action' => 'Repair'], ['action' => 'close'], ['resolved_delta' => 0], ['resolved_delta' => -1],
                ['issue_id' => 0], ['actor_id' => 0], ['observed_at' => '2026-11-28 03:00:00'],
                ['reason' => '   '], ['evidence_ref' => '   '],
            ] as $invalid) {
                $this->assertRejected(fn () => DB::table('condition_events')->insert([...$resolution, ...$invalid]));
            }
            $id = DB::table('condition_events')->insertGetId($resolution);
            $event = [
                ...$damage, 'receipt_id' => null, 'condition_event_id' => $id,
                'command_id' => $this->command($actor, $time, 'custody.resolve'),
                'unavailable_delta' => -1, 'reason' => $resolution['reason'],
            ];
            foreach ([
                ['condition_event_id' => null], ['condition_event_id' => 0], ['receipt_id' => $issue['receipt_id']],
                ['unavailable_delta' => 0], ['unavailable_delta' => 1], ['total_delta' => 1],
            ] as $invalid) {
                $this->assertRejected(fn () => DB::table('inventory_events')->insert([...$event, ...$invalid]));
            }
            DB::table('inventory_events')->insert($event);
            $this->assertRejected(fn () => DB::table('inventory_events')->insert([
                ...$event, 'command_id' => $this->command($actor, $time, 'custody.resolve'),
            ]));
            $this->assertRejected(fn () => DB::table('condition_issues')->where('id', $issueId)->delete());
            $this->assertRejected(fn () => DB::table('condition_events')->where('id', $id)->delete());

            foreach (self::RESOLUTION_MIGRATIONS as $path) {
                $migration = require base_path($path);
                try {
                    $migration->down();
                    $this->fail('Rollback discarded recorded condition evidence.');
                } catch (\RuntimeException $e) {
                    $this->assertStringStartsWith('Rollback would discard', $e->getMessage());
                }
            }
            $this->assertDatabaseHas('condition_events', ['id' => $id, ...$resolution]);
            $this->assertDatabaseHas('inventory_events', $event);
        } finally {
            DB::rollBack();
        }
    }

    public function test_missing_recoveries_link_one_physical_receipt_to_a_missing_issue_on_its_own_loan(): void
    {
        DB::beginTransaction();
        try {
            [$damage, , $fixture] = $this->returnRows();
            $damagedIssue = DB::table('condition_issues')->insertGetId($damage);
            $missing = [...$damage, 'receipt_id' => null, 'kind' => 'missing'];
            $issue = DB::table('condition_issues')->insertGetId($missing);
            $actor = $damage['opened_by'];
            $time = $damage['opened_at'];
            $link = ['issue_id' => $issue, 'loan_id' => $damage['loan_id'],
                'receipt_id' => $damage['receipt_id'], 'evidence_ref' => 'RECOVERY-17'];

            [, $otherOccurrence] = Rooms::storedGroup($fixture, [
                'resource_id' => $fixture['pool'], 'decision_state' => 'approved',
            ], ['state' => 'approved', 'starts_at' => '2026-11-27 02:15:00', 'ends_at' => '2026-11-27 03:15:00']);
            $otherLoan = DB::table('equipment_loans')->insertGetId([
                'occurrence_id' => $otherOccurrence, 'released_qty' => 1, 'released_by' => $actor,
                'released_at' => '2026-11-27 02:15:00', 'due_at' => '2026-11-27 03:15:00',
            ]);
            $otherIssue = DB::table('condition_issues')->insertGetId([...$missing, 'loan_id' => $otherLoan]);
            $correction = DB::table('custody_receipts')->insertGetId([
                'loan_id' => $link['loan_id'], 'corrects_id' => $link['receipt_id'],
                'command_id' => $this->command($actor, $time, 'custody.correct'),
                'kind' => 'correction', 'good_delta' => 0, 'damaged_delta' => -1, 'actor_id' => $actor,
                'observed_at' => $time, 'recorded_at' => $time, 'reason' => 'Synthetic recount.',
            ]);
            foreach ([
                ['issue_id' => $damagedIssue], ['receipt_id' => $correction],
                ['issue_id' => $damagedIssue, 'issue_kind' => 'damaged'],
                ['receipt_id' => $correction, 'receipt_kind' => 'correction'],
                ['issue_id' => $otherIssue], ['issue_id' => $otherIssue, 'loan_id' => $otherLoan],
                ['evidence_ref' => '   '], ['issue_id' => 0], ['receipt_id' => 0],
            ] as $invalid) {
                $this->assertRejected(fn () => DB::table('equipment_missing_recoveries')->insert([...$link, ...$invalid]));
            }

            $this->assertDatabaseCount('equipment_missing_recoveries', 0);
            try {
                (require base_path(self::MISSING_RECOVERY_MIGRATION))->down();
                $this->fail('Rollback removed the recovery workflow for an unresolved missing observation.');
            } catch (\RuntimeException $exception) {
                $this->assertStringStartsWith('Rollback would leave missing observations', $exception->getMessage());
            }
            $this->assertDatabaseHas('condition_issues', ['id' => $issue, ...$missing]);
            DB::table('equipment_missing_recoveries')->insert($link);
            $anotherMissingIssue = DB::table('condition_issues')->insertGetId($missing);
            $this->assertRejected(fn () => DB::table('equipment_missing_recoveries')->insert([...$link, 'issue_id' => $anotherMissingIssue]));
            $this->assertRejected(fn () => DB::table('condition_issues')->where('id', $issue)->delete());
            try {
                (require base_path(self::MISSING_RECOVERY_MIGRATION))->down();
                $this->fail('Rollback discarded recorded missing recovery evidence.');
            } catch (\RuntimeException $exception) {
                $this->assertStringStartsWith('Rollback would discard', $exception->getMessage());
            }
            $this->assertDatabaseHas('equipment_missing_recoveries', $link);
        } finally {
            DB::rollBack();
        }
    }

    public function test_missing_recovery_storage_can_upgrade_and_roll_back_over_existing_custody_history(): void
    {
        [$damage] = $this->returnRows();
        $issue = DB::table('condition_issues')->insertGetId($damage);
        $name = pathinfo(self::MISSING_RECOVERY_MIGRATION, PATHINFO_FILENAME);
        $batch = DB::table('migrations')->where('migration', $name)->soleValue('batch');
        $this->artisan('migrate:rollback', ['--path' => [self::MISSING_RECOVERY_MIGRATION], '--batch' => $batch])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('equipment_missing_recoveries'));
        $this->assertFalse(Schema::hasIndex('condition_issues', 'condition_issues_missing_recovery_target'));
        $this->assertFalse(Schema::hasIndex('custody_receipts', 'custody_receipts_missing_recovery_target'));
        $this->assertTrue(Schema::hasIndex('custody_receipts', ['id', 'loan_id'], 'unique'));

        $this->artisan('migrate', ['--path' => [self::MISSING_RECOVERY_MIGRATION]])->assertExitCode(0);
        $this->assertTrue(Schema::hasIndex('equipment_missing_recoveries', ['loan_id']));
        $this->assertDatabaseHas('condition_issues', ['id' => $issue, ...$damage]);
        $this->assertDatabaseHas('custody_receipts', ['id' => $damage['receipt_id'], 'loan_id' => $damage['loan_id']]);
        $this->assertDatabaseCount('equipment_missing_recoveries', 0);
    }

    private function command(int $actor, string $time, string $operation): int
    {
        $key = (string) Str::uuid();

        return DB::table('command_receipts')->insertGetId([
            'actor_id' => $actor, 'operation' => $operation, 'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key), 'result' => '{}', 'committed_at' => $time,
        ]);
    }

    private function returnRows(): array
    {
        $f = Equipment::releasedForReturn();
        $actor = $f['receiver']->id;
        $time = '2026-11-27 03:00:00.123456';
        $command = $this->command($actor, $time, 'custody.receive');
        $receipt = DB::table('custody_receipts')->insertGetId([
            'loan_id' => $f['loan'], 'command_id' => $command, 'kind' => 'receipt', 'good_delta' => 0, 'damaged_delta' => 1,
            'actor_id' => $actor, 'observed_at' => $time, 'recorded_at' => $time, 'reason' => 'Cracked case.',
        ]);

        return [
            ['resource_id' => $f['pool'], 'loan_id' => $f['loan'], 'receipt_id' => $receipt,
                'kind' => 'damaged', 'opened_qty' => 1, 'opened_by' => $actor, 'opened_at' => $time],
            ['resource_id' => $f['pool'], 'receipt_id' => $receipt, 'command_id' => $command, 'actor_id' => $actor,
                'total_delta' => 0, 'unavailable_delta' => 1, 'reason' => 'Cracked case.', 'recorded_at' => $time],
            $f,
        ];
    }

    private function assertRejected(Closure $write): void
    {
        try {
            $write();
            $this->fail('The database accepted an invalid physical return record.');
        } catch (QueryException $exception) {
            $allowed = DB::getDriverName() === 'mysql' ? [3819, 1062, 1216, 1217, 1451, 1452] : [19];
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $allowed, $exception->getMessage());
        }
    }
}
