<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Room availability') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-6xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('reservations.index') }}">{{ __('My reservations') }}</a>
        <p class="text-sm text-gray-600">{{ __('Select a room to review its timetable and current commitments. Requester details are private. Availability can change before submission.') }}</p>
        <p class="text-sm text-gray-600">{{ __('Classes, live Pending holds, approved reservations, holidays and closures block conflicting requests. An exam marker alone does not block a single-occurrence request unless a closure also applies.') }}</p>
        <ul class="flex flex-wrap gap-4">@forelse ($rooms as $room)<li><a class="underline text-indigo-700" href="{{ route('availability.rooms', ['resource_id' => $room->id]) }}">{{ $room->label }}</a></li>@empty<li>{{ __('No active rooms are available.') }}</li>@endforelse</ul>{{ $rooms->links() }}
        @if ($failure)<p class="text-red-700" role="alert">{{ $failure }}</p>@endif
        @if ($availability)
            <h3 class="font-semibold text-lg">{{ $availability['resource']['label'] }}</h3>
            <p>{{ __('Week starting') }} {{ $availability['week_start'] }} · {{ __('Asia/Manila') }}</p>
            <div class="flex flex-wrap gap-4"><a class="underline text-indigo-700" href="{{ route('availability.rooms', ['resource_id' => $availability['resource']['id'], 'week' => $availability['previous_week']]) }}">{{ __('Previous week') }}</a><a class="underline text-indigo-700" href="{{ route('availability.rooms', ['resource_id' => $availability['resource']['id'], 'week' => $availability['next_week']]) }}">{{ __('Next week') }}</a><a class="underline text-indigo-700" href="{{ route('reservations.create', ['resource_id' => $availability['resource']['id']]) }}">{{ __('Request this room') }}</a></div>
            <p class="text-sm text-gray-600">{{ __('Timetable baseline reviewed:') }} {{ \Carbon\CarbonImmutable::parse($availability['last_import_at'], 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</p>
            <div class="overflow-x-auto"><table class="min-w-full text-sm text-left"><thead><tr class="border-b"><th class="p-3">{{ __('Start (Manila)') }}</th><th class="p-3">{{ __('End (Manila)') }}</th><th class="p-3">{{ __('Calendar entry') }}</th></tr></thead><tbody>
            @forelse ($availability['intervals'] as $interval)<tr class="border-b"><td class="p-3">{{ \Carbon\CarbonImmutable::parse($interval['starts_at'], 'UTC')->setTimezone('Asia/Manila')->format('D d M H:i') }}</td><td class="p-3">{{ \Carbon\CarbonImmutable::parse($interval['ends_at'], 'UTC')->setTimezone('Asia/Manila')->format('D d M H:i') }}</td><td class="p-3">{{ ucfirst($interval['state']) }}</td></tr>@empty<tr><td colspan="3" class="p-3">{{ __('No recorded calendar entries in this week. Timing and term rules still apply.') }}</td></tr>@endforelse
            </tbody></table></div>
        @endif
    </div></div></div>
</x-app-layout>
