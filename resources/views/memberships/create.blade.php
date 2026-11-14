<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Add affiliation membership') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-5xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <a href="{{ route('memberships.index') }}" class="text-sm underline text-indigo-700">{{ __('Back to memberships') }}</a>
                <p class="text-sm text-gray-600">{{ __('Choose an account and an active affiliation, then review both before adding a pending membership. Confirmation is a separate decision. Use synthetic demonstration information only.') }}</p>

                @if ($useOldInput)
                    <x-input-error :messages="$errors->all()" />
                @endif
                @if ($staleForm)
                    <p class="text-sm text-red-600" role="alert">{{ __('The account or affiliation changed after your review. Your earlier input is retained. Reload the current details before adding this membership.') }}</p>
                @endif

                <div class="grid gap-8 md:grid-cols-2">
                    <section aria-labelledby="select-account-heading">
                        <h3 id="select-account-heading" class="text-lg font-medium text-gray-900">{{ __('1. Choose an account') }}</h3>
                        <ul class="mt-3 divide-y">
                            @forelse ($users as $user)
                                <li class="py-3 text-sm break-words">
                                    <span class="block font-medium">{{ $user->name }}</span><span class="block text-gray-600">{{ $user->email }}</span>
                                    @if ((string) $user->id === $userId)
                                        <span class="block mt-1 text-gray-700">{{ __('Selected account') }}</span>
                                    @else
                                        <a href="{{ route('memberships.create', ['user_id' => $user->id, 'affiliation_id' => $affiliationId, 'fresh' => 1]) }}" class="inline-block mt-1 underline text-indigo-700">{{ __('Select account') }}<span class="sr-only">: {{ $user->name }}, {{ $user->email }}</span></a>
                                    @endif
                                </li>
                            @empty
                                <li class="py-3 text-sm text-gray-600">{{ __('No accounts available.') }}</li>
                            @endforelse
                        </ul>
                        {{ $users->links() }}
                    </section>
                    <section aria-labelledby="select-affiliation-heading">
                        <h3 id="select-affiliation-heading" class="text-lg font-medium text-gray-900">{{ __('2. Choose an active affiliation') }}</h3>
                        <ul class="mt-3 divide-y">
                            @forelse ($affiliations as $option)
                                <li class="py-3 text-sm break-words">
                                    <span class="block font-medium">{{ $option->name }}</span><span class="block text-gray-600">{{ ucfirst($option->kind) }}</span>
                                    @if ((string) $option->id === $affiliationId)
                                        <span class="block mt-1 text-gray-700">{{ __('Selected affiliation') }}</span>
                                    @else
                                        <a href="{{ route('memberships.create', ['user_id' => $userId, 'affiliation_id' => $option->id, 'fresh' => 1]) }}" class="inline-block mt-1 underline text-indigo-700">{{ __('Select affiliation') }}<span class="sr-only">: {{ $option->name }}</span></a>
                                    @endif
                                </li>
                            @empty
                                <li class="py-3 text-sm text-gray-600">{{ __('No active affiliations available.') }}</li>
                            @endforelse
                        </ul>
                        {{ $affiliations->links() }}
                    </section>
                </div>

                <section aria-labelledby="review-membership-heading" class="border-t pt-6">
                    <h3 id="review-membership-heading" class="text-lg font-medium text-gray-900">{{ __('3. Review the selected membership') }}</h3>
                    @if ($target === null || $affiliation === null)
                        <p class="mt-3 text-sm text-gray-600">{{ __('Choose an available account and affiliation above to continue.') }}</p>
                    @else
                        <dl class="mt-4 space-y-3 text-sm">
                            <div><dt class="font-medium text-gray-700">{{ __('Account') }}</dt><dd class="break-words">{{ $target->name }} — {{ $target->email }}</dd></div>
                            <div><dt class="font-medium text-gray-700">{{ __('Email verification') }}</dt><dd>{{ $target->email_verified_at !== null ? __('Verified') : __('Unverified') }}</dd></div>
                            <div><dt class="font-medium text-gray-700">{{ __('Requester eligibility') }}</dt><dd>{{ ucfirst($target->eligibility_state) }}</dd></div>
                            <div><dt class="font-medium text-gray-700">{{ __('Affiliation') }}</dt><dd class="break-words">{{ $affiliation->name }} — {{ ucfirst($affiliation->kind) }}</dd></div>
                            <div><dt class="font-medium text-gray-700">{{ __('Catalog state') }}</dt><dd>{{ (string) $affiliation->active === '1' ? __('Active') : ((string) $affiliation->active === '0' ? __('Inactive') : __('Requires review')) }}</dd></div>
                        </dl>
                        <p class="mt-4 text-sm text-gray-600">{{ __('Adding a membership does not verify the email, confirm requester eligibility or grant roles or permissions. A former membership stays in history; rejoining creates a new pending membership.') }}</p>
                        @if ($isSelf)
                            <p class="mt-4 text-sm text-red-600" role="alert">{{ __('Another authorized administrator must manage your own memberships.') }}</p>
                        @elseif (! $coherentSelection)
                            <p class="mt-4 text-sm text-red-600" role="alert">{{ __('The selected account or affiliation requires administrator review before membership changes.') }}</p>
                        @elseif ((string) $affiliation->active !== '1')
                            <p class="mt-4 text-sm text-red-600" role="alert">{{ __('This affiliation is inactive. A new membership requires an active affiliation.') }}</p>
                        @elseif ($openMembership !== null)
                            <p class="mt-4 text-sm text-gray-600">{{ __('This account already has a pending or confirmed membership in this affiliation.') }} <a href="{{ route('memberships.show', ['membership' => $openMembership->id]) }}" class="underline text-indigo-700">{{ __('Review existing membership') }}</a></p>
                        @endif

                        <a href="{{ route('memberships.create', ['user_id' => $userId, 'affiliation_id' => $affiliationId, 'fresh' => 1]) }}" class="block mt-4 text-sm underline text-indigo-700">{{ __('Reload current details and start a new review') }}</a>
                        <form method="post" action="{{ route('memberships.store') }}" class="mt-4 space-y-6">
                            @csrf
                            <input type="hidden" name="user_id" value="{{ $userId }}">
                            <input type="hidden" name="affiliation_id" value="{{ $affiliationId }}">
                            <input type="hidden" name="expected_identity_revision" value="{{ $expectedIdentityRevision }}">
                            <input type="hidden" name="expected_affiliation_revision" value="{{ $expectedAffiliationRevision }}">
                            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                            <div>
                                <x-input-label for="reason" :value="__('Reason for adding the membership')" />
                                <p id="reason-help" class="mt-1 text-sm text-gray-600">{{ __('Briefly record the synthetic evidence or reason. Do not include credentials or real personal documents. Maximum 1,000 characters.') }}</p>
                                <textarea id="reason" name="reason" rows="4" maxlength="1000" aria-describedby="reason-help" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>{{ $reason }}</textarea>
                            </div>
                            <x-primary-button :disabled="! $canCreate" class="disabled:opacity-50">{{ __('Add pending membership') }}</x-primary-button>
                        </form>
                    @endif
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
