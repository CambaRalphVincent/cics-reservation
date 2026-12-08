<?php

namespace App\Http\Controllers;

use App\Http\Requests\MembershipDecisionRequest;
use App\Models\User;
use App\Services\MembershipAccess;
use App\Services\MembershipService;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MembershipController extends Controller
{
    public function index(Request $request, MembershipAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);
        $listQuery = $this->listQuery($request);
        $state = $listQuery['state'];
        $search = $listQuery['q'] ?? '';

        $memberships = DB::table('user_affiliations as memberships')
            ->join('users as members', 'members.id', '=', 'memberships.user_id')
            ->join('affiliations', 'affiliations.id', '=', 'memberships.affiliation_id')
            ->select([
                'memberships.id as id', 'members.name as member_name', 'members.email as member_email',
                'affiliations.name as affiliation_name', 'affiliations.kind', 'affiliations.active',
                'memberships.confirmed_by', 'memberships.confirmed_at', 'memberships.withdrawn_at',
            ]);

        if ($state === 'withdrawn') {
            $memberships->whereNotNull('memberships.withdrawn_at');
        } else {
            $memberships->whereNull('memberships.withdrawn_at');
            if ($state === 'confirmed') {
                $memberships->whereNotNull('memberships.confirmed_by')->whereNotNull('memberships.confirmed_at');
            } else {
                $memberships->whereNull('memberships.confirmed_by')->whereNull('memberships.confirmed_at');
            }
        }

        if ($search !== '') {
            $pattern = $this->containsPattern($search);
            $memberships->whereRaw("(LOWER(members.name) LIKE LOWER(?) ESCAPE '!' OR LOWER(affiliations.name) LIKE LOWER(?) ESCAPE '!')",
                [$pattern, $pattern]);
        }

        return view('memberships.index', [
            'state' => $state, 'search' => $search, 'listQuery' => $listQuery, 'listContext' => $this->formContext($listQuery),
            'memberships' => $memberships->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $listQuery['cursor'] ?? null)
                ->appends($listQuery),
        ]);
    }

    public function create(Request $request, MembershipAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);
        $userId = $request->query('user_id', '');
        $affiliationId = $request->query('affiliation_id', '');
        abort_unless(is_string($userId) && is_string($affiliationId), 422);
        $listQuery = $this->listQuery($request);
        $accountSearch = $this->searchTerm($request, 'account_search');
        $usersCursor = $this->cursor($request, 'users_cursor');

        // A failed review belongs to its exact pair, never to a newly selected account or affiliation.
        $useOldInput = ! $request->boolean('fresh')
            && $request->session()->get('membership_input_target') === 'create'
            && $this->input($request, true, 'user_id') === $userId
            && $this->input($request, true, 'affiliation_id') === $affiliationId;
        if ($useOldInput) {
            // A refresh or selector page must not silently replace a failed review.
            $request->session()->keep(['membership_input_target', '_old_input', 'errors']);
        }
        $target = $this->validId($userId) ? $this->users()->find($userId) : null;
        $affiliation = $this->validId($affiliationId)
            ? DB::table('affiliations')->where('id', $affiliationId)
                ->first(['id', 'name', 'kind', 'active', 'revision', 'adviser_or_head_name']) : null;
        $expectedIdentityRevision = $this->input($request, $useOldInput, 'expected_identity_revision', (string) ($target?->identity_revision ?? ''));
        $expectedAffiliationRevision = $this->input($request, $useOldInput, 'expected_affiliation_revision', (string) ($affiliation?->revision ?? ''));
        $staleForm = $useOldInput && ($target === null || $affiliation === null
            || $expectedIdentityRevision !== (string) $target->identity_revision
            || $expectedAffiliationRevision !== (string) $affiliation->revision);
        $openMembership = $target !== null && $affiliation !== null
            ? DB::table('user_affiliations')->where('user_id', $target->id)
                ->where('affiliation_id', $affiliation->id)->whereNull('withdrawn_at')->first(['id']) : null;
        $isSelf = $target !== null && (string) $request->user()->getKey() === (string) $target->id;
        $coherentSelection = $target !== null && $affiliation !== null
            && $this->coherentIdentity($target) && $this->coherentCatalog($affiliation);

        return view('memberships.create', [
            'listQuery' => $listQuery, 'listContext' => $this->formContext($listQuery),
            'users' => $target === null ? $this->accountChoices($accountSearch, $usersCursor) : null,
            'accountSearch' => $accountSearch,
            'affiliations' => DB::table('affiliations')->select(['id', 'name', 'kind'])
                ->where('active', true)->orderBy('id')->cursorPaginate(20, ['*'], 'affiliations_cursor', $this->cursor($request, 'affiliations_cursor'))->withQueryString(),
            'target' => $target, 'affiliation' => $affiliation,
            'userId' => $userId, 'affiliationId' => $affiliationId,
            'useOldInput' => $useOldInput, 'staleForm' => $staleForm,
            'expectedIdentityRevision' => $expectedIdentityRevision,
            'expectedAffiliationRevision' => $expectedAffiliationRevision,
            'idempotencyKey' => $this->input($request, $useOldInput, 'idempotency_key', (string) Str::uuid()),
            'reason' => $this->input($request, $useOldInput, 'reason'),
            'isSelf' => $isSelf, 'openMembership' => $openMembership,
            'coherentSelection' => $coherentSelection,
            'canCreate' => $coherentSelection && (string) $affiliation->active === '1'
                && ! $isSelf && $openMembership === null && ! $staleForm,
        ]);
    }

    public function store(MembershipDecisionRequest $request, MembershipService $service): RedirectResponse
    {
        $listContext = $this->formContext($this->listQuery($request));

        try {
            $result = $service->create($request->user(), $request->validated());
        } catch (ValidationException $exception) {
            $request->rememberReview();
            $exception->redirectTo($request->reviewUrl());

            throw $exception;
        }

        return redirect()->route('memberships.show', ['membership' => $result['membership_id'], ...$listContext])
            ->with('status', $result['replayed'] ? 'membership-replayed' : 'membership-created');
    }

    public function show(Request $request, string $membership, MembershipAccess $access): View
    {
        // Denied readers must not learn whether a particular membership exists.
        abort_unless($access->allows($request->user()), 403);
        abort_unless($this->validId($membership), 404);
        $listQuery = $this->listQuery($request);
        $listContext = $this->formContext($listQuery);
        $record = $this->memberships()->where('memberships.id', $membership)->first();
        abort_if($record === null, 404);
        $target = $this->users()->findOrFail($record->user_id);
        $affiliation = DB::table('affiliations')->where('id', $record->affiliation_id)
            ->first(['id', 'name', 'kind', 'active', 'revision', 'adviser_or_head_name']);
        abort_if($affiliation === null, 404);

        $useOldInput = ! $request->boolean('fresh')
            && $request->session()->get('membership_input_target') === (string) $record->id;
        if ($useOldInput) {
            $request->session()->keep(['membership_input_target', '_old_input', 'errors']);
        }
        $userId = $this->input($request, $useOldInput, 'user_id', (string) $record->user_id);
        $affiliationId = $this->input($request, $useOldInput, 'affiliation_id', (string) $record->affiliation_id);
        $expectedIdentityRevision = $this->input($request, $useOldInput, 'expected_identity_revision', (string) $target->identity_revision);
        $expectedAffiliationRevision = $this->input($request, $useOldInput, 'expected_affiliation_revision', (string) $affiliation->revision);
        $staleForm = $useOldInput && ($expectedIdentityRevision !== (string) $target->identity_revision
            || $expectedAffiliationRevision !== (string) $affiliation->revision
            || $userId !== (string) $record->user_id || $affiliationId !== (string) $record->affiliation_id);
        $pairedConfirmation = ($record->confirmed_by === null) === ($record->confirmed_at === null);
        $state = ! $pairedConfirmation ? 'review' : ($record->withdrawn_at !== null
            ? 'withdrawn' : ($record->confirmed_at === null ? 'pending' : 'confirmed'));
        $isSelf = (string) $request->user()->getKey() === (string) $target->id;
        $coherentSelection = $this->coherentIdentity($target) && $this->coherentCatalog($affiliation)
            && $pairedConfirmation && ($record->confirmed_by === null
                || (string) $record->confirmed_by !== (string) $record->user_id);
        $canChange = $coherentSelection && ! $isSelf && ! $staleForm;

        return view('memberships.show', [
            'listQuery' => $listQuery, 'listContext' => $listContext,
            'membership' => $record, 'target' => $target, 'affiliation' => $affiliation,
            'state' => $state, 'isSelf' => $isSelf, 'coherentSelection' => $coherentSelection,
            'history' => $this->memberships()->where('memberships.user_id', $record->user_id)
                ->where('memberships.affiliation_id', $record->affiliation_id)
                ->orderBy('id')->cursorPaginate(20, ['*'], 'cursor', $this->cursor($request))->withQueryString(),
            'useOldInput' => $useOldInput, 'staleForm' => $staleForm,
            'userId' => $userId, 'affiliationId' => $affiliationId,
            'expectedIdentityRevision' => $expectedIdentityRevision,
            'expectedAffiliationRevision' => $expectedAffiliationRevision,
            'idempotencyKey' => $this->input($request, $useOldInput, 'idempotency_key', (string) Str::uuid()),
            'action' => $this->input($request, $useOldInput, 'action'),
            'reason' => $this->input($request, $useOldInput, 'reason'),
            'canConfirm' => $canChange && $state === 'pending' && (string) $affiliation->active === '1',
            'canWithdraw' => $canChange && in_array($state, ['pending', 'confirmed'], true),
        ]);
    }

    public function update(MembershipDecisionRequest $request, string $membership, MembershipService $service): RedirectResponse
    {
        $listContext = $this->formContext($this->listQuery($request));

        try {
            $result = $service->change($request->user(), $membership, $request->validated());
        } catch (ValidationException $exception) {
            $request->rememberReview();
            $exception->redirectTo($request->reviewUrl());

            throw $exception;
        }

        return redirect()->route('memberships.show', ['membership' => $membership, ...$listContext])
            ->with('status', $result['replayed'] ? 'membership-replayed' : 'membership-recorded');
    }

    private function listQuery(Request $request): array
    {
        $onIndex = $request->routeIs('memberships.index');
        $state = $onIndex ? $request->query('state', 'pending') : $request->query('list_state');
        abort_unless((! $onIndex && $state === null) || in_array($state, ['pending', 'confirmed', 'withdrawn'], true), 422);

        return array_filter([
            'state' => $state,
            'q' => $this->searchTerm($request, 'q'),
            'cursor' => $this->cursor($request, $onIndex ? 'cursor' : 'list_cursor')?->encode(),
        ], static fn ($value) => $value !== null && $value !== '');
    }

    private function formContext(array $listQuery): array
    {
        // The decision command protects "state", and membership history has its own "cursor".
        return array_filter([
            'list_state' => $listQuery['state'] ?? null,
            'q' => $listQuery['q'] ?? null,
            'list_cursor' => $listQuery['cursor'] ?? null,
        ], static fn ($value) => $value !== null);
    }

    private function searchTerm(Request $request, string $key): string
    {
        $search = $request->query($key) ?? '';
        abort_unless(is_string($search) && Str::length($search) <= 255, 422);

        return trim($search);
    }

    private function containsPattern(string $search): string
    {
        return '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
    }

    private function accountChoices(string $search, ?Cursor $cursor): CursorPaginator
    {
        $users = $this->users()->select(['id', 'name', 'email']);
        if ($search !== '') {
            $pattern = $this->containsPattern($search);
            $users->whereRaw("(LOWER(name) LIKE LOWER(?) ESCAPE '!' OR LOWER(email) LIKE LOWER(?) ESCAPE '!')", [$pattern, $pattern]);
        }

        return $users->orderBy('id')->cursorPaginate(20, ['*'], 'users_cursor', $cursor)->withQueryString();
    }

    private function users(): Builder
    {
        return User::query()->withCasts(['id' => 'string'])->select([
            'id', 'name', 'email', 'email_verified_at', 'eligibility_state',
            'eligibility_confirmed_by', 'eligibility_confirmed_at', 'identity_revision',
        ]);
    }

    private function memberships(): \Illuminate\Database\Query\Builder
    {
        return DB::table('user_affiliations as memberships')
            ->leftJoin('users as confirmers', 'confirmers.id', '=', 'memberships.confirmed_by')
            ->select([
                'memberships.id as id', 'memberships.user_id', 'memberships.affiliation_id',
                'memberships.confirmed_by', 'memberships.confirmed_at', 'memberships.withdrawn_at',
                'confirmers.name as confirmer_name',
            ]);
    }

    private function input(Request $request, bool $useOldInput, string $key, string $default = ''): string
    {
        $value = $useOldInput ? $request->old($key, '') : $default;

        return is_string($value) ? $value : '';
    }

    private function validId(string $value): bool
    {
        return preg_match('/\A[1-9][0-9]{0,19}\z/', $value) === 1;
    }

    private function cursor(Request $request, string $name = 'cursor'): ?Cursor
    {
        $encoded = $request->query($name);
        if ($encoded === null) {
            return null;
        }

        abort_unless(is_string($encoded) && strlen($encoded) <= 512, 422);
        $parameters = json_decode(base64_decode(strtr($encoded, '-_', '+/'), true) ?: '', true);
        abort_unless(is_array($parameters) && count($parameters) === 2
            && isset($parameters['id'], $parameters['_pointsToNextItems'])
            && (is_string($parameters['id']) || is_int($parameters['id']))
            && $this->validId((string) $parameters['id'])
            && is_bool($parameters['_pointsToNextItems']), 422);

        return new Cursor(['id' => $parameters['id']], $parameters['_pointsToNextItems']);
    }

    private function coherentIdentity(User $user): bool
    {
        return in_array($user->eligibility_state, ['pending', 'confirmed', 'withdrawn'], true)
            && ($user->eligibility_state === 'confirmed'
                ? $user->eligibility_confirmed_by !== null && $user->eligibility_confirmed_at !== null
                    && (string) $user->eligibility_confirmed_by !== (string) $user->id
                : $user->eligibility_confirmed_by === null && $user->eligibility_confirmed_at === null);
    }

    private function coherentCatalog(object $affiliation): bool
    {
        return in_array($affiliation->kind, ['organization', 'department'], true)
            && in_array((string) $affiliation->active, ['0', '1'], true);
    }
}
