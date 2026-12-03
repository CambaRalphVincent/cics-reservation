<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Room catalog') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-5xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('rooms.create') }}">{{ __('Create room') }}</a>
        <p class="text-sm text-gray-600">{{ __('Maintain room labels and retirement state. Timetable configuration and staff assignment are separate. Retirement preserves existing requests and history.') }}</p>
        <form method="get" class="flex flex-wrap items-end gap-4"><div><x-input-label for="state" :value="__('Catalog state')" /><select id="state" name="state" class="mt-1 border-gray-300 rounded-md"><option value="active" @selected($state === 'active')>{{ __('Active') }}</option><option value="retired" @selected($state === 'retired')>{{ __('Retired') }}</option></select></div><x-primary-button>{{ __('Show rooms') }}</x-primary-button></form>
        <ul class="divide-y">@forelse ($rooms as $room)<li class="py-4"><a class="underline text-indigo-700" href="{{ route('rooms.show', ['room' => $room->id]) }}">{{ $room->label }}</a></li>@empty<li class="py-4">{{ __('No rooms in this state.') }}</li>@endforelse</ul>{{ $rooms->links() }}
    </div></div></div>
</x-app-layout>
