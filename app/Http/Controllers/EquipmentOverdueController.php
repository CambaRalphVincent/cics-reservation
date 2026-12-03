<?php

namespace App\Http\Controllers;

use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentMissingBalance;
use App\Services\RoomBookingPolicy;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EquipmentOverdueController extends ReservationFormController
{
    public function __invoke(Request $request, EquipmentDecisionAccess $access): View
    {
        $pools = $access->overduePools($request->user());
        abort_unless($pools !== null && (clone $pools)->exists(), 403);

        $cursor = $this->cursor($request, withDueAt: true);
        // SQLite can store the same UTC instant with or without trailing fractional zeros.
        $cutoff = rtrim(rtrim(RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')), '0'), '.');
        $records = DB::table('equipment_loans as loan')
            ->join('reservation_occurrences as o', 'o.id', '=', 'loan.occurrence_id')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id')
            ->join('resources as pool', 'pool.id', '=', 'g.resource_id')
            ->leftJoin('custody_receipts as receipt', 'receipt.loan_id', '=', 'loan.id')
            ->whereIn('g.resource_id', $pools)->where('loan.due_at', '<', $cutoff)
            ->groupBy('loan.id', 'loan.due_at', 'loan.released_qty', 'g.public_reference', 'o.sequence', 'pool.label')
            ->select('loan.id as id', 'loan.due_at as due_at', 'g.public_reference', 'o.sequence', 'pool.label')
            ->selectRaw('loan.released_qty - COALESCE(SUM(receipt.good_delta + receipt.damaged_delta), 0) AS outstanding_qty')
            ->selectSub(EquipmentMissingBalance::missingForLoan(), 'missing_qty')
            ->having('outstanding_qty', '>', 0)
            ->orderBy('due_at')->orderBy('id')
            ->cursorPaginate(20, ['*'], 'cursor', $cursor);

        return view('equipment-overdue.index', ['records' => $records]);
    }
}
