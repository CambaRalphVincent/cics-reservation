<x-app-layout>
    @php
        $listQuery = request()->only('equipment_cursor');
        if ($equipmentSearch !== '') {
            $listQuery['q'] = $equipmentSearch;
        }
    @endphp
    <div class="availability-page">
        <div class="availability-content max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            @if ($selectedResource)
                <a class="availability-back" href="{{ route('availability.equipment', $listQuery) }}">
                    <span aria-hidden="true">←</span> {{ __('Choose other equipment') }}
                </a>
                @php
                    $requestQuery = $interval ? $draft : ['resource_id' => $selectedResource->id];
                @endphp
                <div class="availability-heading">
                    <h1>{{ $selectedResource->label }}</h1>
                    @if ($canStartRequest)
                        <a class="availability-button" href="{{ route('equipment-reservations.create', $requestQuery) }}">
                            {{ __('Request this equipment') }}
                        </a>
                    @endif
                </div>
                <p class="availability-lead">{{ __('Check how many units are available from pickup through return.') }}</p>
            @else
                <h1>{{ __('Equipment availability') }}</h1>
                <p class="availability-lead">{{ __('Choose an equipment type to check how many units are available for your dates.') }}</p>
            @endif

            @if ($failure)
                <div class="availability-alert" role="alert">
                    @foreach ($failure as $message)
                        <p>{{ $message }}</p>
                    @endforeach
                </div>
            @endif

            @if (! $selectedResource)
                <form method="get" action="{{ route('availability.equipment') }}" role="search" aria-labelledby="equipment-search-label" class="mt-6 max-w-2xl">
                    <label id="equipment-search-label" for="equipment-search" class="block font-semibold">{{ __('Search by equipment name') }}</label>
                    <div class="mt-2 flex flex-wrap items-center gap-2">
                        <input id="equipment-search" name="q" type="search" value="{{ $equipmentSearch }}" maxlength="255"
                               class="min-h-11 w-full min-w-0 rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 sm:w-auto sm:flex-1">
                        <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Search') }}</button>
                        @if ($equipmentSearch !== '')
                            <a class="inline-flex min-h-11 items-center px-2 font-semibold text-indigo-700 hover:underline" href="{{ route('availability.equipment') }}">{{ __('Clear search') }}</a>
                        @endif
                    </div>
                </form>

                <ul class="availability-list" aria-label="{{ __('Equipment types') }}">
                    @forelse ($resources as $resource)
                        <li>
                            <a class="availability-row" href="{{ route('availability.equipment', ['resource_id' => $resource->id, ...$listQuery]) }}">
                                <span class="availability-name">{{ $resource->label }}</span>
                                <span class="availability-row-action">{{ __('Check availability') }} <span aria-hidden="true">→</span></span>
                            </a>
                        </li>
                    @empty
                        <li class="availability-empty">{{ $equipmentSearch === '' ? __('No active equipment types are listed.') : __('No equipment types match your search.') }}</li>
                    @endforelse
                </ul>
                {{ $resources->links() }}
            @else
                @php
                    $field = static fn (string $name): string => is_string($draft[$name] ?? null) ? $draft[$name] : '';
                    $manila = static fn (string $utc) => \Carbon\CarbonImmutable::parse($utc, 'UTC')->setTimezone('Asia/Manila');
                    $units = static fn (int $count) => trans_choice('{0} No units available|{1} 1 unit available|[2,*] :count units available', $count);
                @endphp
                @if ($interval)
                    <div class="equipment-result" role="status">
                        <strong>{{ $units($interval['available_qty']) }}</strong>
                        @php
                            $pickup = $manila($interval['starts_at']);
                            $due = $manila($interval['ends_at']);
                        @endphp
                        @if ($pickup->isSameDay($due))
                            <p>{{ $pickup->format('l, F j, Y') }} · {{ $pickup->format('g:i A') }} {{ __('to') }} {{ $due->format('g:i A') }} {{ __('(Manila).') }}</p>
                        @else
                            <p>{{ __('Pickup') }} · {{ $pickup->format('l, F j, Y \a\t g:i A') }} {{ __('(Manila).') }}</p>
                            <p>{{ __('Return due') }} · {{ $due->format('l, F j, Y \a\t g:i A') }} {{ __('(Manila).') }}</p>
                        @endif
                        @if ($interval['shortage'])
                            <p><strong>{{ __('Stock shortage') }}</strong> · {{ __('Existing commitments exceed stock during these dates.') }}</p>
                        @endif
                        @if ($interval['available_qty'] === 0)
                            <p>{{ __('Try different pickup or return dates.') }}</p>
                        @endif
                    </div>
                @endif

                <form class="equipment-check" method="get" action="{{ route('availability.equipment') }}" aria-labelledby="equipment-check-heading">
                    <h2 id="equipment-check-heading">{{ __('Check your dates') }}</h2>
                    <input type="hidden" name="resource_id" value="{{ $selectedResource->id }}">
                    @foreach ($listQuery as $key => $value)
                        <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                    @endforeach
                    <div class="equipment-fields">
                        @include('equipment-reservations.interval-fields')
                    </div>
                    <button class="availability-button" type="submit">{{ __('Check available quantity') }}</button>
                </form>

                @if ($week)
                    @php
                        $weekStart = \Carbon\CarbonImmutable::parse($week['week_start'], 'Asia/Manila')->startOfDay();
                        $lastDay = $weekStart->addDays(6);
                        $weekQuery = [...$requestQuery, ...$listQuery];
                        $periods = collect($week['intervals']);
                        $lowest = $periods->min('available_qty');
                        $highest = $periods->max('available_qty');
                        $lowerPeriods = $periods->where('available_qty', '<', $highest);
                        $singleDip = $lowerPeriods->count() === 1 ? $lowerPeriods->first() : null;
                    @endphp
                    <section class="equipment-week" aria-labelledby="equipment-week-heading">
                        <div class="week-toolbar">
                            <div>
                                <h2 id="equipment-week-heading">{{ __('Equipment available this week') }}</h2>
                                <p><time datetime="{{ $weekStart->toDateString() }}">{{ $weekStart->format($weekStart->year === $lastDay->year ? 'F j' : 'F j, Y') }}</time>
                                    {{ __('to') }} <time datetime="{{ $lastDay->toDateString() }}">{{ $lastDay->format('F j, Y') }}</time> · {{ __('Manila time') }}</p>
                            </div>
                            <nav class="week-navigation" aria-label="{{ __('Stock by week') }}">
                                <a href="{{ route('availability.equipment', [...$weekQuery, 'week' => $week['previous_week']]) }}"><span aria-hidden="true">←</span> {{ __('Previous week') }}</a>
                                <a href="{{ route('availability.equipment', [...$weekQuery, 'week' => $week['next_week']]) }}">{{ __('Next week') }} <span aria-hidden="true">→</span></a>
                            </nav>
                        </div>
                        <div class="equipment-stock-summary">
                            @if ($periods->isEmpty())
                                <p>{{ __('Stock figures are unavailable for this week.') }}</p>
                            @elseif ($lowest === $highest)
                                <p><strong>{{ $units($highest) }}</strong> {{ __('all week.') }}</p>
                            @elseif ($singleDip)
                                @php
                                    $from = $manila($singleDip['starts_at']);
                                    $until = $manila($singleDip['ends_at']);
                                @endphp
                                <p>
                                    <strong>{{ $units($singleDip['available_qty']) }}</strong>
                                    @if ($from->isSameDay($until))
                                        {{ __('on :day from :start to :end.', ['day' => $from->format('l, F j'), 'start' => $from->format('g:i A'), 'end' => $until->format('g:i A')]) }}
                                    @else
                                        {{ __('from :start until :end.', ['start' => $from->format('l, F j, Y \a\t g:i A'), 'end' => $until->format('l, F j, Y \a\t g:i A')]) }}
                                    @endif
                                </p>
                                <p><strong>{{ $units($highest) }}</strong> {{ __('at all other times this week.') }}</p>
                            @else
                                <p>{{ __('The quantity available this week ranges from :low to :high.', ['low' => $lowest, 'high' => $highest]) }}</p>
                            @endif
                            @if ($periods->contains('shortage', true))
                                <p><strong>{{ __('Stock shortage') }}</strong> · {{ __('Existing commitments exceed stock during part or all of this week.') }}</p>
                            @endif
                        </div>
                        <p class="equipment-stock-hint">{{ __('The lowest count during your loan is the most you can borrow.') }}
                            <a href="#pickup_date">{{ __('Check your dates') }}</a> {{ __('for pickup and return hours.') }}</p>
                        @if ($periods->count() > 1)
                            <details class="equipment-stock-details">
                                <summary>{{ __('View all stock periods') }}</summary>
                                <ul class="equipment-stock-list" aria-label="{{ __('Stock periods') }}">
                                    @foreach ($periods as $period)
                                        @php
                                            $from = $manila($period['starts_at']);
                                            $until = $manila($period['ends_at']);
                                        @endphp
                                        <li>
                                            <div>
                                                @if ($from->isSameDay($until))
                                                    <strong>{{ $from->format('l, F j, Y') }}</strong>
                                                    <p>{{ $from->format('g:i A') }} {{ __('to') }} {{ $until->format('g:i A') }}</p>
                                                @else
                                                    <p>{{ __('From') }} {{ $from->format('l, F j, Y \a\t g:i A') }}</p>
                                                    <p>{{ __('Until') }} {{ $until->format('l, F j, Y \a\t g:i A') }}</p>
                                                @endif
                                            </div>
                                            <div>
                                                <strong>{{ $units($period['available_qty']) }}</strong>
                                                @if ($period['shortage'])
                                                    <p>{{ __('Stock shortage') }}</p>
                                                @endif
                                            </div>
                                        </li>
                                    @endforeach
                                </ul>
                            </details>
                        @endif
                        @if ($week['exceptions'])
                            <h3 class="equipment-calendar-heading">{{ __('Calendar notices') }}</h3>
                            <ul class="equipment-notices">
                                @foreach ($week['exceptions'] as $notice)
                                    <li><strong>{{ __(ucfirst($notice['kind'])) }}</strong> · {{ $manila($notice['starts_at'])->format('F j, Y \a\t g:i A') }}
                                        {{ __('to') }} {{ $manila($notice['ends_at'])->format('F j, Y \a\t g:i A') }}</li>
                                @endforeach
                            </ul>
                        @endif
                    </section>
                @endif
            @endif
        </div>
    </div>
</x-app-layout>
