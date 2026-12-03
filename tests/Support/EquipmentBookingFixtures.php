<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\EquipmentReservationService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EquipmentBookingFixtures
{
    public static function make(array $windowOverrides = []): array
    {
        $room = RoomBookingFixtures::make();
        $pool = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Synthetic camera pool', 'total_qty' => 5, 'unavailable_on_hand' => 0,
        ]);
        $window = [
            'resource_id' => $pool, 'pickup_date' => '2026-11-27', 'pickup_time' => '10:15',
            'due_date' => '2026-11-27', 'due_time' => '11:15', ...$windowOverrides,
        ];
        $input = [
            ...$window, 'user_affiliation_id' => $room['membership'], 'requested_qty' => '3',
            'purpose' => 'Synthetic camera borrowing rehearsal.',
        ];

        return [...$room, 'pool' => $pool, 'window' => $window, 'equipment_input' => $input];
    }

    public static function pendingDecision(array $windowOverrides = []): array
    {
        $fixture = self::make($windowOverrides);
        $saved = app(EquipmentReservationService::class)->submit($fixture['requester'], self::command($fixture));
        RoomDecisionFixtures::assign($fixture['reviewer'], $fixture['pool']);

        return [...$fixture, 'group' => $saved['group_id'], 'reference' => $saved['public_reference']];
    }

    public static function approvedForRelease(array $windowOverrides = []): array
    {
        return self::approvedForCustody('equipment.release-assigned', $windowOverrides);
    }

    public static function approvedForNoShow(array $windowOverrides = []): array
    {
        return self::approvedForCustody('equipment.no-show-assigned', $windowOverrides);
    }

    private static function approvedForCustody(string $ability, array $windowOverrides): array
    {
        $fixture = self::pendingDecision($windowOverrides);
        app(EquipmentReservationService::class)->decide($fixture['reviewer'], $fixture['group'], self::decision());
        $custodian = User::factory()->create();
        RoomDecisionFixtures::assign($custodian, $fixture['pool'], ['reservation.view-assigned', $ability]);
        $occurrence = DB::table('reservation_occurrences')->where('group_id', $fixture['group'])->sole();

        return [...$fixture, 'custodian' => $custodian, 'occurrence' => (string) $occurrence->id];
    }

    public static function releasedForReturn(): array
    {
        $fixture = self::approvedForRelease();
        $receiver = User::factory()->create();
        RoomDecisionFixtures::assign($receiver, $fixture['pool'], ['reservation.view-assigned', 'equipment.receive-assigned']);
        Carbon::setTestNow(Carbon::parse('2026-11-27 10:15', 'Asia/Manila'));
        $release = app(EquipmentReservationService::class)->release($fixture['custodian'], $fixture['occurrence'], self::releaseCommand());

        return [...$fixture, 'receiver' => $receiver, 'loan' => $release['loan_id']];
    }

    public static function releasedForMissingReview(): array
    {
        $fixture = self::releasedForReturn();
        RoomDecisionFixtures::assign($fixture['receiver'], $fixture['pool'], ['equipment.condition-assigned']);

        return $fixture;
    }

    public static function missingInput(int $quantity = 1): array
    {
        return ['quantity' => (string) $quantity, 'reason' => 'The desk count is short.',
            'evidence_ref' => 'Private desk count M-13'];
    }

    public static function recoveryInput(string $issue, int $good = 1, int $damaged = 0): array
    {
        return ['issue_id' => $issue, 'good_qty' => (string) $good, 'damaged_qty' => (string) $damaged,
            'condition_notes' => 'Inspected the recovered cameras.', 'evidence_ref' => 'Private recovery R-17'];
    }

    public static function reviewedCustodyCommand(array $preview): array
    {
        return [...$preview['input'], ...$preview['versions'], 'idempotency_key' => (string) Str::uuid()];
    }

    public static function damagedForInspection(int $good = 1, int $damaged = 2): array
    {
        $fixture = self::releasedForReturn();
        self::recordReturn($fixture, $good, $damaged);
        RoomDecisionFixtures::assign($fixture['receiver'], $fixture['pool'], [
            'equipment.condition-assigned', 'equipment.reconcile-assigned', 'equipment.close-assigned',
        ]);

        return [...$fixture, 'issue' => (string) DB::table('condition_issues')->where('loan_id', $fixture['loan'])->soleValue('id')];
    }

    public static function recordReturn(array $fixture, int $good, int $damaged): void
    {
        $service = app(EquipmentReservationService::class);
        $preview = $service->previewReturn($fixture['receiver'], $fixture['occurrence'], [
            'good_qty' => (string) $good, 'damaged_qty' => (string) $damaged, 'condition_notes' => 'Synthetic desk inspection.',
        ]);
        $service->receive($fixture['receiver'], $fixture['occurrence'], [
            ...$preview['input'], ...$preview['versions'], 'idempotency_key' => (string) Str::uuid(),
        ]);
    }

    public static function releaseCommand(): array
    {
        return ['confirm_release' => '1', 'expected_version' => '1', 'expected_scope_revision' => '0',
            'expected_resource_version' => '0', 'idempotency_key' => (string) Str::uuid()];
    }

    public static function noShowCommand(array $overrides = []): array
    {
        return ['reason' => 'Borrower did not collect the cameras.', 'expected_version' => '1', 'expected_scope_revision' => '0',
            'expected_resource_version' => '0', 'idempotency_key' => (string) Str::uuid(), ...$overrides];
    }

    public static function decision(string $action = 'approve', array $overrides = []): array
    {
        return RoomDecisionFixtures::command($action, ['expected_resource_version' => '0', ...$overrides]);
    }

    public static function largeApprovedPool(array $fixture): void
    {
        DB::table('resources')->where('id', $fixture['pool'])->update(['total_qty' => 5000]);
        $start = '2026-11-27 02:15:00.000000';
        $end = '2026-11-27 03:15:00.000000';
        [$firstGroup, $firstOccurrence] = RoomBookingFixtures::storedGroup($fixture, [
            'resource_id' => $fixture['pool'], 'decision_state' => 'approved', 'requested_qty' => 2,
            'fixed_expiry' => $start, 'pending_reminder_at' => '2026-11-25 01:00:00.000000',
        ], ['starts_at' => $start, 'ends_at' => $end, 'state' => 'approved']);
        $group = (array) DB::table('reservation_groups')->where('id', $firstGroup)->firstOrFail();
        $occurrence = (array) DB::table('reservation_occurrences')->where('id', $firstOccurrence)->firstOrFail();

        // Each booking has its own group and occurrence. Bounded inserts also fit older SQLite parameter limits.
        $perCohort = 1001;
        $lastOffset = $perCohort * 2 - 1;
        foreach (array_chunk(range(1, $lastOffset), 40) as $offsets) {
            $groups = [];
            $occurrences = [];
            $loans = [];
            foreach ($offsets as $offset) {
                $groupId = (int) $firstGroup + $offset;
                $occurrenceId = (int) $firstOccurrence + $offset;
                $groups[] = [...$group, 'id' => $groupId, 'public_reference' => (string) Str::uuid()];
                $occurrences[] = [...$occurrence, 'id' => $occurrenceId, 'group_id' => $groupId];
                if ($offset >= $perCohort) {
                    $loans[] = ['occurrence_id' => $occurrenceId, 'released_qty' => 2, 'released_by' => $fixture['reviewer']->id,
                        'released_at' => $start, 'due_at' => $end];
                }
            }
            DB::table('reservation_groups')->insert($groups);
            DB::table('reservation_occurrences')->insert($occurrences);
            if ($loans !== []) {
                DB::table('equipment_loans')->insert($loans);
            }
        }
        $receiptTime = '2026-11-27 02:20:00.000000';
        $command = DB::table('command_receipts')->insertGetId([
            'actor_id' => $fixture['reviewer']->id, 'operation' => 'custody.receive', 'idempotency_key' => (string) Str::uuid(),
            'payload_hash' => hash('sha256', 'last large-pool receipt'), 'result' => '{}', 'committed_at' => $receiptTime,
        ]);
        $lastLoan = DB::table('equipment_loans')->where('occurrence_id', (int) $firstOccurrence + $lastOffset)->firstOrFail();
        DB::table('custody_receipts')->insert([
            'loan_id' => $lastLoan->id, 'kind' => 'receipt', 'good_delta' => 1, 'damaged_delta' => 0, 'command_id' => $command,
            'actor_id' => $fixture['reviewer']->id, 'observed_at' => $receiptTime, 'recorded_at' => $receiptTime,
        ]);
    }

    public static function command(array $fixture, array $overrides = []): array
    {
        $input = array_replace($fixture['equipment_input'], $overrides);
        $preview = app(EquipmentReservationService::class)->preview($fixture['requester'], $input);

        return [...$input, ...$preview['versions'], 'idempotency_key' => (string) Str::uuid()];
    }
}
