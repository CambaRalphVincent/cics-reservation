<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomBookingFixtures as Bookings;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentReturnTransactionTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
    }

    public function test_replay_after_a_later_return_preserves_the_original_result_and_cannot_apply_damage_twice(): void
    {
        $f = Equipment::releasedForReturn();
        $service = app(EquipmentReservationService::class);
        $first = $this->command($f, 0, 1);
        $result = $service->receive($f['receiver'], $f['occurrence'], $first);
        $this->assertFalse($result['replayed']);
        $this->assertSame(2, $result['outstanding_after']);
        $second = $this->command($f, 2, 0);
        $service->receive($f['receiver'], $f['occurrence'], $second);
        $replay = $service->receive($f['receiver'], $f['occurrence'], $first);
        $this->assertTrue($replay['replayed']);
        $this->assertEquals([...$result, 'replayed' => true], $replay);
        $this->assertSame($result['recorded_at'], $replay['recorded_at']);
        $this->assertSame(2, $replay['outstanding_after']);
        $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'],
            [...$first, 'condition_notes' => 'Different evidence from the preview.']), 409);
        $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'],
            [...$first, 'idempotency_key' => (string) Str::uuid()]), 409);
        $f['receiver']->revokePermissionTo('equipment.receive-assigned');
        $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'], $first), 404);
        $this->assertDatabaseHas('equipment_loans', ['id' => $f['loan'], 'version' => 2, 'closed_at' => null]);
        $this->assertDatabaseCount('custody_receipts', 2);
        $this->assertDatabaseCount('inventory_events', 1);
        $this->assertDatabaseCount('condition_issues', 1);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'unavailable_on_hand' => 1]);
        $this->assertSame(2, DB::table('command_receipts')->where('operation', 'custody.receive')->count());
        $this->assertSame(2, DB::table('audit_events')->where('event_type', 'equipment.returned')->count());
    }

    public function test_a_late_write_failure_rolls_back_receipt_damage_stock_and_audit_and_allows_retry(): void
    {
        $f = Equipment::releasedForReturn();
        $command = $this->command($f, 1, 1);
        $before = Bookings::state();
        $loan = (array) DB::table('equipment_loans')->where('id', $f['loan'])->sole();
        $pool = (array) DB::table('resources')->where('id', $f['pool'])->sole();
        $service = app(EquipmentReservationService::class);
        $inject = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$inject): void {
            if ($inject && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'audit_events')) {
                $inject = false;
                throw new RuntimeException('Synthetic return history write failed.');
            }
        });
        try {
            $service->receive($f['receiver'], $f['occurrence'], $command);
            $this->fail('The return survived a failed write.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic return history write failed.', $exception->getMessage());
        }
        $this->assertFalse($inject);
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, Bookings::state());
        $this->assertDatabaseHas('equipment_loans', $loan);
        $this->assertDatabaseHas('resources', $pool);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseCount('condition_issues', 0);
        $this->assertDatabaseCount('inventory_events', 0);
        $this->assertFalse($service->receive($f['receiver'], $f['occurrence'], $command)['replayed']);
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseCount('condition_issues', 1);
        $this->assertDatabaseCount('inventory_events', 1);
    }

    public function test_the_borrower_cannot_confirm_their_own_return_even_with_both_grants_on_the_pool(): void
    {
        $f = Equipment::releasedForReturn();
        $command = $this->command($f, 1, 0);
        Assignments::assign($f['requester'], $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        $this->assertRejected(fn () => app(EquipmentReservationService::class)->receive($f['requester'], $f['occurrence'], $command), 403);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertDatabaseMissing('audit_events', ['event_type' => 'equipment.returned']);
    }

    public function test_loan_pool_and_scope_version_changes_each_invalidate_a_pending_confirmation(): void
    {
        $f = Equipment::releasedForReturn();
        $command = $this->command($f, 1, 1);
        $service = app(EquipmentReservationService::class);
        foreach (['expected_loan_version', 'expected_resource_version', 'expected_scope_revision'] as $field) {
            $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'], [...$command, $field => '5']), 409);
        }
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->assertFalse($service->receive($f['receiver'], $f['occurrence'], $command)['replayed']);
        $this->assertDatabaseHas('resources', ['id' => $f['pool'], 'unavailable_on_hand' => 1]);
    }

    public function test_receipts_cannot_predate_handover_but_retiring_the_pool_preserves_the_obligation(): void
    {
        $f = Equipment::releasedForReturn();
        $service = app(EquipmentReservationService::class);
        $first = $this->command($f, 1, 1);
        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:14:59', 'Asia/Manila'));
        $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'], $first), 409);
        $this->assertDatabaseCount('custody_receipts', 0);
        $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00', 'Asia/Manila'));
        DB::table('resources')->where('id', $f['pool'])->update(['retired_at' => now()->utc(), 'version' => 1]);
        $command = $this->command($f, 1, 1);
        $result = $service->receive($f['receiver'], $f['occurrence'], $command);
        $this->assertSame(1, $result['outstanding_after']);
        $this->assertDatabaseHas('custody_receipts', ['loan_id' => $f['loan'], 'good_delta' => 1, 'damaged_delta' => 1]);
    }

    public function test_mysql_preserves_large_internal_ids_when_linking_a_damaged_unit_to_its_receipt(): void
    {
        $this->requireMySql();
        $f = Equipment::releasedForReturn();
        // Disposable migrated tables exercise native unsigned IDs above the PHP integer range.
        DB::statement('ALTER TABLE command_receipts AUTO_INCREMENT = 9223372036854775808');
        DB::statement('ALTER TABLE custody_receipts AUTO_INCREMENT = 9223372036854775810');
        $command = $this->command($f, 0, 1);
        app(EquipmentReservationService::class)->receive($f['receiver'], $f['occurrence'], $command);
        $recorded = DB::table('command_receipts')->where('idempotency_key', $command['idempotency_key'])->sole();
        $receipt = DB::table('custody_receipts')->where('loan_id', $f['loan'])->sole();
        $this->assertSame('9223372036854775808', (string) $recorded->id);
        $this->assertSame('9223372036854775810', (string) $receipt->id);
        $this->assertSame((string) $recorded->id, (string) $receipt->command_id);
        $this->assertDatabaseHas('condition_issues', ['receipt_id' => $receipt->id]);
        $this->assertDatabaseHas('inventory_events', ['receipt_id' => $receipt->id, 'command_id' => $recorded->id]);
    }

    public function test_mysql_cannot_receive_more_than_the_outstanding_quantity_from_an_old_snapshot(): void
    {
        $this->requireMySql();
        $f = Equipment::releasedForReturn();
        $service = app(EquipmentReservationService::class);
        $winner = User::factory()->create();
        Assignments::assign($winner, $f['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        $first = $this->command([...$f, 'receiver' => $winner], 2, 0);
        $second = $this->command($f, 0, 2);
        $primary = DB::connection();
        $original = DB::getDefaultConnection();
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_return_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $other->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table('custody_receipts')->count());
            DB::setDefaultConnection($other->getName());
            $service->receive($winner, $f['occurrence'], $first);
            $currentVersion = (string) $other->table('equipment_loans')->where('id', $f['loan'])->soleValue('version');
            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table('custody_receipts')->count());
            $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'], $second), 409);
            // Even with the new version, a stale consistent read must not admit both receipts.
            $this->assertRejected(fn () => $service->receive($f['receiver'], $f['occurrence'],
                [...$second, 'expected_loan_version' => $currentVersion]), 409);
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($other->getName());
        }
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseHas('custody_receipts', ['loan_id' => $f['loan'], 'actor_id' => $winner->id, 'good_delta' => 2]);
        $this->assertDatabaseCount('condition_issues', 0);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $second['idempotency_key']]);
    }

    public function test_mysql_return_waits_for_the_pool_lock_before_changing_what_may_be_booked(): void
    {
        $this->requireMySql();
        $f = Equipment::releasedForReturn();
        $command = $this->command($f, 1, 1);
        $primary = DB::connection();
        $originalTimeout = (int) $primary->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds')->seconds;
        $other = DB::build([...config('database.connections.mysql'), 'name' => 'equipment_return_pool_reader']);
        try {
            $primary->statement('SET SESSION innodb_lock_wait_timeout = 1');
            $other->beginTransaction();
            $other->table('resources')->where('id', $f['pool'])->sharedLock()->firstOrFail();
            try {
                app(EquipmentReservationService::class)->receive($f['receiver'], $f['occurrence'], $command);
                $this->fail('A return committed while another transaction held a shared pool lock.');
            } catch (QueryException $exception) {
                $this->assertSame(1205, (int) ($exception->errorInfo[1] ?? 0));
            }
            $this->assertDatabaseCount('custody_receipts', 0);
            $this->assertDatabaseCount('condition_issues', 0);
            $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $command['idempotency_key']]);
        } finally {
            if ($other->transactionLevel() > 0) {
                $other->rollBack();
            }
            DB::purge($other->getName());
            $primary->statement('SET SESSION innodb_lock_wait_timeout = '.$originalTimeout);
        }
        $this->assertFalse(app(EquipmentReservationService::class)->receive($f['receiver'], $f['occurrence'], $command)['replayed']);
    }

    private function command(array $f, int $good, int $damaged): array
    {
        $input = ['good_qty' => (string) $good, 'damaged_qty' => (string) $damaged, 'condition_notes' => 'Counted at the desk.'];
        $preview = app(EquipmentReservationService::class)->previewReturn($f['receiver'], $f['occurrence'], $input);

        return [...$preview['input'], ...$preview['versions'], 'idempotency_key' => (string) Str::uuid()];
    }

    private function assertRejected(callable $action, int $status): void
    {
        try {
            $action();
            $this->fail('An invalid return was accepted.');
        } catch (HttpExceptionInterface $exception) {
            $this->assertSame($status, $exception->getStatusCode());
        }
    }

    private function requireMySql(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent transactions require InnoDB.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }
}
