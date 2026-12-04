<?php

namespace Tests\Feature\Database;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\EquipmentBookingFixtures as Equipment;
use Tests\Support\RoomDecisionFixtures as Assignments;
use Tests\Support\TestEnvironment;
use Tests\TestCase;

class EquipmentReceiptCorrectionConcurrencyTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('This race needs independent InnoDB repeatable-read snapshots.');
        }
        TestEnvironment::assertSafeConfiguration(config(), (string) getenv('DB_CONNECTION'));
    }

    public function test_two_staff_recounting_the_same_receipt_cannot_apply_the_same_reduction_twice(): void
    {
        $this->beforeApplicationDestroyed(fn () => $this->truncateTablesForAllConnections());
        $this->travelTo(CarbonImmutable::parse('2026-11-20 09:00', 'Asia/Manila'));
        $f = Equipment::releasedForReturn();
        Equipment::recordReturn($f, 3, 0);
        Assignments::assign($f['receiver'], $f['pool'], ['equipment.correct-assigned']);
        $otherActor = User::factory()->create();
        Assignments::assign($otherActor, $f['pool'], ['reservation.view-assigned', 'equipment.correct-assigned']);
        $service = app(EquipmentReservationService::class);
        $occurrence = $f['occurrence'];
        $receipt = (string) DB::table('custody_receipts')->where('loan_id', $f['loan'])->soleValue('id');
        $input = ['receipt_id' => $receipt, 'corrected_good_qty' => '2', 'reason' => 'Two cameras present at recount.',
            'evidence_ref' => 'SYNTHETIC-RECOUNT-47'];
        $first = Equipment::reviewedCustodyCommand($service->previewReceiptCorrection($otherActor, $occurrence, $input));
        $second = Equipment::reviewedCustodyCommand($service->previewReceiptCorrection($f['receiver'], $occurrence, $input));

        $original = DB::getDefaultConnection();
        $primary = DB::connection();
        $competitor = DB::build([...config('database.connections.mysql'), 'name' => 'receipt_correction_competitor']);
        try {
            $this->assertNotSame($primary->getPdo(), $competitor->getPdo());
            $primary->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $primary->beginTransaction();
            $this->assertSame(1, $primary->table('custody_receipts')->count());
            DB::setDefaultConnection($competitor->getName());
            $service->correctReceipt($otherActor, $occurrence, $first);
            $currentVersion = (string) $competitor->table('equipment_loans')->where('id', $f['loan'])->soleValue('version');

            DB::setDefaultConnection($original);
            $this->assertSame(1, $primary->table('custody_receipts')->count());
            // The first attempt has the stale review. The second has the current version but
            // still sees the old snapshot on ordinary reads. The ledger must be read under lock.
            foreach ([$second, [...$second, 'expected_loan_version' => $currentVersion]] as $command) {
                try {
                    $service->correctReceipt($f['receiver'], $occurrence, $command);
                    $this->fail('Two operators applied the same recount.');
                } catch (HttpExceptionInterface $error) {
                    $this->assertSame(409, $error->getStatusCode());
                }
            }
        } finally {
            DB::setDefaultConnection($original);
            while ($primary->transactionLevel() > 0) {
                $primary->rollBack();
            }
            DB::purge($competitor->getName());
        }
        $this->assertSame(1, DB::table('custody_receipts')->where('corrects_id', $receipt)->count());
        $this->assertEquals(2, DB::table('custody_receipts')->where('loan_id', $f['loan'])->sum('good_delta'));
        $this->assertSame(1, DB::table('audit_events')->where('event_type', 'equipment.receipt-corrected')->count());
        $this->assertDatabaseMissing('command_receipts', ['idempotency_key' => $second['idempotency_key']]);
    }
}
