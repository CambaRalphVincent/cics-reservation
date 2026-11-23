<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentReleaseTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_receipt_failure_rolls_back_the_loan_and_audit_and_the_same_key_can_retry(): void
    {
        $f = $this->ready();
        $before = Bookings::state();
        $command = Equipment::releaseCommand();
        $service = app(EquipmentReservationService::class);
        $inject = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$inject): void {
            if ($inject && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $inject = false;
                throw new RuntimeException('Synthetic custody receipt write failed.');
            }
        });
        try {
            $service->release($f['custodian'], $f['occurrence'], $command);
            $this->fail('The release survived the receipt failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic custody receipt write failed.', $exception->getMessage());
        }
        $this->assertFalse($inject);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
        $this->assertFalse($service->release($f['custodian'], $f['occurrence'], $command)['replayed']);
        $this->assertDatabaseCount('equipment_loans', 1);
        $this->assertDatabaseHas('command_receipts', ['operation' => 'custody.release', 'idempotency_key' => $command['idempotency_key']]);
    }

    public function test_reaching_the_cutoff_at_the_final_write_rolls_back_the_handover(): void
    {
        $f = $this->ready();
        $before = Bookings::state();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:44:59', 'Asia/Manila'));
        $advance = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$advance): void {
            if ($advance && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $advance = false;
                $this->travelTo(CarbonImmutable::parse('2026-11-27 10:45', 'Asia/Manila'));
            }
        });
        $this->assertConflict(fn () => app(EquipmentReservationService::class)->release($f['custodian'], $f['occurrence'], Equipment::releaseCommand()));
        $this->assertFalse($advance);
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_mysql_only_one_custodian_can_release_an_occurrence_even_on_an_older_snapshot(): void
    {
        $this->requireMySql();
        $f = $this->ready();
        $otherCustodian = User::factory()->create();
        Assignments::assign($otherCustodian, $f['pool'], ['equipment.release-assigned']);
        $winner = Equipment::releaseCommand();
        $loser = Equipment::releaseCommand();
        $service = app(EquipmentReservationService::class);
        $this->afterCompetingWrite(
            fn () => $service->release($otherCustodian, $f['occurrence'], $winner),
            fn () => $this->assertConflict(fn () => $service->release($f['custodian'], $f['occurrence'], $loser))
        );
        $this->assertDatabaseCount('equipment_loans', 1);
        $this->assertDatabaseHas('equipment_loans', ['occurrence_id' => $f['occurrence'], 'released_by' => $otherCustodian->id, 'released_qty' => 3]);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.released')->count());
        $this->assertSame(1, DB::table('command_receipts')->where('operation', 'custody.release')->count());
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $loser['idempotency_key']]);
    }

    public function test_mysql_release_rechecks_physical_stock_after_a_competing_loan_commits(): void
    {
        $this->requireMySql();
        $f = $this->ready();
        [, $oldOccurrence] = Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'requested_qty' => 3, 'decision_state' => 'approved'],
            ['starts_at' => '2026-11-20 01:00:00', 'ends_at' => '2026-11-20 02:00:00', 'state' => 'approved']);
        $command = Equipment::releaseCommand();
        $this->afterCompetingWrite(
            fn () => DB::transaction(function () use ($f, $oldOccurrence): void {
                DB::table('resources')->where('id', $f['pool'])->lockForUpdate()->firstOrFail();
                DB::table('equipment_loans')->insert(['occurrence_id' => $oldOccurrence, 'released_qty' => 3,
                    'released_by' => $f['custodian']->id, 'released_at' => '2026-11-20 01:00:00', 'due_at' => '2026-11-20 02:00:00']);
            }),
            fn () => $this->assertConflict(fn () => app(EquipmentReservationService::class)->release($f['custodian'], $f['occurrence'], $command))
        );
        $this->assertDatabaseCount('equipment_loans', 1);
        $this->assertDatabaseMissing('equipment_loans', ['occurrence_id' => $f['occurrence']]);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.released']);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
    }

    public function test_mysql_release_cannot_commit_until_it_holds_the_pool_exclusively(): void
    {
        $this->requireMySql();
        $f = $this->ready();
        $command = Equipment::releaseCommand();
        $service = app(EquipmentReservationService::class);
        $before = Bookings::state();
        $primary = DB::connection();
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_release_pool_reader']);
        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->beginTransaction();
            $other->table('resources')->where('id', $f['pool'])->sharedLock()->firstOrFail();
            try {
                $service->release($f['custodian'], $f['occurrence'], $command);
                $this->fail('The handover committed while a competing reader held its pool lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            }
            $this->assertSame($before, Bookings::state());
            $this->assertDatabaseCount('equipment_loans', 0);
        } finally {
            while ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            DB::purge($other->getName());
            $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
        }
        $this->assertFalse($service->release($f['custodian'], $f['occurrence'], $command)['replayed']);
        $this->assertDatabaseCount('equipment_loans', 1);
    }

    private function ready(): array
    {
        $fixture = Equipment::approvedForRelease();
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));

        return $fixture;
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent InnoDB transactions and repeatable-read snapshots require MySQL.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    private function afterCompetingWrite(Closure $winner, Closure $staleTransaction): void
    {
        $primary = DB::connection();
        $original = DB::getDefaultConnection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_release_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $other->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table('equipment_loans')->count());
            DB::setDefaultConnection($other->getName());
            $winner();
            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table('equipment_loans')->count());
            $staleTransaction();
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($other->getName());
        }
    }

    private function assertConflict(Closure $action): void
    {
        try {
            $action();
            $this->fail('The invalid handover succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }
}
