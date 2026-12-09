@php
    $manilaTime = static fn ($time) => \App\Services\RoomBookingPolicy::utc($time)->setTimezone('Asia/Manila');
    $manila = static fn ($time, $format = 'd M Y H:i') => $manilaTime($time)->format($format);
    $reservationLabel = static fn ($value) => $value === 'pending' ? __('Pending approval') : __(ucfirst($value));
    $occurrenceLabel = static function (string $value) use ($occurrences, $state, $reservationLabel): ?string {
        $effective = $value === 'pending' && $state === 'expired' ? 'expired' : $value;

        return $occurrences->count() > 1 || $effective !== $state ? $reservationLabel($effective) : null;
    };
    $requestedUnits = $isEquipment ? trans_choice(':count unit|:count units', (int) $reservation->requested_qty) : null;
    $decisionColor = match ($state) {
        'approved' => 'bg-green-100 text-green-900',
        'pending' => 'bg-amber-100 text-amber-900',
        'rejected' => 'bg-red-100 text-red-900',
        default => 'bg-gray-100 text-gray-800',
    };
    $deliveryLabels = [
        'pending' => __('Queued for sending'),
        'sending' => __('Sending'),
        'sent' => __('Accepted by mail service'),
        'failed' => __('Delivery failed'),
        'suppressed' => __('Not sent'),
    ];
@endphp

