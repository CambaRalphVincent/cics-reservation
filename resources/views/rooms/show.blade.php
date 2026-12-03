<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Review room') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('rooms.index') }}">{{ __('Room catalog') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        @foreach ($failure as $message)<p class="text-red-700 text-sm" role="alert">{{ $message }}</p>@endforeach
        <h3 class="text-lg font-semibold">{{ $room->label }}</h3><p>{{ $room->retired_at === null ? __('Active') : __('Retired') }}</p>
        @if ($stale)<p class="text-red-700" role="alert">{{ __('This room changed after your review. Your earlier input is retained; reload before deciding again.') }}</p>@endif
        <p class="text-sm text-gray-600">{{ __('Rename preserves the room ID and saved request names. Retirement blocks new requests; it does not cancel existing commitments. Reactivation reuses this room.') }}</p>
        <form method="post" action="{{ route('rooms.update', ['room' => $room->id]) }}" class="space-y-5" x-data="{ action: @js($action) }">@csrf
            <input type="hidden" name="expected_version" value="{{ $expectedVersion }}"><input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div><x-input-label for="action" :value="__('Action')" /><select id="action" name="action" x-model="action" class="mt-1 block w-full border-gray-300 rounded-md"><option value="rename" @selected($action === 'rename')>{{ __('Rename') }}</option><option value="retire" @selected($action === 'retire')>{{ __('Retire') }}</option><option value="reactivate" @selected($action === 'reactivate')>{{ __('Reactivate') }}</option></select></div>
            <div x-show="action === 'rename'"><x-input-label for="label" :value="__('Room label')" /><x-text-input id="label" name="label" maxlength="120" :value="$label" x-bind:disabled="action !== 'rename'" x-bind:required="action === 'rename'" class="mt-1 block w-full" /></div>
            <div><x-input-label for="reason" :value="__('Reason')" /><textarea id="reason" name="reason" maxlength="1000" rows="3" required class="mt-1 block w-full border-gray-300 rounded-md">{{ $reason }}</textarea></div>
            <x-primary-button :disabled="$stale">{{ __('Record room change') }}</x-primary-button>
        </form>
        <a class="block underline text-indigo-700" href="{{ route('rooms.show', ['room' => $room->id, 'fresh' => 1]) }}">{{ __('Reload current details and start a new review') }}</a>
    </div></div></div>
</x-app-layout>
