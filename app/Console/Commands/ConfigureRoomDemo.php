<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\RoomBookingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ConfigureRoomDemo extends Command
{
    protected $signature = 'laan:configure-room-demo {file : Reviewed synthetic JSON file} {--actor= : Verified demo administrator ID}';

    protected $description = 'Initialize one reviewed local synthetic booking context; never replace an existing configuration';

    public function handle(): int
    {
        // This owner-run bootstrap is intentionally not a runtime administration API.
        if (! app()->environment('local') || DB::getDriverName() !== 'mysql'
            || DB::connection()->getConfig('host') !== '127.0.0.1'
            || DB::connection()->getConfig('database') !== 'cics_reservation') {
            $this->error('This bootstrap requires the reviewed local cics_reservation MySQL target.');

            return self::FAILURE;
        }
        $identity = DB::selectOne('SELECT DATABASE() AS database_name, CURRENT_USER() AS database_account');
        if ($identity->database_name !== 'cics_reservation' || $identity->database_account !== 'cics_app@localhost') {
            $this->error('The actual database/account does not match the reviewed local target.');

            return self::FAILURE;
        }
        $file = $this->argument('file');
        if (! is_file($file) || filesize($file) > 262144) {
            $this->error('Supply a reviewed JSON file no larger than 256 KiB.');

            return self::FAILURE;
        }
        $source = file_get_contents($file);
        try {
            $input = json_decode($source, true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->error('The configuration file is not valid JSON.');

            return self::FAILURE;
        }
        if (! is_array($input)) {
            $this->error('The configuration must be a JSON object.');

            return self::FAILURE;
        }
        $data = Validator::make($input, [
            'synthetic' => ['required', 'accepted'],
            'name' => ['required', 'string', 'max:160'],
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date_exclusive' => ['required', 'date_format:Y-m-d', 'after:start_date'],
            'review_reason' => ['required', 'string', 'max:1000'],
            'reviewed_empty_timetable' => ['required', 'boolean'],
            'room_ids' => ['required', 'array', 'min:1', 'max:100'],
            'room_ids.*' => ['required', 'string', 'distinct', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'classes' => ['present', 'array', 'max:1000'],
            'classes.*' => ['array:resource_id,date,start_time,end_time'],
            'classes.*.resource_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/'],
            'classes.*.date' => ['required', 'date_format:Y-m-d'],
            'classes.*.start_time' => ['required', 'date_format:H:i'],
            'classes.*.end_time' => ['required', 'date_format:H:i'],
            'holidays' => ['present', 'array', 'max:100'],
            'holidays.*' => ['date_format:Y-m-d', 'distinct'],
            'exam_dates' => ['present', 'array', 'max:100'],
            'exam_dates.*' => ['date_format:Y-m-d', 'distinct'],
            'closures' => ['present', 'array', 'max:100'],
            'closures.*' => ['date_format:Y-m-d', 'distinct'],
        ])->validate();
        $actorId = (string) $this->option('actor');
        Validator::make(['actor' => $actorId], ['actor' => ['required', 'regex:/\A[1-9][0-9]{0,19}\z/']])->validate();
        if (($data['classes'] === []) !== $data['reviewed_empty_timetable']) {
            throw ValidationException::withMessages(['reviewed_empty_timetable' => 'Explicitly acknowledge an empty timetable only when no class rows are supplied.']);
        }
        $clock = app(RoomBookingPolicy::class);
        $start = $clock->localDateTime($data['start_date'], '00:00');
        $end = $clock->localDateTime($data['end_date_exclusive'], '00:00');
        if ($start->diffInDays($end) > 366) {
            throw ValidationException::withMessages(['end_date_exclusive' => 'Use a synthetic term no longer than 366 days.']);
        }
        $slots = [];
        $blocks = [];
        foreach ($data['classes'] as $index => $class) {
            $a = $clock->localDateTime($class['date'], $class['start_time']);
            $b = $clock->localDateTime($class['date'], $class['end_time']);
            if (! in_array($class['resource_id'], $data['room_ids'], true)
                || $a < $start || $b > $end || $a >= $b || $a->minute % 30 || $b->minute % 30) {
                throw ValidationException::withMessages(['classes.'.$index => 'Class rows must use a reviewed room, fit the term and have positive half-hour-aligned intervals.']);
            }
            foreach ($this->slots($a, $b) as $slot) {
                $key = $class['resource_id'].':'.$slot;
                if (isset($slots[$key])) {
                    throw ValidationException::withMessages(['classes.'.$index => 'Class rows overlap or duplicate an earlier row.']);
                }
                $slots[$key] = true;
            }
            $blocks[] = ['resource_id' => $class['resource_id'], 'starts_at' => RoomBookingPolicy::stamp($a), 'ends_at' => RoomBookingPolicy::stamp($b)];
        }
        $exceptions = [];
        foreach (['holidays' => 'holiday', 'exam_dates' => 'exam', 'closures' => 'closure'] as $field => $kind) {
            foreach ($data[$field] as $date) {
                $a = $clock->localDateTime($date, '00:00');
                // Include the preceding year so filing cutoffs can cross the term start.
                if ($a < $start->subYear() || $a >= $end) {
                    throw ValidationException::withMessages([$field => 'Calendar dates must be within the term or its preceding year.']);
                }
                $exceptions[] = ['kind' => $kind, 'starts_at' => RoomBookingPolicy::stamp($a),
                    'ends_at' => RoomBookingPolicy::stamp($a->addDay()), 'reason' => $data['review_reason']];
            }
        }
        $checksum = hash('sha256', $source);
        $storageKey = 'room-demo-baselines/'.$checksum.'.json';
        if (config('filesystems.disks.local.driver') !== 'local'
            || str_replace('\\', '/', rtrim((string) config('filesystems.disks.local.root'), '/\\'))
                !== str_replace('\\', '/', rtrim(storage_path('app/private'), '/\\'))) {
            $this->error('Use the reviewed private local storage disk.');

            return self::FAILURE;
        }
        if (! Storage::disk('local')->put($storageKey, $source)) {
            $this->error('The reviewed source could not be preserved privately.');

            return self::FAILURE;
        }
        $result = DB::transaction(function () use ($data, $actorId, $start, $end, $blocks, $exceptions, $checksum, $storageKey): array {
            abort_if(DB::table('system_settings')->where('id', 1)->lockForUpdate()->exists(), 409, 'Booking configuration already exists; this initializer never replaces it.');
            $actor = User::query()->whereKey($actorId)->lockForUpdate()->first();
            abort_unless($actor !== null && $actor->hasVerifiedEmail()
                && $actor->name === 'Demo Administrator' && $actor->email === 'laan-demo-admin@example.test',
                403, 'Select the independently registered, verified local demo administrator.');
            $roomIds = $data['room_ids'];
            usort($roomIds, static fn ($a, $b) => (strlen($a) <=> strlen($b)) ?: strcmp($a, $b));
            foreach ($roomIds as $id) {
                $room = DB::table('resources')->where('id', $id)->lockForUpdate()->first();
                abort_unless($room !== null && $room->kind === 'room' && $room->retired_at === null, 409, 'Every reviewed resource must be an active room.');
            }
            // Initial setup has no bookings. Never use this as an import replacement path.
            abort_if(DB::table('reservation_groups')->exists() || DB::table('terms')->exists()
                || DB::table('policy_versions')->exists(), 409, 'This initializer requires an unused booking context.');
            $timestamp = RoomBookingPolicy::stamp(CarbonImmutable::now('UTC'));
            $termId = DB::table('terms')->insertGetId(['name' => $data['name'], 'starts_at' => RoomBookingPolicy::stamp($start),
                'ends_at' => RoomBookingPolicy::stamp($end), 'active_import_id' => null, 'revision' => 0]);
            $policyId = DB::table('policy_versions')->insertGetId(['code' => RoomBookingPolicy::CODE,
                'rules' => json_encode(RoomBookingPolicy::rules(), JSON_THROW_ON_ERROR), 'created_by' => $actorId, 'created_at' => $timestamp]);
            $importId = DB::table('schedule_imports')->insertGetId(['term_id' => $termId, 'uploaded_by' => $actorId,
                'checksum' => $checksum, 'storage_key' => $storageKey, 'state' => 'active', 'validated_at' => $timestamp,
                'reviewed_room_ids' => json_encode($roomIds, JSON_THROW_ON_ERROR)]);
            foreach ($exceptions as $exception) {
                DB::table('calendar_exceptions')->insert(['term_id' => $termId, 'resource_id' => null, 'supersedes_id' => null, ...$exception]);
            }
            foreach ($blocks as $block) {
                $blockId = DB::table('class_blocks')->insertGetId(['import_id' => $importId, ...$block]);
                foreach ($this->slots(RoomBookingPolicy::utc($block['starts_at']), RoomBookingPolicy::utc($block['ends_at'])) as $slot) {
                    DB::table('room_claims')->insert(['resource_id' => $block['resource_id'], 'slot_start' => $slot,
                        'occurrence_id' => null, 'class_block_id' => $blockId, 'pending_expires_at' => null]);
                }
            }
            DB::table('terms')->where('id', $termId)->update(['active_import_id' => $importId]);
            DB::table('system_settings')->insert(['id' => 1, 'active_term_id' => $termId, 'active_policy_version_id' => $policyId,
                'config_revision' => 0, 'calendar_revision' => 0]);
            $eventKey = (string) Str::uuid();
            DB::table('audit_events')->insert(['event_key' => $eventKey, 'actor_id' => $actorId, 'subject_type' => 'system_settings',
                'subject_id' => 1, 'event_type' => 'booking.demo_initialized', 'before' => 'null',
                'after' => json_encode(['term_id' => (string) $termId, 'policy_version_id' => (string) $policyId,
                    'import_id' => (string) $importId, 'checksum' => $checksum, 'reviewed_empty_timetable' => $data['reviewed_empty_timetable']], JSON_THROW_ON_ERROR),
                'reason' => $data['review_reason'], 'recorded_at' => $timestamp]);

            return ['term_id' => $termId, 'import_id' => $importId, 'audit_event_key' => $eventKey];
        }, 3);
        $this->info('Synthetic booking context initialized. Existing identity, membership and grants were preserved.');
        $this->line(json_encode($result, JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    private function slots(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $slots = [];
        for ($at = $start; $at < $end; $at = $at->addMinutes(30)) {
            $slots[] = RoomBookingPolicy::stamp($at);
        }

        return $slots;
    }
}
