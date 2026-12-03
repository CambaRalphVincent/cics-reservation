<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Create room') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('rooms.index') }}">{{ __('Room catalog') }}</a>
        @foreach ($failure as $message)<p class="text-red-700 text-sm" role="alert">{{ $message }}</p>@endforeach
        <p class="text-sm text-gray-600">{{ __('Use a distinct synthetic room label, including its location where needed. A new room still needs a reviewed timetable before bookings can be accepted.') }}</p>
        <form method="post" action="{{ route('rooms.store') }}" class="space-y-5">@csrf
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <div><x-input-label for="label" :value="__('Room label')" /><x-text-input id="label" name="label" maxlength="120" :value="$label" required class="mt-1 block w-full" /></div>
            <div><x-input-label for="reason" :value="__('Reason')" /><textarea id="reason" name="reason" maxlength="1000" rows="3" required class="mt-1 block w-full border-gray-300 rounded-md">{{ $reason }}</textarea></div>
            <x-primary-button>{{ __('Create room') }}</x-primary-button>
        </form><a class="block underline text-indigo-700" href="{{ route('rooms.create', ['fresh' => 1]) }}">{{ __('Start a new review') }}</a>
    </div></div></div>
</x-app-layout>
