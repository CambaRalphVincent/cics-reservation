<x-app-layout>
    @php($searchQuery = $search === '' ? [] : ['q' => $search])
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <header class="availability-heading">
                <h1>{{ __('Affiliation catalog') }}</h1>
                <a href="{{ route('affiliations.create', $listQuery) }}" class="availability-button">{{ __('Create affiliation') }}</a>
            </header>
            <p class="mt-3 max-w-2xl text-stone-700">{{ __('Manage demo organizations and departments. Membership and booking eligibility are reviewed separately.') }}</p>

            <nav aria-label="{{ __('Affiliation status') }}" class="mt-8 flex flex-wrap items-center gap-x-2 border-b border-[#d8d8cf]">
                <span class="w-full text-sm font-semibold text-stone-700 sm:me-3 sm:w-auto">{{ __('Affiliation status') }}</span>
                @foreach (['inactive' => __('Inactive'), 'active' => __('Active')] as $value => $label)
                    <a href="{{ route('affiliations.index', ['state' => $value, ...$searchQuery]) }}" @if ($value === $state) aria-current="page" @endif
                       class="inline-flex min-h-11 items-center border-b-2 px-3 font-semibold hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700 {{ $value === $state ? 'border-indigo-700 text-indigo-800' : 'border-transparent text-stone-700' }}">{{ $label }}</a>
                @endforeach
            </nav>

            <form method="get" action="{{ route('affiliations.index') }}" role="search" aria-label="{{ __('Affiliations') }}"
                  class="mt-4 flex flex-wrap items-end gap-3 border-b border-[#d8d8cf] pb-5">
                <input type="hidden" name="state" value="{{ $state }}">
                <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                    <label for="affiliation-search" class="block font-semibold">{{ __('Search by affiliation name, adviser, or department head') }}</label>
                    <input id="affiliation-search" type="search" name="q" value="{{ $search }}" maxlength="255"
                           class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                </div>
                <button type="submit" class="availability-button">{{ __('Search') }}</button>
                @if ($search !== '')
                    <a href="{{ route('affiliations.index', ['state' => $state]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Clear search') }}</a>
                @endif
            </form>

            @if ($affiliations->isNotEmpty())
                <table class="mt-5 w-full table-fixed border-b border-[#d8d8cf] text-left">
                    <caption class="sr-only">{{ $state === 'active' ? __('Active affiliations') : __('Inactive affiliations') }}</caption>
                    <thead class="border-b border-[#d8d8cf] text-sm text-stone-600">
                        <tr>
                            <th scope="col" class="py-3 sm:w-[42%] sm:pe-5">{{ __('Affiliation name') }}</th>
                            <th scope="col" class="hidden py-3 pe-5 sm:table-cell sm:w-[23%]">{{ __('Affiliation type') }}</th>
                            <th scope="col" class="hidden py-3 sm:table-cell">{{ __('Adviser or department head') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-[#d8d8cf]">
                        @foreach ($affiliations as $affiliation)
                            <tr>
                                <td class="py-2 sm:pe-5">
                                    <a href="{{ route('affiliations.show', ['affiliation' => $affiliation->id, ...$listQuery]) }}"
                                       class="inline-flex min-h-11 max-w-full items-center rounded-sm font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">
                                        <span class="min-w-0 [overflow-wrap:anywhere]">{{ $affiliation->name }}</span>
                                    </a>
                                    <dl class="space-y-1 pb-2 text-sm text-stone-700 sm:hidden">
                                        <dt class="sr-only">{{ __('Affiliation type') }}</dt>
                                        <dd>{{ __(ucfirst($affiliation->kind)) }}</dd>
                                        <dt class="font-semibold">{{ $affiliation->kind === 'department' ? __('Department head') : __('Adviser') }}</dt>
                                        <dd class="[overflow-wrap:anywhere]">{{ $affiliation->adviser_or_head_name }}</dd>
                                    </dl>
                                </td>
                                <td class="hidden py-2 pe-5 sm:table-cell">{{ __(ucfirst($affiliation->kind)) }}</td>
                                <td class="hidden py-2 [overflow-wrap:anywhere] sm:table-cell">{{ $affiliation->adviser_or_head_name }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($affiliations->hasPages())
                    <div class="mt-5">{{ $affiliations->links() }}</div>
                @endif
            @elseif ($affiliations->cursor())
                <p class="mt-6 font-semibold">{{ __('No affiliations on this page.') }}</p>
                <a href="{{ route('affiliations.index', ['state' => $state, ...$searchQuery]) }}" class="mt-1 inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Back to first page') }}</a>
            @elseif ($search !== '')
                <p class="mt-6 font-semibold">{{ __('No affiliations match your search in this tab.') }}</p>
            @else
                <p class="mt-6 font-semibold">{{ $state === 'active' ? __('No active affiliations.') : __('No inactive affiliations.') }}</p>
                <p class="mt-1 text-sm text-stone-700">{{ __('New affiliations appear under Inactive until an administrator activates them.') }}</p>
            @endif
        </div>
    </div>
</x-app-layout>
