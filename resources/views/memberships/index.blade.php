<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto w-[min(70rem,calc(100%_-_clamp(2.25rem,10vw,8rem)))]">
            <header class="flex flex-wrap items-center justify-between gap-4">
                <h1>{{ __('Memberships') }}</h1>
                <a class="availability-button" href="{{ route('memberships.create') }}">{{ __('Add membership') }}</a>
            </header>

            <nav aria-label="{{ __('Membership state') }}" class="mt-8 flex flex-wrap gap-x-4 border-b border-[#d8d8cf] sm:gap-x-7">
                @foreach (['pending' => 'Pending', 'confirmed' => 'Confirmed', 'withdrawn' => 'Withdrawn'] as $filter => $label)
                    <a href="{{ route('memberships.index', ['state' => $filter]) }}"
                       @if ($filter === $state) aria-current="page" @endif
                       @class([
                           'inline-flex min-h-11 items-center border-b-2 px-1 font-semibold',
                           'border-indigo-700 text-indigo-700' => $filter === $state,
                           'border-transparent text-gray-600 hover:text-indigo-700' => $filter !== $state,
                       ])>{{ __($label) }}</a>
                @endforeach
            </nav>

            @if ($memberships->isEmpty())
                <p class="py-8 text-gray-600">{{ __('No :state memberships.', ['state' => $state]) }}</p>
            @else
                <div aria-hidden="true" class="hidden grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_8rem_5rem] gap-4 border-b border-[#d8d8cf] px-3 py-3 text-sm font-semibold text-gray-600 md:grid">
                    <span>{{ __('Account') }}</span>
                    <span>{{ __('Affiliation') }}</span>
                    <span>{{ __('Affiliation status') }}</span>
                </div>
                <ul aria-label="{{ __(':state memberships', ['state' => ucfirst($state)]) }}" class="divide-y divide-[#d8d8cf] border-b border-[#d8d8cf]">
                    @foreach ($memberships as $membership)
                        <li>
                            <a href="{{ route('memberships.show', ['membership' => $membership->id]) }}"
                               class="group grid gap-2 rounded-sm px-3 py-4 hover:bg-indigo-50 focus-visible:bg-indigo-50 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_8rem_5rem] md:items-center md:gap-4">
                                <span class="min-w-0 [overflow-wrap:anywhere]">
                                    <strong class="block font-semibold">{{ $membership->member_name }}</strong>
                                    <span class="block text-sm text-gray-600">{{ $membership->member_email }}</span>
                                </span>
                                <span class="min-w-0 [overflow-wrap:anywhere]">
                                    <span class="block">{{ $membership->affiliation_name }}</span>
                                    <span class="block text-sm text-gray-600">{{ ucfirst($membership->kind) }}</span>
                                </span>
                                <span class="text-sm text-gray-700">
                                    <span class="md:sr-only">{{ __('Affiliation status') }} · </span>
                                    {{ (string) $membership->active === '1' ? __('Active') : ((string) $membership->active === '0' ? __('Inactive') : __('Requires review')) }}
                                </span>
                                <span class="font-semibold text-indigo-700 group-hover:underline md:justify-self-end">
                                    {{ __('Review') }} <span aria-hidden="true">&rarr;</span>
                                </span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
            @if ($memberships->hasPages())
                <div class="mt-5">{{ $memberships->links() }}</div>
            @endif
        </div>
    </div>
</x-app-layout>
