<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Overdue equipment') }}</h2></x-slot>

    <div class="py-10 px-4">
        <div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm">
            <ul class="divide-y">
                @forelse ($records as $record)
                    <li class="py-4 space-y-1">
                        <h3 class="font-medium">{{ $record->label }}</h3>
                        <p class="break-words">{{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</p>
                        <p>{{ __('Due at (Manila)') }} · {{ \App\Services\RoomBookingPolicy::utc($record->due_at)->setTimezone('Asia/Manila')->format('d M Y H:i') }}</p>
                        <p>{{ __('Outstanding quantity') }} · {{ $record->outstanding_qty }}</p>
                        <p>{{ __('Reported missing (included in outstanding)') }} · {{ $record->missing_qty }}</p>
                    </li>
                @empty
                    <li class="py-4">{{ __('No overdue equipment loans in your assigned pools.') }}</li>
                @endforelse
            </ul>
            {{ $records->links() }}
        </div>
    </div>
</x-app-layout>
