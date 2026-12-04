<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class EquipmentCorrectableReceipts
{
    public static function query(): Builder
    {
        $corrections = DB::table('custody_receipts as adjustment')
            ->whereColumn('adjustment.loan_id', 'original.loan_id')
            ->whereColumn('adjustment.corrects_id', 'original.id')
            ->selectRaw('COALESCE(SUM(adjustment.good_delta), 0)');

        $receipts = DB::table('custody_receipts as original')
            ->join('equipment_loans as source_loan', 'source_loan.id', '=', 'original.loan_id')
            ->where('original.kind', 'receipt')->where('original.good_delta', '>', 0)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')
                ->from('equipment_missing_recoveries')->whereColumn('receipt_id', 'original.id'))
            // Older ledger data can point at a correction. Only direct adjustments have an unambiguous total here.
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('custody_receipts as direct')
                ->join('custody_receipts as nested', 'nested.corrects_id', '=', 'direct.id')
                ->whereColumn('direct.loan_id', 'original.loan_id')->whereColumn('direct.corrects_id', 'original.id'))
            ->select('source_loan.released_qty', 'original.id', 'original.loan_id', 'original.good_delta', 'original.damaged_delta', 'original.recorded_at')
            ->selectRaw('original.good_delta + ('.$corrections->toSql().') AS effective_good_qty', $corrections->getBindings());

        return DB::query()->fromSub($receipts, 'correctable_receipts')->where('effective_good_qty', '>', 0)
            ->whereColumn('effective_good_qty', '<=', 'released_qty');
    }
}
