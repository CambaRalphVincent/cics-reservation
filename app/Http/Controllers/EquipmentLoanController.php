<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\EquipmentDecisionAccess;
use App\Services\EquipmentReservationService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class EquipmentLoanController extends ReservationFormController
{
    public function __construct(protected EquipmentDecisionAccess $access, protected EquipmentReservationService $service) {}

    protected function reviewKey(Request $request, string $occurrence, string $action, array $preview): string
    {
        $key = (string) Str::uuid();
        $sessionKey = 'equipment_'.$action.'_reviews';
        $reviews = $request->session()->get($sessionKey, []);
        $reviews[$key] = ['actor' => (string) $request->user()->getRawOriginal('id'), 'occurrence' => $occurrence,
            'command' => [...$preview['input'], ...$preview['versions']]];
        $request->session()->put($sessionKey, array_slice($reviews, -5, null, true));

        return $key;
    }

    protected function confirmedCommand(Request $request, string $occurrence, string $action): array
    {
        $input = $request->except('_token');
        $confirm = 'confirm_'.$action;
        abort_unless(array_diff(array_keys($input), ['idempotency_key', $confirm]) === []
            && in_array($input[$confirm] ?? null, ['1', 1], true)
            && is_string($input['idempotency_key'] ?? null) && Str::isUuid($input['idempotency_key']),
            422, 'Confirm the reviewed '.$action.'.');
        $key = $input['idempotency_key'];
        $review = $request->session()->get('equipment_'.$action.'_reviews', [])[$key] ?? null;
        abort_unless(($review['actor'] ?? null) === (string) $request->user()->getRawOriginal('id')
            && $review['occurrence'] === $occurrence, 409, 'Preview this '.$action.' again before confirming.');

        return [...$review['command'], 'idempotency_key' => $key];
    }

    protected function actionTarget(User $actor, string $occurrence, string ...$abilities): object
    {
        $target = $this->loans()->where('o.id', $occurrence)->first(['o.id', 'g.resource_id', 'g.requester_id']);
        abort_unless($target !== null && (string) $target->id === $occurrence, 404);
        foreach ($abilities as $ability) {
            abort_if($this->access->scope($actor, (string) $target->resource_id, $ability) === null, 404);
        }
        abort_if((string) $target->requester_id === (string) $actor->getRawOriginal('id'), 403);

        return $target;
    }

    protected function visibleLoan(User $actor, string $occurrence, ?Builder $pools): object
    {
        abort_if($pools === null, 404);
        $record = $this->assignedLoans($actor, $pools)->where('o.id', $occurrence)->first();
        abort_unless($record !== null && (string) $record->id === $occurrence, 404);

        return $record;
    }

    private function loans(): Builder
    {
        return DB::table('equipment_loans as loan')->join('reservation_occurrences as o', 'o.id', '=', 'loan.occurrence_id')
            ->join('reservation_groups as g', 'g.id', '=', 'o.group_id');
    }

    protected function assignedLoans(User $actor, Builder $pools): Builder
    {
        $query = $this->loans()->join('resources as pool', 'pool.id', '=', 'g.resource_id')
            ->whereIn('g.resource_id', $pools)->where('g.requester_id', '<>', $actor->getRawOriginal('id'))
            ->select('o.id as id', 'o.sequence', 'g.public_reference', 'g.snapshots->requester_name as borrower', 'pool.label',
                'g.resource_id', 'loan.id as loan_id', 'loan.released_qty', 'loan.due_at', 'loan.closed_at');
        $this->addReturnTotals($query);

        return $query;
    }
}
