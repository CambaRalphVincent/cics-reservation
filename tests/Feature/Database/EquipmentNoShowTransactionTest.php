<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentNoShowTransactionTest extends TestCase
{
    use DatabaseMigrations;

    private const MIGRATION = 'database/migrations/2026_11_23_000000_create_equipment_no_shows_table.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_storage_requires_one_reasoned_record_with_an_existing_occurrence_and_actor(): void
    {
        $f = Equipment::approvedForNoShow();
        // This actor has no other references that could mask a missing no-show foreign key.
        $actor = User::factory()->create();
        $values = ['occurrence_id' => $f['occurrence'], 'recorded_by' => $actor->id,
            'recorded_at' => '2026-11-27 02:45:00.123456', 'reason' => str_repeat('á', 1000)];
        foreach ([
            ['occurrence_id' => null], ['occurrence_id' => 0], ['recorded_by' => 0], ['recorded_at' => null],
            ['reason' => ''], ['reason' => '   '], ['reason' => "\t\r\n"], ['reason' => '  Padded.'],
            ['reason' => "Padded at the end.\r"], ['reason' => "Before\0after"], ['reason' => str_repeat('á', 1001)],
        ] as $invalid) {
            $this->assertConstraintViolation(fn () => DB::table('equipment_no_shows')->insert([...$values, ...$invalid]));
        }

        DB::table('equipment_no_shows')->insert($values);
        $this->assertDatabaseHas('equipment_no_shows', $values);
        $this->assertConstraintViolation(fn () => DB::table('equipment_no_shows')->insert($values));
        $this->assertConstraintViolation(fn () => DB::table('users')->where('id', $actor->id)->delete());
        $this->assertConstraintViolation(fn () => DB::table('reservation_occurrences')->where('id', $f['occurrence'])->delete());
        $this->assertDatabaseCount('equipment_no_shows', 1);
    }

    public function test_rolling_back_and_reapplying_no_show_storage_preserves_an_existing_checkout(): void
    {
        $f = Equipment::approvedForRelease();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
        app(EquipmentReservationService::class)->release($f['custodian'], $f['occurrence'], Equipment::releaseCommand());
        $before = Bookings::state();
        $loan = (array) DB::table('equipment_loans')->where('occurrence_id', $f['occurrence'])->sole();
        $batch = DB::table('migrations')->where('migration', pathinfo(self::MIGRATION, PATHINFO_FILENAME))->soleValue('batch');

        $this->artisan('migrate:rollback', ['--path' => [self::MIGRATION], '--batch' => $batch])->assertExitCode(0);
        $this->assertFalse(Schema::hasTable('equipment_no_shows'));
        $this->artisan('migrate', ['--path' => [self::MIGRATION]])->assertExitCode(0);
        $this->assertDatabaseCount('equipment_no_shows', 0);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseHas('equipment_loans', $loan);
    }

    public function test_receipt_failure_rolls_back_the_observation_and_history_and_the_same_key_can_retry(): void
    {
        $f = Equipment::approvedForNoShow();
        $this->atCutoff();
        $before = Bookings::state();
        $command = Equipment::noShowCommand();
        $service = app(EquipmentReservationService::class);
        $inject = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$inject): void {
            if ($inject && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $inject = false;
                throw new RuntimeException('Synthetic no-show receipt write failed.');
            }
        });
        try {
            $service->noShow($f['custodian'], $f['occurrence'], $command);
            $this->fail('The no-show survived the receipt failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic no-show receipt write failed.', $exception->getMessage());
        }
        $this->assertFalse($inject);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_no_shows', 0);
        $this->assertFalse($service->noShow($f['custodian'], $f['occurrence'], $command)['replayed']);
        $this->assertTrue($service->noShow($f['custodian'], $f['occurrence'], $command)['replayed']);
        $this->assertDatabaseCount('equipment_no_shows', 1);
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.no-show')->count());
        $this->assertSame(1, DB::table('command_receipts')->where('operation', 'custody.no-show')->count());
    }

    public function test_mysql_no_show_sees_a_competing_committed_handover_despite_an_old_snapshot(): void
    {
        $this->requireMySql();
        $f = Equipment::approvedForNoShow();
        $releaser = User::factory()->create();
        Assignments::assign($releaser, $f['pool'], ['equipment.release-assigned']);
        $command = Equipment::noShowCommand();
        $service = app(EquipmentReservationService::class);
        $this->beforeCutoff();
        $this->assertLoserSeesWinner($f, 'equipment_loans',
            fn () => $service->release($releaser, $f['occurrence'], Equipment::releaseCommand()),
            function (string $version) use ($f, $service, $command): void {
                $this->atCutoff();
                $service->noShow($f['custodian'], $f['occurrence'], [...$command, 'expected_version' => $version]);
            });
        $this->assertDatabaseHas('equipment_loans', ['occurrence_id' => $f['occurrence'], 'released_by' => $releaser->id]);
        $this->assertDatabaseCount('equipment_no_shows', 0);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.no-show']);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
    }

    public function test_mysql_release_sees_a_competing_committed_no_show_despite_an_old_snapshot(): void
    {
        $this->requireMySql();
        $f = Equipment::approvedForNoShow();
        $releaser = User::factory()->create();
        Assignments::assign($releaser, $f['pool'], ['equipment.release-assigned']);
        $command = Equipment::releaseCommand();
        $service = app(EquipmentReservationService::class);
        $this->atCutoff();
        $this->assertLoserSeesWinner($f, 'equipment_no_shows',
            fn () => $service->noShow($f['custodian'], $f['occurrence'], Equipment::noShowCommand()),
            function (string $version) use ($f, $releaser, $service, $command): void {
                // Simulate a slow release worker's clock so the closed-window check cannot mask the race.
                $this->beforeCutoff();
                $service->release($releaser, $f['occurrence'], [...$command, 'expected_version' => $version]);
            });
        $this->assertDatabaseHas('equipment_no_shows', ['occurrence_id' => $f['occurrence'], 'recorded_by' => $f['custodian']->id]);
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.released']);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
    }

    public function test_mysql_no_show_waits_for_the_pool_lock_before_freeing_the_hold(): void
    {
        $this->requireMySql();
        $f = Equipment::approvedForNoShow();
        $this->atCutoff();
        $command = Equipment::noShowCommand();
        $service = app(EquipmentReservationService::class);
        $before = Bookings::state();
        $primary = DB::connection();
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'no_show_pool_reader']);
        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->beginTransaction();
            $other->table('resources')->where('id', $f['pool'])->sharedLock()->firstOrFail();
            try {
                $service->noShow($f['custodian'], $f['occurrence'], $command);
                $this->fail('The no-show committed while a reader held the pool lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            }
            $this->assertSame($before, Bookings::state());
            $this->assertDatabaseCount('equipment_no_shows', 0);
        } finally {
            if ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            DB::purge($other->getName());
            $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
        }
        $this->assertFalse($service->noShow($f['custodian'], $f['occurrence'], $command)['replayed']);
        $this->assertDatabaseCount('equipment_no_shows', 1);
    }

    private function atCutoff(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:45:00', 'Asia/Manila'));
    }

    private function beforeCutoff(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:44:59', 'Asia/Manila'));
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent InnoDB connections require MySQL.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    private function assertLoserSeesWinner(array $f, string $winnerTable, Closure $winner, Closure $loser): void
    {
        $primary = DB::connection();
        $original = DB::getDefaultConnection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'no_show_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $other->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table($winnerTable)->count());
            DB::setDefaultConnection($other->getName());
            $winner();
            $version = (string) $other->table('reservation_groups')->where('id', $f['group'])->soleValue('version');
            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table($winnerTable)->count());
            try {
                $loser($version);
                $this->fail('The competing custody outcomes both succeeded.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($other->getName());
        }
    }

    private function assertConstraintViolation(Closure $write): void
    {
        try {
            $write();
            $this->fail('Storage accepted an invalid no-show record.');
        } catch (QueryException $exception) {
            $allowed = DB::getDriverName() === 'mysql' ? [1048, 1062, 1216, 1217, 1451, 1452, 3819] : [19];
            $this->assertContains((int) ($exception->errorInfo[1] ?? 0), $allowed, $exception->getMessage());
        }
    }
}
