<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ $isEquipment ? __('Provisional equipment request letter') : __('Provisional room request letter') }}</h2></x-slot>
    <div class="room-letter-page py-10"><div class="room-letter-container max-w-3xl mx-auto sm:px-6 lg:px-8"><div @class([
        'room-letter-card bg-white p-6 shadow-sm sm:rounded-lg space-y-6',
        'equipment-letter-card' => $isEquipment,
    ])>
        <div class="print-hidden flex gap-4"><a class="underline text-indigo-700" href="{{ route('reservations.show', ['reservation' => $reservation->id]) }}">{{ __('Back to request') }}</a><button type="button" onclick="window.print()" class="underline text-indigo-700">{{ __('Print letter') }}</button></div>
        <h1 class="text-2xl font-semibold">{{ $isEquipment ? __('CICS Laan — Equipment borrowing request') : __('CICS Laan — Room request') }}</h1>
        <p class="break-all">{{ __('Reference:') }} {{ $reservation->public_reference }}</p>
        <p>{{ __('Current status:') }} {{ ucfirst($state) }}</p>
        <p>{{ $isEquipment ? __('Please review this equipment borrowing request and sign below.') : __('Please review the following room request. Printing this letter does not approve the request.') }}</p>
        <dl class="space-y-4"><div><dt class="font-medium">{{ __('Requester') }}</dt><dd>{{ $snapshots['requester_name'] }}</dd></div><div><dt class="font-medium">{{ __('Affiliation') }}</dt><dd>{{ $snapshots['affiliation_name'] }}</dd></div><div><dt class="font-medium">{{ $isEquipment ? __('Equipment type') : __('Room') }}</dt><dd>{{ $snapshots['resource_label'] }}</dd></div>
            @if ($isEquipment)
                <div><dt class="font-medium">{{ __('Requested quantity') }}</dt><dd>{{ $reservation->requested_qty }}</dd></div>
                @foreach ($occurrences as $occurrence)
                    <div><dt class="font-medium">{{ __('Occurrence') }}</dt><dd>{{ $occurrence->sequence }}</dd></div>
                    <div><dt class="font-medium">{{ __('Pickup (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($occurrence->starts_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
                    <div><dt class="font-medium">{{ __('Return due (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($occurrence->ends_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
                @endforeach
            @else
                <div><dt class="font-medium">{{ __('Schedule (Manila)') }}</dt><dd>@foreach ($occurrences as $occurrence)<p>{{ \Carbon\CarbonImmutable::parse($occurrence->starts_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($occurrence->ends_at, 'UTC')->setTimezone('Asia/Manila')->format('H:i') }}</p>@endforeach</dd></div>
            @endif
            <div><dt class="font-medium">{{ __('Purpose') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $reservation->purpose }}</dd></div></dl>
        <div class="pt-8 space-y-8"><p>________________________________<br>{{ $snapshots['requester_name'] }}<br>{{ __('Requester signature and date') }}</p><p>________________________________<br>{{ $snapshots['adviser_or_head_name'] }}<br>{{ __('Adviser or department head signature and date') }}</p><p>________________________________<br>{{ __('Authorized paper reviewer — signature and date') }}</p></div>
        <p class="text-sm text-gray-600">{{ __('Provisional demonstration form. Saved names and schedule are preserved from submission; an authorized approver must record the decision separately.') }}</p>
        <style>
            @media print {
                nav, header, .print-hidden { display: none !important; }
                body { background: white; }
                .room-letter-page, .room-letter-container, .room-letter-card { padding: 0; }
                .room-letter-card { box-shadow: none; border-radius: 0; }
                /* The hidden toolbar still matches Tailwind's sibling spacing selector. */
                .room-letter-card > .print-hidden + h1 { margin-top: 0 !important; }
                .equipment-letter-card > :not([hidden]) ~ :not([hidden]) { margin-top: 0.75rem; }
                .equipment-letter-card > dl > :not([hidden]) ~ :not([hidden]) { margin-top: 0.5rem; }
            }
        </style>
    </div></div></div>
</x-app-layout>
