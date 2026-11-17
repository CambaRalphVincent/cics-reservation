<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class RoomCatalogService
{
    public function create(User $actor, array $input): array
    {
        return $this->execute($actor, null, $input);
    }

    public function change(User $actor, string $roomId, array $input): array
    {
        Validator::make(['room_id' => $roomId], ['room_id' => ['required', 'string', 'regex:/\A[1-9][0-9]{0,19}\z/']])->validate();

        return $this->execute($actor, $roomId, $input);
    }

    private function execute(User $actor, ?string $roomId, array $input): array
    {
        if (array_diff(array_keys($input), ['action', 'label', 'expected_version', 'reason', 'idempotency_key',
            'id', 'kind', 'version', 'total_qty', 'unavailable_on_hand', 'retired_at']) !== []) {
            throw ValidationException::withMessages(['input' => 'Unexpected room catalog input.']);
        }
        foreach (['label', 'reason'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = $field === 'label'
                    ? Str::trim(preg_replace('/[\p{Z}\s\x{0085}]+/u', ' ', $input[$field]) ?? $input[$field])
                    : Str::trim($input[$field]);
            }
        }
        $data = Validator::make($input, [
            'action' => $roomId === null ? ['prohibited'] : ['required', 'string', 'in:rename,retire,reactivate'],
            'label' => $roomId === null || ($input['action'] ?? null) === 'rename'
                ? ['required', 'string', 'max:120', 'not_regex:/\x00/'] : ['prohibited'],
            'expected_version' => $roomId === null ? ['prohibited'] : ['required', 'string', 'regex:/\A(?:0|[1-9][0-9]{0,9})\z/'],
            'reason' => ['required', 'string', 'max:1000'],
            'idempotency_key' => ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'],
            'id' => ['prohibited'], 'kind' => ['prohibited'], 'version' => ['prohibited'],
            'total_qty' => ['prohibited'], 'unavailable_on_hand' => ['prohibited'], 'retired_at' => ['prohibited'],
        ])->validate();
        $data['action'] = $roomId === null ? 'create' : $data['action'];
        $hash = hash('sha256', json_encode([
            'room_id' => $roomId, 'action' => $data['action'], 'label' => $data['label'] ?? null,
            'expected_version' => $data['expected_version'] ?? null, 'reason' => $data['reason'],
        ], JSON_THROW_ON_ERROR));
        $actorId = (string) $actor->getRawOriginal('id');

        return DB::transaction(function () use ($actorId, $roomId, $data, $hash): array {
            // This resource-only command never acquires booking configuration after a user lock.
            $current = User::query()->whereKey($actorId)->lockForUpdate()->first();
            $current?->setKeyType('string');
            $room = $roomId === null ? null : DB::table('resources')->where('id', $roomId)->lockForUpdate()->first();
            abort_unless($current !== null && app(CurrentAdministrativeAccess::class)->allows($current, 'resource.manage', true), 403);
            abort_if($roomId !== null && ($room === null || $room->kind !== 'room'), 404);
            $receipt = DB::table('command_receipts')->where('actor_id', $actorId)->where('operation', 'room.catalog')
                ->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
            if ($receipt !== null) {
                abort_unless(hash_equals($receipt->payload_hash, $hash), 409, 'This command key was used for different input. Start a new review.');

                return [...json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
            }
            $timestamp = now()->utc()->format('Y-m-d H:i:s.u');
            $before = $room === null ? null : $this->snapshot($room);
            if ($room !== null) {
                abort_unless($data['expected_version'] === (string) $room->version, 409, 'This room changed after your review. Reload the current details.');
                abort_unless($room->total_qty === null && $room->unavailable_on_hand === null
                    && preg_match('/\A(?:0|[1-9][0-9]*)\z/', (string) $room->version) === 1
                    && (int) $room->version < 2147483647, 409, 'This room requires catalog-state review.');
                $changes = ['version' => (int) $room->version + 1];
                if ($data['action'] === 'rename') {
                    abort_if($data['label'] === $room->label, 409, 'The room already has this label.');
                    $changes['label'] = $data['label'];
                } elseif ($data['action'] === 'retire') {
                    abort_if($room->retired_at !== null, 409, 'This room is already retired.');
                    $changes['retired_at'] = $timestamp;
                } else {
                    abort_if($room->retired_at === null, 409, 'This room is already active.');
                    $changes['retired_at'] = null;
                }
            }
            try {
                if ($roomId === null) {
                    DB::table('resources')->insert(['kind' => 'room', 'label' => $data['label'], 'version' => 0]);
                    $room = DB::table('resources')->where('kind', 'room')->where('label', $data['label'])->lockForUpdate()->firstOrFail();
                } else {
                    DB::table('resources')->where('id', $roomId)->update($changes);
                    $room = DB::table('resources')->where('id', $roomId)->firstOrFail();
                }
            } catch (UniqueConstraintViolationException $exception) {
                if ($exception->index === 'resources_kind_label_unique' || $exception->columns === ['kind', 'label']) {
                    throw ValidationException::withMessages(['label' => 'This label is already reserved by an active or retired room.']);
                }
                throw $exception;
            }
            $eventKey = (string) Str::uuid();
            DB::table('audit_events')->insert([
                'event_key' => $eventKey, 'actor_id' => $actorId, 'subject_type' => 'resource', 'subject_id' => $room->id,
                'event_type' => 'room.'.$data['action'], 'before' => json_encode($before, JSON_THROW_ON_ERROR),
                'after' => json_encode($this->snapshot($room), JSON_THROW_ON_ERROR), 'reason' => $data['reason'], 'recorded_at' => $timestamp,
            ]);
            $result = ['room_id' => (string) $room->id, 'version' => (string) $room->version, 'event_key' => $eventKey];
            DB::table('command_receipts')->insert([
                'actor_id' => $actorId, 'operation' => 'room.catalog', 'idempotency_key' => $data['idempotency_key'],
                'payload_hash' => $hash, 'result' => json_encode($result, JSON_THROW_ON_ERROR), 'committed_at' => $timestamp,
            ]);

            return [...$result, 'replayed' => false];
        }, 3);
    }

    private function snapshot(object $room): array
    {
        return ['id' => (string) $room->id, 'kind' => $room->kind, 'label' => $room->label,
            'retired_at' => $room->retired_at, 'version' => (string) $room->version];
    }
}
