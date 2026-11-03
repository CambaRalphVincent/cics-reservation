<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Create affiliation') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-3xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <a href="{{ route('affiliations.index') }}" class="text-sm underline text-indigo-700">{{ __('Back to affiliations') }}</a>
                <p class="text-sm text-gray-600">{{ __('A new affiliation starts inactive. Review it and activate it separately when ready. Use synthetic names only. The affiliation kind cannot be changed later.') }}</p>

                @if ($useOldInput)
                    <x-input-error :messages="$errors->all()" />
                @endif

                <a href="{{ route('affiliations.create', ['fresh' => 1]) }}" class="block text-sm underline text-indigo-700">{{ __('Start a new blank form') }}</a>

                <form method="post" action="{{ route('affiliations.store') }}" class="space-y-6">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <div>
                        <x-input-label for="kind" :value="__('Kind')" />
                        <select id="kind" name="kind" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>
                            <option value="">{{ __('Choose a kind') }}</option>
                            <option value="organization" @selected($kind === 'organization')>{{ __('Organization') }}</option>
                            <option value="department" @selected($kind === 'department')>{{ __('Department') }}</option>
                        </select>
                    </div>
                    <div>
                        <x-input-label for="name" :value="__('Affiliation name')" />
                        <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="$name" maxlength="160" required />
                    </div>
                    <div>
                        <x-input-label for="adviser_or_head_name" :value="__('Adviser or head name')" />
                        <x-text-input id="adviser_or_head_name" name="adviser_or_head_name" type="text" class="mt-1 block w-full" :value="$adviserOrHeadName" maxlength="160" required />
                    </div>
                    <div>
                        <x-input-label for="reason" :value="__('Reason')" />
                        <p id="reason-help" class="mt-1 text-sm text-gray-600">{{ __('Explain this catalog addition using synthetic information. Do not include credentials or real personal documents. Maximum 1,000 characters.') }}</p>
                        <textarea id="reason" name="reason" rows="4" maxlength="1000" aria-describedby="reason-help" class="mt-1 block w-full border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500" required>{{ $reason }}</textarea>
                    </div>
                    <x-primary-button>{{ __('Create inactive affiliation') }}</x-primary-button>
                </form>
            </div>
        </div>
    </div>
</x-app-layout>
