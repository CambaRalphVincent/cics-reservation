<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <header class="availability-heading">
                <h1>{{ __('Room catalog') }}</h1>
                <a href="{{ route('rooms.create', $listQuery) }}" class="availability-button">{{ __('Create room') }}</a>
            </header>

            <form method="get" action="{{ route('rooms.index') }}" role="search" aria-label="{{ __('Room catalog') }}"
                  class="mt-8 flex flex-wrap items-end gap-3 border-y border-[#d8d8cf] py-5">
                <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                    <label for="room-search" class="block font-semibold">{{ __('Search by room name or number') }}</label>
                    <input type="search" id="room-search" name="q" value="{{ $search }}" maxlength="255"
                           class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                </div>
                <div>
                    <label for="state" class="block font-semibold">{{ __('Room status') }}</label>
                    <select id="state" name="state" class="mt-2 block min-h-11 rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                        <option value="active" @selected($state === 'active')>{{ __('Active') }}</option>
                        <option value="retired" @selected($state === 'retired')>{{ __('Retired') }}</option>
                    </select>
                </div>
                <button type="submit" class="min-h-11 rounded-md border border-indigo-700 px-4 font-semibold text-indigo-700 hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Search rooms') }}</button>
                @if ($search !== '')
                    <a href="{{ route('rooms.index', ['state' => $state]) }}" class="inline-flex min-h-11 items-center px-1 text-indigo-700 underline underline-offset-4">{{ __('Clear search') }}</a>
                @endif
            </form>

            @if ($rooms->isNotEmpty())
                @php
                    $lastItem = $firstItem + $rooms->count() - 1;
                    $range = $firstItem === $lastItem ? (string) $firstItem : $firstItem.'–'.$lastItem;
                @endphp
                <p class="mt-6 text-sm font-semibold text-stone-700">{{ trans_choice('Showing :range of :count :state room|Showing :range of :count :state rooms', $total, ['range' => $range, 'state' => $state]) }}</p>
                <ul class="mt-3 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf]">
                    @foreach ($rooms as $room)
                        <li>
                            <a href="{{ route('rooms.show', ['room' => $room->id, ...$listQuery]) }}"
                               class="group flex min-h-12 items-center justify-between gap-4 px-3 py-2 font-semibold hover:bg-indigo-50 focus-visible:bg-indigo-50 sm:px-4">
                                <span class="min-w-0 [overflow-wrap:anywhere] group-hover:text-indigo-800 group-hover:underline group-hover:underline-offset-4">{{ $room->label }}</span>
                                <span aria-hidden="true" class="shrink-0 text-indigo-700">→</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
                @if ($rooms->hasPages())
                    <div class="mt-5">{{ $rooms->links() }}</div>
                @endif
            @else
                <p class="mt-6 font-semibold">{{ $search !== '' ? __('No :state rooms match your search.', ['state' => $state]) : __('No :state rooms in the catalog.', ['state' => $state]) }}</p>
            @endif
        </div>
    </div>
</x-app-layout>
