<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class EquipmentPoolAvailability
{
    private const CHUNK_SIZE = 400;

    /**
     * The caller holds the pool resource lock. Each segment includes its start and
     * excludes its end. Equal-time deltas combine before the next segment begins.
     */
    public function segments(object $pool, string $start, string $end, CarbonImmutable $now, ?string $ownOccurrence = null): array
    {
        $baseline = (int) $pool->total_qty - (int) $pool->unavailable_on_hand - $this->outstanding((string) $pool->id);
        $holds = DB::table('reservation_groups as g')
            ->join('reservation_occurrences as o', 'o.group_id', '=', 'g.id')
            ->leftJoin('equipment_loans as l', 'l.occurrence_id', '=', 'o.id')
            ->leftJoin('equipment_no_shows as n', 'n.occurrence_id', '=', 'o.id')
            ->where('g.resource_id', $pool->id)->whereNull('l.id')
            ->when($ownOccurrence !== null, fn ($query) => $query->where('o.id', '<>', $ownOccurrence))
            ->where('o.starts_at', '<', $end)->where('o.ends_at', '>', $start)
            ->where(fn ($q) => $q->where('o.state', 'approved')->orWhere(fn ($p) => $p
                ->where('o.state', 'pending')->where('g.fixed_expiry', '>', RoomBookingPolicy::stamp($now))))
            ->select(['o.id', 'o.starts_at', 'o.ends_at', 'g.requested_qty', 'n.recorded_at as uncollected_at'])->sharedLock()
            ->lazyById(self::CHUNK_SIZE, 'o.id', 'id');

        $deltas = [$start => 0, $end => 0];
        foreach ($holds as $hold) {
            $from = max($start, RoomBookingPolicy::stamp(RoomBookingPolicy::utc($hold->starts_at)));
            $until = min($end, RoomBookingPolicy::stamp(RoomBookingPolicy::utc($hold->ends_at)));
            // A manual no-show releases the rest of this hold from the recorded instant.
            if ($hold->uncollected_at !== null) {
                $until = min($until, RoomBookingPolicy::stamp(RoomBookingPolicy::utc($hold->uncollected_at)));
            }
            if ($from < $until) {
                $deltas[$from] = ($deltas[$from] ?? 0) + (int) $hold->requested_qty;
                $deltas[$until] = ($deltas[$until] ?? 0) - (int) $hold->requested_qty;
            }
        }
        ksort($deltas, SORT_STRING);
        $used = 0;
        $previous = $start;
        $segments = [];
        foreach ($deltas as $instant => $delta) {
            if ($delta === 0 && $instant !== $end) {
                continue;
            }
            if ($instant > $previous) {
                $free = $baseline - $used;
                $segments[] = ['starts_at' => $previous, 'ends_at' => $instant,
                    'available_qty' => max(0, $free), 'shortage' => $free < 0];
            }
            $used += $delta;
            $previous = $instant;
        }

        return $segments;
    }

    private function outstanding(string $poolId): int
    {
        // Outstanding persists beyond due. Closed loans have been fully received.
        // A receipt removes good AND damaged units from physical outstanding;
        // the D04 unavailable-on-hand projection continues to account for damage.
        $outstanding = 0;
        DB::table('equipment_loans as l')->join('reservation_occurrences as o', 'o.id', '=', 'l.occurrence_id')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->where('g.resource_id', $poolId)->whereNull('l.closed_at')
            ->select(['l.id', 'l.released_qty'])->sharedLock()
            ->chunkById(self::CHUNK_SIZE, function (Collection $loans) use (&$outstanding): void {
                $received = DB::table('custody_receipts')->whereIn('loan_id', $loans->pluck('id'))
                    ->groupBy('loan_id')->sharedLock()->selectRaw('loan_id, SUM(good_delta) AS good, SUM(damaged_delta) AS damaged')
                    ->get()->keyBy('loan_id');
                foreach ($loans as $loan) {
                    $receipt = $received->get($loan->id);
                    $good = (int) ($receipt->good ?? 0);
                    $damaged = (int) ($receipt->damaged ?? 0);
                    $released = (int) $loan->released_qty;
                    abort_if($good < 0 || $damaged < 0 || $good > $released || $damaged > $released - $good,
                        409, 'The equipment custody balances need administrator review.');
                    $outstanding += $released - $good - $damaged;
                }
            }, 'l.id', 'id');

        return $outstanding;
    }
}
