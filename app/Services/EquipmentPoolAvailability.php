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
        return $this->calculate($pool, $start, $end, $now, $ownOccurrence);
    }

    /** The caller has checked staff access and holds a shared lock on this pool. Offset counts shortage intervals. */
    public function shortages(object $pool, string $start, string $end, CarbonImmutable $now, int $offset = 0, int $limit = 21): array
    {
        if ($limit <= 0) {
            return [];
        }

        return $this->calculate($pool, $start, $end, $now, null, $offset, $limit);
    }

    /** The caller holds the pool lock. Reservations awaiting pickup are still physically on the shelf. */
    public function shelfStock(object $pool): array
    {
        $outstanding = $this->outstanding((string) $pool->id);
        $withheld = (int) DB::table('equipment_shelf_counts')->where('resource_id', $pool->id)
            ->orderByDesc('id')->sharedLock()->value('shortage_after');

        return [
            'outstanding_qty' => $outstanding,
            'shortage_qty' => $withheld,
            'expected_qty' => (int) $pool->total_qty - (int) $pool->unavailable_on_hand - $outstanding - $withheld,
        ];
    }

    private function calculate(object $pool, string $start, string $end, CarbonImmutable $now, ?string $ownOccurrence, int $offset = 0, ?int $shortageLimit = null): array
    {
        $baseline = $this->shelfStock($pool)['expected_qty'];
        $holds = DB::table('reservation_groups as g')
            ->join('reservation_occurrences as o', 'o.group_id', '=', 'g.id')
            ->leftJoin('equipment_loans as l', 'l.occurrence_id', '=', 'o.id')
            ->leftJoin('equipment_no_shows as n', 'n.occurrence_id', '=', 'o.id')
            ->where('g.resource_id', $pool->id)->whereNull('l.id')
            ->when($ownOccurrence !== null, fn ($query) => $query->where('o.id', '<>', $ownOccurrence))
            ->where('o.starts_at', '<', $end)->where('o.ends_at', '>', $start)
            ->where(fn ($q) => $q->where('o.state', 'approved')->orWhere(fn ($p) => $p
                ->where('o.state', 'pending')->where('g.fixed_expiry', '>', RoomBookingPolicy::stamp($now))))
            ->select(['o.id', 'o.starts_at', 'o.ends_at', 'g.requested_qty', 'n.recorded_at as uncollected_at'])
            ->when($shortageLimit !== null, fn ($query) => $query->addSelect('g.public_reference', 'o.sequence', 'o.state'))
            ->sharedLock()->lazyById(self::CHUNK_SIZE, 'o.id', 'id');

        return $this->intervals($holds, $start, $end, $baseline, $offset, $shortageLimit);
    }

    private function intervals(iterable $holds, string $start, string $end, int $baseline, int $offset, ?int $shortageLimit): array
    {
        $review = $shortageLimit !== null;
        $deltas = [$start => 0, $end => 0];
        $arrivals = [];
        $departures = [];
        foreach ($holds as $hold) {
            $pickup = RoomBookingPolicy::stamp(RoomBookingPolicy::utc($hold->starts_at));
            $from = max($start, $pickup);
            $until = min($end, RoomBookingPolicy::stamp(RoomBookingPolicy::utc($hold->ends_at)));
            // A manual no-show releases the rest of this hold from the recorded instant.
            if ($hold->uncollected_at !== null) {
                $until = min($until, RoomBookingPolicy::stamp(RoomBookingPolicy::utc($hold->uncollected_at)));
            }
            if ($from >= $until) {
                continue;
            }
            $quantity = (int) $hold->requested_qty;
            $deltas[$from] = ($deltas[$from] ?? 0) + $quantity;
            $deltas[$until] = ($deltas[$until] ?? 0) - $quantity;
            if ($review) {
                $arrivals[$from][$hold->id] = [
                    'public_reference' => $hold->public_reference, 'sequence' => (int) $hold->sequence,
                    'starts_at' => $pickup, 'requested_qty' => $quantity, 'state' => $hold->state,
                ];
                $departures[$until][] = $hold->id;
            }
        }
        ksort($deltas, SORT_STRING);
        $free = $baseline;
        $previous = $start;
        $active = [];
        $segments = [];
        foreach ($deltas as $instant => $delta) {
            // A swap of equally sized bookings changes the affected references even when capacity stays the same.
            if (! $review && $delta === 0 && $instant !== $end) {
                continue;
            }
            if ($instant > $previous) {
                if (! $review) {
                    $segments[] = ['starts_at' => $previous, 'ends_at' => $instant,
                        'available_qty' => max(0, $free), 'shortage' => $free < 0];
                } elseif ($free < 0 && $active !== []) {
                    if ($offset > 0) {
                        $offset--;
                    } else {
                        $segments[] = ['starts_at' => $previous, 'ends_at' => $instant,
                            'shortage_qty' => -$free, 'commitments' => array_values($active)];
                        if (count($segments) === $shortageLimit) {
                            break;
                        }
                    }
                }
            }
            if ($review) {
                foreach ($departures[$instant] ?? [] as $id) {
                    unset($active[$id]);
                }
                foreach ($arrivals[$instant] ?? [] as $id => $commitment) {
                    $active[$id] = $commitment;
                }
            }
            $free -= $delta;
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
