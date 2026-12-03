<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Review cancellation') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('reservations.show', ['reservation' => $reservation->id]) }}">{{ __('Back to request') }}</a>
        @foreach ($failure as $message)<p class="text-sm text-red-700" role="alert">{{ $message }}</p>@endforeach
        <p class="break-all">{{ $reservation->public_reference }}</p><p>{{ $snapshots['resource_label'] }} · {{ ucfirst($state) }}</p>
        @foreach ($occurrences as $occurrence)<p>{{ \Carbon\CarbonImmutable::parse($occurrence->starts_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($occurrence->ends_at, 'UTC')->setTimezone('Asia/Manila')->format($isEquipment ? 'd M Y H:i' : 'H:i') }} {{ __('Manila') }}</p>@endforeach
        @if ($isEquipment)<p>{{ __('Requested quantity') }}: {{ $reservation->requested_qty }}</p>@endif
        <p class="text-sm text-gray-600">{{ __('Cancellation releases this occurrence’s hold and keeps its history. The server rechecks ownership, state and start time before saving.') }}</p>
        @if (! $canCancel)<p class="text-sm text-red-700">{{ __('This request is not currently eligible for cancellation.') }}</p>@endif
        @if ($expectedVersion !== (string) $reservation->version)<p class="text-sm text-red-700" role="alert">{{ __('This request changed after your review. Reload before deciding again.') }}</p>@endif
        <form method="post" action="{{ route('reservations.cancel', ['reservation' => $reservation->id]) }}" class="space-y-4">
            @csrf
            <input type="hidden" name="expected_version" value="{{ $expectedVersion }}"><input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div><x-input-label for="reason" :value="__('Cancellation reason')" /><textarea id="reason" name="reason" rows="3" maxlength="1000" required class="mt-1 block w-full border-gray-300 rounded-md">{{ $reason }}</textarea></div>
            <x-danger-button :disabled="! $canCancel || $expectedVersion !== (string) $reservation->version">{{ __('Confirm cancellation') }}</x-danger-button>
        </form>
        <a class="block underline text-indigo-700" href="{{ route('reservations.cancel-preview', ['reservation' => $reservation->id, 'fresh' => 1]) }}">{{ __('Reload current details and start a new review') }}</a>
    </div></div></div>
</x-app-layout>
