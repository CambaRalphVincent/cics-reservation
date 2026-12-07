<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('My reservations') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-5xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <div class="flex flex-wrap gap-4">
            <a class="underline text-indigo-700" href="{{ route('availability.rooms') }}">{{ __('Room availability') }}</a>
            <a class="underline text-indigo-700" href="{{ route('availability.equipment') }}">{{ __('Equipment availability') }}</a>
            @if ($canStartRequest)
                <a class="underline text-indigo-700" href="{{ route('reservations.create') }}">{{ __('New room request') }}</a>
                <a class="underline text-indigo-700" href="{{ route('equipment-reservations.create') }}">{{ __('New equipment request') }}</a>
            @endif
        </div>
        <p class="text-sm text-gray-600">{{ __('Saved requests remain available after an email change or eligibility withdrawal. New requests require current verification, eligibility and confirmed affiliation.') }}</p>
        <div class="overflow-x-auto"><table class="min-w-full text-left text-sm"><thead><tr class="border-b"><th class="p-3">{{ __('Reference') }}</th><th class="p-3">{{ __('Room or equipment') }}</th><th class="p-3">{{ __('Status') }}</th><th class="p-3">{{ __('Submitted (Manila)') }}</th></tr></thead><tbody>
        @forelse ($reservations as $reservation)
            @php
                $saved = json_decode($reservation->snapshots, true, 512, JSON_THROW_ON_ERROR);
                $state = $reservation->decision_state === 'pending' && \Carbon\CarbonImmutable::parse($reservation->fixed_expiry, 'UTC')->lte(now()->utc()) ? 'expired' : $reservation->decision_state;
            @endphp
            <tr class="border-b"><td class="p-3 break-all"><a class="underline text-indigo-700" href="{{ route('reservations.show', ['reservation' => $reservation->id]) }}">{{ $reservation->public_reference }}</a></td><td class="p-3">{{ $saved['resource_label'] }}
                @if (($saved['resource_kind'] ?? null) === 'equipment')
                    <span class="block text-gray-600">{{ __('Equipment quantity') }}: {{ $reservation->requested_qty }}</span>
                @endif
            </td><td class="p-3">{{ ucfirst($state) }}</td><td class="p-3">{{ \Carbon\CarbonImmutable::parse($reservation->submitted_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</td></tr>
        @empty
            <tr><td colspan="4" class="p-3 text-gray-600">{{ __('You have no saved reservations.') }}</td></tr>
        @endforelse
        </tbody></table></div>{{ $reservations->links() }}
    </div></div></div>
</x-app-layout>
