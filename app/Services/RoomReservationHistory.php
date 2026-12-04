<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RoomReservationHistory
{
    public static function requesterLabel(string $kind): string
    {
        return __(match ($kind) {
            'reservation.submitted' => 'Request submitted',
            'reservation.approved' => 'Request approved',
            'reservation.rejected' => 'Request rejected',
            'reservation.cancelled' => 'Request cancelled',
            'reservation.expired' => 'Request expired',
            'reservation.pending-reminder' => 'Pending request reminder',
            'equipment.released' => 'Equipment checked out',
            'equipment.no-show' => 'Pickup marked uncollected',
            'equipment.returned' => 'Equipment return recorded',
            'equipment.partial-receipt' => 'Partial return recorded',
            'equipment.final-receipt' => 'Final return recorded',
            'equipment.final-receipt-review-needed' => 'Return received for review',
            'equipment.missing-observed' => 'Missing equipment reported',
            'equipment.missing-recovered' => 'Missing equipment recovered',
            'equipment.receipt-corrected' => 'Receipt corrected',
            'equipment.damage-resolved' => 'Damage resolved',
            'equipment.loan-closed' => 'Loan closed',
            default => 'Reservation update',
        });
    }

    // Callers first establish owner access or current staff scope for this group.
    public static function query(string $groupId): Builder
    {
        return DB::table('audit_events')->where('subject_type', 'reservation_group')
            ->where('subject_id', $groupId)
            ->select(['id', 'event_type', 'actor_id', 'reason', 'recorded_at', 'after->actor_name as decision_actor_name'])
            ->addSelect(['actor_name' => DB::table('users')->select('name')
                ->whereColumn('users.id', 'audit_events.actor_id')])
            ->orderBy('id');
    }
}
