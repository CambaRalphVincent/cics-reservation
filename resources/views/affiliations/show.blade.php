<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Review affiliation') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <a href="{{ route('affiliations.index', ['state' => (string) $affiliation->active === '1' ? 'active' : 'inactive']) }}" class="text-sm underline text-indigo-700">{{ __('Back to affiliations') }}</a>

                @if (session('status') === 'affiliation-created')
                    <p class="text-sm text-green-700" role="status">{{ __('The inactive affiliation was created. Current details are shown below.') }}</p>
                @elseif (session('status') === 'affiliation-recorded')
                    <p class="text-sm text-green-700" role="status">{{ __('The change was recorded. Current details are shown below.') }}</p>
                @elseif (session('status') === 'affiliation-replayed')
                    <p class="text-sm text-green-700" role="status">{{ __('This change was already recorded. It was not applied again. Current details are shown below.') }}</p>
                @endif

                <section aria-labelledby="current-affiliation-heading">
                    <h3 id="current-affiliation-heading" class="text-lg font-medium text-gray-900">{{ __('Current affiliation details') }}</h3>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div><dt class="font-medium text-gray-700">{{ __('Name') }}</dt><dd class="break-words">{{ $affiliation->name }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Kind') }}</dt><dd>{{ ucfirst($affiliation->kind) }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('Adviser or head') }}</dt><dd class="break-words">{{ $affiliation->adviser_or_head_name }}</dd></div>
                        <div><dt class="font-medium text-gray-700">{{ __('State') }}</dt><dd>{{ (string) $affiliation->active === '1' ? __('Active') : ((string) $affiliation->active === '0' ? __('Inactive') : __('Requires review')) }}</dd></div>
                    </dl>
                </section>

                <p class="text-sm text-gray-600">{{ __('Catalog changes preserve existing memberships and history. They do not confirm a membership, verify an email or grant requester eligibility. The affiliation kind stays unchanged.') }}</p>
                @if ($useOldInput)
                    <x-input-error :messages="$errors->all()" />
                @endif
                @if ($staleForm)
                    <p class="text-sm text-red-600" role="alert">{{ __('The affiliation changed or the submitted form was invalid. Your earlier input is retained below. Reload and review the current details before saving.') }}</p>
                @endif

                <a href="{{ route('affiliations.show', ['affiliation' => $affiliation->id, 'fresh' => 1]) }}" class="block text-sm underline text-indigo-700">{{ __('Reload current affiliation and start a new change') }}</a>

                @if (! $coherentCatalog)
                    <p class="text-sm text-red-600" role="alert">{{ __('This catalog record requires administrator review before it can be changed.') }}</p>
                @else
                    <section aria-labelledby="edit-details-heading">
                        <h3 id="edit-details-heading" class="text-lg font-medium text-gray-900">{{ __('Edit details') }}</h3>
                        <form method="post" action="{{ route('affiliations.update', ['affiliation' => $affiliation->id]) }}" class="mt-4 space-y-6">
                            @csrf
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="expected_revision" value="{{ $expectedRevision }}">
                            <input type="hidden" name="idempotency_key" value="{{ $updateKey }}">
                            <div>
                                <x-input-label for="name" :value="__('Affiliation name')" />
                                <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="$name" maxlength="160" required />
                            </div>
                            <div>
                                <x-input-label for="adviser_or_head_name" :value="__('Adviser or head name')" />
                                <x-text-input id="adviser_or_head_name" name="adviser_or_head_name" type="text" class="mt-1 block w-full" :value="$adviserOrHeadName" maxlength="160" required />
                            </div>
                            <div>
                                <x-input-label for="update-reason" :value="__('Reason for editing')" />
                                <p id="update-reason-help" class="mt-1 text-sm text-gray-600">{{ __('Explain the change using synthetic information. Do not include credentials or real personal documents. Maximum 1,000 characters.') }}</p>
                                <textarea id="update-reason" name="reason" rows="4" maxlength="1000" aria-describedby="update-reason-help" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>{{ $updateReason }}</textarea>
                            </div>
                            <x-primary-button :disabled="$staleForm" class="disabled:opacity-50">{{ __('Save details') }}</x-primary-button>
                        </form>
                    </section>

                    <section aria-labelledby="change-state-heading" class="border-t pt-6">
                        <h3 id="change-state-heading" class="text-lg font-medium text-gray-900">{{ $stateAction === 'activate' ? __('Activate affiliation') : __('Deactivate affiliation') }}</h3>
                        <p class="mt-2 text-sm text-gray-600">{{ __('Deactivation keeps this record and its memberships. Reactivation keeps earlier confirmations, so previously confirmed memberships may become usable again when their other requirements are satisfied.') }}</p>
                        @if ($stateAction === 'activate' && $activationRestricted)
                            <p class="mt-4 text-sm text-gray-600">{{ __('You have a confirmed current membership in this affiliation. Another authorized administrator must activate it.') }}</p>
                        @else
                            <form method="post" action="{{ route('affiliations.update', ['affiliation' => $affiliation->id]) }}" class="mt-4 space-y-6">
                                @csrf
                                <input type="hidden" name="action" value="{{ $stateAction }}">
                                <input type="hidden" name="expected_revision" value="{{ $expectedRevision }}">
                                <input type="hidden" name="idempotency_key" value="{{ $stateKey }}">
                                <div>
                                    <x-input-label for="state-reason" :value="__('Reason for changing the state')" />
                                    <p id="state-reason-help" class="mt-1 text-sm text-gray-600">{{ __('Record why this affiliation should be active or inactive. Use synthetic information only. Maximum 1,000 characters.') }}</p>
                                    <textarea id="state-reason" name="reason" rows="4" maxlength="1000" aria-describedby="state-reason-help" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>{{ $stateReason }}</textarea>
                                </div>
                                <x-primary-button :disabled="$staleForm" class="disabled:opacity-50">{{ $stateAction === 'activate' ? __('Activate affiliation') : __('Deactivate affiliation') }}</x-primary-button>
                            </form>
                        @endif
                    </section>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
