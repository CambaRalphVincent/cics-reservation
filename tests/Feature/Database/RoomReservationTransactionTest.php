<?php

namespace Tests\Feature\Database;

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
use Tests\Support\RoomBookingFixtures as Fixtures;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

// These tests use physical commits, unlike the HTTP suite's RefreshDatabase wrapper.
class RoomReservationTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC'));
    }

    public function test_submission_is_invisible_until_outer_commit_and_outer_rollback_allows_retry(): void
    {
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        $primary = DB::connection();
        $observer = DB::getDriverName() === 'mysql' ? $this->secondary() : null;
        $before = Fixtures::state();
        try {
            $primary->beginTransaction();
            $this->service()->submit($fixture['requester'], $command);
            $this->assertSame(1, $primary->transactionLevel());
            $this->assertDatabaseCount('reservation_groups', 1);
            if ($observer !== null) {
                $this->assertSame($before, Fixtures::state($observer));
            }
            $primary->rollBack();
            $this->assertSame($before, Fixtures::state());
            $primary->beginTransaction();
            $result = $this->service()->submit($fixture['requester'], $command);
            $this->assertFalse($result['replayed']);
            $after = Fixtures::state();
            $primary->commit();
            $this->assertSame($after, Fixtures::state());
            if ($observer !== null) {
                $this->assertSame($after, Fixtures::state($observer));
            }
        } finally {
            $this->rollback($primary);
            if ($observer !== null) {
                $this->close($observer);
            }
        }
    }

    #[DataProvider('failureTables')]
    public function test_each_submission_write_failure_rolls_back_every_effect_and_allows_same_key_retry(string $table): void
    {
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        $before = Fixtures::state();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use ($table, &$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, $table)) {
                $injected = true;
                throw new RuntimeException('Synthetic reservation write failure');
            }
        });
        try {
            $this->service()->submit($fixture['requester'], $command);
            $this->fail('The injected storage failure was suppressed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic reservation write failure', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame(0, DB::connection()->transactionLevel());
        $this->assertSame($before, Fixtures::state());
        $this->assertFalse($this->service()->submit($fixture['requester'], $command)['replayed']);
        $this->assertDatabaseCount('reservation_groups', 1);
        $this->assertDatabaseCount('room_claims', 2);
    }

    public static function failureTables(): array
    {
        return array_map(fn ($table) => [$table], ['reservation_occurrences', 'room_claims', 'audit_events', 'notification_outbox', 'command_receipts']);
    }

    public function test_cancellation_failure_restores_claims_state_and_history(): void
    {
        $fixture = Fixtures::make();
        $submitted = $this->service()->submit($fixture['requester'], Fixtures::command($fixture));
        $command = ['expected_version' => '0', 'reason' => 'Synthetic cancellation', 'idempotency_key' => (string) Str::uuid()];
        $before = Fixtures::state();
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$injected): void {
            if (! $injected && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'notification_outbox')) {
                $injected = true;
                throw new RuntimeException('Synthetic cancellation notification failure');
            }
        });
        try {
            $this->service()->cancel($fixture['requester'], $submitted['group_id'], $command);
            $this->fail('Cancellation suppressed the injected failure.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic cancellation notification failure', $exception->getMessage());
        }
        $this->assertTrue($injected);
        $this->assertSame($before, Fixtures::state());
        $this->assertFalse($this->service()->cancel($fixture['requester'], $submitted['group_id'], $command)['replayed']);
        $this->assertDatabaseCount('room_claims', 0);
    }

    public function test_mysql_configuration_requester_and_resource_locks_block_submission_until_release(): void
    {
        $this->requireMySql();
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        $primary = DB::connection();
        $blocker = $this->secondary();
        $timeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $before = Fixtures::state();
        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            foreach (['system_settings' => '1', 'users' => (string) $fixture['requester']->id, 'resources' => $fixture['room']] as $table => $id) {
                $blocker->beginTransaction();
                try {
                    $blocker->table($table)->where('id', $id)->lockForUpdate()->first();
                    try {
                        $this->service()->submit($fixture['requester'], $command);
                        $this->fail('Submission bypassed a required transaction lock.');
                    } catch (QueryException $exception) {
                        $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
                    }
                    $this->assertSame(0, $primary->transactionLevel());
                    $this->assertSame($before, Fixtures::state());
                } finally {
                    $this->rollback($blocker);
                }
            }
        } finally {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$timeout);
            $this->close($blocker);
        }
        $this->assertFalse($this->service()->submit($fixture['requester'], $command)['replayed']);
    }

    public function test_mysql_competing_room_claim_is_visible_beyond_an_old_empty_snapshot(): void
    {
        $this->requireMySql();
        $fixture = Fixtures::make();
        [$other, $membership] = Fixtures::additionalRequester($fixture['reviewer'], $fixture['affiliation']);
        $otherFixture = [...$fixture, 'requester' => $other, 'membership' => $membership,
            'input' => [...$fixture['input'], 'user_affiliation_id' => $membership]];
        $first = Fixtures::command($fixture);
        $second = Fixtures::command($otherFixture);
        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($fixture, $other, $first, $second): void {
            $this->onConnection($competitor, fn () => $this->service()->submit($other, $second));
            $this->assertSame(0, $primary->table('reservation_groups')->count());
            $this->assertStatus(409, fn () => $this->service()->submit($fixture['requester'], $first));
        });
        $this->assertDatabaseCount('reservation_groups', 1);
        $this->assertDatabaseCount('room_claims', 2);
    }

    public function test_mysql_competing_third_pending_group_prevents_a_fourth_from_an_old_snapshot(): void
    {
        $this->requireMySql();
        $fixture = Fixtures::make();
        $equipment = (string) DB::table('resources')->insertGetId(['kind' => 'equipment', 'label' => 'Synthetic quota pool', 'total_qty' => 5, 'unavailable_on_hand' => 0]);
        Fixtures::storedGroup($fixture, ['resource_id' => $equipment]);
        Fixtures::storedGroup($fixture, ['resource_id' => $equipment]);
        $otherRoom = (string) DB::table('resources')->insertGetId(['kind' => 'room', 'label' => 'Synthetic second room']);
        DB::table('schedule_imports')->where('id', $fixture['import'])->update([
            'reviewed_room_ids' => json_encode([$fixture['room'], $otherRoom], JSON_THROW_ON_ERROR),
        ]);
        $first = Fixtures::command($fixture);
        $second = Fixtures::command($fixture, ['resource_id' => $otherRoom]);
        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($fixture, $first, $second): void {
            $this->onConnection($competitor, fn () => $this->service()->submit($fixture['requester'], $second));
            $this->assertSame(2, $primary->table('reservation_groups')->count());
            $this->assertStatus(409, fn () => $this->service()->submit($fixture['requester'], $first));
        });
        $this->assertDatabaseCount('reservation_groups', 3);
        $this->assertDatabaseCount('room_claims', 2);
    }

    public function test_mysql_committed_receipt_replays_from_an_older_empty_snapshot(): void
    {
        $this->requireMySql();
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($fixture, $command): void {
            $first = $this->onConnection($competitor, fn () => $this->service()->submit($fixture['requester'], $command));
            $this->assertSame(0, $primary->table('command_receipts')->count());
            $again = $this->service()->submit($fixture['requester'], $command);
            $this->assertTrue($again['replayed']);
            $this->assertSame($first['group_id'], $again['group_id']);
            $primary->commit();
        });
        $this->assertDatabaseCount('reservation_groups', 1);
        $this->assertDatabaseCount('command_receipts', 1);
    }

    public function test_mysql_committed_membership_withdrawal_is_seen_after_waits_even_from_an_old_snapshot(): void
    {
        $this->requireMySql();
        $fixture = Fixtures::make();
        $command = Fixtures::command($fixture);
        $this->withOldSnapshot(function (Connection $primary, Connection $competitor) use ($fixture, $command): void {
            $competitor->transaction(function () use ($competitor, $fixture): void {
                $competitor->table('users')->where('id', $fixture['requester']->id)->lockForUpdate()->first();
                $competitor->table('affiliations')->where('id', $fixture['affiliation'])->lockForUpdate()->first();
                $competitor->table('user_affiliations')->where('id', $fixture['membership'])->lockForUpdate()->first();
                $competitor->table('user_affiliations')->where('id', $fixture['membership'])->update(['withdrawn_at' => '2026-11-16 08:00:00.000000']);
            });
            $this->assertNull($primary->table('user_affiliations')->where('id', $fixture['membership'])->value('withdrawn_at'));
            $this->assertStatus(403, fn () => $this->service()->submit($fixture['requester'], $command));
        });
        $this->assertDatabaseCount('reservation_groups', 0);
    }

    private function service(): RoomReservationService
    {
        return app(RoomReservationService::class);
    }

    private function assertStatus(int $status, Closure $action): void
    {
        try {
            $action();
            $this->fail('A conflicting reservation operation was accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('SQLite cannot reproduce MySQL independent session row locks and repeatable-read snapshots.');
        }
    }

    private function secondary(): Connection
    {
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
        $connection = DB::build([...config('database.connections.mysql'), 'name' => 'room_booking_competitor']);
        $this->assertNotSame(DB::connection()->getPdo(), $connection->getPdo());

        return $connection;
    }

    private function onConnection(Connection $connection, Closure $action): mixed
    {
        $original = DB::getDefaultConnection();
        try {
            DB::setDefaultConnection($connection->getName());

            return $action();
        } finally {
            DB::setDefaultConnection($original);
        }
    }

    private function withOldSnapshot(Closure $interleave): void
    {
        $primary = DB::connection();
        $competitor = $this->secondary();
        $isolation = str_replace('-', ' ', strtoupper((string) $primary->selectOne('SELECT @@SESSION.transaction_isolation AS isolation_level')->isolation_level));
        $this->assertContains($isolation, ['READ UNCOMMITTED', 'READ COMMITTED', 'REPEATABLE READ', 'SERIALIZABLE']);
        try {
            $primary->statement('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            Fixtures::state($primary);
            // Controlled overlapping-session snapshots test fresh locking reads. They
            // are not a benchmark or an exhaustive simultaneous-worker schedule.
            $interleave($primary, $competitor);
        } finally {
            $this->rollback($primary);
            $primary->statement('SET SESSION TRANSACTION ISOLATION LEVEL '.$isolation);
            $this->close($competitor);
        }
    }

    private function rollback(Connection $connection): void
    {
        while ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    private function close(Connection $connection): void
    {
        try {
            $this->rollback($connection);
        } finally {
            DB::purge($connection->getName());
        }
    }
}
