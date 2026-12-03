<?php

namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class EquipmentMissingBalance
{
    private static function recovered(): Builder
    {
        return DB::table('equipment_missing_recoveries as recovery')
            ->join('custody_receipts as receipt', 'receipt.id', '=', 'recovery.receipt_id')
            ->selectRaw('COALESCE(SUM(receipt.good_delta + receipt.damaged_delta), 0)');
    }

    // Read projections use "issue" for a condition issue and "loan" for the selected loan.
    public static function recoveredForIssue(): Builder
    {
        return self::recovered()->whereColumn('recovery.issue_id', 'issue.id');
    }

    public static function missingForLoan(): Builder
    {
        $opened = DB::table('condition_issues')->whereColumn('loan_id', 'loan.id')->where('kind', 'missing')
            ->selectRaw('COALESCE(SUM(opened_qty), 0)');
        $recovered = self::recovered()->whereColumn('recovery.loan_id', 'loan.id');

        return DB::query()->selectRaw('('.$opened->toSql().') - ('.$recovered->toSql().')',
            [...$opened->getBindings(), ...$recovered->getBindings()]);
    }
}
