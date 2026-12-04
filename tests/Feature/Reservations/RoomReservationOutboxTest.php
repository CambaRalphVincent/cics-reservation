<?php

namespace Tests\Feature\Reservations;

use App\Services\EquipmentReservationService;
use App\Services\RoomBookingPolicy;
use App\Services\RoomReservationOutbox;
use App\Services\RoomReservationService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\EquipmentBookingFixtures;
use Tests\Support\RoomBookingFixtures;
use Tests\Support\RoomDecisionFixtures;
use Tests\TestCase;

// Physical commits are necessary: a Feature-wide wrapping transaction must not
// disguise sending mail for state that can still be rolled back.
class RoomReservationOutboxTest extends TestCase
{
    use DatabaseMigrations;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(CarbonImmutable::parse('2026-11-16 08:00:00', 'UTC'));
    }

    public function test_submission_only_persists_mail_and_explicit_delivery_sends_once_after_commit(): void
    {
        $fixture = RoomBookingFixtures::make();
        $transport = $this->transport();
        $result = app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $this->assertSame(0, DB::transactionLevel());
        $this->assertCount(0, $transport->messages());
        $this->assertDatabaseCount('notification_outbox', 1);
        $business = $this->businessState();

        $counts = app(RoomReservationOutbox::class)->deliver();
        $this->assertSame(['sent' => 1, 'failed' => 0, 'suppressed' => 0, 'skipped' => 0], $counts);
        $this->assertCount(1, $transport->messages());
        $mail = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame($fixture['requester']->email, $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString($result['public_reference'], $mail->getTextBody());
        $this->assertStringContainsString('Pending', $mail->getTextBody());
        $this->assertStringNotContainsString($fixture['input']['purpose'], $mail->getTextBody());
        $this->assertStringNotContainsString($fixture['requester']->name, $mail->getTextBody());
        $this->assertSame('sent', DB::table('notification_outbox')->value('delivery_state'));
        $this->assertSame('1', (string) DB::table('notification_outbox')->value('attempts'));
        $this->assertNotNull(DB::table('notification_outbox')->value('delivered_at'));
        $this->assertSame($business, $this->businessState());
        $this->assertSame(['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'skipped' => 0], app(RoomReservationOutbox::class)->deliver());
        $this->assertCount(1, $transport->messages());
    }

    public static function decisions(): array
    {
        return [
            'room approval' => [false, 'approve', 'Approved'],
            'room rejection' => [false, 'reject', 'Rejected'],
            'equipment approval' => [true, 'approve', 'Approved'],
            'equipment rejection' => [true, 'reject', 'Rejected'],
        ];
    }

    #[DataProvider('decisions')]
    public function test_decision_notice_uses_the_saved_outcome_and_keeps_review_details_private(bool $equipment, string $decision, string $status): void
    {
        $fixture = $equipment ? EquipmentBookingFixtures::pendingDecision() : RoomDecisionFixtures::pending();
        $transport = $this->transport();
        $outbox = app(RoomReservationOutbox::class);
        $this->assertSame(1, $outbox->deliver(equipment: $equipment)['sent']);
        $transport->flush();

        $reason = 'Private synthetic paper review details.';
        $command = $equipment
            ? EquipmentBookingFixtures::decision($decision, ['reason' => $reason])
            : RoomDecisionFixtures::command($decision, ['reason' => $reason]);
        $service = $equipment ? app(EquipmentReservationService::class) : app(RoomReservationService::class);
        $service->decide($fixture['reviewer'], $fixture['group'], $command);
        $service->decide($fixture['reviewer'], $fixture['group'], $command);
        $this->assertSame(0, $outbox->deliver(equipment: ! $equipment)['sent']);
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $outbox->deliver(equipment: $equipment)['sent']);
        $this->assertSame(0, $outbox->deliver(equipment: $equipment)['sent']);
        $this->assertCount(1, $transport->messages());

        $message = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame($fixture['requester']->email, $message->getTo()[0]->getAddress());
        $this->assertStringContainsString($fixture['reference'], $message->getTextBody());
        $this->assertStringContainsString($status, $message->getTextBody());
        $this->assertStringNotContainsString($reason, $message->getTextBody());
        $this->assertStringNotContainsString($fixture[$equipment ? 'equipment_input' : 'input']['purpose'], $message->getTextBody());
    }

    public function test_replaying_equipment_release_queues_one_checkout_notice_for_the_borrower(): void
    {
        $fixture = EquipmentBookingFixtures::approvedForRelease();
        $outbox = app(RoomReservationOutbox::class);
        $transport = $this->transport();
        $this->assertSame(2, $outbox->deliver(equipment: true)['sent']);
        $transport->flush();

        $this->travelTo(CarbonImmutable::parse('2026-11-27 10:15', 'Asia/Manila'));
        $service = app(EquipmentReservationService::class);
        $command = EquipmentBookingFixtures::releaseCommand();
        $this->assertFalse($service->release($fixture['custodian'], $fixture['occurrence'], $command)['replayed']);
        $notices = DB::table('notification_outbox')->where('kind', 'equipment.released');
        $notice = $notices->sole();
        $this->assertEquals($fixture['requester']->id, $notice->recipient_id);
        $this->assertEquals($fixture['group'], $notice->group_id);
        $this->assertEquals($fixture['occurrence'], $notice->occurrence_id);
        $this->assertSame('pending', $notice->delivery_state);
        $this->assertDatabaseHas('audit_events', ['id' => $notice->audit_event_id, 'event_type' => 'equipment.released']);

        $this->assertTrue($service->release($fixture['custodian'], $fixture['occurrence'], $command)['replayed']);
        $this->assertSame($notice->id, $notices->sole()->id);
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $outbox->deliver(equipment: true)['sent']);
        $this->assertSame(0, $outbox->deliver(equipment: true)['sent']);
        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame([$fixture['requester']->email], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertStringContainsString($fixture['reference'], $message->getTextBody());
        $this->assertStringContainsString('Checked out', $message->getTextBody());
    }

    public function test_replaying_a_partial_return_queues_one_notice_for_the_borrower(): void
    {
        $fixture = EquipmentBookingFixtures::releasedForReturn();
        $outbox = app(RoomReservationOutbox::class);
        $transport = $this->transport();
        $this->assertSame(3, $outbox->deliver(equipment: true)['sent']);
        $transport->flush();

        $service = app(EquipmentReservationService::class);
        $receiver = $fixture['receiver'];
        $occurrence = $fixture['occurrence'];
        $input = ['good_qty' => '1', 'damaged_qty' => '0', 'condition_notes' => 'Synthetic desk inspection.'];
        $preview = $service->previewReturn($receiver, $occurrence, $input);
        $command = EquipmentBookingFixtures::reviewedCustodyCommand($preview);
        $notices = DB::table('notification_outbox')->where('kind', 'equipment.partial-receipt');
        $this->assertFalse($notices->exists());
        $result = $service->receive($receiver, $occurrence, $command);
        $this->assertFalse($result['replayed']);
        $this->assertSame(2, $result['outstanding_after']);
        $notice = $notices->sole();
        $this->assertEquals($fixture['requester']->id, $notice->recipient_id);
        $this->assertEquals($occurrence, $notice->occurrence_id);
        $this->assertSame('pending', $notice->delivery_state);
        $this->assertDatabaseHas('audit_events', ['id' => $notice->audit_event_id, 'event_type' => 'equipment.returned',
            'subject_id' => $fixture['group']]);

        $this->assertTrue($service->receive($receiver, $occurrence, $command)['replayed']);
        $this->assertSame($notice->id, $notices->sole()->id);
        $this->assertDatabaseCount('custody_receipts', 1);
        $next = $service->previewReturn($receiver, $occurrence, $input);
        $this->assertSame(2, $next['outstanding_before']);
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $outbox->deliver(equipment: true)['sent']);
        $message = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame([$fixture['requester']->email], array_map(fn ($address) => $address->getAddress(), $message->getTo()));
        $this->assertStringContainsString($fixture['reference'], $message->getTextBody());
        $this->assertStringContainsString('Partial receipt', $message->getTextBody());
        $this->assertStringNotContainsString($input['condition_notes'], $message->getTextBody());

        // A second physical receipt leaves this loan partially returned.
        $service->receive($receiver, $occurrence, EquipmentBookingFixtures::reviewedCustodyCommand($next));
        $this->assertSame($notice->id, $notices->sole()->id);
        $this->assertSame(0, $outbox->deliver(equipment: true)['sent']);
        $this->assertCount(1, $transport->messages());
    }

    public static function finalReturnConditions(): array
    {
        return [
            'all units good' => [3, 0, 'equipment.final-receipt', 'Returned'],
            'final receipt includes damage' => [2, 1, 'equipment.final-receipt-review-needed', 'Received / review needed'],
        ];
    }

    #[DataProvider('finalReturnConditions')]
    public function test_replaying_a_final_return_sends_one_saved_outcome_to_the_borrower(int $good, int $damaged, string $kind, string $status): void
    {
        $fixture = EquipmentBookingFixtures::releasedForReturn();
        $service = app(EquipmentReservationService::class);
        $outbox = app(RoomReservationOutbox::class);
        $transport = $this->transport();
        $this->assertSame(3, $outbox->deliver(equipment: true)['sent']);
        $transport->flush();

        $actor = $fixture['receiver'];
        $occurrence = $fixture['occurrence'];
        $input = ['good_qty' => $good, 'damaged_qty' => $damaged, 'condition_notes' => 'Synthetic final desk inspection.'];
        $command = EquipmentBookingFixtures::reviewedCustodyCommand($service->previewReturn($actor, $occurrence, $input));
        $this->assertDatabaseMissing('notification_outbox', ['delivery_state' => 'pending']);
        $result = $service->receive($actor, $occurrence, $command);
        $this->assertFalse($result['replayed']);
        $this->assertSame(0, $result['outstanding_after']);
        $notice = DB::table('notification_outbox')->where('delivery_state', 'pending')->sole();
        $this->assertSame($kind, $notice->kind);
        $this->assertEquals($occurrence, $notice->occurrence_id);
        $this->assertEquals($fixture['requester']->id, $notice->recipient_id);
        $this->assertDatabaseHas('audit_events', ['id' => $notice->audit_event_id,
            'event_type' => 'equipment.returned', 'subject_id' => $fixture['group']]);

        $this->assertTrue($service->receive($actor, $occurrence, $command)['replayed']);
        $this->assertSame($notice->id, DB::table('notification_outbox')->where('delivery_state', 'pending')->soleValue('id'));
        $this->assertDatabaseCount('custody_receipts', 1);
        $this->assertDatabaseHas('equipment_loans', ['id' => $fixture['loan'], 'closed_at' => null]);
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $outbox->deliver(equipment: true)['sent']);
        $this->assertSame(0, $outbox->deliver(equipment: true)['sent']);
        $mail = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame([$fixture['requester']->email], array_map(fn ($address) => $address->getAddress(), $mail->getTo()));
        $this->assertStringContainsString($fixture['reference'], $mail->getTextBody());
        $this->assertStringContainsString('recorded status: '.$status.'.', $mail->getTextBody());
        $this->assertStringNotContainsString($input['condition_notes'], $mail->getTextBody());
    }

    public static function finalReturnRepairTiming(): array
    {
        return [
            'repair before final receipt' => [true, 'Returned'],
            'repair after final receipt and before delivery' => [false, 'Received / review needed'],
        ];
    }

    #[DataProvider('finalReturnRepairTiming')]
    public function test_final_return_notice_uses_the_earlier_damage_state_at_receipt_time(bool $repairBeforeReceipt, string $status): void
    {
        try {
            $this->assertFinalReceiptStatusAfterRepair($repairBeforeReceipt, $status);
        } finally {
            // A committed repair protects the restoration ledger from migration rollback.
            // Rebuild the disposable schema before DatabaseMigrations tears it down.
            $this->refreshTestDatabase();
        }
    }

    private function assertFinalReceiptStatusAfterRepair(bool $repairBeforeReceipt, string $status): void
    {
        $fixture = EquipmentBookingFixtures::damagedForInspection(0, 1);
        $service = app(EquipmentReservationService::class);
        $outbox = app(RoomReservationOutbox::class);
        $transport = $this->transport();
        $this->assertSame(4, $outbox->deliver(equipment: true)['sent']);
        $transport->flush();

        $actor = $fixture['receiver'];
        $occurrence = $fixture['occurrence'];
        $repair = function () use ($service, $actor, $occurrence, $fixture): void {
            $preview = $service->previewRepair($actor, $occurrence, [
                'issue_id' => $fixture['issue'], 'quantity' => '1', 'action' => 'repair',
                'reason' => 'Synthetic inspection passed.', 'evidence_ref' => 'Private workshop ticket 19',
            ]);
            $result = $service->repair($actor, $occurrence, EquipmentBookingFixtures::reviewedCustodyCommand($preview));
            $this->assertSame(0, $result['remaining_issue_qty']);
        };

        if ($repairBeforeReceipt) {
            $repair();
        }
        $this->travel(1)->minutes();
        EquipmentBookingFixtures::recordReturn($fixture, 2, 0);
        if (! $repairBeforeReceipt) {
            $this->travel(1)->minutes();
            $repair();
        }

        $this->assertSame(0, $service->previewClosure($actor, $occurrence, [])['outstanding_qty']);
        $this->assertDatabaseHas('equipment_loans', ['id' => $fixture['loan'], 'closed_at' => null]);
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $outbox->deliver(equipment: true)['sent']);
        $mail = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame($fixture['requester']->email, $mail->getTo()[0]->getAddress());
        $this->assertStringContainsString('recorded status: '.$status.'.', $mail->getTextBody());
        $this->assertStringNotContainsString('Private workshop ticket 19', $mail->getTextBody());
    }

    public function test_replaying_explicit_loan_closure_queues_one_closed_notice_for_the_borrower(): void
    {
        $fixture = EquipmentBookingFixtures::releasedForReturn();
        $actor = $fixture['receiver'];
        $occurrence = $fixture['occurrence'];
        RoomDecisionFixtures::assign($actor, $fixture['pool'], ['equipment.close-assigned']);
        EquipmentBookingFixtures::recordReturn($fixture, 3, 0);
        $this->assertDatabaseHas('equipment_loans', ['id' => $fixture['loan'], 'closed_at' => null]);
        $this->assertDatabaseHas('notification_outbox', ['occurrence_id' => $occurrence, 'kind' => 'equipment.final-receipt']);

        $service = app(EquipmentReservationService::class);
        $command = EquipmentBookingFixtures::reviewedCustodyCommand($service->previewClosure($actor, $occurrence, []));
        $notices = DB::table('notification_outbox')->where('kind', 'equipment.loan-closed');
        $this->assertFalse($notices->exists());

        $outbox = app(RoomReservationOutbox::class);
        $transport = $this->transport();
        $outbox->deliver(equipment: true);
        $transport->flush();

        $closed = $service->closeLoan($actor, $occurrence, $command);
        $this->assertFalse($closed['replayed']);
        $this->assertDatabaseHas('equipment_loans', ['id' => $fixture['loan'], 'closed_at' => $closed['closed_at'], 'closed_by' => $actor->id]);
        $notice = $notices->sole();
        $this->assertSame('pending', $notice->delivery_state);
        $this->assertEquals($fixture['requester']->id, $notice->recipient_id);
        $this->assertEquals($occurrence, $notice->occurrence_id);
        $this->assertDatabaseHas('audit_events', ['id' => $notice->audit_event_id, 'event_type' => 'equipment.loan-closed',
            'subject_id' => $fixture['group']]);

        $this->assertTrue($service->closeLoan($actor, $occurrence, $command)['replayed']);
        $this->assertSame($notice->id, $notices->sole()->id);
        $this->assertCount(0, $transport->messages());
        $this->assertSame(1, $outbox->deliver(equipment: true)['sent']);
        $this->assertSame(0, $outbox->deliver(equipment: true)['sent']);
        $mail = $transport->messages()->sole()->getOriginalMessage();
        $this->assertSame([$fixture['requester']->email], array_map(fn ($address) => $address->getAddress(), $mail->getTo()));
        $this->assertStringContainsString($fixture['reference'], $mail->getTextBody());
        $this->assertStringContainsString('recorded status: Closed.', $mail->getTextBody());
    }

    public function test_outer_rollback_cannot_send_the_uncommitted_notification(): void
    {
        $fixture = RoomBookingFixtures::make();
        $command = RoomBookingFixtures::command($fixture);
        $transport = $this->transport();
        DB::beginTransaction();
        try {
            app(RoomReservationService::class)->submit($fixture['requester'], $command);
            $this->assertDatabaseCount('notification_outbox', 1);
            try {
                app(RoomReservationOutbox::class)->deliver();
                $this->fail('Delivery inside an outer transaction must be refused.');
            } catch (LogicException $exception) {
                $this->assertStringContainsString('outer transaction', $exception->getMessage());
            }
        } finally {
            DB::rollBack();
        }
        $this->assertCount(0, $transport->messages());
        $this->assertDatabaseCount('reservation_groups', 0);
        $this->assertDatabaseCount('notification_outbox', 0);
        $this->assertDatabaseCount('audit_events', 0);
        $this->assertDatabaseCount('command_receipts', 0);
    }

    public function test_transport_failures_preserve_booking_state_sanitize_errors_and_stop_after_five_attempts(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $business = $this->businessState();
        Mail::shouldReceive('raw')->times(5)->andThrow(new TransportException('smtp://synthetic-secret@private.example.test'));
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $counts = app(RoomReservationOutbox::class)->deliver();
            $this->assertSame(1, $counts['failed']);
            $row = DB::table('notification_outbox')->first();
            $this->assertSame('failed', $row->delivery_state);
            $this->assertSame($attempt, (int) $row->attempts);
            $this->assertNull($row->claimed_at);
            $this->assertNull($row->delivered_at);
            $this->assertStringNotContainsString('synthetic-secret', $row->last_error);
            $this->assertSame($business, $this->businessState());
            // A retry cannot run early or create another logical notification.
            $this->assertSame(0, app(RoomReservationOutbox::class)->deliver()['failed']);
            $this->travel(5)->minutes();
        }
        $this->assertStringContainsString('operator review', DB::table('notification_outbox')->value('last_error'));
        $this->assertSame(['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'skipped' => 0], app(RoomReservationOutbox::class)->deliver());
        $this->assertDatabaseCount('notification_outbox', 1);
    }

    public function test_unverified_or_mismatched_recipient_is_suppressed_without_transport_access(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $row = (array) DB::table('notification_outbox')->first();
        unset($row['id']);
        DB::table('notification_outbox')->insert(array_replace($row, [
            'recipient_id' => $fixture['reviewer']->getKey(), 'logical_key' => 'synthetic.wrong-recipient',
        ]));
        DB::table('users')->where('id', $fixture['requester']->getKey())->update(['email_verified_at' => null]);
        Mail::shouldReceive('raw')->never();

        $this->assertSame(['sent' => 0, 'failed' => 0, 'suppressed' => 2, 'skipped' => 0], app(RoomReservationOutbox::class)->deliver());
        $this->assertSame(['suppressed', 'suppressed'], DB::table('notification_outbox')->orderBy('id')->pluck('delivery_state')->all());
        $this->assertSame([0, 0], DB::table('notification_outbox')->orderBy('id')->pluck('attempts')->map(intval(...))->all());
    }

    public function test_current_verified_email_is_used_after_identity_change_and_payload_cannot_leak_saved_details(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $transport = $this->transport();
        DB::table('users')->where('id', $fixture['requester']->getKey())->update([
            'email' => 'current-owner@example.test', 'email_verified_at' => now(),
            'eligibility_state' => 'withdrawn', 'eligibility_confirmed_by' => null, 'eligibility_confirmed_at' => null,
        ]);
        DB::table('notification_outbox')->update(['payload' => json_encode([
            'email' => 'wrong-recipient@example.test', 'purpose' => 'Private synthetic purpose',
            'body' => 'Do not forward arbitrary payload text',
        ], JSON_THROW_ON_ERROR)]);

        $this->assertSame(1, app(RoomReservationOutbox::class)->deliver()['sent']);
        $mail = $transport->messages()->first()->getOriginalMessage();
        $this->assertSame('current-owner@example.test', $mail->getTo()[0]->getAddress());
        $this->assertStringNotContainsString('Private synthetic purpose', $mail->getTextBody());
        $this->assertStringNotContainsString('arbitrary payload', $mail->getTextBody());
    }

    public function test_recent_lease_is_respected_and_an_abandoned_lease_can_be_recovered(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $transport = $this->transport();
        DB::table('notification_outbox')->update([
            'delivery_state' => 'sending', 'claimed_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')), 'attempts' => 1,
        ]);
        $this->assertSame(0, app(RoomReservationOutbox::class)->deliver()['sent']);
        $this->assertCount(0, $transport->messages());
        $this->travel(5)->minutes();
        $this->assertSame(1, app(RoomReservationOutbox::class)->deliver()['sent']);
        $this->assertSame('2', (string) DB::table('notification_outbox')->value('attempts'));
        $this->assertCount(1, $transport->messages());
    }

    public function test_abandoned_final_attempt_is_marked_failed_without_another_send(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        DB::table('notification_outbox')->update([
            'delivery_state' => 'sending', 'claimed_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')->subMinutes(5)), 'attempts' => 5,
        ]);
        Mail::shouldReceive('raw')->never();
        $this->assertSame(1, app(RoomReservationOutbox::class)->deliver()['failed']);
        $this->assertSame('failed', DB::table('notification_outbox')->value('delivery_state'));
        $this->assertNull(DB::table('notification_outbox')->value('claimed_at'));
    }

    public function test_room_worker_leaves_other_notification_kinds_and_equipment_groups_untouched(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $row = (array) DB::table('notification_outbox')->first();
        unset($row['id']);
        DB::table('notification_outbox')->insert(array_replace($row, ['kind' => 'reservation.pending-reminder', 'logical_key' => 'future.reminder']));
        $equipment = (string) DB::table('resources')->insertGetId([
            'kind' => 'equipment', 'label' => 'Synthetic pooled equipment', 'total_qty' => 5, 'unavailable_on_hand' => 0,
        ]);
        [$group] = RoomBookingFixtures::storedGroup($fixture, ['resource_id' => $equipment]);
        DB::table('notification_outbox')->insert(array_replace($row, ['group_id' => $group, 'logical_key' => 'future.equipment']));
        $transport = $this->transport();

        $this->assertSame(1, app(RoomReservationOutbox::class)->deliver()['sent']);
        $this->assertCount(1, $transport->messages());
        $this->assertSame(['pending', 'pending'], DB::table('notification_outbox')->whereIn('logical_key', ['future.reminder', 'future.equipment'])
            ->orderBy('logical_key')->pluck('delivery_state')->all());
    }

    public function test_unexpected_mail_failure_propagates_without_falsely_marking_delivery_success(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        Mail::shouldReceive('raw')->once()->andThrow(new RuntimeException('Synthetic adapter failure.'));
        try {
            app(RoomReservationOutbox::class)->deliver();
            $this->fail('A programming or configuration failure must not be silently suppressed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Synthetic adapter failure.', $exception->getMessage());
        }
        $row = DB::table('notification_outbox')->first();
        $this->assertSame('sending', $row->delivery_state);
        $this->assertNull($row->delivered_at);
        $this->assertNull($row->last_error);
        $this->assertNotNull($row->claimed_at);
    }

    public function test_vetoed_mail_is_failed_instead_of_reported_as_sent(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        Mail::shouldReceive('raw')->once()->andReturnNull();
        $this->assertSame(1, app(RoomReservationOutbox::class)->deliver()['failed']);
        $this->assertSame('failed', DB::table('notification_outbox')->value('delivery_state'));
        $this->assertNull(DB::table('notification_outbox')->value('delivered_at'));
    }

    public function test_processing_command_validates_limits_and_reports_transport_acceptance(): void
    {
        $fixture = RoomBookingFixtures::make();
        app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        $transport = $this->transport();
        foreach (['0', '-1', '501', '1.5', 'invalid'] as $limit) {
            $this->artisan('laan:process-room-reservations', ['--limit' => $limit])->assertExitCode(2);
        }
        $this->assertCount(0, $transport->messages());
        $this->artisan('laan:process-room-reservations', ['--limit' => '1'])
            ->expectsOutput('Expired room groups: 0.')
            ->expectsOutput('Notifications: 1 accepted by transport; 0 failed; 0 suppressed; 0 skipped.')
            ->assertExitCode(0);
        $this->assertCount(1, $transport->messages());
    }

    private function transport(): ArrayTransport
    {
        $transport = Mail::mailer()->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $transport->flush();

        return $transport;
    }

    private function businessState(): array
    {
        $state = RoomBookingFixtures::state();
        unset($state['notification_outbox']);

        return $state;
    }
}
