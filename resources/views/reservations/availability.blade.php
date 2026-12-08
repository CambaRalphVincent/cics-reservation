<x-app-layout>
    @php
        $listQuery = request()->only('cursor');
        if ($roomSearch !== '') {
            $listQuery['q'] = $roomSearch;
        }
    @endphp
    <div class="availability-page">
        <div class="availability-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            @if ($availability)
                @php
                    $room = $availability['resource'];
                    $roomQuery = ['resource_id' => $room['id'], ...$listQuery];
                    $weekStart = \Carbon\CarbonImmutable::parse($availability['week_start'], 'Asia/Manila');
                    $reviewed = \Carbon\CarbonImmutable::parse($availability['last_import_at'], 'UTC')->setTimezone('Asia/Manila');
                    $entryDescriptions = [
                        'class' => ['Unavailable', 'Scheduled class'],
                        'pending' => ['Unavailable', 'Held for a pending request'],
                        'approved' => ['Unavailable', 'Approved reservation'],
                        'holiday' => ['Unavailable', 'Holiday closure'],
                        'closure' => ['Unavailable', 'Room closure'],
                        'exam' => ['Exam notice', 'For a single booking, check for other entries that block this time.'],
                    ];
                @endphp
                <a class="availability-back" href="{{ route('availability.rooms', $listQuery) }}">
                    <span aria-hidden="true">←</span> {{ __('Choose another room') }}
                </a>
                <div class="availability-heading">
                    <h1>{{ $room['label'] }}</h1>
                    @if ($canStartRequest)
                        <a class="availability-button" href="{{ route('reservations.create', ['resource_id' => $room['id']]) }}">
                            {{ __('Request this room') }}
                        </a>
                    @endif
                </div>

                <section class="room-week" aria-labelledby="room-week-heading">
                    <div class="week-toolbar">
                        <div>
                            <h2 id="room-week-heading">{{ __('Week of') }} <time datetime="{{ $availability['week_start'] }}">{{ $weekStart->format('F j, Y') }}</time></h2>
                            <p>{{ __('All times are in Manila time.') }} @if ($availability['intervals']) {{ __('Choose a time outside the periods marked unavailable.') }} @endif</p>
                        </div>
                        <nav class="week-navigation" aria-label="{{ __('Timetable weeks') }}">
                            <a href="{{ route('availability.rooms', [...$roomQuery, 'week' => $availability['previous_week']]) }}"><span aria-hidden="true">←</span> {{ __('Previous week') }}</a>
                            <a href="{{ route('availability.rooms', [...$roomQuery, 'week' => $availability['next_week']]) }}">{{ __('Next week') }} <span aria-hidden="true">→</span></a>
                        </nav>
                    </div>

                    @if ($availability['intervals'])
                        <ul class="room-entries" aria-label="{{ __('Room timetable in Manila time') }}">
                            @foreach (collect($availability['intervals'])->sortBy('starts_at') as $interval)
                                @php
                                    $start = \Carbon\CarbonImmutable::parse($interval['starts_at'], 'UTC')->setTimezone('Asia/Manila');
                                    $end = \Carbon\CarbonImmutable::parse($interval['ends_at'], 'UTC')->setTimezone('Asia/Manila');
                                    [$status, $reason] = $entryDescriptions[$interval['state']] ?? ['Calendar notice', ucfirst($interval['state'])];
                                @endphp
                                <li>
                                    <div class="entry-when">
                                        @if ($start->isSameDay($end))
                                            <time class="entry-date" datetime="{{ $start->toDateString() }}">{{ $start->format('l, F j, Y') }}</time>
                                            <div class="entry-hours">
                                                <time datetime="{{ $start->toAtomString() }}">{{ $start->format('g:i A') }}</time>
                                                {{ __('to') }}
                                                <time datetime="{{ $end->toAtomString() }}">{{ $end->format('g:i A') }}</time>
                                            </div>
                                        @else
                                            <div>{{ __('From') }} <time datetime="{{ $start->toAtomString() }}">{{ $start->format('l, F j, Y') }} {{ __('at') }} {{ $start->format('g:i A') }}</time></div>
                                            <div>{{ __('Until') }} <time datetime="{{ $end->toAtomString() }}">{{ $end->format('l, F j, Y') }} {{ __('at') }} {{ $end->format('g:i A') }}</time></div>
                                        @endif
                                    </div>
                                    <div class="entry-booking">
                                        <strong>{{ __($status) }}</strong>
                                        <span>{{ __($reason) }}</span>
                                    </div>
                                </li>
                            @endforeach
                        </ul>
                    @else
                        <p class="availability-empty">{{ __('No calendar entries this week. Booking rules still apply.') }}</p>
                    @endif

                    <p class="room-note">
                        {{ __('Base timetable last reviewed on') }} <time datetime="{{ $reviewed->toAtomString() }}">{{ $reviewed->format('F j, Y') }} {{ __('at') }} {{ $reviewed->format('g:i A') }}</time> {{ __('(Manila). Requester details are private.') }}
                    </p>
                </section>

                <details class="room-rules">
                    <summary>{{ __('What can block a booking?') }}</summary>
                    <p>{{ __('Classes, active pending holds, approved reservations, holidays, and closures block overlapping requests. On an exam date, single bookings follow the usual conflict and closure rules. Availability can change before you submit.') }}</p>
                </details>
            @else
                <h1>{{ __('Room availability') }}</h1>
                <p class="availability-lead">{{ __('Choose a room to view its weekly timetable.') }}</p>

                @if ($failure)
                    <div class="availability-alert" role="alert">
                        <strong>{{ __('Timetable unavailable') }}</strong>
                        <p>{{ $failure }}</p>
                    </div>
                @endif

                @php
                    $verified = auth()->user()->hasVerifiedEmail();
                @endphp
                @unless ($verified)
                    <p class="room-note">{{ __('Verify your email to open a weekly timetable.') }}</p>
                @endunless

                <form method="get" action="{{ route('availability.rooms') }}" role="search" aria-labelledby="room-search-label" class="mt-6 max-w-2xl">
                    <label id="room-search-label" for="room-search" class="block font-semibold">{{ __('Search by room name or number') }}</label>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <input id="room-search" name="q" type="search" value="{{ $roomSearch }}" maxlength="255"
                               class="min-h-11 w-full min-w-0 rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 sm:w-auto sm:flex-1">
                        <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Search') }}</button>
                        @if ($roomSearch !== '')
                            <a class="inline-flex min-h-11 items-center px-2 font-semibold text-indigo-700 hover:underline" href="{{ route('availability.rooms') }}">{{ __('Clear search') }}</a>
                        @endif
                    </div>
                </form>

                <ul class="availability-list" aria-label="{{ __('Rooms') }}">
                    @forelse ($rooms as $room)
                        <li>
                            <a class="availability-row" href="{{ $verified ? route('availability.rooms', ['resource_id' => $room->id, ...$listQuery]) : route('verification.notice') }}">
                                <span class="availability-name">{{ $room->label }}</span>
                                <span class="availability-row-action">{{ $verified ? __('View timetable') : __('Verify email') }} <span aria-hidden="true">→</span></span>
                            </a>
                        </li>
                    @empty
                        <li class="availability-empty">{{ $roomSearch === '' ? __('No active rooms are listed.') : __('No rooms match your search.') }}</li>
                    @endforelse
                </ul>
                {{ $rooms->links() }}
            @endif
        </div>
    </div>
</x-app-layout>
