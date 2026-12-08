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

    protected $signature = 'laan:configure-equipment-demo {--actor= : Verified local demo catalog administrator ID}
        {--catalog : Include the classroom demonstration equipment pools}';

    protected $description = 'Initialize the local laptop walkthrough or the full sample equipment catalog';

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

        $result = $this->configurePools($actorId, $access, (bool) $this->option('catalog'));
        $this->info(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    protected function configurePools(string $actorId, CurrentAdministrativeAccess $access, bool $catalog): array
    {
        return DB::transaction(function () use ($actorId, $access, $catalog): array {
            // Serialize initial setup with repeat invocations and changes of active term.
            abort_unless(DB::table('system_settings')->where('id', 1)->lockForUpdate()->first() !== null,
                409, 'Configure the reviewed booking context first.');
            $actor = User::query()->whereKey($actorId)->lockForUpdate()->first();
            abort_unless($actor !== null && $actor->name === 'Demo Administrator' && $actor->email === 'laan-demo-admin@example.test'
                && $access->allows($actor, 'resource.manage', true), 403, 'A verified local demo catalog administrator is required.');

            $laptops = $this->initializePool($actorId, 'Demo Laptops', 5);
            if (! $catalog) {
                return $laptops;
            }

            $pools = [$laptops];
            foreach (['Projectors' => 3, 'Wireless Microphones' => 6, 'Portable Speakers' => 4, 'HDMI Adapters' => 8] as $label => $quantity) {
                $pools[] = $this->initializePool($actorId, $label, $quantity);
            }

            return ['pools' => $pools];
        }, 3);
    }

    private function initializePool(string $actorId, string $label, int $quantity): array
    {
        $laptops = $label === 'Demo Laptops';
        $eventType = $laptops ? 'equipment.demo_initialized' : 'equipment.demo_catalog_initialized';
        $origin = DB::table('audit_events')->where('subject_type', 'resource')->where('event_type', $eventType);
        if (! $laptops) {
            // The creation snapshot identifies the pool even if staff rename or retire it later.
            $origin->where('after->label', $label);
        }
        $id = $origin->value('subject_id');
        $equipment = DB::table('resources')->where('kind', 'equipment');
        if ($id !== null) {
            $existing = $equipment->where('id', $id)->firstOrFail();

            return ['resource_id' => (string) $existing->id, 'label' => $existing->label, 'created' => false];
        }

        $existing = $equipment->where('label', $label)->first();
        if ($existing !== null) {
            abort_if($laptops, 409, 'An equipment pool already uses this label. Review its origin before configuring the demo.');

            return ['resource_id' => (string) $existing->id, 'label' => $existing->label, 'created' => false, 'skipped' => 'label already in use'];
        }

        $stock = ['kind' => 'equipment', 'label' => $label, 'total_qty' => $quantity, 'unavailable_on_hand' => 0, 'version' => 0];
        $id = DB::table('resources')->insertGetId($stock);
        DB::table('audit_events')->insert([
            'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'resource', 'subject_id' => $id,
            'event_type' => $eventType, 'before' => 'null', 'after' => json_encode($stock, JSON_THROW_ON_ERROR),
            'reason' => $laptops ? 'Five serviceable laptops for the local synthetic borrowing walkthrough.' : 'Sample equipment for the local CICS borrowing demonstration.',
            'recorded_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
        ]);

        return ['resource_id' => (string) $id, 'label' => $label, 'created' => true];
    }
}
