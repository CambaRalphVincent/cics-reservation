<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Review requester eligibility') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <a href="{{ route('eligibility.index', ['state' => in_array($target->eligibility_state, ['pending', 'confirmed', 'withdrawn'], true) ? $target->eligibility_state : 'pending']) }}" class="text-sm underline text-indigo-700">
                    {{ __('Back to accounts') }}
                </a>

                @if (session('status') === 'eligibility-recorded')
                    <p class="text-sm text-green-700" role="status">{{ __('The decision was recorded. Current account details are shown below.') }}</p>
                @elseif (session('status') === 'eligibility-replayed')
                    <p class="text-sm text-green-700" role="status">{{ __('This decision was already recorded. It was not applied again. Current account details are shown below.') }}</p>
                @endif

                <section aria-labelledby="current-account-heading">
                    <h3 id="current-account-heading" class="text-lg font-medium text-gray-900">{{ __('Current account details') }}</h3>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div>
                            <dt class="font-medium text-gray-700">{{ __('Name') }}</dt>
                            <dd>{{ $target->name }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-700">{{ __('Email') }}</dt>
                            <dd class="break-all">{{ $target->email }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-700">{{ __('Email verified') }}</dt>
                            <dd>{{ $target->hasVerifiedEmail() ? __('Yes') : __('No') }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-700">{{ __('Eligibility') }}</dt>
                            <dd>{{ ucfirst($target->eligibility_state) }}</dd>
                        </div>
                        @if ($target->eligibility_confirmed_at)
                            <div>
                                <dt class="font-medium text-gray-700">{{ __('Confirmed at (UTC)') }}</dt>
                                <dd>{{ $target->eligibility_confirmed_at }}</dd>
                            </div>
                        @endif
                    </dl>
                </section>

                <p class="text-sm text-gray-600">
                    {{ __('Confirmation records your review of synthetic faculty, staff or officer evidence. It does not verify the email, confirm an affiliation or grant staff permissions. Withdrawal preserves existing records and otherwise valid owner rights.') }}
                </p>

                @if ($isSelf)
                    <p class="text-sm text-gray-600">{{ __('Another authorized administrator must confirm or withdraw your eligibility.') }}</p>
                @elseif (! in_array($target->eligibility_state, ['pending', 'confirmed', 'withdrawn'], true))
                    <p class="text-sm text-red-600" role="alert">{{ __('This account requires identity-state review before an eligibility decision.') }}</p>
                @else
                    @if ($staleForm)
                        <p class="text-sm text-red-600" role="alert">
                            {{ __('The account changed or the submitted form revision was invalid. Your earlier input is retained below. Reload the current account and review the evidence again before deciding.') }}
                        </p>
                    @endif

                    <a href="{{ route('eligibility.show', ['user' => $target->getKey(), 'fresh' => 1]) }}" class="block text-sm underline text-indigo-700">
                        {{ __('Reload current account and start a new decision') }}
                    </a>

                    <form method="post" action="{{ route('eligibility.update', ['user' => $target->getKey()]) }}" class="space-y-6">
                        @csrf
                        <input type="hidden" name="expected_identity_revision" value="{{ $expectedIdentityRevision }}">
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                        @if ($useOldInput)
                            <x-input-error :messages="$errors->get('expected_identity_revision')" />
                            <x-input-error :messages="$errors->get('idempotency_key')" />
                        @endif

                        <div>
                            <x-input-label for="decision" :value="__('Decision')" />
                            <select id="decision" name="decision" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>
                                <option value="">{{ __('Choose a decision') }}</option>
                                <option value="confirm" @selected($decision === 'confirm') @disabled($target->eligibility_state === 'confirmed')>{{ __('Confirm eligibility') }}</option>
                                <option value="withdraw" @selected($decision === 'withdraw') @disabled($target->eligibility_state === 'withdrawn')>{{ __('Withdraw eligibility') }}</option>
                            </select>
                            @if ($useOldInput)
                                <x-input-error class="mt-2" :messages="$errors->get('decision')" />
                            @endif
                        </div>

                        <div>
                            <x-input-label for="reason" :value="__('Decision reason')" />
                            <p id="reason-help" class="mt-1 text-sm text-gray-600">{{ __('Describe the synthetic evidence reviewed and why you are making this decision. Do not enter real personal documents or credentials. Maximum 1,000 characters.') }}</p>
                            <textarea id="reason" name="reason" rows="4" maxlength="1000" aria-describedby="reason-help" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>{{ $reason }}</textarea>
                            @if ($useOldInput)
                                <x-input-error class="mt-2" :messages="$errors->get('reason')" />
                            @endif
                        </div>

                        <x-primary-button :disabled="$staleForm" class="disabled:opacity-50">{{ __('Record decision') }}</x-primary-button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
