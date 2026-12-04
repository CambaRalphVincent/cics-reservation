<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

trait CommandReceiptSupport
{
    private function rejectUnknown(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => 'Unexpected fields were supplied. Review the request form.']);
        }
    }

    private function keyRules(): array
    {
        return ['required', 'string', 'regex:/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/'];
    }

    private function hash(array $data): string
    {
        unset($data['idempotency_key']);
        ksort($data);

        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    private function replay(string $actorId, string $operation, array $data, string $hash): ?array
    {
        $receipt = DB::table('command_receipts')->where('actor_id', $actorId)->where('operation', $operation)
            ->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
        if ($receipt === null) {
            return null;
        }
        abort_unless(hash_equals($receipt->payload_hash, $hash), 409, 'This command key was already used for different input.');

        return [...json_decode($receipt->result, true, 512, JSON_THROW_ON_ERROR), 'replayed' => true];
    }

    private function receipt(string $actorId, string $operation, array $data, string $hash, array $result): void
    {
        DB::table('command_receipts')->insert([
            'actor_id' => $actorId, 'operation' => $operation, 'idempotency_key' => $data['idempotency_key'],
            'payload_hash' => $hash, 'result' => json_encode($result, JSON_THROW_ON_ERROR),
            'committed_at' => RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')),
        ]);
    }
}
