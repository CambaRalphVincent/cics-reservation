<?php

namespace App\Console\Commands;

use App\Services\RoomReservationOutbox;
use App\Services\RoomReservationService;
use Illuminate\Console\Command;

class ProcessRoomReservations extends Command
{
    protected $signature = 'laan:process-room-reservations {--equipment : Process equipment groups only} {--limit=100 : Maximum resources and notifications to process (1-500)}';

    protected $aliases = ['laan:process-reservations'];

    protected $description = 'Expire pending holds and deliver committed notifications for the selected resource kind';

    public function handle(RoomReservationService $reservations, RoomReservationOutbox $outbox): int
    {
        $value = (string) $this->option('limit');
        if (! preg_match('/\A[1-9][0-9]{0,2}\z/', $value) || (int) $value > 500) {
            $this->error('The limit must be an integer between 1 and 500.');

            return self::INVALID;
        }

        $equipment = (bool) $this->option('equipment');
        $kind = $equipment ? 'equipment' : 'room';
        $expired = $reservations->expire((int) $value, $equipment);
        $delivery = $outbox->deliver((int) $value, $equipment);
        $this->info("Expired {$kind} groups: {$expired}.");
        $this->line("Notifications: {$delivery['sent']} accepted by transport; {$delivery['failed']} failed; {$delivery['suppressed']} suppressed; {$delivery['skipped']} skipped.");
        $this->line('Transport acceptance does not establish inbox delivery. No recurring schedule is enabled by this command.');

        return $delivery['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
