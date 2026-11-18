<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Decisions;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class RoomReservationDecisionTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC'));
    }

    #[DataProvider('failedWrites')]
    public function test_partial_decisions_roll_back_and_retry_with_the_original_key(string $decision, string $verb, string $table): void
    {
        $f = Decisions::pending();
        $command = Decisions::command($decision);
        $before = Bookings::state();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($table, $verb, &$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), $verb) && str_contains($sql, $table)) {
                $injected = true;
                throw new RuntimeException('Synthetic decision write failure');
            }
        });
        try {
            $this->service()->decide($f['reviewer'], $f['group'], $command);
            $this->fail('The write failure did not abort the decision.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic decision write failure', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, Bookings::state());
        $this->assertFalse($this->service()->decide($f['reviewer'], $f['group'], $command)['replayed']);
        $this->assertDatabaseCount('command_receipts', 2);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('notification_outbox', 2);
    }

    public static function failedWrites(): array
    {
        return [
            ['approve', 'update', 'room_claims'], ['reject', 'delete', 'room_claims'],
            ['reject', 'update', 'reservation_occurrences'], ['approve', 'update', 'reservation_groups'],
            ['approve', 'insert', 'audit_events'], ['reject', 'insert', 'notification_outbox'], ['approve', 'insert', 'command_receipts'],
        ];
    }

    public function test_expiry_crossed_during_a_late_write_rolls_back_the_entire_approval(): void
    {
        $f = Decisions::pending();
        $before = Bookings::state();
        $clockAdvanced = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$clockAdvanced): void {
            if (! $clockAdvanced && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'command_receipts')) {
                $clockAdvanced = true;
                $this->travelTo(CarbonImmutable::parse('2026-11-20 01:00:00', 'UTC'));
            }
        });
        $this->assertHttpStatus(409, fn () => $this->service()->decide($f['reviewer'], $f['group'], Decisions::command()));
        $this->assertTrue($clockAdvanced);
        $this->assertSame($before, Bookings::state());
    }

    public function test_mysql_decision_waits_for_the_competing_resource_lock_and_can_retry(): void
    {
        $this->requireMySql();
        $f = Decisions::pending();
        $before = Bookings::state();
        $command = Decisions::command();
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        $primary = DB::connection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'decision_resource_lock']);
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->beginTransaction();
            $other->table('resources')->where('id', $f['room'])->lockForUpdate()->firstOrFail();
            try {
                $this->service()->decide($f['reviewer'], $f['group'], $command);
                $this->fail('Decision bypassed a competing room lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            }
            $this->assertSame(0, $primary->transactionLevel());
            $this->assertSame($before, Bookings::state());
        } finally {
            while ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            DB::purge($other->getName());
            $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
        }
        $this->assertSame('approved', $this->service()->decide($f['reviewer'], $f['group'], $command)['state']);
    }

    #[DataProvider('competingOutcomes')]
    public function test_mysql_stale_staff_review_cannot_overturn_a_committed_outcome(string $winner, string $finalState): void
    {
        $this->requireMySql();
        $f = Decisions::pending();
        $secondApprover = User::factory()->create();
        Decisions::assign($secondApprover, $f['room']);
        $loser = Decisions::command($winner === 'approve' ? 'reject' : 'approve');
        $this->withOldSnapshot(function (Connection $primary, Connection $other) use ($f, $secondApprover, $winner, $loser): void {
            $this->onConnection($other, function () use ($f, $winner, $secondApprover): void {
                if ($winner === 'cancel') {
                    $this->service()->cancel($f['requester'], $f['group'], [
                        'expected_version' => '0', 'idempotency_key' => (string) Str::uuid(), 'reason' => 'Synthetic owner withdrawal.',
                    ]);
                } elseif ($winner === 'expire') {
                    $this->travelTo(CarbonImmutable::parse('2026-11-20 01:00:00', 'UTC'));
                    $this->assertSame(1, $this->service()->expire());
                } else {
                    $this->service()->decide($secondApprover, $f['group'], Decisions::command($winner));
                }
            });
            $this->assertSame('pending', $primary->table('reservation_groups')->value('decision_state'));
            $this->assertHttpStatus(409, fn () => $this->service()->decide($f['reviewer'], $f['group'], $loser));
        });
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => $finalState, 'version' => 1]);
        $this->assertDatabaseHas('reservation_occurrences', ['group_id' => $f['group'], 'state' => $finalState]);
        $this->assertDatabaseCount('audit_events', 2);
        $this->assertDatabaseCount('notification_outbox', 2);
        $this->assertDatabaseCount('command_receipts', $winner === 'expire' ? 1 : 2);
        $this->assertDatabaseCount('room_claims', $winner === 'approve' ? 2 : 0);
    }

    public static function competingOutcomes(): array
    {
        return [['approve', 'approved'], ['reject', 'rejected'], ['cancel', 'cancelled'], ['expire', 'expired']];
    }

    public function test_mysql_old_snapshot_and_warmed_grants_cannot_replay_after_scope_revocation(): void
    {
        $this->requireMySql();
        $f = Decisions::pending();
        $command = Decisions::command();
        $this->service()->decide($f['reviewer'], $f['group'], $command);
        $f['reviewer']->load('permissions', 'roles.permissions');
        $before = Bookings::state();
        $this->withOldSnapshot(function (Connection $primary, Connection $other) use ($f, $command): void {
            $scope = fn (Connection $db) => $db->table('staff_scopes')->where('user_id', $f['reviewer']->id)
                ->where('resource_id', $f['room'])->where('capability', 'reservation.decide-assigned');
            $other->transaction(function () use ($f, $scope, $other): void {
                $other->table('users')->where('id', $f['reviewer']->id)->lockForUpdate()->firstOrFail();
                $other->table('resources')->where('id', $f['room'])->lockForUpdate()->firstOrFail();
                $scope($other)->update(['active' => 0, 'revision' => 1]);
            });
            $this->assertSame(1, (int) $scope($primary)->value('active'));
            $this->assertHttpStatus(404, fn () => $this->service()->decide($f['reviewer'], $f['group'], $command));
        });
        $this->assertSame($before, Bookings::state());
    }

    public function test_mysql_competing_overlap_introduced_after_snapshot_cannot_be_ignored_as_the_candidates_own_hold(): void
    {
        $this->requireMySql();
        $f = Decisions::pending();
        // Two overlapping real submissions cannot both own these unique slots.
        // Place an already-approved overlapping occurrence (no physical claims)
        // on another connection to exercise the separate occurrence conflict check.
        $this->withOldSnapshot(function (Connection $primary, Connection $other) use ($f): void {
            $this->onConnection($other, fn () => Bookings::storedGroup($f, ['decision_state' => 'approved'], ['state' => 'approved']));
            $this->assertSame(1, $primary->table('reservation_groups')->count());
            $this->assertHttpStatus(409, fn () => $this->service()->decide($f['reviewer'], $f['group'], Decisions::command()));
        });
        $this->assertDatabaseHas('reservation_groups', ['id' => $f['group'], 'decision_state' => 'pending']);
        $this->assertSame(1, DB::table('reservation_groups')->where('decision_state', 'approved')->count());
        $this->assertSame(2, DB::table('room_claims')->whereNotNull('pending_expires_at')->count());
        $this->assertDatabaseCount('audit_events', 1);
    }

    private function service(): RoomReservationService
    {
        return app(RoomReservationService::class);
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent InnoDB sessions and repeatable-read snapshots require MySQL.');
        }
    }

    private function withOldSnapshot(Closure $interleave): void
    {
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        $primary = DB::connection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'room_decision_competitor']);
        $this->assertNotSame($primary->getPdo(), $other->getPdo());
        try {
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

    private function onConnection(Connection $connection, Closure $callback): mixed
    {
        $original = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection($connection->getName());

            return $callback();
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    private function assertHttpStatus(int $status, Closure $action): void
    {
        try {
            $action();
            $this->fail('The stale decision unexpectedly succeeded.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }
}
