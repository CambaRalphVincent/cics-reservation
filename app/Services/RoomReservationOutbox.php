<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use LogicException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class RoomReservationOutbox
{
    public const PARTIAL_RECEIPT = 'equipment.partial-receipt';

    private const FINAL_RECEIPT = 'equipment.final-receipt';

    private const FINAL_RECEIPT_REVIEW = 'equipment.final-receipt-review-needed';

    private const RECEIPT_STATUSES = [
        self::PARTIAL_RECEIPT => 'Partial receipt',
        self::FINAL_RECEIPT => 'Returned',
        self::FINAL_RECEIPT_REVIEW => 'Received / review needed',
    ];

    private const MAX_ATTEMPTS = 5;

    private const LEASE_MINUTES = 5;

    private const STATUS = [
        'reservation.submitted' => 'Pending',
        'reservation.approved' => 'Approved',
        'reservation.rejected' => 'Rejected',
        'reservation.cancelled' => 'Cancelled',
        'reservation.expired' => 'Expired',
        'equipment.released' => 'Checked out',
        'equipment.loan-closed' => 'Closed',
        ...self::RECEIPT_STATUSES,
    ];

    public static function startsPartialReceipt(array $receipt): bool
    {
        return isset($receipt['released_qty'], $receipt['outstanding_before'], $receipt['outstanding_after'])
            && $receipt['outstanding_before'] === $receipt['released_qty']
            && $receipt['outstanding_after'] > 0 && $receipt['outstanding_after'] < $receipt['outstanding_before'];
    }

    public static function receiptNoticeKind(array $receipt): ?string
    {
        if (self::startsPartialReceipt($receipt)) {
            return self::PARTIAL_RECEIPT;
        }
        $before = $receipt['outstanding_before'] ?? null;
        $released = $receipt['released_qty'] ?? null;
        if (($receipt['outstanding_after'] ?? null) !== 0 || ! is_int($before) || ! is_int($released)
            || $before < 1 || $before > $released) {
            return null;
        }

        // Only a final receipt that recorded a condition assessment can authorize a final notice.
        return match ($receipt['damage_review_needed'] ?? null) {
            false => self::FINAL_RECEIPT,
            true => self::FINAL_RECEIPT_REVIEW,
            default => null,
        };
    }

    /** @return array{sent: int, failed: int, suppressed: int, skipped: int} */
    public function deliver(int $limit = 100, bool $equipment = false): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Delivery limit must be between 1 and 500.');
        }
        // Never send a message for a transaction that another caller can still
        // roll back. This worker is explicit; submission only writes D22 rows.
        if (DB::transactionLevel() !== 0) {
            throw new LogicException('Process reservation notifications after the outer transaction commits.');
        }

        $now = CarbonImmutable::now('UTC');
        $kind = $equipment ? 'equipment' : 'room';
        $ids = DB::table('notification_outbox')->whereIn('kind', array_keys(self::STATUS))
            ->whereIn('group_id', fn ($query) => $query->select('g.id')->from('reservation_groups as g')
                ->join('resources as r', 'r.id', '=', 'g.resource_id')->where('r.kind', $kind))
            ->where(function ($query) use ($now): void {
                $query->where(function ($ready) use ($now): void {
                    $ready->whereIn('delivery_state', ['pending', 'failed'])
                        ->where('attempts', '<', self::MAX_ATTEMPTS)
                        ->where('due_at', '<=', RoomBookingPolicy::stamp($now));
                })->orWhere(function ($abandoned) use ($now): void {
                    $abandoned->where('delivery_state', 'sending')->where(function ($lease) use ($now): void {
                        $lease->whereNull('claimed_at')->orWhere('claimed_at', '<=', RoomBookingPolicy::stamp($now->subMinutes(self::LEASE_MINUTES)));
                    });
                });
            })->orderBy('due_at')->orderBy('id')->limit($limit)->pluck('id');

        $counts = ['sent' => 0, 'failed' => 0, 'suppressed' => 0, 'skipped' => 0];
        foreach ($ids as $id) {
            $claim = $this->claim((string) $id);
            if ($claim['state'] !== 'claimed') {
                $counts[$claim['state']]++;

                continue;
            }

            // No purpose, affiliation, signatory, personal history or signed URL
            // leaves the application in this status message. The reference is
            // only a locator; viewing the record still requires an owner session.
            $text = "CICS Laan request {$claim['reference']} recorded status: {$claim['status']}.\n\n"
                .'Sign in to CICS Laan and open My reservations to review its current status.';
            try {
                $sent = Mail::raw($text, function (Message $message) use ($claim): void {
                    $message->to($claim['email'])->subject('CICS Laan reservation update');
                });
            } catch (TransportExceptionInterface) {
                $counts[$this->finish($claim, false) ? 'failed' : 'skipped']++;

                continue;
            }

            // Laravel may return null when a MessageSending listener vetoes mail.
            // Transport acceptance is not a claim of inbox delivery.
            $accepted = $sent !== null;
            $counts[$this->finish($claim, $accepted) ? ($accepted ? 'sent' : 'failed') : 'skipped']++;
        }

        return $counts;
    }

    private function claim(string $id): array
    {
        return DB::transaction(function () use ($id): array {
            $reference = DB::table('notification_outbox')->where('id', $id)->first();
            if ($reference === null) {
                return ['state' => 'skipped'];
            }

            // Discover immutable IDs first, then keep user -> group -> delivery
            // ordering compatible with business writers. No external I/O here.
            $user = User::query()->whereKey($reference->recipient_id)->lockForUpdate()->first();
            $group = DB::table('reservation_groups')->where('id', $reference->group_id)->sharedLock()->first();
            $row = DB::table('notification_outbox')->where('id', $id)->lockForUpdate()->first();
            if ($row === null || (string) $row->recipient_id !== (string) $reference->recipient_id
                || (string) $row->group_id !== (string) $reference->group_id) {
                return ['state' => 'skipped'];
            }
            $now = CarbonImmutable::now('UTC');
            $ready = in_array($row->delivery_state, ['pending', 'failed'], true)
                && RoomBookingPolicy::utc($row->due_at) <= $now;
            $abandoned = $row->delivery_state === 'sending'
                && ($row->claimed_at === null || RoomBookingPolicy::utc($row->claimed_at) <= $now->subMinutes(self::LEASE_MINUTES));
            if (! $ready && ! $abandoned) {
                return ['state' => 'skipped'];
            }
            if ((int) $row->attempts >= self::MAX_ATTEMPTS) {
                if ($abandoned) {
                    DB::table('notification_outbox')->where('id', $id)->update([
                        'delivery_state' => 'failed', 'claimed_at' => null,
                        'last_error' => 'Delivery attempt limit reached; operator review is required.',
                    ]);

                    return ['state' => 'failed'];
                }

                return ['state' => 'skipped'];
            }

            $audit = $row->audit_event_id === null ? null : DB::table('audit_events')->where('id', $row->audit_event_id)->first();
            if ($user === null || ! $user->hasVerifiedEmail() || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)
                || $group === null || (string) $group->requester_id !== (string) $row->recipient_id
                || ! array_key_exists($row->kind, self::STATUS)
                || $audit === null || $audit->subject_type !== 'reservation_group'
                || (string) $audit->subject_id !== (string) $group->id || ! $this->matchesAudit($row, $audit)) {
                DB::table('notification_outbox')->where('id', $id)->update([
                    'delivery_state' => 'suppressed', 'claimed_at' => null,
                    'last_error' => 'Current recipient or notification context is not eligible for delivery.',
                ]);

                return ['state' => 'suppressed'];
            }

            $lease = RoomBookingPolicy::stamp($now);
            $attempt = (int) $row->attempts + 1;
            DB::table('notification_outbox')->where('id', $id)->update([
                'delivery_state' => 'sending', 'claimed_at' => $lease, 'attempts' => $attempt, 'last_error' => null,
            ]);

            return ['state' => 'claimed', 'id' => $id, 'lease' => $lease, 'attempt' => $attempt,
                'email' => $user->email, 'reference' => $group->public_reference, 'status' => self::STATUS[$row->kind]];
        }, 3);
    }

    private function matchesAudit(object $notice, object $audit): bool
    {
        if (! isset(self::RECEIPT_STATUSES[$notice->kind])) {
            return $audit->event_type === $notice->kind;
        }

        // Both an ordinary return and a recovered unit can start the same borrower status.
        if (! in_array($audit->event_type, ['equipment.returned', 'equipment.missing-recovered'], true)) {
            return false;
        }
        $receipt = json_decode((string) $audit->after, true);

        return is_array($receipt) && ($receipt['occurrence_id'] ?? null) === (string) $notice->occurrence_id
            && self::receiptNoticeKind($receipt) === $notice->kind;
    }

    private function finish(array $claim, bool $accepted): bool
    {
        // A recovered worker owns a newer lease/attempt. A late transport result
        // must not overwrite that worker's result. A crash after transport acceptance
        // can still cause a duplicate physical email on recovery; D22 deduplicates
        // logical notifications, not SMTP delivery across a process failure.
        $now = CarbonImmutable::now('UTC');
        $changes = $accepted
            ? ['delivery_state' => 'sent', 'delivered_at' => RoomBookingPolicy::stamp($now), 'claimed_at' => null, 'last_error' => null]
            : ['delivery_state' => 'failed', 'claimed_at' => null,
                'due_at' => RoomBookingPolicy::stamp($now->addMinutes(self::LEASE_MINUTES)),
                'last_error' => $claim['attempt'] >= self::MAX_ATTEMPTS
                    ? 'Delivery attempt limit reached; operator review is required.'
                    : 'Mail transport did not accept delivery; a later attempt is scheduled.'];

        return DB::table('notification_outbox')->where('id', $claim['id'])
            ->where('delivery_state', 'sending')->where('claimed_at', $claim['lease'])
            ->where('attempts', $claim['attempt'])->update($changes) === 1;
    }
}
