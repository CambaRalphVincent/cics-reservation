<?php

namespace App\Http\Controllers;

use App\Http\Requests\AffiliationCatalogRequest;
use App\Services\AffiliationAccess;
use App\Services\AffiliationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AffiliationController extends Controller
{
    public function index(Request $request, AffiliationAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);

        $state = $request->query('state', 'inactive');
        abort_unless(is_string($state) && in_array($state, ['active', 'inactive'], true), 422);

        return view('affiliations.index', [
            'state' => $state,
            'affiliations' => DB::table('affiliations')
                ->select(['id', 'kind', 'name', 'adviser_or_head_name'])
                ->where('active', $state === 'active')
                ->orderBy('id')->cursorPaginate(20)->withQueryString(),
        ]);
    }

    public function create(Request $request, AffiliationAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);
        $useOldInput = ! $request->boolean('fresh')
            && $request->session()->get('affiliation_input_target') === 'create';

        return view('affiliations.create', [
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
        try {
            $result = $service->create($request->user(), $request->validated());
        } catch (ValidationException $exception) {
            $request->session()->flash('affiliation_input_target', 'create');
            $exception->redirectTo(route('affiliations.create'));

            throw $exception;
        }

        return redirect()->route('affiliations.show', ['affiliation' => $result['affiliation_id']])
            ->with('status', $result['replayed'] ? 'affiliation-replayed' : 'affiliation-created');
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
            'affiliation' => $target,
            'useOldInput' => $useOldInput,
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
        try {
            $result = $service->change($request->user(), $affiliation, $request->validated());
        } catch (ValidationException $exception) {
            $request->session()->flash('affiliation_input_target', $affiliation);
            $exception->redirectTo(route('affiliations.show', ['affiliation' => $affiliation]));

            throw $exception;
        }

        return redirect()->route('affiliations.show', ['affiliation' => $affiliation])
            ->with('status', $result['replayed'] ? 'affiliation-replayed' : 'affiliation-recorded');
    }

    private function input(Request $request, bool $useOldInput, string $key, string $default = ''): string
    {
        $value = $useOldInput ? $request->old($key, '') : $default;

        return is_string($value) ? $value : '';
    }
}
