<?php

namespace App\Http\Controllers;

use App\Http\Requests\AffiliationCatalogRequest;
use App\Services\AffiliationAccess;
use App\Services\AffiliationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AffiliationController extends Controller
{
    public function index(Request $request, AffiliationAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);

        $listQuery = $this->listQuery($request);
        $state = $listQuery['state'] ?? 'inactive';
        $search = $listQuery['q'] ?? '';
        $listQuery = ['state' => $state, ...$listQuery];

        $affiliations = DB::table('affiliations')->where('active', $state === 'active');
        if ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $affiliations->whereRaw("(LOWER(name) LIKE LOWER(?) ESCAPE '!' OR LOWER(adviser_or_head_name) LIKE LOWER(?) ESCAPE '!')",
                [$pattern, $pattern]);
        }

        return view('affiliations.index', [
            'state' => $state,
            'search' => $search,
            'listQuery' => $listQuery,
            'affiliations' => $affiliations->orderBy('id')
                ->cursorPaginate(20, ['id', 'kind', 'name', 'adviser_or_head_name'], 'cursor', $listQuery['cursor'] ?? null)
                ->appends($listQuery),
        ]);
    }

    public function create(Request $request, AffiliationAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);
        $useOldInput = ! $request->boolean('fresh')
            && $request->session()->get('affiliation_input_target') === 'create';

        return view('affiliations.create', [
            'listQuery' => $this->listQuery($request),
            'useOldInput' => $useOldInput,
            'kind' => $this->input($request, $useOldInput, 'kind'),
            'name' => $this->input($request, $useOldInput, 'name'),
            'adviserOrHeadName' => $this->input($request, $useOldInput, 'adviser_or_head_name'),
            'reason' => $this->input($request, $useOldInput, 'reason'),
            'idempotencyKey' => $this->input($request, $useOldInput, 'idempotency_key', (string) Str::uuid()),
        ]);
    }

    public function store(AffiliationCatalogRequest $request, AffiliationService $service): RedirectResponse
    {
        $listQuery = $this->listQuery($request);

        try {
            $result = $service->create($request->user(), $request->validated());
        } catch (ValidationException $exception) {
            $request->session()->flash('affiliation_input_target', 'create');
            $exception->redirectTo(route('affiliations.create', $listQuery));

            throw $exception;
        }

        return redirect()->route('affiliations.show', ['affiliation' => $result['affiliation_id'], ...$listQuery])
            ->with('status', $result['replayed'] ? 'affiliation-replayed' : 'affiliation-created')
            ->with('affiliation_status_target', (string) $result['affiliation_id']);
    }

    public function show(Request $request, string $affiliation, AffiliationAccess $access): View
    {
        // Authorize before looking up the record so denied readers cannot enumerate it.
        abort_unless($access->allows($request->user()), 403);
        $target = DB::table('affiliations')->where('id', $affiliation)
            ->first(['id', 'kind', 'name', 'adviser_or_head_name', 'active', 'revision']);
        abort_if($target === null, 404);

        $useOldInput = ! $request->boolean('fresh')
            && $request->session()->get('affiliation_input_target') === (string) $target->id;
        $oldAction = $this->input($request, $useOldInput, 'action');
        $useUpdateInput = $useOldInput && $oldAction === 'update';
        // Keep the failed action and its key even if another administrator changed the state.
        $stateAction = $useOldInput && in_array($oldAction, ['activate', 'deactivate'], true)
            ? $oldAction : ((string) $target->active === '1' ? 'deactivate' : 'activate');
        $useStateInput = $useOldInput && $oldAction === $stateAction;
        $expectedRevision = $this->input($request, $useOldInput, 'expected_revision', (string) $target->revision);

        return view('affiliations.show', [
            'listQuery' => $this->listQuery($request),
            'affiliation' => $target,
            'useOldInput' => $useOldInput,
            'useUpdateInput' => $useUpdateInput,
            'useStateInput' => $useStateInput,
            'expectedRevision' => $expectedRevision,
            'staleForm' => $useOldInput && $expectedRevision !== (string) $target->revision,
            'name' => $this->input($request, $useUpdateInput, 'name', $target->name),
            'adviserOrHeadName' => $this->input($request, $useUpdateInput, 'adviser_or_head_name', $target->adviser_or_head_name),
            'updateReason' => $this->input($request, $useUpdateInput, 'reason'),
            'updateKey' => $this->input($request, $useUpdateInput, 'idempotency_key', (string) Str::uuid()),
            'stateAction' => $stateAction,
            'stateReason' => $this->input($request, $useStateInput, 'reason'),
            'stateKey' => $this->input($request, $useStateInput, 'idempotency_key', (string) Str::uuid()),
            'activationRestricted' => $access->hasConfirmedMembership($request->user(), (string) $target->id),
            'coherentCatalog' => in_array($target->kind, ['organization', 'department'], true)
                && in_array((string) $target->active, ['0', '1'], true),
        ]);
    }

    public function update(AffiliationCatalogRequest $request, string $affiliation, AffiliationService $service): RedirectResponse
    {
        $listQuery = $this->listQuery($request);

        try {
            $result = $service->change($request->user(), $affiliation, $request->validated());
        } catch (ValidationException $exception) {
            $request->session()->flash('affiliation_input_target', $affiliation);
            $exception->redirectTo(route('affiliations.show', ['affiliation' => $affiliation, ...$listQuery]));

            throw $exception;
        }

        return redirect()->route('affiliations.show', ['affiliation' => $affiliation, ...$listQuery])
            ->with('status', $result['replayed'] ? 'affiliation-replayed' : 'affiliation-recorded')
            ->with('affiliation_status_target', (string) $result['affiliation_id']);
    }

    private function listQuery(Request $request): array
    {
        $state = $request->query('state');
        abort_unless($state === null || in_array($state, ['active', 'inactive'], true), 422);
        $search = $request->query('q') ?? '';
        abort_unless(is_string($search) && Str::length($search) <= 255, 422);

        $encoded = $request->query('cursor');
        if ($encoded !== null) {
            abort_unless(is_string($encoded) && strlen($encoded) <= 512, 422);
            $page = Cursor::fromEncoded($encoded)?->toArray() ?? [];
            abort_unless(count($page) === 2 && isset($page['id'], $page['_pointsToNextItems'])
                && (is_string($page['id']) || is_int($page['id']))
                && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $page['id']) === 1
                && is_bool($page['_pointsToNextItems']), 422);
        }

        return array_filter(['state' => $state, 'q' => trim($search), 'cursor' => $encoded],
            static fn ($value) => $value !== null && $value !== '');
    }

    private function input(Request $request, bool $useOldInput, string $key, string $default = ''): string
    {
        $value = $useOldInput ? $request->old($key, '') : $default;

        return is_string($value) ? $value : '';
    }
}
