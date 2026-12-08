<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <a href="{{ route('rooms.index', $listQuery) }}" class="availability-back">
                <span aria-hidden="true">←</span> {{ __('Back to catalog') }}
            </a>
            <h1>{{ __('Create room') }}</h1>

            @if ($failure)
                <div role="alert" class="mt-6 border-l-2 border-red-700 bg-red-50 px-4 py-3">
                    <p class="font-semibold">{{ __('Check the room details') }}</p>
                    <ul class="mt-1 list-disc space-y-1 ps-5 text-sm [overflow-wrap:anywhere]">
                        @foreach ($failure as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="post" action="{{ route('rooms.store', $listQuery) }}" class="mt-7 space-y-6 border-t border-[#d8d8cf] pt-6">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                <div>
                    <label for="label" class="block font-semibold">{{ __('Room name or number') }}</label>
                    <p id="room-name-help" class="mt-1 text-sm text-stone-600">{{ __('Use a unique name, such as Demo Lab B. Include the location if rooms share a name.') }}</p>
                    <input type="text" id="label" name="label" value="{{ $label }}" required maxlength="120" aria-describedby="room-name-help"
                           class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                </div>

                <div>
                    <label for="reason" class="block font-semibold">{{ __('Reason for adding this room') }}</label>
                    <p id="room-reason-help" class="mt-1 text-sm text-stone-600">{{ __('Your reason is saved in the audit log.') }}</p>
                    <textarea id="reason" name="reason" required maxlength="1000" rows="3" aria-describedby="room-reason-help"
                              class="mt-2 block w-full resize-y rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">{{ $reason }}</textarea>
                </div>

                <p class="border-l-2 border-indigo-700 bg-indigo-50 px-4 py-3 text-sm text-stone-800">
                    <strong class="block font-semibold">{{ __('Before bookings open') }}</strong>
                    {{ __('The room needs a reviewed timetable before anyone can book it.') }}
                </p>

                <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                    <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Create room') }}</button>
                    @if ($failure)
                        <a href="{{ route('rooms.create', ['fresh' => 1, ...$listQuery]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">
                            {{ __('Start with a blank form') }}
                        </a>
                    @endif
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
