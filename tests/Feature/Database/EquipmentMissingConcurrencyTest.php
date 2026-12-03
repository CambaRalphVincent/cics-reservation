<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentMissingConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Independent repeatable-read snapshots require InnoDB.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    #[DataProvider('races')]
    public function test_a_competing_missing_command_is_seen_even_from_an_older_snapshot(bool $recovery): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
        $f = Equipment::releasedForMissingReview();
        $service = app(EquipmentReservationService::class);
        $other = User::factory()->create();
        Assignments::assign($other, $f['pool'], ['reservation.view-assigned', 'equipment.condition-assigned', 'equipment.receive-assigned']);
        $occurrence = $f['occurrence'];
        if ($recovery) {
            $preview = $service->previewMissing($f['receiver'], $occurrence, Equipment::missingInput());
            $service->observeMissing($f['receiver'], $occurrence, Equipment::reviewedCustodyCommand($preview));
            $input = Equipment::recoveryInput((string) DB::table('condition_issues')->soleValue('id'));
            $win = Equipment::reviewedCustodyCommand($service->previewRecovery($other, $occurrence, $input));
            $lose = Equipment::reviewedCustodyCommand($service->previewRecovery($f['receiver'], $occurrence, $input));
            $applyWinner = fn () => $service->recoverMissing($other, $occurrence, $win);
            $applyLoser = fn (array $cmd) => $service->recoverMissing($f['receiver'], $occurrence, $cmd);
            $ledger = 'equipment_missing_recoveries';
        } else {
            $win = Equipment::reviewedCustodyCommand($service->previewMissing($other, $occurrence, Equipment::missingInput(2)));
            $lose = Equipment::reviewedCustodyCommand($service->previewReturn($f['receiver'], $occurrence,
                ['good_qty' => '2', 'damaged_qty' => '0', 'condition_notes' => 'Two cameras presented.']));
            $applyWinner = fn () => $service->observeMissing($other, $occurrence, $win);
            $applyLoser = fn (array $cmd) => $service->receive($f['receiver'], $occurrence, $cmd);
            $ledger = 'condition_issues';
        }
        $primary = DB::connection();
        $original = DB::getDefaultConnection();
        $competing = DB::build([...config('database.connections.mysql'), 'name' => 'missing_workflow_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $competing->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(0, $primary->table($ledger)->count());
            DB::setDefaultConnection($competing->getName());
            $applyWinner();
            $currentVersion = (string) $competing->table('equipment_loans')->where('id', $f['loan'])->soleValue('version');
            DB::setDefaultConnection($original);
            $this->assertSame(0, $primary->table($ledger)->count());
            // First reject a stale preview. Then supply the current version: only a
            // current read of this issue can prevent receipt or recovery a second time.
            foreach ([$lose, [...$lose, 'expected_loan_version' => $currentVersion]] as $command) {
                try {
                    $applyLoser($command);
                    $this->fail('A stale snapshot admitted an inconsistent equipment receipt.');
                } catch (HttpExceptionInterface $exception) {
                    $this->assertSame(409, $exception->getStatusCode());
                }
            }
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($competing->getName());
        }
        $this->assertDatabaseCount($ledger, 1);
        $this->assertDatabaseCount('custody_receipts', $recovery ? 1 : 0);
        $this->assertDatabaseCount('inventory_events', 0);
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $lose['idempotency_key']]);
    }

    public static function races(): array
    {
        return ['flag versus ordinary receipt' => [false], 'recovery versus recovery' => [true]];
    }
}
