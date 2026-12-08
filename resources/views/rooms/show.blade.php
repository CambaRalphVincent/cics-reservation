<x-app-layout>
    @php
        $active = $room->retired_at === null;
        $selectedAction = in_array($action, ['rename', 'retire', 'reactivate'], true) ? $action : 'rename';
    @endphp
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <a href="{{ route('rooms.index', $listQuery) }}" class="availability-back">
                <span aria-hidden="true">←</span> {{ __('Back to catalog') }}
            </a>
            <h1>{{ $room->label }}</h1>

            @if (session('room_catalog_created') === (string) $room->id)
                <p role="status" class="mt-4 dashboard-flash [overflow-wrap:anywhere]">{{ __(':room was created.', ['room' => $room->label]) }}</p>
            @elseif (session('status'))
                <p role="status" class="mt-4 dashboard-flash">{{ session('status') }}</p>
            @endif

            <div class="mt-6 border-y border-[#d8d8cf] py-5">
                <dl>
                    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
                        <dt class="font-semibold">{{ __('Room status') }}</dt>
                        <dd class="rounded-full px-3 py-1 text-sm font-semibold {{ $active ? 'bg-emerald-100 text-emerald-900' : 'bg-stone-200 text-stone-800' }}">
                            {{ $active ? __('Active') : __('Retired') }}
                        </dd>
                    </div>
                </dl>
                <p class="mt-2 text-sm text-stone-700">{{ $active
                    ? __('A reviewed timetable is required before this room can accept booking requests.')
                    : __('This room is closed to new requests. Existing reservations and their history are preserved.') }}</p>
            </div>

            <details class="mt-5" @if ($failure || $stale || request()->boolean('fresh')) open @endif>
                <summary class="min-h-11 w-fit cursor-pointer rounded-md border border-indigo-700 px-4 py-2.5 font-semibold text-indigo-700 hover:bg-indigo-50">
                    {{ __('Manage room') }}
                </summary>

                @if ($failure || $stale)
                    <div role="alert" class="mt-5 border-l-2 border-amber-700 bg-amber-50 px-4 py-3 [overflow-wrap:anywhere]">
                        <p class="font-semibold">{{ $stale ? __('Reload this room before saving') : __('Check the room change') }}</p>
                        @if ($failure)
                            <ul class="mt-1 list-disc space-y-1 ps-5 text-sm">
                                @foreach ($failure as $message)
                                    <li>{{ $message }}</li>
                                @endforeach
                            </ul>
                        @endif
                        <a href="{{ route('rooms.show', ['room' => $room->id, 'fresh' => 1, ...$listQuery]) }}"
                           class="mt-1 inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4">{{ __('Reload saved details and start again') }}</a>
                    </div>
                @endif

                <form method="post" action="{{ route('rooms.update', ['room' => $room->id, ...$listQuery]) }}"
                      x-data="{ action: @js($selectedAction) }" class="mt-5 space-y-5">
                    @csrf
                    <input type="hidden" name="expected_version" value="{{ $expectedVersion }}">
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                    <div>
                        <label for="action" class="block font-semibold">{{ __('Change to make') }}</label>
                        <select id="action" name="action" x-model="action" aria-describedby="change-help"
                                class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                            <option value="rename" @selected($selectedAction === 'rename')>{{ __('Rename room') }}</option>
                            @if ($active || $selectedAction === 'retire')
                                <option value="retire" @selected($selectedAction === 'retire') @disabled(! $active)>{{ __('Retire room') }}</option>
                            @endif
                            @if (! $active || $selectedAction === 'reactivate')
                                <option value="reactivate" @selected($selectedAction === 'reactivate') @disabled($active)>{{ __('Reactivate room') }}</option>
                            @endif
                        </select>
                        <div id="change-help" class="mt-2 text-sm text-stone-600">
                            <p x-show="action === 'rename'">{{ __('Existing requests keep the room name they were filed with.') }}</p>
                            <p x-show="action === 'retire'">{{ __('Retiring this room closes it to new requests. Existing reservations stay in place.') }}</p>
                            <p x-show="action === 'reactivate'">{{ __('Reactivating this room returns it to the active catalog.') }}</p>
                        </div>
                    </div>

                    <div x-show="action === 'rename'">
                        <label for="label" class="block font-semibold">{{ __('Room name or number') }}</label>
                        <input type="text" id="label" name="label" value="{{ $label }}" maxlength="120"
                               x-bind:required="action === 'rename'" x-bind:disabled="action !== 'rename'"
                               class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                    </div>

                    <div>
                        <label for="reason" class="block font-semibold">{{ __('Reason for this change') }}</label>
                        <p id="reason-help" class="mt-1 text-sm text-stone-600">{{ __('Your reason is saved in the audit log.') }}</p>
                        <textarea id="reason" name="reason" required maxlength="1000" rows="3" aria-describedby="reason-help"
                                  class="mt-2 block w-full resize-y rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">{{ $reason }}</textarea>
                    </div>
                    <button type="submit" @disabled($stale) class="availability-button disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Save room change') }}</button>
                </form>
            </details>
        </div>
    </div>
</x-app-layout>
