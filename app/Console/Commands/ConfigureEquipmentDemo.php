<?php

namespace App\Console\Commands;

use App\Console\ChecksLocalDemoTarget;
use App\Models\User;
use App\Services\CurrentAdministrativeAccess;
use App\Services\RoomBookingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ConfigureEquipmentDemo extends Command
{
    use ChecksLocalDemoTarget;

    protected $signature = 'laan:configure-equipment-demo {--actor= : Verified local demo catalog administrator ID}';

    protected $description = 'Create the five-laptop synthetic pool once in the reviewed development database';

    public function handle(CurrentAdministrativeAccess $access): int
    {
        if (! $this->hasReviewedLocalTarget()) {
            return self::FAILURE;
        }
        $actorId = (string) $this->option('actor');
        if (! preg_match('/\A[1-9][0-9]{0,19}\z/', $actorId)) {
            $this->error('Supply the verified Demo Administrator user ID.');

            return self::INVALID;
        }

        $result = DB::transaction(function () use ($actorId, $access): array {
            // Serialize initial setup with repeat invocations and changes of active term.
            abort_unless(DB::table('system_settings')->where('id', 1)->lockForUpdate()->first() !== null,
                409, 'Configure the reviewed booking context first.');
            $actor = User::query()->whereKey($actorId)->lockForUpdate()->first();
            abort_unless($actor !== null && $actor->name === 'Demo Administrator' && $actor->email === 'laan-demo-admin@example.test'
                && $access->allows($actor, 'resource.manage', true), 403, 'A verified local demo catalog administrator is required.');

            $event = DB::table('audit_events')->where('subject_type', 'resource')->where('event_type', 'equipment.demo_initialized')->first();
            if ($event !== null) {
                $existing = DB::table('resources')->where('id', $event->subject_id)->where('kind', 'equipment')->firstOrFail();

                return ['resource_id' => (string) $existing->id, 'label' => $existing->label, 'created' => false];
            }
            $label = 'Demo Laptops';
            abort_if(DB::table('resources')->where('kind', 'equipment')->where('label', $label)->exists(),
                409, 'An equipment pool already uses this label. Review its origin before configuring the demo.');
            $stock = ['kind' => 'equipment', 'label' => $label, 'total_qty' => 5, 'unavailable_on_hand' => 0, 'version' => 0];
            $id = DB::table('resources')->insertGetId($stock);
            DB::table('audit_events')->insert([
                'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'resource', 'subject_id' => $id,
                'event_type' => 'equipment.demo_initialized', 'before' => 'null', 'after' => json_encode($stock, JSON_THROW_ON_ERROR),
                'reason' => 'Five serviceable laptops for the local synthetic borrowing walkthrough.',
                'recorded_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
            ]);

            return ['resource_id' => (string) $id, 'label' => $label, 'created' => true];
        }, 3);

        $this->info(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }
}
