<?php

namespace App\Console\Commands;

use App\Console\ChecksLocalDemoTarget;
use App\Models\User;
use App\Services\CurrentAdministrativeAccess;
use App\Services\RoomBookingPolicy;
use App\Services\RoomCatalogService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ConfigureRoomDemo extends Command
{
    use ChecksLocalDemoTarget;

    protected $signature = 'laan:configure-room-demo {file? : Reviewed synthetic JSON for initial setup} {--actor= : Verified demo administrator ID} {--catalog : Add the CICS room catalog with reviewed empty demo schedules}';

    protected $description = 'Initialize the local synthetic booking context or extend its reviewed room catalog';

    public function handle(): int
    {
        // This owner-run bootstrap is intentionally not a runtime administration API.
        if (! $this->hasReviewedLocalTarget()) {
            return self::FAILURE;
        }
        $file = $this->argument('file');
        if ($this->option('catalog')) {
            if ($file !== null || ! $this->hasPrivateLocalStorage()) {
                $this->error('Use --catalog without a file and with the private local storage disk.');

                return self::INVALID;
            }
            $actorId = (string) $this->option('actor');
            if (! preg_match('/\A[1-9][0-9]{0,19}\z/', $actorId)) {
                $this->error('Supply the verified Demo Administrator user ID.');

                return self::INVALID;
            }
            $this->info(json_encode($this->extendCatalog($actorId), JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if ($file === null || ! is_file($file) || filesize($file) > 262144) {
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
        if (! $this->hasPrivateLocalStorage()) {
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

    private const CATALOG_ROOMS = [
        'RM 101', 'RM 102', 'RM 103', 'RM 104', 'RM 105', 'RM 106',
        'RM 201', 'RM 202', 'RM 203',
        'Lab 1', 'Lab 2', 'Lab 3', 'Lab 4', 'Lab 5', 'Lab 6',
        'RM 401', 'RM 402', 'RM 403', 'EDL', 'Smart Room', 'ITL Room',
        'RM 501', 'RM 502', 'RM 503', 'RM 504', 'RM 505', 'RM 506',
    ];

    private function hasPrivateLocalStorage(): bool
    {
        return config('filesystems.disks.local.driver') === 'local'
            && str_replace('\\', '/', rtrim((string) config('filesystems.disks.local.root'), '/\\'))
                === str_replace('\\', '/', rtrim(storage_path('app/private'), '/\\'));
    }

    protected function extendCatalog(string $actorId): array
    {
        return DB::transaction(function () use ($actorId): array {
            $settings = DB::table('system_settings')->where('id', 1)->lockForUpdate()->first();
            abort_if($settings === null, 409, 'Initialize the local demo booking context before adding the catalog.');
            $term = DB::table('terms')->where('id', $settings->active_term_id)->lockForUpdate()->firstOrFail();
            $import = DB::table('schedule_imports')->where('id', $term->active_import_id)->where('term_id', $term->id)
                ->where('state', 'active')->whereNotNull('validated_at')->lockForUpdate()->firstOrFail();
            $actor = User::query()->whereKey($actorId)->lockForUpdate()->first();
            abort_unless($actor !== null && $actor->name === 'Demo Administrator' && $actor->email === 'laan-demo-admin@example.test'
                && app(CurrentAdministrativeAccess::class)->allows($actor, 'resource.manage', true),
                403, 'A verified local demo catalog administrator is required.');

            $event = DB::table('audit_events')->where('event_type', 'booking.demo_catalog_added')
                ->where('subject_type', 'term')->where('subject_id', $term->id)->first();
            if ($event !== null) {
                return ['already_applied' => true, 'term_id' => (string) $term->id, 'active_import_id' => (string) $import->id];
            }

            $catalog = app(RoomCatalogService::class);
            $rooms = [];
            $created = 0;
            $retired = [];
            foreach (self::CATALOG_ROOMS as $label) {
                $room = DB::table('resources')->where('kind', 'room')->where('label', $label)->lockForUpdate()->first();
                if ($room === null) {
                    $result = $catalog->create($actor, ['label' => $label, 'idempotency_key' => (string) Str::uuid(),
                        'reason' => 'Add this CICS room to the local classroom demonstration.']);
                    $rooms[$label] = $result['room_id'];
                    $created++;
                } elseif ($room->retired_at === null) {
                    $rooms[$label] = (string) $room->id;
                } else {
                    $retired[] = $label;
                }
            }

            $importId = $this->extendTimetable($term, $import, $rooms, $actorId);
            $result = ['term_id' => (string) $term->id, 'active_import_id' => $importId, 'rooms_created' => $created,
                'catalog_rooms' => $rooms, 'retired_rooms_skipped' => $retired];
            DB::table('audit_events')->insert([
                'event_key' => (string) Str::uuid(), 'actor_id' => $actorId, 'subject_type' => 'term', 'subject_id' => $term->id,
                'event_type' => 'booking.demo_catalog_added', 'before' => json_encode(['active_import_id' => (string) $import->id], JSON_THROW_ON_ERROR),
                'after' => json_encode($result, JSON_THROW_ON_ERROR), 'reason' => 'Owner-reviewed empty demo schedules for newly covered CICS rooms.',
                'recorded_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
            ]);

            return ['already_applied' => false, ...$result];
        }, 3);
    }

    private function extendTimetable(object $term, object $import, array $rooms, string $actorId): string
    {
        $existing = json_decode($import->reviewed_room_ids, true, 64, JSON_THROW_ON_ERROR);
        abort_unless(is_array($existing) && array_is_list($existing), 409, 'Review the existing demo timetable coverage.');
        $newRooms = array_diff($rooms, $existing);
        if ($newRooms === []) {
            return (string) $import->id;
        }
        $covered = [...$existing, ...array_values($newRooms)];
        abort_if(count($covered) > 100, 409, 'The combined timetable would exceed the 100-room coverage limit.');

        // Keep the previous source intact and publish a complete source for the extended import.
        abort_unless($import->storage_key === 'room-demo-baselines/'.$import->checksum.'.json', 409, 'A reviewed local demo timetable source is required.');
        $disk = Storage::disk('local');
        $source = $disk->get($import->storage_key);
        abort_unless(is_string($source) && hash_equals($import->checksum, hash('sha256', $source)), 409, 'The reviewed demo timetable source is missing or its checksum differs.');
        $baseline = json_decode($source, true, 64, JSON_THROW_ON_ERROR);
        $sourceRooms = $baseline['room_ids'] ?? null;
        abort_unless(is_array($sourceRooms) && array_is_list($sourceRooms)
            && in_array($baseline['synthetic'] ?? null, [true, 1, '1', 'true', 'yes', 'on'], true), 409, 'A synthetic room timetable is required.');
        sort($sourceRooms, SORT_STRING);
        sort($existing, SORT_STRING);
        abort_unless($sourceRooms === $existing, 409, 'The saved timetable source and active room coverage differ.');
        $baseline['room_ids'] = $covered;
        $baseline['catalog_review'] = ['previous_checksum' => $import->checksum, 'reviewed_empty_rooms' => $newRooms];
        $source = json_encode($baseline, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $checksum = hash('sha256', $source);
        $storageKey = 'room-demo-baselines/'.$checksum.'.json';
        abort_unless($disk->put($storageKey, $source), 409, 'The extended timetable source could not be saved privately.');

        $id = DB::table('schedule_imports')->insertGetId(['term_id' => $term->id, 'uploaded_by' => $actorId, 'checksum' => $checksum,
            'storage_key' => $storageKey, 'state' => 'active', 'validated_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
            'reviewed_room_ids' => json_encode($covered, JSON_THROW_ON_ERROR)]);
        // Keep the old import's class rows for history. Existing class holds now point to their copies.
        foreach (DB::table('class_blocks')->where('import_id', $import->id)->orderBy('id')->get() as $block) {
            $copyId = DB::table('class_blocks')->insertGetId(['import_id' => $id, 'resource_id' => $block->resource_id,
                'starts_at' => $block->starts_at, 'ends_at' => $block->ends_at]);
            DB::table('room_claims')->where('class_block_id', $block->id)->update(['class_block_id' => $copyId]);
        }
        DB::table('schedule_imports')->where('id', $import->id)->update(['state' => 'validated']);
        DB::table('terms')->where('id', $term->id)->increment('revision', 1, ['active_import_id' => $id]);

        return (string) $id;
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
