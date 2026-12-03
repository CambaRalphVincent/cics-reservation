<?php

namespace Tests\Support;

use App\Models\User;
use App\Services\RoomBookingPolicy;
use App\Services\RoomReservationService;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RoomBookingFixtures
{
    public static function make(): array
    {
        $reviewer = User::factory()->create();
        $name = 'Synthetic Booking Circle '.Str::uuid();
        $affiliation = (string) DB::table('affiliations')->insertGetId([
            'kind' => 'organization', 'name' => $name, 'normalized_name' => strtolower($name),
            'adviser_or_head_name' => 'Synthetic Adviser', 'active' => 1, 'revision' => 0,
        ]);
        [$requester, $membership] = self::additionalRequester($reviewer, $affiliation);
        $room = (string) DB::table('resources')->insertGetId([
            'kind' => 'room', 'label' => 'Synthetic Room '.Str::uuid(), 'version' => 0,
        ]);
        $term = (string) DB::table('terms')->insertGetId([
            'name' => 'Synthetic 2026 Term', 'starts_at' => '2026-10-31 16:00:00.000000',
            'ends_at' => '2026-12-31 16:00:00.000000',
        ]);
        $policy = (string) DB::table('policy_versions')->insertGetId([
            'code' => 'WD-2026-10-06+AD-01-05', 'rules' => json_encode(RoomBookingPolicy::rules(), JSON_THROW_ON_ERROR),
            'created_by' => $reviewer->getKey(), 'created_at' => '2026-11-01 00:00:00.000000',
        ]);
        $import = (string) DB::table('schedule_imports')->insertGetId([
            'term_id' => $term, 'uploaded_by' => $reviewer->getKey(), 'checksum' => hash('sha256', 'reviewed synthetic empty timetable'),
            'storage_key' => 'synthetic-tests/empty-timetable.csv', 'state' => 'active',
            'reviewed_room_ids' => json_encode([$room], JSON_THROW_ON_ERROR),
            'validated_at' => '2026-11-01 00:00:00.000000',
        ]);
        DB::table('terms')->where('id', $term)->update(['active_import_id' => $import]);
        DB::table('system_settings')->insert([
            'id' => 1, 'active_term_id' => $term, 'active_policy_version_id' => $policy,
            'config_revision' => 0, 'calendar_revision' => 0,
        ]);
        $input = [
            'resource_id' => $room, 'user_affiliation_id' => $membership,
            'date' => '2026-11-20', 'start_time' => '09:00', 'end_time' => '10:00',
            'purpose' => 'Synthetic workshop planning.',
        ];

        return compact('reviewer', 'requester', 'affiliation', 'membership', 'room', 'term', 'policy', 'import', 'input');
    }

    public static function additionalRequester(User $reviewer, string $affiliation): array
    {
        $requester = User::factory()->create([
            'eligibility_state' => 'confirmed', 'eligibility_confirmed_by' => $reviewer->getKey(),
            'eligibility_confirmed_at' => '2026-11-01 00:00:00.000000',
        ]);
        $membership = (string) DB::table('user_affiliations')->insertGetId([
            'user_id' => $requester->getKey(), 'affiliation_id' => $affiliation,
            'confirmed_by' => $reviewer->getKey(), 'confirmed_at' => '2026-11-01 00:00:00.000000',
        ]);

        return [$requester, $membership];
    }

    public static function command(array $fixture, array $overrides = []): array
    {
        $input = array_replace($fixture['input'], $overrides);
        $preview = app(RoomReservationService::class)->preview($fixture['requester'], $input);

        return [...$input, ...$preview['versions'], 'idempotency_key' => (string) Str::uuid()];
    }

    public static function state(?Connection $connection = null): array
    {
        $connection ??= DB::connection();
        $state = [];
        foreach (['reservation_groups', 'reservation_occurrences', 'audit_events', 'command_receipts', 'notification_outbox'] as $table) {
            $state[$table] = $connection->table($table)->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        }
        $state['room_claims'] = $connection->table('room_claims')->orderBy('resource_id')->orderBy('slot_start')
            ->get()->map(fn ($row) => (array) $row)->all();

        return $state;
    }

    // Synthetic existing commitments exercise shared quota and delayed cleanup without
    // pretending that Increment A exposes equipment or recurring submission commands.
    public static function storedGroup(array $fixture, array $groupOverrides = [], array $occurrenceOverrides = []): array
    {
        $affiliation = DB::table('affiliations')->where('id', $fixture['affiliation'])->firstOrFail();
        $resource = DB::table('resources')->where('id', $groupOverrides['resource_id'] ?? $fixture['room'])->firstOrFail();
        $snapshots = [
            'requester_name' => $fixture['requester']->name, 'requester_email' => $fixture['requester']->email,
            'resource_label' => $resource->label, 'affiliation_name' => $affiliation->name,
            'affiliation_kind' => $affiliation->kind, 'adviser_or_head_name' => $affiliation->adviser_or_head_name,
            'policy_code' => RoomBookingPolicy::CODE, 'policy_rules' => RoomBookingPolicy::rules(),
        ];
        $group = (string) DB::table('reservation_groups')->insertGetId(array_replace([
            'public_reference' => (string) Str::uuid(), 'requester_id' => $fixture['requester']->getKey(),
            'user_affiliation_id' => $fixture['membership'], 'resource_id' => $fixture['room'],
            'term_id' => $fixture['term'], 'policy_version_id' => $fixture['policy'], 'requested_qty' => 1,
            'purpose' => 'Synthetic existing commitment', 'snapshots' => json_encode($snapshots, JSON_THROW_ON_ERROR), 'decision_state' => 'pending',
            'fixed_expiry' => '2026-11-20 01:00:00.000000', 'pending_reminder_at' => '2026-11-18 01:00:00.000000',
            'submitted_at' => '2026-11-15 00:00:00.000000', 'version' => 0,
        ], $groupOverrides));
        $occurrence = (string) DB::table('reservation_occurrences')->insertGetId(array_replace([
            'group_id' => $group, 'sequence' => 1, 'starts_at' => '2026-11-20 01:00:00.000000',
            'ends_at' => '2026-11-20 02:00:00.000000', 'state' => 'pending',
        ], $occurrenceOverrides));

        return [$group, $occurrence];
    }
}
