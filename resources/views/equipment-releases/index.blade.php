<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __($noShow ? 'Review closed pickup windows' : 'Assigned equipment pickups') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-6">
        @unless ($noShow)
            @if ($window === 'due')
                <p>{{ __('Showing pickups due now.') }} <a class="text-indigo-700 underline" href="{{ route('staff.equipment-releases.index') }}">{{ __('Show all assigned pickups') }}</a></p>
            @endif
            <form method="get" action="{{ route('staff.equipment-releases.index') }}" role="search" class="space-y-2">
                <x-input-label for="reservation-reference" :value="__('Reservation reference from the request letter')" />
                <div class="flex flex-wrap items-center gap-3">
                    <x-text-input id="reservation-reference" name="reference" type="search" :value="$reference"
                        maxlength="36" autocomplete="off" spellcheck="false" required class="w-full sm:w-96" />
                    <x-primary-button>{{ __('Find pickup') }}</x-primary-button>
                    @if ($reference !== null)
                        <a href="{{ route('staff.equipment-releases.index') }}" class="text-indigo-700 underline">{{ __('Show all assigned pickups') }}</a>
                    @endif
                </div>
            </form>

            <form method="post" action="{{ route('staff.equipment-releases.scan') }}" data-equipment-qr-lookup hidden class="space-y-2">
                @csrf
                <input type="hidden" name="lookup_token" value="" autocomplete="off">
                <div class="flex flex-wrap items-center gap-3">
                    <x-secondary-button type="button" data-camera-start aria-controls="equipment-qr-preview">{{ __('Start camera') }}</x-secondary-button>
                    <x-secondary-button type="button" data-camera-stop aria-controls="equipment-qr-preview" disabled>{{ __('Stop camera') }}</x-secondary-button>
                </div>
                <p role="status" class="text-sm text-gray-700">{{ __('Use the camera to scan the reservation QR code.') }}</p>
                <div id="equipment-qr-preview" data-camera-preview class="w-full max-w-sm overflow-hidden rounded"></div>
            </form>
        @endunless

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
                @if ($reference !== null)
                    <li class="py-4">{{ __('No matching assigned pickup.') }}</li>
                @else
                    <li class="py-4">{{ __(match ($window) {
                        'closed' => 'No closed pickup windows await review.',
                        'due' => 'No assigned pickups are due now.',
                        default => 'No approved pickups to display for your assigned equipment.',
                    }) }}</li>
                @endif
            @endforelse
        </ul>
        {{ $occurrences->links() }}
    </div></div>
</x-app-layout>
