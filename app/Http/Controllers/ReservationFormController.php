<?php

namespace App\Http\Controllers;

use App\Services\EquipmentMissingBalance;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class ReservationFormController extends Controller
{
    // Both the borrower and staff views join the selected occurrence's loan as "loan".
    protected function addReturnTotals(Builder $query): void
    {
        $receipts = DB::table('custody_receipts')->whereColumn('loan_id', 'loan.id');
        $query->selectSub((clone $receipts)->selectRaw('COALESCE(SUM(good_delta), 0)'), 'returned_good')
            ->selectSub($receipts->selectRaw('COALESCE(SUM(damaged_delta), 0)'), 'returned_damaged')
            ->selectSub(EquipmentMissingBalance::missingForLoan(), 'missing_qty');
    }

    /** Filter an already scoped reservation group query. Null means the full queue was requested. */
    protected function filterByPublicReference(Request $request, Builder $query): ?string
    {
        if (! $request->query->has('reference')) {
            return null;
        }

        $reference = $request->query('reference');
        if (! Str::isUuid($reference)) {
            $query->whereRaw('1 = 0');

            return '';
        }

        $reference = strtolower($reference);
        $query->where('g.public_reference', $reference);

        return $reference;
    }

    protected function choices(Request $request, string $kind): array
    {
        $selected = $request->input('user_affiliation_id', $request->old('user_affiliation_id', ''));
        $memberships = DB::table('user_affiliations as memberships')
            ->join('affiliations', 'affiliations.id', '=', 'memberships.affiliation_id')
            ->where('memberships.user_id', $request->user()->getKey())->whereNull('memberships.withdrawn_at')
            ->whereNotNull('memberships.confirmed_by')->whereNotNull('memberships.confirmed_at')->where('affiliations.active', true)
            ->select(['memberships.id as id', 'affiliations.name', 'affiliations.kind']);

        return [
            ...$this->resourceChoices($request, $kind),
            'memberships' => (clone $memberships)->orderBy('id')
                ->cursorPaginate(20, ['*'], 'memberships_cursor', $this->cursor($request, 'memberships_cursor'))->withQueryString(),
            'selectedMembership' => $this->validId($selected) ? $memberships->where('memberships.id', $selected)->first() : null,
        ];
    }

    protected function resourceChoices(Request $request, string $kind): array
    {
        $selected = $request->input('resource_id', $request->old('resource_id', ''));
        $resources = DB::table('resources')->where('kind', $kind)->whereNull('retired_at')->select(['id', 'label']);
        $cursor = $kind === 'room' ? 'rooms_cursor' : 'equipment_cursor';

        return [
            'resources' => (clone $resources)->orderBy('id')
                ->cursorPaginate(20, ['*'], $cursor, $this->cursor($request, $cursor))->withQueryString(),
            'selectedResource' => $this->validId($selected) ? $resources->where('id', $selected)->first() : null,
        ];
    }

    private function validId(mixed $id): bool
    {
        return is_string($id) && preg_match('/\A[1-9][0-9]{0,19}\z/', $id) === 1;
    }

    protected function cursor(Request $request, string $name = 'cursor', bool $withDueAt = false): ?Cursor
    {
        $value = $request->query($name);
        if ($value === null) {
            return null;
        }
        abort_unless(is_string($value) && strlen($value) <= 512, 422);
        $decoded = json_decode(base64_decode(strtr($value, '-_', '+/'), true) ?: '', true);
        abort_unless(is_array($decoded) && count($decoded) === ($withDueAt ? 3 : 2) && isset($decoded['id'], $decoded['_pointsToNextItems'])
            && (is_string($decoded['id']) || is_int($decoded['id']))
            && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $decoded['id']) === 1
            && is_bool($decoded['_pointsToNextItems']), 422);

        $parameters = ['id' => $decoded['id']];
        if ($withDueAt) {
            $dueAt = $decoded['due_at'] ?? null;
            abort_unless(is_string($dueAt)
                && preg_match('/\A(\d{4})-(\d{2})-(\d{2}) (?:[01]\d|2[0-3]):[0-5]\d:[0-5]\d(?:\.\d{1,6})?\z/', $dueAt, $date) === 1
                && checkdate((int) $date[2], (int) $date[3], (int) $date[1]), 422);
            $parameters['due_at'] = $dueAt;
        }

        return new Cursor($parameters, $decoded['_pointsToNextItems']);
    }
}
