<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\RoomReservationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

class RoomDecisionFixtures
{
    public static function pending(): array
    {
        $fixture = RoomBookingFixtures::make();
        $result = app(RoomReservationService::class)->submit($fixture['requester'], RoomBookingFixtures::command($fixture));
        self::assign($fixture['reviewer'], $fixture['room']);

        return [...$fixture, 'group' => $result['group_id'], 'reference' => $result['public_reference']];
    }

    public static function assign(User $user, string $room, array $abilities = ['reservation.view-assigned', 'reservation.decide-assigned']): void
    {
        foreach ($abilities as $ability) {
            $user->givePermissionTo(Permission::findOrCreate($ability, 'web'));
            DB::table('staff_scopes')->insert([
                'user_id' => $user->getKey(), 'resource_id' => $room, 'capability' => $ability,
                'active' => 1, 'assigned_at' => now()->utc()->format('Y-m-d H:i:s.u'), 'revision' => 0,
            ]);
        }
    }

    public static function command(string $decision = 'approve', array $overrides = []): array
    {
        return array_replace([
            'decision' => $decision, 'expected_version' => '0', 'expected_scope_revision' => '0',
            'expected_term_revision' => '0', 'expected_config_revision' => '0', 'expected_calendar_revision' => '0',
            'idempotency_key' => (string) Str::uuid(),
        ], $decision === 'approve' ? ['paper_reviewed' => '1'] : ['reason' => 'The signed paper is incomplete.'], $overrides);
    }
}
