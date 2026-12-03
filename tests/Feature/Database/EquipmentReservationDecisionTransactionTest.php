<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentReservationDecisionTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_failed_decision_receipt_rolls_back_rejection_and_allows_the_same_key_to_retry(): void
    {
        $f = Equipment::pendingDecision();
        $before = Bookings::state();
        $service = app(EquipmentReservationService::class);
        $command = Equipment::decision('reject');
        $inject = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$inject): void {
            if ($inject && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $inject = false;
                throw new RuntimeException('Synthetic decision receipt failure.');
            }
        });
        try {
            $service->decide($f['reviewer'], $f['group'], $command);
            $this->fail('A failed command receipt left a committed rejection.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic decision receipt failure.', $exception->getMessage());
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, Bookings::state());
        $this->assertEquals(2, $service->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertFalse($service->decide($f['reviewer'], $f['group'], $command)['replayed']);
        $this->assertEquals(5, $service->availability($f['requester'], $f['window'])['available_qty']);
        $this->assertDatabaseCount('command_receipts', 2);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('notification_outbox', 2);
    }

    public function test_reaching_pickup_during_the_last_write_rolls_back_approval(): void
    {
        $f = Equipment::pendingDecision();
        $before = Bookings::state();
        $advance = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$advance): void {
            if ($advance && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $advance = false;
                $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
            }
        });
        $this->assertConflict(fn () => app(EquipmentReservationService::class)->decide($f['reviewer'], $f['group'], Equipment::decision()));
        $this->assertFalse($advance);
        $this->assertSame($before, Bookings::state());
    }

    public function test_mysql_two_assigned_approvers_cannot_commit_two_approvals_for_one_hold(): void
    {
        $this->requireMySql();
        $f = Equipment::pendingDecision();
        $service = app(EquipmentReservationService::class);
        $otherHold = $service->submit($f['requester'], Equipment::command($f, ['requested_qty' => '2']));
        $secondStaff = User::factory()->create();
        Assignments::assign($secondStaff, $f['pool']);
        $review = Equipment::decision();
        $winner = Equipment::decision();
        $this->withOldSnapshot(function (Connection $primary, Connection $other) use ($f, $secondStaff, $service, $winner, $review): void {
            $original = DB::getDefaultConnection();
            try {
                DB::setDefaultConnection($other->getName());
                $this->assertSame('approved', $service->decide($secondStaff, $f['group'], $winner)['state']);
            } finally {
                DB::setDefaultConnection($original);
            }
            $this->assertSame('pending', $primary->table('reservation_groups')->where('id', $f['group'])->value('decision_state'));
            $this->assertConflict(fn () => $service->decide($f['reviewer'], $f['group'], $review));
        });
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'approved', 'version' => 1, 'requested_qty' => 3]);
        $this->assertDatabaseHas('reservation_groups', ['id' => $otherHold['group_id'], 'decision_state' => 'pending', 'requested_qty' => 2]);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'reservation.approved')->count());
        $this->assertSame(1, DB::table('notification_outbox')->where('kind', 'reservation.approved')->count());
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $review['idempotency_key']]);
        $this->assertDatabaseHas('command_receipts', ['idempotency_key' => $winner['idempotency_key']]);
        $capacity = $service->availability($f['requester'], $f['window']);
        $this->assertEquals(0, $capacity['available_qty']);
        $this->assertFalse($capacity['shortage']);
        $this->assertDatabaseCount('equipment_loans', 0);
    }

    public function test_mysql_competing_requests_recheck_the_pool_after_another_approval_and_release(): void
    {
        $this->requireMySql();
        $f = Equipment::pendingDecision();
        $service = app(EquipmentReservationService::class);
        $second = $service->submit($f['requester'], Equipment::command($f, ['requested_qty' => '2']));
        $secondStaff = User::factory()->create();
        Assignments::assign($secondStaff, $f['pool']);
        [, $oldOccurrence] = Bookings::storedGroup($f, ['resource_id' => $f['pool'], 'requested_qty' => 2, 'decision_state' => 'approved'],
            ['starts_at' => '2026-11-20 00:00:00', 'ends_at' => '2026-11-20 00:30:00', 'state' => 'approved']);
        $command = Equipment::decision();
        $this->withOldSnapshot(function (Connection $primary, Connection $other) use ($f, $oldOccurrence, $second, $secondStaff, $service, $command): void {
            $original = DB::getDefaultConnection();
            try {
                DB::setDefaultConnection($other->getName());
                $this->assertSame('approved', $service->decide($secondStaff, $second['group_id'], Equipment::decision())['state']);
                // The five units originally covered both requests. A separate, overdue
                // loan now consumes two units even outside its scheduled interval.
                $other->transaction(function () use ($f, $oldOccurrence, $other): void {
                    $other->table('resources')->where('id', $f['pool'])->lockForUpdate()->firstOrFail();
                    $other->table('equipment_loans')->insert(['occurrence_id' => $oldOccurrence, 'released_qty' => 2,
                        'released_by' => $f['reviewer']->id, 'released_at' => '2026-11-20 00:00:00', 'due_at' => '2026-11-20 00:30:00']);
                });
            } finally {
                DB::setDefaultConnection($original);
            }
            $this->assertSame('pending', $primary->table('reservation_groups')->where('id', $second['group_id'])->value('decision_state'));
            $this->assertSame(0, $primary->table('equipment_loans')->count());
            $this->assertConflict(fn () => $service->decide($f['reviewer'], $f['group'], $command));
        });
        $this->assertDatabaseHas('reservation_groups', ['id' => $second['group_id'], 'decision_state' => 'approved', 'version' => 1]);
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'pending', 'version' => 0]);
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'reservation.approved')->count());
        $this->assertDatabaseMissing('notification_outbox', ['group_id' => $f['group'], 'kind' => 'reservation.approved']);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent InnoDB transactions and repeatable-read snapshots require MySQL.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    private function withOldSnapshot(Closure $interleave): void
    {
        $primary = DB::connection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_decision_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $other->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $primary->table('reservation_groups')->count();
            $interleave($primary, $other);
        } finally {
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
            $this->fail('An expired or stale approval succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame(409, $exception->getStatusCode());
        }
    }
}
