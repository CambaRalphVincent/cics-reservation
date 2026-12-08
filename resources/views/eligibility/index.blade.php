<x-app-layout>
    @php
        $filters = [
            'pending' => __('All pending'),
            'ready' => __('Ready for review'),
            'confirmed' => __('Confirmed'),
            'withdrawn' => __('Withdrawn'),
            'all' => __('All statuses'),
        ];
        $searchQuery = $search === '' ? [] : ['q' => $search];
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <h1>{{ __('Requester eligibility') }}</h1>
            <p class="mt-3 max-w-2xl text-stone-700">{{ __('Review demo accounts to confirm or withdraw requester eligibility. Email verification and affiliation confirmation are separate steps.') }}</p>

            <nav aria-label="{{ __('Eligibility filters') }}" class="mt-8 grid grid-cols-2 gap-1 border-b border-[#d8d8cf] sm:flex sm:flex-wrap">
                @foreach ($filters as $value => $label)
                    <a href="{{ route('eligibility.index', ['state' => $value, ...$searchQuery]) }}" @if ($state === $value) aria-current="page" @endif
                       class="inline-flex min-h-11 items-center justify-center border-b-2 px-3 py-2 text-center font-semibold hover:bg-indigo-50 {{ $state === $value ? 'border-indigo-700 bg-indigo-50 text-indigo-800' : 'border-transparent text-stone-700' }}">{{ $label }}</a>
                @endforeach
            </nav>

            @if ($state === 'pending')
                <p class="mt-4 text-sm text-stone-700">{{ __('All pending includes accounts that are still waiting for email verification.') }}</p>
            @elseif ($state === 'ready')
                <p class="mt-4 text-sm text-stone-700">{{ __('These accounts have verified their email and are waiting for an eligibility review. Your own account is excluded.') }}</p>
            @endif

            <form method="get" action="{{ route('eligibility.index') }}" role="search" aria-label="{{ __('Requester accounts') }}"
                  class="mt-4 flex flex-wrap items-end gap-3 border-b border-[#d8d8cf] pb-5">
                <input type="hidden" name="state" value="{{ $state }}">
                <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                    <label for="account-search" class="block font-semibold">{{ __('Search by name or email') }}</label>
                    <input id="account-search" type="search" name="q" value="{{ $search }}" maxlength="255"
                           class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                </div>
                <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Search') }}</button>
                @if ($search !== '')
                    <a href="{{ route('eligibility.index', ['state' => $state]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Clear search') }}</a>
                @endif
            </form>

            @if ($users->isNotEmpty())
                <div aria-hidden="true" class="mt-5 hidden gap-x-5 border-b border-[#d8d8cf] py-3 text-sm font-semibold text-stone-600 md:grid md:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_minmax(0,0.8fr)_minmax(0,0.9fr)]">
                    <span>{{ __('Account name') }}</span>
                    <span>{{ __('Email address') }}</span>
                    <span>{{ __('Eligibility') }}</span>
                    <span>{{ __('Email verification') }}</span>
                </div>
                <ul role="list" aria-label="{{ __('Requester accounts') }}" class="mt-4 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf] md:mt-0 md:border-t-0">
                    @foreach ($users as $user)
                        @php($verified = $user->hasVerifiedEmail())
                        <li class="grid min-w-0 justify-items-start gap-y-1 py-3 md:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)_minmax(0,0.8fr)_minmax(0,0.9fr)] md:items-center md:gap-x-5 md:py-2">
                            <a href="{{ route('eligibility.show', ['user' => $user->getKey(), ...$listQuery]) }}" aria-describedby="account-email-{{ $user->getKey() }}"
                               class="inline-flex min-h-11 max-w-full items-center rounded-sm font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900">
                                <span class="min-w-0 [overflow-wrap:anywhere]">{{ $user->name }}</span>
                            </a>
                            <span id="account-email-{{ $user->getKey() }}" class="min-w-0 max-w-full text-sm text-stone-700 [overflow-wrap:anywhere]">{{ $user->email }}</span>
                            <span class="text-sm font-semibold">
                                {{ match ($user->eligibility_state) {
                                    'pending' => __('Eligibility pending'),
                                    'confirmed' => __('Eligibility confirmed'),
                                    'withdrawn' => __('Eligibility withdrawn'),
                                    default => __('Eligibility needs review'),
                                } }}
                            </span>
                            <span class="mt-1 inline-flex items-center rounded-full px-2.5 py-1 text-sm font-semibold sm:mt-0 {{ $verified ? 'bg-emerald-50 text-emerald-800' : 'bg-amber-50 text-amber-900' }}">
                                {{ $verified ? __('Email verified') : __('Email unverified') }}
                            </span>
                        </li>
                    @endforeach
                </ul>
                @if ($users->hasPages())
                    <div class="mt-5">{{ $users->links() }}</div>
                @endif
            @elseif ($users->cursor())
                <p class="mt-6 font-semibold">{{ __('No accounts on this page.') }}</p>
                <a href="{{ route('eligibility.index', ['state' => $state, ...$searchQuery]) }}" class="mt-1 inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Back to first page') }}</a>
            @elseif ($search !== '')
                <p class="mt-6 font-semibold">{{ __('No accounts match your search in this tab.') }}</p>
                @unless ($state === 'all')
                    <a href="{{ route('eligibility.index', ['state' => 'all', ...$searchQuery]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Search all statuses') }}</a>
                @endunless
            @else
                <p class="mt-6 font-semibold">{{ match ($state) {
                    'pending' => __('No accounts are pending eligibility review.'),
                    'ready' => __('No accounts are ready for review.'),
                    'confirmed' => __('No accounts with confirmed eligibility.'),
                    'withdrawn' => __('No accounts with withdrawn eligibility.'),
                    'all' => __('No requester accounts.'),
                } }}</p>
            @endif
        </div>
    </div>
</x-app-layout>