<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-6xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route('reservations.index') }}">
                <span aria-hidden="true">&larr;</span> {{ __('My reservations') }}
            </a>

            <header class="flex flex-wrap items-end justify-between gap-x-8 gap-y-4">
                <div class="min-w-0">
                    <p class="mb-1 text-sm font-semibold text-stone-600">{{ $isEquipment ? __('Equipment request') : __('Room request') }}</p>
                    <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                        <h1 class="min-w-0">{{ $snapshots['resource_label'] }}</h1>
                        <dl>
                            <dt class="sr-only">{{ __('Reservation status') }}</dt>
                            <dd class="inline-block rounded-full px-3 py-1 text-sm font-semibold {{ $decisionColor }}">{{ $reservationLabel($state) }}</dd>
                        </dl>
                    </div>
                    @if ($isEquipment)
                        <p class="mt-2 font-medium text-stone-700">{{ __(':quantity requested', ['quantity' => $requestedUnits]) }}</p>
                    @endif
                </div>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <a class="availability-button" href="{{ route('reservations.letter', ['reservation' => $reservation->id]) }}">{{ __('View printable letter') }}</a>
                    @if ($canCancel)
                        <a class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4" href="{{ route('reservations.cancel-preview', ['reservation' => $reservation->id]) }}">{{ __('Review cancellation') }}</a>
                    @endif
                </div>
            </header>
            @if (session('status'))
                <p role="status" class="dashboard-flash mt-5">{{ session('status') }}</p>
            @endif

            <div class="mt-6 grid items-start gap-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] lg:gap-10">
                <section aria-labelledby="reservation-schedule" class="min-w-0 rounded-lg border border-[#d8d8cf] bg-white">
                    <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-b border-[#d8d8cf] px-4 py-3 sm:px-5">
                        <h2 id="reservation-schedule">{{ __('Schedule') }}</h2>
                        <span class="text-sm text-stone-600">{{ __('Manila time') }}</span>
                    </div>
                    <ul role="list" class="divide-y divide-[#d8d8cf] px-4 sm:px-5">
                        @foreach ($occurrences as $occurrence)
                            @php
                                $start = $manilaTime($occurrence->starts_at);
                                $end = $manilaTime($occurrence->ends_at);
                                $label = $occurrenceLabel($occurrence->state);
                            @endphp
                            <li class="py-4">
                                @if ($label !== null)
                                    <p class="mb-2 text-sm font-semibold text-stone-600">{{ __('Occurrence :number', ['number' => $occurrence->sequence]) }} &middot; {{ $label }}</p>
                                @endif
                                @if ($isEquipment)
                                    <dl class="grid gap-3 sm:grid-cols-2">
                                        @foreach ([__('Pick up') => $start, __('Return by') => $end] as $handoff => $moment)
                                            <div>
                                                <dt class="text-sm text-stone-600">{{ $handoff }}</dt>
                                                <dd class="mt-1">
                                                    <time datetime="{{ $moment->toAtomString() }}">
                                                        <span class="block font-semibold">{{ $moment->format('l, j M Y') }}</span>
                                                        <span class="tabular-nums">{{ $moment->format('g:i A') }}</span>
                                                    </time>
                                                </dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                @else
                                    <p class="text-lg font-semibold"><time datetime="{{ $start->toDateString() }}">{{ $start->format('l, j M Y') }}</time></p>
                                    <p class="mt-1 tabular-nums"><time datetime="{{ $start->toAtomString() }}">{{ $start->format('g:i A') }}</time> – <time datetime="{{ $end->toAtomString() }}">{{ $end->format($start->isSameDay($end) ? 'g:i A' : 'D, j M Y · g:i A') }}</time></p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($state === 'pending')
                        <p class="rounded-b-lg border-t border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-950 sm:px-5">
                            {{ $isEquipment ? __('If your request is still pending at pickup time, your hold on :quantity expires.', ['quantity' => $requestedUnits]) : __('If your request is still pending when the booking starts, the room hold expires.') }}
                        </p>
                    @endif
                </section>

                <section aria-labelledby="request-details" class="min-w-0">
                    <h2 id="request-details">{{ __('Request details') }}</h2>
                    <dl class="mt-3 space-y-3 [overflow-wrap:anywhere]">
                        <div>
                            <dt class="text-sm text-stone-600">{{ __('Affiliation') }}</dt>
                            <dd class="mt-0.5 font-semibold">{{ $snapshots['affiliation_name'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-stone-600">{{ __('Reservation reference') }}</dt>
                            <dd class="mt-1 font-mono text-sm">{{ $reservation->public_reference }}</dd>
                        </div>
                        <div>
                            <dt class="text-sm text-stone-600">{{ __('Purpose') }}</dt>
                            <dd class="mt-0.5 whitespace-pre-wrap">{{ $reservation->purpose }}</dd>
                        </div>
                    </dl>
                </section>
            </div>

            @if ($isEquipment)
                <section aria-labelledby="equipment-handover" class="mt-8 border-t border-[#d8d8cf] pt-6 [overflow-wrap:anywhere]">
                    <h2 id="equipment-handover">{{ __('Equipment handover') }}</h2>
                    <div class="divide-y divide-[#d8d8cf]">
                        @foreach ($occurrences as $released)
                            <div class="space-y-4 py-4 last:pb-0">
                                @if ($occurrences->count() > 1)
                                    <h3 class="text-sm font-semibold">{{ __('Occurrence :number', ['number' => $released->sequence]) }} · {{ $manila($released->starts_at) }} {{ __('Manila') }}</h3>
                                @endif
                                <dl class="flex flex-wrap items-center gap-3">
                                    <dt class="text-sm font-medium text-gray-600">{{ __('Loan status') }}</dt>
                                    <dd class="rounded-full bg-gray-100 px-3 py-1 text-sm font-semibold text-gray-900">
                                        {{ $released->loan_id === null ? __('Not checked out') : ($released->closed_at === null ? __('Open') : __('Closed')) }}
                                    </dd>
                                </dl>
                                @if ($released->no_show_at !== null)
                                    <dl class="rounded-lg bg-amber-50 p-3 text-sm text-amber-900">
                                        <dt class="font-semibold">{{ __('Pickup outcome') }}</dt>
                                        <dd>{{ __('Uncollected') }} · {{ $manila($released->no_show_at, 'd M Y H:i:s') }} {{ __('Manila') }}</dd>
                                        <dd class="mt-1 whitespace-pre-wrap break-words">{{ $released->no_show_reason }}</dd>
                                    </dl>
                                @endif
                                @if ($released->loan_id !== null)
                                    @php
                                        $outstanding = $released->released_qty - $released->returned_good - $released->returned_damaged;
                                    @endphp
                                    @if ($released->closed_at === null && $outstanding === 0)
                                        <p class="text-sm text-gray-700">{{ __('All units have been received. Staff still need to close the loan.') }}</p>
                                    @elseif ($released->closed_at === null && $outstanding < $released->released_qty)
                                        <p class="text-sm text-gray-700">{{ __('Partially returned. :received of :released units received.', ['received' => $released->released_qty - $outstanding, 'released' => $released->released_qty]) }}</p>
                                    @endif
                                    <dl class="grid grid-cols-2 gap-x-4 gap-y-3 rounded-lg border border-[#d8d8cf] bg-white p-4 text-sm sm:grid-cols-3">
                                        @foreach ([
                                            __('Released quantity') => $released->released_qty,
                                            __('Returned in good condition') => $released->returned_good,
                                            __('Returned damaged') => $released->returned_damaged,
                                            __('Outstanding quantity') => $outstanding,
                                            __('Reported missing') => $released->missing_qty,
                                        ] as $label => $count)
                                            <div>
                                                <dt class="text-gray-600">{{ $label }}</dt>
                                                <dd class="mt-1 text-lg font-semibold tabular-nums text-gray-900">{{ $count }}</dd>
                                            </div>
                                        @endforeach
                                    </dl>
                                    <dl class="grid gap-3 text-sm sm:grid-cols-2">
                                        <div><dt class="font-medium text-gray-600">{{ __('Released at (Manila)') }}</dt><dd>{{ $manila($released->released_at, 'd M Y H:i:s') }}</dd></div>
                                        <div><dt class="font-medium text-gray-600">{{ __('Due at (Manila)') }}</dt><dd>{{ $manila($released->loan_due_at) }}</dd></div>
                                        @if ($released->closed_at !== null)
                                            <div><dt class="font-medium text-gray-600">{{ __('Closed at (Manila)') }}</dt><dd>{{ $manila($released->closed_at, 'd M Y H:i:s') }}</dd></div>
                                        @endif
                                    </dl>
                                @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif

            <div class="mt-8 grid items-start gap-8 border-t border-[#d8d8cf] pt-6 lg:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)] lg:gap-10">
                <div class="min-w-0 [overflow-wrap:anywhere]">
                    @include('reservations.history', ['requesterHistory' => true])
                </div>
                <section aria-labelledby="email-delivery" class="min-w-0 [overflow-wrap:anywhere]">
                    <h2 id="email-delivery">{{ __('Email delivery') }}</h2>
                    <ul role="list" class="mt-2 divide-y divide-[#d8d8cf]">
                        @forelse ($notifications as $notification)
                            <li class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 py-3 text-sm">
                                <p class="font-semibold text-gray-900">{{ \App\Services\RoomReservationHistory::requesterLabel($notification->kind) }}</p>
                                <p class="text-stone-600">{{ $deliveryLabels[$notification->delivery_state] ?? __('Delivery status unavailable') }}</p>
                            </li>
                        @empty
                            <li class="py-3 text-sm text-gray-600">{{ __('No emails recorded for this reservation.') }}</li>
                        @endforelse
                    </ul>
                    @if ($notifications->count() === 20)
                        <p class="mt-2 text-sm text-gray-600">{{ __('Showing the 20 most recent emails.') }}</p>
                    @endif
                    @if ($notifications->isNotEmpty())
                        <p class="mt-3 text-xs leading-relaxed text-gray-600">{{ __('Mail service acceptance does not confirm inbox delivery. Local demo mail may be written to the application log.') }}</p>
                    @endif
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
