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

        $listQuery = $this->listQuery($request);
        $state = $listQuery['state'] ?? 'pending';
        $search = $listQuery['q'] ?? '';
        $users = match ($state) {
            'ready' => $access->readyForReview($request->user()),
            'all' => User::query(),
            default => User::query()->where('eligibility_state', $state),
        };

        if (filter_var($search, FILTER_VALIDATE_EMAIL) !== false) {
            $users->whereRaw('LOWER(email) = LOWER(?)', [$search]);
        } elseif ($search !== '') {
            $pattern = '%'.strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $users->whereRaw("(LOWER(name) LIKE LOWER(?) ESCAPE '!' OR LOWER(email) LIKE LOWER(?) ESCAPE '!')",
                [$pattern, $pattern]);
        }

        $listQuery = ['state' => $state, ...$listQuery];

        return view('eligibility.index', [
            'state' => $state, 'search' => $search, 'listQuery' => $listQuery,
            'users' => $users->orderBy('id')
                ->cursorPaginate(20, ['id', 'name', 'email', 'email_verified_at', 'eligibility_state'], 'cursor', $listQuery['cursor'] ?? null)
                ->appends($listQuery),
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
            'listQuery' => $this->listQuery($request),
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
        $listQuery = $this->listQuery($request);
        $data = $request->validated();
        $result = $identity->decideEligibility(
            $request->user(), $user, $data['decision'], $data['expected_identity_revision'],
            $data['reason'], $data['idempotency_key'],
        );

        return redirect()->route('eligibility.show', ['user' => $user, ...$listQuery])
            ->with('status', $result['replayed'] ? 'eligibility-replayed' : 'eligibility-recorded');
    }

    private function listQuery(Request $request): array
    {
        $state = $request->query('state');
        abort_unless($state === null || in_array($state, ['pending', 'ready', 'confirmed', 'withdrawn', 'all'], true), 422);
        $search = $request->query('q') ?? '';
        abort_unless(is_string($search) && Str::length($search) <= 255, 422);

        $cursor = $request->query('cursor');
        if ($cursor !== null) {
            abort_unless(is_string($cursor) && strlen($cursor) <= 512, 422);
            $page = json_decode(base64_decode(strtr($cursor, '-_', '+/'), true) ?: '', true);
            abort_unless(is_array($page) && count($page) === 2 && isset($page['id'], $page['_pointsToNextItems'])
                && (is_int($page['id']) || is_string($page['id'])) && preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $page['id'])
                && is_bool($page['_pointsToNextItems']), 422);
        }

        return array_filter(['state' => $state, 'q' => trim($search), 'cursor' => $cursor],
            static fn ($value) => $value !== null && $value !== '');
    }
}
