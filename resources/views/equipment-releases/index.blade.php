<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __($noShow ? 'Review closed pickup windows' : 'Assigned equipment pickups') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-6">
        <ul class="divide-y">
            @forelse ($occurrences as $record)
                @php
                    $pickup = \App\Services\RoomBookingPolicy::utc($record->starts_at)->setTimezone('Asia/Manila');
                    $due = \App\Services\RoomBookingPolicy::utc($record->ends_at);
                    $cutoff = \App\Services\EquipmentBookingPolicy::releaseCutoff($pickup, $due);
                @endphp
                <li class="py-4 space-y-1">
                    <a class="underline text-indigo-700 break-all" href="{{ route($noShow ? 'staff.equipment-no-shows.show' : 'staff.equipment-releases.show', $record->id) }}">
                        {{ $record->label }} · {{ $record->public_reference }}
                    </a>
                    <p>{{ __('Approved quantity: :quantity', ['quantity' => $record->requested_qty]) }}</p>
                    <p>{{ __('Pickup') }} · {{ $pickup->format('d M Y H:i') }} {{ __('Manila') }}</p>
                    @if ($now->gte($cutoff))
                        <p class="font-medium">{{ __('Pickup window closed') }}</p>
                    @endif
                </li>
            @empty
                <li class="py-4">{{ __($noShow ? 'No closed pickup windows await review.' : 'No approved pickups to display for your assigned equipment.') }}</li>
            @endforelse
        </ul>
        {{ $occurrences->links() }}
    </div></div>
</x-app-layout>
