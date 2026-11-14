<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Review affiliation membership') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <a href="{{ route('memberships.index', ['state' => $state === 'review' ? 'pending' : $state]) }}" class="text-sm underline text-indigo-700">{{ __('Back to memberships') }}</a>

                @if (session('status') === 'membership-created')
                    <p class="text-sm text-green-700" role="status">{{ __('The pending membership was added. Current details are shown below.') }}</p>
                @elseif (session('status') === 'membership-recorded')
                    <p class="text-sm text-green-700" role="status">{{ __('The membership decision was recorded. Current details are shown below.') }}</p>
                @elseif (session('status') === 'membership-replayed')
                    <p class="text-sm text-green-700" role="status">{{ __('This decision was already recorded. It was not applied again. Current details are shown below.') }}</p>
                @endif

                <section aria-labelledby="current-membership-heading">
                    <h3 id="current-membership-heading" class="text-lg font-medium text-gray-900">{{ __('Current membership details') }}</h3>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div><dt class="font-medium text-gray-700">{{ __('Account') }}</dt><dd class="break-words">{{ $target->name }} — {{ $target->email }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Email verification') }}</dt><dd>{{ $target->email_verified_at !== null ? __('Verified') : __('Unverified') }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Requester eligibility') }}</dt><dd>{{ ucfirst($target->eligibility_state) }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Affiliation') }}</dt><dd class="break-words">{{ $affiliation->name }} — {{ ucfirst($affiliation->kind) }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Adviser or head') }}</dt><dd class="break-words">{{ $affiliation->adviser_or_head_name }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Catalog state') }}</dt><dd>{{ (string) $affiliation->active === '1' ? __('Active') : ((string) $affiliation->active === '0' ? __('Inactive') : __('Requires review')) }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Membership state') }}</dt><dd>{{ $state === 'review' ? __('Requires review') : ucfirst($state) }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Confirmed by') }}</dt><dd class="break-words">{{ $membership->confirmer_name ?? __('Not confirmed') }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Confirmed at') }}</dt><dd>{{ $membership->confirmed_at ?? __('Not confirmed') }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Withdrawn at') }}</dt><dd>{{ $membership->withdrawn_at ?? __('Not withdrawn') }}</dd></div>
                    </dl>
                </section>

                <p class="text-sm text-gray-600">{{ __('Membership confirmation, email verification and requester eligibility are separate. Confirmation alone does not make this account ready to reserve. Withdrawal preserves any earlier confirmation and the membership history.') }}</p>
                @if ($useOldInput)
                    <x-input-error :messages="$errors->all()" />
                @endif
                @if ($staleForm)
                    <p class="text-sm text-red-600" role="alert">{{ __('The account, affiliation or selected membership changed after your review. Your earlier decision and reason are retained below. Reload and review the current details before saving.') }}</p>
                @endif
                <a href="{{ route('memberships.show', ['membership' => $membership->id, 'fresh' => 1]) }}" class="block text-sm underline text-indigo-700">{{ __('Reload current details and start a new review') }}</a>

                @if (! $coherentSelection)
                    <p class="text-sm text-red-600" role="alert">{{ __('This membership, account or affiliation requires administrator review before membership changes.') }}</p>
                @elseif ($isSelf)
                    <p class="text-sm text-gray-600">{{ __('Another authorized administrator must manage your own memberships.') }}</p>
                @else
                    @if ($state === 'withdrawn')
                        <p class="text-sm text-gray-600">{{ __('This withdrawn membership is retained as history. Rejoining creates a new pending record and requires a new confirmation.') }}</p>
                        @if ((string) $affiliation->active === '1')
                            <a href="{{ route('memberships.create', ['user_id' => $target->id, 'affiliation_id' => $affiliation->id, 'fresh' => 1]) }}" class="block text-sm underline text-indigo-700">{{ __('Review a new membership for this account and affiliation') }}</a>
                        @else
                            <p class="text-sm text-gray-600">{{ __('This affiliation must be active before a new membership can be added.') }}</p>
                        @endif
                    @elseif ((string) $affiliation->active !== '1')
                        <p class="text-sm text-gray-600">{{ __('This affiliation is inactive. Confirmation is unavailable; the current membership can still be withdrawn.') }}</p>
                    @endif

                    @if (in_array($state, ['pending', 'confirmed'], true) || $useOldInput)
                        <section aria-labelledby="membership-decision-heading" class="border-t pt-6">
                            <h3 id="membership-decision-heading" class="text-lg font-medium text-gray-900">{{ __('Record a membership decision') }}</h3>
                            <form method="post" action="{{ route('memberships.update', ['membership' => $membership->id]) }}" class="mt-4 space-y-6">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ $userId }}">
                                <input type="hidden" name="affiliation_id" value="{{ $affiliationId }}">
                                <input type="hidden" name="expected_identity_revision" value="{{ $expectedIdentityRevision }}">
                                <input type="hidden" name="expected_affiliation_revision" value="{{ $expectedAffiliationRevision }}">
                                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                                <div>
                                    <x-input-label for="action" :value="__('Decision')" />
                                    <select id="action" name="action" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>
                                        <option value="" @selected($action === '')>{{ __('Choose a decision') }}</option>
                                        @if (! in_array($action, ['', 'confirm', 'withdraw'], true))
                                            <option value="{{ $action }}" selected disabled>{{ __('Previous decision is invalid; choose again') }}</option>
                                        @endif
                                        <option value="confirm" @selected($action === 'confirm') @disabled(! $canConfirm)>{{ __('Confirm pending membership') }}</option>
                                        <option value="withdraw" @selected($action === 'withdraw') @disabled(! $canWithdraw)>{{ __('Withdraw membership') }}</option>
                                    </select>
                                </div>
                                <div>
                                    <x-input-label for="reason" :value="__('Evidence or decision reason')" />
                                    <p id="reason-help" class="mt-1 text-sm text-gray-600">{{ __('Briefly record the synthetic evidence or reason for this decision. Do not include credentials or real personal documents. Maximum 1,000 characters.') }}</p>
                                    <textarea id="reason" name="reason" rows="4" maxlength="1000" aria-describedby="reason-help" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>{{ $reason }}</textarea>
                                </div>
                                <x-primary-button :disabled="! $canConfirm && ! $canWithdraw" class="disabled:opacity-50">{{ __('Record decision') }}</x-primary-button>
                            </form>
                        </section>
                    @endif
                @endif

                <section aria-labelledby="membership-history-heading" class="border-t pt-6">
                    <h3 id="membership-history-heading" class="text-lg font-medium text-gray-900">{{ __('History for this account and affiliation') }}</h3>
                    <p class="mt-2 text-sm text-gray-600">{{ __('These retained records are read-only. Account and affiliation names above reflect their current details.') }}</p>
                    <div class="mt-4 overflow-x-auto">
                        <table class="min-w-full text-left text-sm">
                            <thead><tr class="border-b">
                                <th scope="col" class="py-3 pe-4">{{ __('State') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Confirmed by') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Confirmed at') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Withdrawn at') }}</th>
                                <th scope="col" class="py-3">{{ __('Record') }}</th>
                            </tr></thead>
                            <tbody>
                                @foreach ($history as $entry)
                                    <tr class="border-b">
                                        <td class="py-3 pe-4">{{ ($entry->confirmed_by === null) !== ($entry->confirmed_at === null) ? __('Requires review') : ($entry->withdrawn_at !== null ? __('Withdrawn') : ($entry->confirmed_at === null ? __('Pending') : __('Confirmed'))) }}</td>
                                        <td class="py-3 pe-4 break-words">{{ $entry->confirmer_name ?? __('Not confirmed') }}</td>
                                        <td class="py-3 pe-4">{{ $entry->confirmed_at ?? __('Not confirmed') }}</td>
                                        <td class="py-3 pe-4">{{ $entry->withdrawn_at ?? __('Not withdrawn') }}</td>
                                        <td class="py-3">
                                            @if ((string) $entry->id === (string) $membership->id)
                                                {{ __('Current record') }}
                                            @else
                                                <a href="{{ route('memberships.show', ['membership' => $entry->id]) }}" class="underline text-indigo-700">{{ __('Review record') }}</a>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="mt-4">{{ $history->links() }}</div>
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
