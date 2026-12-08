<x-app-layout>
    <div class="dashboard-page">
        <div class="dashboard-content">
            <h1 class="sr-only">{{ __('Dashboard') }}</h1>

            @foreach (['room_decision_status', 'equipment_decision_status', 'equipment_release_status'] as $flashKey)
                @if (session($flashKey))
                    <p class="dashboard-flash" role="status">{{ session($flashKey) }}</p>
                @endif
            @endforeach

            @if ($queues)
                <section class="dashboard-attention" aria-labelledby="attention-heading">
                    <div class="dashboard-heading">
                        <h2 id="attention-heading">{{ $requestQueuesOnly ? __('Requests to review') : __('Needs attention') }}</h2>
                        @if (! $requestQueuesOnly && array_sum($queues) === 0)
                            <p class="dashboard-clear">{{ __('All caught up in these queues') }}</p>
                        @endif
                    </div>
                    @if ($requestQueuesOnly && array_sum($queues) === 0)
                        <p class="dashboard-clear mt-3">{{ __('No requests awaiting review.') }}</p>
                    @else
                        <ul class="dashboard-metrics">
                            @foreach ($queues as $routeName => $count)
                                <li>
                                    <a class="dashboard-metric" href="{{ route($routeName, $queueFilters[$routeName] ?? []) }}">
                                        <span class="dashboard-metric-label">
                                            {{ __($queueLabels[$routeName]) }} <span class="dashboard-arrow" aria-hidden="true">&rarr;</span>
                                        </span>
                                        <span class="dashboard-metric-value">
                                            <strong>{{ $count }}</strong>
                                            {{ $routeName === 'staff.equipment-releases.index' ? __('due now') : __('awaiting review') }}
                                        </span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif

            @if ($staffTools)
                <section class="dashboard-section" aria-labelledby="staff-tools">
                    <h2 id="staff-tools">{{ __('Staff tools') }}</h2>
                    <div class="dashboard-groups">
                        @foreach ($staffTools as $title => $links)
                            <section class="dashboard-group" aria-labelledby="work-section-{{ $loop->index }}">
                                <h3 id="work-section-{{ $loop->index }}">{{ __($title) }}</h3>
                                <ul class="dashboard-actions">
                                    @foreach ($links as $routeName => $label)
                                        <li>
                                            <a class="dashboard-action" href="{{ route($routeName, $queueFilters[$routeName] ?? []) }}">
                                                <span>{{ __($label) }} <span class="dashboard-arrow" aria-hidden="true">&rarr;</span></span>
                                            </a>
                                        </li>
                                    @endforeach
                                </ul>
                            </section>
                        @endforeach
                    </div>
                </section>
            @endif

            @if (! $staffSections || $upcoming->isNotEmpty())
                <section class="dashboard-section dashboard-personal" aria-labelledby="your-reservations">
                    <div class="dashboard-heading">
                        <h2 id="your-reservations">{{ __('Your reservations') }}</h2>
                        @if ($upcoming->isNotEmpty())
                            <span class="dashboard-meta">{{ __('Manila time') }}</span>
                        @endif
                    </div>
                    @if ($actor->eligibility_state === 'pending' && ! $staffSections)
                        <p class="dashboard-status">
                            {{ __('Personal booking access') }}
                            <strong class="rounded-md bg-amber-100 px-2 py-1 text-amber-900">{{ __('Pending approval') }}</strong>
                        </p>
                        <p class="dashboard-note">{{ __('Your email is verified. You can check availability while an administrator reviews your eligibility.') }}</p>
                    @elseif ($actor->eligibility_state === 'withdrawn')
                        <p class="dashboard-note">{{ __('Your eligibility is withdrawn. You can still view your reservations, but you cannot submit a new request.') }}</p>
                    @elseif (! in_array($actor->eligibility_state, ['confirmed', 'pending'], true))
                        <p class="dashboard-note">{{ __('Your account eligibility requires administrator review.') }}</p>
                    @endif

                    @if ($upcoming->isEmpty())
                        <div class="dashboard-empty">
                            <p>{{ __('No upcoming reservations') }}</p>
                            <div class="dashboard-availability">
                                <a class="availability-button" href="{{ route('availability.rooms') }}">{{ __('Check room availability') }}</a>
                                <a class="dashboard-secondary" href="{{ route('availability.equipment') }}">{{ __('Check equipment availability') }} <span aria-hidden="true">&rarr;</span></a>
                            </div>
                        </div>
                    @else
                        <ul class="dashboard-bookings">
                            @foreach ($upcoming as $booking)
                                @php
                                    $start = \App\Services\RoomBookingPolicy::utc($booking->starts_at)->setTimezone('Asia/Manila');
                                    $end = \App\Services\RoomBookingPolicy::utc($booking->ends_at)->setTimezone('Asia/Manila');
                                @endphp
                                <li>
                                    <a class="dashboard-booking" href="{{ route('reservations.show', ['reservation' => $booking->id]) }}">
                                        <span>
                                            <strong>{{ $booking->booked_label ?? $booking->label }}</strong>
                                            <span class="dashboard-booking-date">
                                                <time datetime="{{ $start->toIso8601String() }}">{{ $start->format('D, M j, Y · g:i A') }}</time>
                                                {{ __('to') }}
                                                <time datetime="{{ $end->toIso8601String() }}">{{ $end->format($start->isSameDay($end) ? 'g:i A' : 'D, M j, Y · g:i A') }}</time>
                                            </span>
                                        </span>
                                        <span class="dashboard-booking-state">{{ __($booking->state === 'approved' ? 'Approved' : 'Pending approval') }} <span class="dashboard-arrow" aria-hidden="true">&rarr;</span></span>
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
