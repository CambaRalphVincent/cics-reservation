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
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-gray-900">{{ $isEquipment ? __('Equipment request') : __('Room request') }}</h1>
    </x-slot>

    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <a class="text-sm font-semibold text-indigo-700 underline underline-offset-4" href="{{ route('reservations.index') }}">{{ __('My reservations') }}</a>
        @if (session('status'))
            <p role="status" class="mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-900">{{ session('status') }}</p>
        @endif

        <div class="mt-4 grid items-start gap-6 lg:grid-cols-3 lg:grid-rows-[auto_1fr]">
            <div class="min-w-0 space-y-6 lg:col-span-2">
                <section aria-labelledby="request-details" class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm">
                    <div class="border-b border-gray-200 px-5 py-5 sm:px-6">
                        <div @class(['flex flex-wrap gap-x-4 gap-y-2', 'items-center' => $isEquipment, 'items-start justify-between' => ! $isEquipment])>
                            <h2 id="request-details" @class(['min-w-0 break-words text-2xl font-semibold text-gray-900', 'w-full' => $isEquipment])>
                                {{ $snapshots['resource_label'] }}
                                @if ($isEquipment)
                                    <span class="inline-block text-lg font-medium"><span aria-hidden="true">·</span> {{ __(':quantity requested', ['quantity' => $requestedUnits]) }}</span>
                                @endif
                            </h2>
                            <dl class="flex flex-wrap items-center gap-2">
                                <dt @class(['sr-only' => ! $isEquipment, 'text-sm font-medium text-gray-600' => $isEquipment])>{{ __('Reservation status') }}</dt>
                                <dd class="inline-block rounded-full px-3 py-1 text-sm font-semibold {{ $decisionColor }}">{{ $reservationLabel($state) }}</dd>
                            </dl>
                            @if ($isEquipment)
                                <p class="min-w-0 break-words text-sm text-gray-600">{{ $snapshots['affiliation_name'] }}</p>
                            @endif
                        </div>
                        @if ($isEquipment)
                            <h3 id="equipment-schedule" class="mt-4 text-sm font-semibold text-gray-700">{{ __('Schedule (Manila time)') }}</h3>
                            <ul aria-labelledby="equipment-schedule" class="mt-1 divide-y divide-gray-200">
                                @foreach ($occurrences as $occurrence)
                                    <li class="py-2">
                                        @if ($label = $occurrenceLabel($occurrence->state))
                                            <p class="mb-2 text-sm font-semibold">{{ __('Occurrence :number', ['number' => $occurrence->sequence]) }} · {{ $label }}</p>
                                        @endif
                                        <dl class="grid gap-3 sm:grid-cols-2 sm:gap-4">
                                            @foreach ([__('Pick up') => $manilaTime($occurrence->starts_at), __('Return by') => $manilaTime($occurrence->ends_at)] as $handoff => $moment)
                                                <div>
                                                    <dt class="text-sm font-medium text-gray-600">{{ $handoff }}</dt>
                                                    <dd class="mt-1 font-medium text-gray-900"><time datetime="{{ $moment->toAtomString() }}">{{ $moment->format('l, j M Y · g:i A') }}</time></dd>
                                                </div>
                                            @endforeach
                                        </dl>
                                    </li>
                                @endforeach
                            </ul>
                            @if ($state === 'pending')
                                <p class="mt-2 text-sm text-gray-700">{{ __('If your request is still pending at pickup time, your hold on :quantity expires.', ['quantity' => $requestedUnits]) }}</p>
                            @endif
                        @else
                            <ul aria-label="{{ __('Room schedule') }}" class="mt-2 space-y-2 text-base font-medium text-gray-900">
                                @foreach ($occurrences as $occurrence)
                                    @php
                                        $start = $manilaTime($occurrence->starts_at);
                                        $end = $manilaTime($occurrence->ends_at);
                                    @endphp
                                    <li>
                                        @if ($occurrences->count() > 1)<span class="font-semibold">{{ __('Occurrence :number', ['number' => $occurrence->sequence]) }} · </span>@endif
                                        <time datetime="{{ $start->toDateString() }}">{{ $start->format('l, j M Y') }}</time> ·
                                        <span class="inline-block"><time datetime="{{ $start->toAtomString() }}">{{ $start->format('g:i A') }}</time> – <time datetime="{{ $end->toAtomString() }}">{{ $end->format('g:i A') }}</time></span>
                                        <span class="inline-block text-sm font-normal text-gray-600">{{ __('(Manila time)') }}</span>
                                        @if ($label = $occurrenceLabel($occurrence->state))
                                            <span class="text-sm text-gray-600">· {{ $label }}</span>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>
                            <p class="mt-1 break-words text-sm text-gray-600">{{ $snapshots['affiliation_name'] }}</p>
                            @if ($state === 'pending')
                                <p class="mt-3 text-sm text-gray-700">{{ __('If your request is still pending when the booking starts, the room hold expires.') }}</p>
                            @endif
                        @endif
                    </div>
                    <div class="space-y-5 px-5 py-5 sm:px-6">
                        <dl class="grid gap-4 text-sm sm:grid-cols-2">
                            <div>
                                <dt class="font-medium text-gray-600">{{ __('Reference') }}</dt>
                                <dd class="mt-1 break-all font-mono text-gray-900">{{ $reservation->public_reference }}</dd>
                            </div>
                            <div class="sm:col-span-2">
                                <dt class="font-medium text-gray-600">{{ __('Purpose') }}</dt>
                                <dd class="mt-1 whitespace-pre-wrap break-words">{{ $reservation->purpose }}</dd>
                            </div>
                        </dl>
                        <div class="flex flex-wrap items-center gap-4">
                            <a class="rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-800 focus-visible:outline-offset-2" href="{{ route('reservations.letter', ['reservation' => $reservation->id]) }}">{{ __('View printable letter') }}</a>
                            @if ($canCancel)
                                <a class="text-sm font-medium text-indigo-700 underline underline-offset-4" href="{{ route('reservations.cancel-preview', ['reservation' => $reservation->id]) }}">{{ __('Review cancellation') }}</a>
                            @endif
                        </div>
                    </div>
                </section>

                @if ($isEquipment)
                    <section aria-labelledby="equipment-handover" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6">
                        <h2 id="equipment-handover" class="text-lg font-semibold text-gray-900">{{ __('Equipment handover') }}</h2>
                        <div class="divide-y divide-gray-200">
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
                                        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 rounded-lg bg-gray-50 p-4 text-sm sm:grid-cols-3">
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

            </div>
            <section aria-labelledby="email-delivery" class="min-w-0 rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6 lg:row-span-2">
                <h2 id="email-delivery" class="text-lg font-semibold text-gray-900">{{ __('Email delivery') }}</h2>
                <ul class="mt-3 divide-y divide-gray-200">
                    @forelse ($notifications as $notification)
                        <li class="py-3 text-sm">
                            <p class="font-semibold text-gray-900">{{ \App\Services\RoomReservationHistory::requesterLabel($notification->kind) }}</p>
                            <p class="mt-1 text-gray-600">{{ $deliveryLabels[$notification->delivery_state] ?? __('Delivery status unavailable') }}</p>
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
            <div class="min-w-0 rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6 lg:col-span-2">
                @include('reservations.history', ['requesterHistory' => true])
            </div>
        </div>
    </div>
</x-app-layout>
