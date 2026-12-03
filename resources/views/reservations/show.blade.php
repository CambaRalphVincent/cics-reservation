<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ $isEquipment ? __('Equipment request') : __('Room request') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-5xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('reservations.index') }}">{{ __('My reservations') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        <dl class="space-y-3"><div><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-all">{{ $reservation->public_reference }}</dd></div><div><dt class="font-medium">{{ __('Status') }}</dt><dd>{{ ucfirst($state) }}</dd></div><div><dt class="font-medium">{{ $isEquipment ? __('Equipment and affiliation at submission') : __('Room and affiliation at submission') }}</dt><dd>{{ $snapshots['resource_label'] }} — {{ $snapshots['affiliation_name'] }}</dd></div>
            @if ($isEquipment)<div><dt class="font-medium">{{ __('Requested quantity') }}</dt><dd>{{ $reservation->requested_qty }}</dd></div>@endif
            <div><dt class="font-medium">{{ __('Purpose') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $reservation->purpose }}</dd></div></dl>
        <ul class="space-y-2">@foreach ($occurrences as $occurrence)<li>{{ \Carbon\CarbonImmutable::parse($occurrence->starts_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($occurrence->ends_at, 'UTC')->setTimezone('Asia/Manila')->format($isEquipment ? 'd M Y H:i' : 'H:i') }} {{ __('Manila') }} · {{ ucfirst($occurrence->state === 'pending' && $state === 'expired' ? 'expired' : $occurrence->state) }}</li>@endforeach</ul>
        @if ($isEquipment && $occurrences->whereNotNull('no_show_at')->isNotEmpty())
            <section class="border-t pt-5" aria-labelledby="equipment-pickup-outcome">
                <h3 id="equipment-pickup-outcome" class="font-semibold">{{ __('Pickup outcome') }}</h3>
                @foreach ($occurrences->whereNotNull('no_show_at') as $missed)
                    <p class="mt-3">{{ __('Uncollected') }} · {{ \App\Services\RoomBookingPolicy::utc($missed->no_show_at)->setTimezone('Asia/Manila')->format('d M Y H:i:s') }} Manila</p>
                    <p class="whitespace-pre-wrap break-words">{{ $missed->no_show_reason }}</p>
                @endforeach
            </section>
        @endif
        @if ($isEquipment && $occurrences->whereNotNull('loan_id')->isNotEmpty())
            <section class="border-t pt-5" aria-labelledby="equipment-handover">
                <h3 id="equipment-handover" class="font-semibold">{{ __('Equipment handover') }}</h3>
                @foreach ($occurrences->whereNotNull('loan_id') as $released)
                    <dl class="mt-3 space-y-2 text-sm">
                        <div><dt class="font-medium">{{ __('Released quantity') }}</dt><dd>{{ $released->released_qty }}</dd></div>
                        <div><dt class="font-medium">{{ __('Returned in good condition') }}</dt><dd>{{ $released->returned_good }}</dd></div>
                        <div><dt class="font-medium">{{ __('Returned damaged') }}</dt><dd>{{ $released->returned_damaged }}</dd></div>
                        <div><dt class="font-medium">{{ __('Outstanding quantity') }}</dt><dd>{{ $released->released_qty - $released->returned_good - $released->returned_damaged }}</dd></div>
                        <div><dt class="font-medium">{{ __('Reported missing') }}</dt><dd>{{ $released->missing_qty }}</dd></div>
                        <div><dt class="font-medium">{{ __('Loan status') }}</dt><dd>{{ $released->closed_at === null ? __('Open') : __('Closed') }}</dd></div>
                        @if ($released->closed_at !== null)
                            <div><dt class="font-medium">{{ __('Closed at (Manila)') }}</dt><dd>{{ \App\Services\RoomBookingPolicy::utc($released->closed_at)->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}</dd></div>
                        @endif
                        <div><dt class="font-medium">{{ __('Released at (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($released->released_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}</dd></div>
                        <div><dt class="font-medium">{{ __('Due at (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($released->loan_due_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
                    </dl>
                @endforeach
            </section>
        @endif
        <p class="text-sm text-gray-600">{{ $isEquipment ? __('Your letter shows the equipment, quantity and due time saved at submission.') : __('A Pending request is not approval. Your letter preserves the submitted details. A later room or affiliation rename does not rewrite it.') }}</p>
        <div class="flex flex-wrap gap-4"><a class="underline text-indigo-700" href="{{ route('reservations.letter', ['reservation' => $reservation->id]) }}">{{ __('View printable letter') }}</a>@if ($canCancel)<a class="underline text-indigo-700" href="{{ route('reservations.cancel-preview', ['reservation' => $reservation->id]) }}">{{ __('Review cancellation') }}</a>@endif</div>
        @include('reservations.history')
        <section class="border-t pt-5"><h3 class="font-semibold">{{ __('Notification status') }}</h3><ul class="mt-3 space-y-2 text-sm">@forelse ($notifications as $notification)<li>{{ $notification->kind }} · {{ ucfirst($notification->delivery_state) }}</li>@empty<li>{{ __('No notifications recorded.') }}</li>@endforelse</ul><p class="text-sm mt-2 text-gray-600">{{ __('A recorded notification does not confirm inbox delivery. Local demonstration mail may be written to the application log.') }}</p></section>
    </div></div></div>
</x-app-layout>
