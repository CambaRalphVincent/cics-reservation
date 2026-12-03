<?php

namespace Tests\Feature\Database;

use App\Services\EquipmentReservationService;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Rooms;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentReservationTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-18 09:00', 'Asia/Manila'));
    }

    public function test_failure_to_write_the_receipt_rolls_back_the_hold_audit_and_outbox_and_allows_retry(): void
    {
        $f = Equipment::make();
        $command = Equipment::command($f);
        $before = Rooms::state();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $injected = true;
                throw new RuntimeException('Synthetic equipment command receipt failure.');
            }
        });

        $service = app(EquipmentReservationService::class);
        try {
            $service->submit($f['requester'], $command);
            $this->fail('Submission ignored the command receipt failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic equipment command receipt failure.', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertSame($before, Rooms::state());
        $this->assertEquals(5, $service->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertFalse($service->submit($f['requester'], $command)['replayed']);
        $this->assertEquals(2, $service->availability($f['requester'], $f['window'])['available_qty']);
    }

    public function test_mysql_overlapping_sessions_cannot_both_reserve_the_last_units_on_an_old_snapshot(): void
    {
        $other = $this->mysqlCompetitor();
        $primary = DB::connection();
        $original = DB::getDefaultConnection();
        $isolation = str_replace('-', ' ', strtoupper($primary->selectOne('SELECT @@SESSION.transaction_isolation AS level')->level));
        $this->assertContains($isolation, ['READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE']);
        $f = Equipment::make();
        [$borrower, $membership] = Rooms::additionalRequester($f['reviewer'], $f['affiliation']);
        $second = [...$f, 'requester' => $borrower];
        $winner = Equipment::command($second, ['user_affiliation_id' => $membership, 'requested_qty' => '5']);
        $loser = Equipment::command($f, ['requested_qty' => '1']);
        $service = app(EquipmentReservationService::class);
        try {
            $primary->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table('reservation_groups')->count());
            DB::setDefaultConnection($other->getName());
            $accepted = $service->submit($borrower, $winner);
            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table('reservation_groups')->count());
            try {
                $service->submit($f['requester'], $loser);
                $this->fail('The second requester reserved stock that had already been claimed.');
            } catch (HttpExceptionInterface $exception) {
                $this->assertSame(409, $exception->getStatusCode());
            }
            $primary->commit();
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            $primary->statement('SET SESSION TRANSACTION ISOLATION LEVEL '.$isolation);
            DB::purge($other->getName());
        }
        $this->assertTrue($service->submit($borrower, $winner)['replayed']);
        $this->assertDatabaseHas('reservation_groups', ['id' => $accepted['group_id'], 'requester_id' => $borrower->id, 'requested_qty' => 5]);
        $this->assertDatabaseCount('reservation_groups', 1);
        $this->assertDatabaseCount('reservation_occurrences', 1);
        $this->assertDatabaseCount('command_receipts', 1);
        $this->assertDatabaseCount('audit_events', 1);
        $this->assertEquals(0, $service->availability($f['requester'], $f['window'])['available_qty']);
    }

    public function test_mysql_submission_waits_on_the_pool_and_the_same_command_can_retry_after_release(): void
    {
        $other = $this->mysqlCompetitor();
        $primary = DB::connection();
        $f = Equipment::make();
        $command = Equipment::command($f);
        $before = Rooms::state();
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $service = app(EquipmentReservationService::class);
        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->beginTransaction();
            $other->table('resources')->where('id', $f['pool'])->lockForUpdate()->firstOrFail();
            try {
                $service->submit($f['requester'], $command);
                $this->fail('An equipment request committed while another session held the pool lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            }
            $this->assertSame($before, Rooms::state());
        } finally {
            while ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            DB::purge($other->getName());
            $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
        }
        $result = $service->submit($f['requester'], $command);
        $this->assertFalse($result['replayed']);
        $this->assertDatabaseHas('reservation_groups', ['id' => $result['group_id'], 'requested_qty' => 3]);
    }

    public function test_expiry_and_notification_processing_select_only_the_requested_resource_kind(): void
    {
        $f = Equipment::make();
        $equipment = app(EquipmentReservationService::class)->submit($f['requester'], Equipment::command($f));
        $room = app(RoomReservationService::class)->submit($f['requester'], Rooms::command($f, ['date' => '2026-11-27']));
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
        $this->artisan('laan:process-room-reservations')->assertExitCode(0);
        $this->assertDatabaseHas('reservation_groups', ['id' => $room['group_id'], 'decision_state' => 'expired']);
        $this->assertDatabaseHas('reservation_groups', ['id' => $equipment['group_id'], 'decision_state' => 'pending']);
        $this->assertDatabaseHas('notification_outbox', [
            'group_id' => $equipment['group_id'], 'kind' => 'reservation.submitted', 'delivery_state' => 'pending',
        ]);
        $this->artisan('laan:process-room-reservations', ['--equipment' => true])->assertExitCode(0);
        $this->assertDatabaseHas('reservation_groups', ['id' => $equipment['group_id'], 'decision_state' => 'expired']);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $equipment['group_id'], 'state' => 'expired']);
        $this->assertDatabaseHas('notification_outbox', [
            'group_id' => $equipment['group_id'], 'kind' => 'reservation.expired', 'delivery_state' => 'sent',
        ]);
        $before = Rooms::state();
        $this->artisan('laan:process-room-reservations', ['--equipment' => true])->assertExitCode(0);
        $this->assertSame($before, Rooms::state());
    }

    private function mysqlCompetitor(): Connection
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('This case requires independent InnoDB sessions and row locks.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_borrowing_competitor']);
        $this->assertNotSame(DB::connection()->getPdo(), $other->getPdo());

        return $other;
    }
}
