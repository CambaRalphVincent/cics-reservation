<?php

namespace App\Http\Controllers;

use App\Http\Requests\EligibilityDecisionRequest;
use App\Models\User;
use App\Services\EligibilityAccess;
use App\Services\IdentityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class EligibilityController extends Controller
{
    public function index(Request $request, EligibilityAccess $access): View
    {
        abort_unless($access->allows($request->user()), 403);

        $state = $request->query('state', 'pending');
        abort_unless(is_string($state) && in_array($state, ['ready', 'pending', 'confirmed', 'withdrawn'], true), 422);

        $users = $state === 'ready'
            ? $access->readyForReview($request->user())
            : User::query()->where('eligibility_state', $state);

        return view('eligibility.index', [
            'state' => $state,
            'users' => $users->select(['id', 'name', 'email', 'email_verified_at', 'eligibility_state'])
                ->orderBy('id')
                ->cursorPaginate(20)
                ->withQueryString(),
        ]);
    }

    public function show(Request $request, string $user, EligibilityAccess $access): View
    {
        // Authorize before resolving a target so denied readers cannot enumerate accounts.
        abort_unless($access->allows($request->user()), 403);

        $target = User::query()->select([
            'id', 'name', 'email', 'email_verified_at', 'eligibility_state',
            'eligibility_confirmed_at', 'identity_revision',
        ])->findOrFail($user);

        $useOldInput = ! $request->boolean('fresh')
            && $request->session()->get('eligibility_input_target') === (string) $target->getKey();

        $input = static function (string $key, string $default = '') use ($request, $useOldInput): string {
            $value = $useOldInput ? $request->old($key, '') : $default;

            return is_string($value) ? $value : '';
        };
        $expectedIdentityRevision = $input('expected_identity_revision', (string) $target->identity_revision);

        return view('eligibility.show', [
            'target' => $target,
            'useOldInput' => $useOldInput,
            'expectedIdentityRevision' => $expectedIdentityRevision,
            'idempotencyKey' => $input('idempotency_key', (string) Str::uuid()),
            'decision' => $input('decision'),
            'reason' => $input('reason'),
            'staleForm' => $useOldInput && $expectedIdentityRevision !== (string) $target->identity_revision,
            'isSelf' => (string) $request->user()->getKey() === (string) $target->getKey(),
        ]);
    }

    public function update(EligibilityDecisionRequest $request, string $user, IdentityService $identity): RedirectResponse
    {
        $data = $request->validated();
        $result = $identity->decideEligibility(
            $request->user(), $user, $data['decision'], $data['expected_identity_revision'],
            $data['reason'], $data['idempotency_key'],
        );

        return redirect()->route('eligibility.show', ['user' => $user])
            ->with('status', $result['replayed'] ? 'eligibility-replayed' : 'eligibility-recorded');
    }
}
