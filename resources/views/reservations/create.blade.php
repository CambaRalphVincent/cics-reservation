<x-app-layout>
    @php
        $draft = $draft ?? [];
        $field = static function (string $name) use ($draft): string {
            $value = array_key_exists($name, $draft) ? $draft[$name] : old($name, '');
            return is_string($value) ? $value : '';
        };
        $pickerQuery = [
            'q' => $roomSearch,
            'rooms_cursor' => $resources->cursor()?->encode(),
            'memberships_cursor' => $memberships->cursor()?->encode(),
        ];
        $pickerUrl = static fn (array $changes) => route('reservations.create', array_filter(
            array_replace($pickerQuery, $changes), static fn ($value) => $value !== null && $value !== ''
        ));
        $searchUrl = $pickerUrl(['q' => null, 'rooms_cursor' => null]).'#room-choice';
        $controlClass = 'mt-2 block min-h-11 w-full min-w-0 rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700';
        $linkClass = 'inline-flex min-h-11 items-center rounded-sm px-1 font-semibold text-indigo-700 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-700';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route('reservations.index') }}"><span aria-hidden="true">←</span> {{ __('My reservations') }}</a>
            <h1>{{ __('New room request') }}</h1>

            @if ($errors->any() || ! empty($failure))
                <div class="availability-alert" role="alert">
                    <p class="font-semibold">{{ __('Check your request') }}</p>
                    <ul class="mt-1 list-disc space-y-1 ps-5">
                        @foreach ([...$errors->all(), ...($failure ?? [])] as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif

            <form method="post" action="{{ route('reservations.preview') }}" class="mt-7">
                @csrf
                <div id="room-filing-deadline" class="border-l-2 border-indigo-700 bg-indigo-50 px-4 py-3">
                    <p class="font-semibold">{{ __('Request your room at least 3 working days in advance') }}</p>
                    <p class="mt-1 text-sm text-stone-700">{{ __('Count back from your booking date, skipping weekends and holidays. Submit by 5:00 PM Manila time on the third working day.') }}</p>
                    <p class="mt-1 text-sm text-stone-700">{{ __('For example, in a week without holidays, submit by Tuesday at 5:00 PM for a Friday booking.') }}</p>
                </div>

                <div class="mt-6 grid gap-8 lg:grid-cols-2 lg:gap-12">
                    <section aria-labelledby="room-affiliation-heading" class="min-w-0 border-t border-[#d8d8cf] pt-5">
                        <h2 id="room-affiliation-heading">{{ __('Room and affiliation') }}</h2>
                        <div id="room-choice" class="mt-5">
                            <label for="room-search" class="block font-semibold">{{ __('Search by room name or number') }}</label>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <input type="search" id="room-search" name="room_search" maxlength="255" value="{{ $roomSearch }}"
                                       class="min-h-11 w-full min-w-0 rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 sm:w-auto sm:flex-1">
                                <button type="submit" name="picker" value="search" formnovalidate formaction="{{ $searchUrl }}"
                                        class="min-h-11 rounded-md border border-indigo-700 px-4 font-semibold text-indigo-700 hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Search rooms') }}</button>
                                @if ($roomSearch !== '')
                                    <button type="submit" name="picker" value="clear" formnovalidate formaction="{{ $searchUrl }}" class="{{ $linkClass }}">{{ __('Clear search') }}</button>
                                @endif
                            </div>
                        </div>

                        <div class="mt-4">
                            <label for="resource_id" class="block font-semibold">{{ __('Room') }}</label>
                            <select id="resource_id" name="resource_id" required class="{{ $controlClass }}" @if ($roomSearch !== '' && $resources->isNotEmpty()) aria-describedby="room-matches" @endif @if ($errors->has('resource_id')) aria-invalid="true" @endif>
                                <option value="">{{ __('Choose a room') }}</option>
                                @if ($selectedResource && ! $resources->getCollection()->contains('id', $selectedResource->id))
                                    <optgroup label="{{ __('Current selection') }}">
                                        <option value="{{ $selectedResource->id }}" selected>{{ $selectedResource->label }}</option>
                                    </optgroup>
                                @endif
                                @foreach ($resources as $room)
                                    <option value="{{ $room->id }}" @selected((string) $selectedResource?->id === (string) $room->id)>{{ $room->label }}</option>
                                @endforeach
                            </select>
                            @if ($roomSearch !== '' && $resources->isNotEmpty())
                                <p id="room-matches" class="mt-1 text-sm text-stone-600">{{ trans_choice('1 matching room on this page.|:count matching rooms on this page.', $resources->count()) }}</p>
                            @endif
                            @if ($resources->isEmpty())
                                <p class="mt-2 text-sm text-stone-700">{{ $roomSearch === '' ? __('No active rooms on this page.') : __('No rooms match your search.') }}</p>
                            @endif
                            @if ($resources->hasPages())
                                <nav aria-label="{{ __('Room choices') }}" class="flex flex-wrap gap-x-4">
                                    @foreach ([__('Previous rooms') => $resources->previousCursor(), __('Next rooms') => $resources->nextCursor()] as $label => $cursor)
                                        @if ($cursor)
                                            <button type="submit" formnovalidate formaction="{{ $pickerUrl(['rooms_cursor' => $cursor->encode()]) }}#room-choice" class="{{ $linkClass }}">{{ $label }}</button>
                                        @endif
                                    @endforeach
                                </nav>
                            @endif
                        </div>

                        <div id="affiliation-choice" class="mt-5">
                            <label for="user_affiliation_id" class="block font-semibold">{{ __('Confirmed affiliation') }}</label>
                            <select id="user_affiliation_id" name="user_affiliation_id" required class="{{ $controlClass }}" @if ($errors->has('user_affiliation_id')) aria-invalid="true" @endif>
                                <option value="">{{ __('Choose your affiliation') }}</option>
                                @if ($selectedMembership && ! $memberships->getCollection()->contains('id', $selectedMembership->id))
                                    <optgroup label="{{ __('Current selection') }}">
                                        <option value="{{ $selectedMembership->id }}" selected>{{ $selectedMembership->name }} ({{ ucfirst($selectedMembership->kind) }})</option>
                                    </optgroup>
                                @endif
                                @foreach ($memberships as $membership)
                                    <option value="{{ $membership->id }}" @selected((string) $selectedMembership?->id === (string) $membership->id)>{{ $membership->name }} ({{ ucfirst($membership->kind) }})</option>
                                @endforeach
                            </select>
                            @if ($memberships->isEmpty() && ! $selectedMembership)
                                <p class="mt-2 text-sm text-stone-700">{{ __('No confirmed active affiliations on this page. An administrator can confirm your membership.') }}</p>
                            @endif
                            @if ($memberships->hasPages())
                                <nav aria-label="{{ __('Affiliation choices') }}" class="flex flex-wrap gap-x-4">
                                    @foreach ([__('Previous affiliations') => $memberships->previousCursor(), __('Next affiliations') => $memberships->nextCursor()] as $label => $cursor)
                                        @if ($cursor)
                                            <button type="submit" formnovalidate formaction="{{ $pickerUrl(['memberships_cursor' => $cursor->encode()]) }}#affiliation-choice" class="{{ $linkClass }}">{{ $label }}</button>
                                        @endif
                                    @endforeach
                                </nav>
                            @endif
                        </div>
                    </section>

                    <section aria-labelledby="schedule-heading" class="min-w-0 border-t border-[#d8d8cf] pt-5">
                        <h2 id="schedule-heading">{{ __('Schedule (Manila time)') }}</h2>
                        <div class="mt-5">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-2">
                                <label for="date" class="font-semibold">{{ __('Date') }}</label>
                                <span id="room-days" class="text-sm text-stone-600">{{ __('Monday through Saturday') }}</span>
                            </div>
                            <input type="date" id="date" name="date" value="{{ $field('date') }}" required aria-describedby="room-days room-filing-deadline" class="{{ $controlClass }}" @if ($errors->has('date')) aria-invalid="true" @endif>
                        </div>
                        <div class="mt-4 grid gap-4 sm:grid-cols-2">
                            @foreach (['start_time' => __('Start time'), 'end_time' => __('End time')] as $name => $label)
                                <div class="min-w-0">
                                    <label for="{{ $name }}" class="block font-semibold">{{ $label }}</label>
                                    <input type="time" id="{{ $name }}" name="{{ $name }}" value="{{ $field($name) }}" min="07:00" max="19:00" step="1800" required
                                           aria-describedby="room-hours" class="{{ $controlClass }}" @if ($errors->has($name)) aria-invalid="true" @endif>
                                </div>
                            @endforeach
                        </div>
                        <p id="room-hours" class="mt-2 text-sm text-stone-600">{{ __('Choose times between 7:00 AM and 7:00 PM, in 30-minute steps. A request can last up to eight hours.') }}</p>
                    </section>
                </div>

                <div class="mt-8 border-t border-[#d8d8cf] pt-5">
                    <label for="purpose" class="block font-semibold">{{ __('Purpose') }}</label>
                    <textarea id="purpose" name="purpose" maxlength="2000" rows="3" required class="{{ $controlClass }}" @if ($errors->has('purpose')) aria-invalid="true" @endif>{{ $field('purpose') }}</textarea>
                    <div class="mt-4 flex flex-col items-start gap-3 sm:flex-row sm:items-center sm:justify-between">
                        <p id="preview-help" class="text-sm text-stone-600">{{ __('You’ll review your request before submitting. Previewing does not hold the room.') }}</p>
                        <button type="submit" class="availability-button shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700" aria-describedby="preview-help">{{ __('Preview room request') }}</button>
                    </div>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
