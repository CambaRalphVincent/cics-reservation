<?php

namespace Tests\Feature\Database;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Rooms;
use Tests\TestCase;

class EquipmentReservationStorageTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_11_18_000000_create_equipment_custody_tables.php';

    public function test_reference_tokens_support_group_lookup_and_reject_duplicate_hashes_and_cross_group_occurrences(): void
    {
        $fixture = Equipment::make();
        [$group, $occurrence] = $this->approvedBooking($fixture);
        [$otherGroup] = $this->approvedBooking($fixture);
        $groupToken = [
            'group_id' => $group, 'occurrence_id' => null, 'token_hash' => hash('sha256', 'synthetic group token'),
            'expires_at' => '2026-12-06 12:00:00.000000',
        ];
        $occurrenceToken = [...$groupToken, 'occurrence_id' => $occurrence, 'token_hash' => hash('sha256', 'synthetic occurrence token')];

        DB::table('reference_tokens')->insert($groupToken);
        $this->assertIntegrityRejected(fn () => DB::table('reference_tokens')->insert([...$groupToken, 'group_id' => $otherGroup]));
        $this->assertIntegrityRejected(fn () => DB::table('reference_tokens')->insert([...$occurrenceToken, 'group_id' => $otherGroup]));
        DB::table('reference_tokens')->insert($occurrenceToken);

        DB::table('reference_tokens')->where('token_hash', $groupToken['token_hash'])->update(['revoked_at' => '2026-12-05 12:00:00.000000']);
        $this->assertNotNull(DB::table('reference_tokens')->where('token_hash', $groupToken['token_hash'])->sole()->revoked_at);
        $this->assertDatabaseHas('reference_tokens', [...$occurrenceToken, 'revoked_at' => null]);
    }

    public function test_one_positive_release_per_occurrence_with_an_identified_closer_and_protected_occurrence(): void
    {
        $f = Equipment::make();
        [, $occurrence] = $this->approvedBooking($f);
        $values = $this->loan($f, $occurrence);
        foreach ([
            ['released_qty' => 0], ['version' => -1], ['closed_at' => '2026-11-27 04:00:00'],
            ['due_at' => $values['released_at']], ['due_at' => '2026-11-27 01:59:59.999999'],
        ] as $invalid) {
            $this->assertIntegrityRejected(fn () => DB::table('equipment_loans')->insert([...$values, ...$invalid]));
        }
        DB::table('equipment_loans')->insert($values);
        $this->assertIntegrityRejected(fn () => DB::table('equipment_loans')->insert($values));
        $this->assertIntegrityRejected(fn () => DB::table('reservation_occurrences')->where('id', $occurrence)->delete());
        $this->assertDatabaseCount('equipment_loans', 1);
    }

    public function test_receipts_deduplicate_commands_and_allow_only_reasoned_corrections_to_the_same_loan(): void
    {
        $f = Equipment::make();
        [, $first] = $this->approvedBooking($f);
        [, $second] = $this->approvedBooking($f);
        $loan = DB::table('equipment_loans')->insertGetId($this->loan($f, $first));
        $other = DB::table('equipment_loans')->insertGetId($this->loan($f, $second));
        $receipt = [
            'loan_id' => $loan, 'kind' => 'receipt', 'good_delta' => 1, 'damaged_delta' => 0,
            'actor_id' => $f['reviewer']->id, 'observed_at' => '2026-11-27 03:00:00.000000',
            'recorded_at' => '2026-11-27 03:00:00.000000', 'command_id' => $this->command($f),
        ];
        $original = DB::table('custody_receipts')->insertGetId($receipt);
        $this->assertIntegrityRejected(fn () => DB::table('custody_receipts')->insert($receipt));
        $next = [...$receipt, 'command_id' => $this->command($f)];
        $correction = [...$next, 'kind' => 'correction', 'corrects_id' => $original, 'good_delta' => -1, 'reason' => 'Correct a synthetic count'];
        foreach ([
            [...$next, 'good_delta' => -1],
            [...$next, 'good_delta' => 0],
            [...$next, 'corrects_id' => $original],
            [...$correction, 'corrects_id' => null],
            [...$correction, 'reason' => '  '],
            [...$correction, 'loan_id' => $other],
        ] as $invalid) {
            $this->assertIntegrityRejected(fn () => DB::table('custody_receipts')->insert($invalid));
        }
        DB::table('custody_receipts')->insert($correction);
        $this->assertIntegrityRejected(fn () => DB::table('equipment_loans')->where('id', $loan)->delete());
        $this->assertIntegrityRejected(fn () => DB::table('custody_receipts')->where('id', $original)->delete());
        $this->assertIntegrityRejected(fn () => DB::table('command_receipts')->where('id', $receipt['command_id'])->delete());
        $this->assertDatabaseCount('custody_receipts', 2);
    }

    public function test_rolling_back_and_reapplying_custody_storage_preserves_the_existing_booking(): void
    {
        $f = Equipment::make();
        [$group, $occurrence] = $this->approvedBooking($f);
        DB::table('equipment_loans')->insert($this->loan($f, $occurrence));
        // Roll back the return tables first because their foreign keys protect custody receipts.
        $paths = [
            self::MIGRATION,
            'database/migrations/2026_11_26_000000_create_condition_issues_table.php',
            'database/migrations/2026_11_26_000100_create_inventory_events_table.php',
            'database/migrations/2026_11_27_000000_create_condition_events_table.php',
            'database/migrations/2026_11_27_000100_extend_inventory_events_for_damage_resolution.php',
            'database/migrations/2026_12_03_000000_create_equipment_missing_recoveries_table.php',
        ];
        $batch = DB::table('migrations')->where('migration', pathinfo(self::MIGRATION, PATHINFO_FILENAME))->soleValue('batch');
        $this->artisan('migrate:rollback', ['--path' => $paths, '--batch' => $batch])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('equipment_loans'));
        $this->assertFalse(Schema::hasTable('custody_receipts'));
        $this->assertDatabaseHas('reservation_occurrences', ['id' => $occurrence, 'group_id' => $group]);
        $this->artisan('migrate', ['--path' => $paths])->assertExitCode(0);
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseHas('reservation_groups', ['id' => $group, 'resource_id' => $f['pool']]);
    }

    private function approvedBooking(array $f): array
    {
        return Rooms::storedGroup($f, [
            'resource_id' => $f['pool'], 'decision_state' => 'approved', 'fixed_expiry' => '2026-11-27 02:00:00.000000',
            'pending_reminder_at' => '2026-11-25 01:00:00.000000',
        ], ['starts_at' => '2026-11-27 02:00:00.000000', 'ends_at' => '2026-11-27 03:15:00.000000', 'state' => 'approved']);
    }

    private function loan(array $f, string $occurrence): array
    {
        return [
            'occurrence_id' => $occurrence, 'released_qty' => 1, 'released_by' => $f['reviewer']->id,
            'released_at' => '2026-11-27 02:00:00.000000', 'due_at' => '2026-11-27 03:15:00.000000',
        ];
    }

    private function command(array $f): int
    {
        $key = (string) Str::uuid();

        return DB::table('command_receipts')->insertGetId([
            'actor_id' => $f['reviewer']->id, 'operation' => 'custody.receive', 'idempotency_key' => $key,
            'payload_hash' => hash('sha256', $key), 'result' => '{}', 'committed_at' => '2026-11-27 03:00:00.000000',
        ]);
    }

    private function assertIntegrityRejected(Closure $write): void
    {
        try {
            $write();
            $this->fail('The database accepted an invalid custody record.');
        } catch (QueryException $exception) {
            $allowed = DB::getDriverName() === 'mysql' ? [3819, 1062, 1216, 1217, 1451, 1452] : [19];
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $allowed, $exception->getMessage());
        }
    }
}
