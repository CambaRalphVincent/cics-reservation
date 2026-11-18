<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class RoomReservationHistory
{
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
