<?php

namespace App\Http\Controllers;

use App\Services\EquipmentMissingBalance;
use App\Services\RoomBookingPolicy;
use App\Services\RoomDecisionAccess;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

abstract class ReservationFormController extends Controller
{
    private const DECISION_STATES = ['pending', 'approved', 'rejected', 'cancelled', 'expired', 'all'];

    protected function decisionQueue(Request $request, ?Builder $resources, string $kind): View
    {
        abort_unless($resources !== null && (clone $resources)->exists(), 403);
        $filters = $this->decisionQueueFilters($request, 'pending');
        $search = $filters['q'] ?? '';
        $now = CarbonImmutable::now('UTC');
        $requests = RoomDecisionAccess::requestsInState($resources, $filters['state'], $now, $search)
            ->select(['id', 'public_reference', 'snapshots', 'fixed_expiry'])
            ->selectRaw("CASE WHEN decision_state = 'pending' AND fixed_expiry <= ? THEN 'expired' ELSE decision_state END AS effective_state",
                [RoomBookingPolicy::stamp($now)])
            ->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->appends($filters);

        // Page the groups first so a recurring request appears once and all its dates stay together.
        $schedules = $requests->isEmpty() ? collect() : DB::table('reservation_occurrences')
            ->whereIn('group_id', $requests->pluck('id'))->orderBy('group_id')->orderBy('sequence')
            ->get(['group_id', 'starts_at', 'ends_at', 'state'])->groupBy('group_id');

        return view('room-decisions.index', [
            'decisionKind' => $kind, 'states' => self::DECISION_STATES, 'state' => $filters['state'],
            'search' => $search, 'requests' => $requests, 'schedules' => $schedules,
        ]);
    }

    protected function decisionQueueFilters(Request $request, string $defaultState): array
    {
        $state = $request->query('state', $defaultState);
        abort_unless(in_array($state, self::DECISION_STATES, true), 422);
        $query = $request->query('q') ?? '';
        abort_unless(is_string($query) && Str::length($query) <= 255, 422);
        $search = trim($query);

        return $search === '' ? ['state' => $state] : ['state' => $state, 'q' => $search];
    }

    // Both the borrower and staff views join the selected occurrence's loan as "loan".
    protected function addReturnTotals(Builder $query): void
    {
        $receipts = DB::table('custody_receipts')->whereColumn('loan_id', 'loan.id');
        $query->selectSub((clone $receipts)->selectRaw('COALESCE(SUM(good_delta), 0)'), 'returned_good')
            ->selectSub($receipts->selectRaw('COALESCE(SUM(damaged_delta), 0)'), 'returned_damaged')
            ->selectSub(EquipmentMissingBalance::missingForLoan(), 'missing_qty');
    }

    /** Return the text for the reference field, or null when showing the full queue. */
    protected function filterByCustodyReference(Request $request, Builder $query): ?string
    {
        if ($request->isMethod('post')) {
            $this->filterByScannedToken($query, $request->post('lookup_token'));

            // Keep the raw token out of the rendered form and pagination links.
            return '';
        }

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

    protected function custodyQueuePage(Request $request, Builder $query, ?string $reference): CursorPaginator|Paginator
    {
        $query->orderBy('id');
        if ($request->isMethod('post')) {
            // A scan selects at most one group (eight occurrences), so every match fits on the first page.
            return $query->simplePaginate(20, page: 1);
        }

        return $query->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->appends(['reference' => $reference]);
    }

    private function filterByScannedToken(Builder $query, mixed $token): void
    {
        if (! is_string($token) || preg_match('/\A[0-9a-f]{64}\z/', $token) !== 1) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->whereExists(DB::table('reference_tokens as token')
            ->selectRaw('1')
            ->where('token.token_hash', hash('sha256', $token))
            ->whereNull('token.revoked_at')
            ->where('token.expires_at', '>', RoomBookingPolicy::stamp(CarbonImmutable::now('UTC')))
            ->whereColumn('token.group_id', 'g.id')
            ->where(fn (Builder $scope) => $scope->whereNull('token.occurrence_id')->orWhereColumn('token.occurrence_id', 'o.id')));
    }

    protected function pickerSearch(Request $request, string $searchField, array $draftFields): string
    {
        $pickerFields = [...$draftFields, '_token', 'picker', $searchField];
        abort_unless(array_diff(array_keys($request->post()), $pickerFields) === [], 422);

        return match ($request->post('picker')) {
            'search' => $this->availabilitySearch($request, $searchField),
            'clear' => '',
            null => $this->availabilitySearch($request),
            default => abort(422),
        };
    }

    protected function choices(Request $request, string $kind, string $search, array $selection): array
    {
        $membershipId = $selection['user_affiliation_id'] ?? null;
        $resourceId = $selection['resource_id'] ?? null;
        $cursorName = $kind === 'room' ? 'rooms_cursor' : 'equipment_cursor';
        $memberships = $request->user()->bookingMemberships()
            ->select(['memberships.id as id', 'affiliations.name', 'affiliations.kind']);

        return [
            'resources' => $this->availabilityPage($kind, $search, $this->cursor($request, $cursorName), $cursorName)->withQueryString(),
            'selectedResource' => $this->validId($resourceId) ? $this->activeResources($kind)->where('id', $resourceId)->first() : null,
            'memberships' => (clone $memberships)->orderBy('id')
                ->cursorPaginate(20, ['*'], 'memberships_cursor', $this->cursor($request, 'memberships_cursor'))->withQueryString(),
            'selectedMembership' => $this->validId($membershipId) ? $memberships->where('memberships.id', $membershipId)->first() : null,
        ];
    }

    protected function availabilitySearch(Request $request, string $field = 'q'): string
    {
        $search = $request->input($field) ?? '';
        abort_unless(is_string($search) && Str::length($search) <= 255, 422);

        return trim($search);
    }

    protected function availabilityPage(string $kind, string $search, ?Cursor $cursor, string $cursorName = 'cursor'): CursorPaginator
    {
        $resources = $this->activeResources($kind);
        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $resources->whereRaw("label LIKE ? ESCAPE '!'", [$pattern]);
        }

        return $resources->orderBy('id')->cursorPaginate(20, ['id', 'label'], $cursorName, $cursor)
            ->appends($search === '' ? [] : ['q' => $search]);
    }

    protected function activeResources(string $kind): Builder
    {
        return DB::table('resources')->where('kind', $kind)->whereNull('retired_at')->select(['id', 'label']);
    }

    protected function validId(mixed $id): bool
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
