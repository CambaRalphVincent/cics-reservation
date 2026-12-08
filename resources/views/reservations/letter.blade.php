<x-app-layout>
    <x-slot name="header">
        <h2 class="text-xl font-semibold text-gray-800">{{ $isEquipment ? __('Provisional equipment request letter') : __('Provisional room request letter') }}</h2>
    </x-slot>

    @php
        $manila = static fn (string $time) => \App\Services\RoomBookingPolicy::utc($time)->setTimezone('Asia/Manila');
    @endphp

    <div class="room-letter-page py-6 sm:py-8">
        <div class="room-letter-container mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <div class="print-hidden mb-4 flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                <a class="inline-flex min-h-11 items-center gap-2 font-semibold text-indigo-700 hover:underline focus-visible:outline-offset-2" href="{{ route('reservations.show', ['reservation' => $reservation->id]) }}">
                    <span aria-hidden="true">←</span> {{ __('Back to request') }}
                </a>
                <div class="flex flex-wrap items-center gap-2">
                    @isset ($qrExpectedId)
                        <form method="post" action="{{ route('reservations.letter-qr', $reservation->id) }}">
                            @csrf
                            <input type="hidden" name="expected_qr_id" value="{{ $qrExpectedId }}" />
                            <x-secondary-button type="submit" class="min-h-11" aria-describedby="letter-qr-help">{{ $qrExpectedId === '0' ? __('Add QR code to letter') : __('Replace QR code') }}</x-secondary-button>
                        </form>
                    @endisset
                    <button type="button" onclick="window.print()" class="inline-flex min-h-11 items-center rounded-md bg-indigo-700 px-5 py-2 font-semibold text-white hover:bg-indigo-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Print letter') }}</button>
                </div>
                @isset ($qrExpectedId)
                    <p id="letter-qr-help" class="w-full text-sm text-gray-600 sm:text-right">
                        {{ $qrExpectedId === '0' ? __('The QR code is optional for pickup and return. Staff can also use the printed reference.') : __('Replacing the code stops earlier copies from scanning. Their printed reference still works.') }}
                    </p>
                @endisset
            </div>

            <article @class(['room-letter-card min-w-0 space-y-4 break-words rounded-lg bg-white p-5 text-gray-900 shadow-sm sm:p-6', 'equipment-letter-card' => $isEquipment])>
                <h1 class="text-2xl font-semibold">{{ $isEquipment ? __('CICS Laan — Equipment borrowing request') : __('CICS Laan — Room request') }}</h1>

                <section aria-labelledby="letter-resource" class="border-y border-gray-300 py-3">
                    <h2 id="letter-resource" class="text-xl font-semibold">
                        {{ $snapshots['resource_label'] }}
                        @if ($isEquipment)
                            <span class="inline-block text-base font-medium">· {{ trans_choice(':count unit requested|:count units requested', (int) $reservation->requested_qty) }}</span>
                        @endif
                    </h2>
                    @unless ($isEquipment)
                        <ul aria-label="{{ __('Room schedule') }}" class="mt-1 space-y-1">
                            @foreach ($occurrences as $occurrence)
                                @php
                                    $start = $manila($occurrence->starts_at);
                                    $end = $manila($occurrence->ends_at);
                                @endphp
                                <li>
                                    <time datetime="{{ $start->toDateString() }}">{{ $start->format('l, j M Y') }}</time> ·
                                    <span class="inline-block"><time datetime="{{ $start->toAtomString() }}">{{ $start->format('g:i A') }}</time> – <time datetime="{{ $end->toAtomString() }}">{{ $end->format('g:i A') }}</time></span>
                                    <span class="inline-block">{{ __('(Manila time)') }}</span>
                                </li>
                            @endforeach
                        </ul>
                    @endunless
                    <dl class="mt-2 flex flex-wrap items-baseline gap-x-2 text-sm">
                        <dt>{{ __('Current status') }}</dt>
                        <dd class="font-bold">{{ $state === 'pending' ? __('Pending approval') : __(ucfirst($state)) }}</dd>
                    </dl>
                    @if ($isEquipment)
                        <h3 class="mt-3 font-semibold">{{ __('Schedule (Manila time)') }}</h3>
                        @foreach ($occurrences as $occurrence)
                            <div class="mt-2 break-inside-avoid">
                                @if ($loop->count > 1)
                                    <h4 class="mb-1 font-medium">{{ __('Occurrence :number', ['number' => $occurrence->sequence]) }}</h4>
                                @endif
                                <dl class="equipment-letter-schedule grid gap-x-6 gap-y-2 sm:grid-cols-2">
                                    @foreach ([__('Pick up') => $occurrence->starts_at, __('Return by') => $occurrence->ends_at] as $label => $timestamp)
                                        @php $time = $manila($timestamp); @endphp
                                        <div>
                                            <dt class="text-sm text-gray-600">{{ $label }}</dt>
                                            <dd><time datetime="{{ $time->toAtomString() }}">{{ $time->format('l, j M Y · g:i A') }}</time></dd>
                                        </div>
                                    @endforeach
                                </dl>
                            </div>
                        @endforeach
                    @endif
                </section>

                <div @class(['letter-reference break-inside-avoid', 'grid items-center gap-3 sm:grid-cols-2' => isset($qrImage)])>
                    <p class="min-w-0 text-sm">{{ __('Reference:') }} <span class="break-all font-mono">{{ $reservation->public_reference }}</span></p>
                    @isset ($qrImage)
                        <figure class="equipment-letter-qr flex items-center gap-3">
                            <img class="w-24 shrink-0" src="{{ $qrImage }}" width="128" height="128" alt="{{ __('Equipment pickup and return QR code') }}" />
                            <figcaption class="text-sm">{{ __('Equipment pickup and return') }}<br>
                                {{ __('QR expires :time (Manila).', ['time' => $qrExpiresAt->setTimezone('Asia/Manila')->format('j M Y · g:i A')]) }}
                            </figcaption>
                        </figure>
                    @endisset
                </div>

                <p>{{ $isEquipment ? __('Please review this equipment borrowing request and sign below.') : __('Please review the following room request. Printing this letter does not approve the request.') }}</p>

                <dl class="room-letter-details grid gap-4 sm:grid-cols-2">
                    <div class="min-w-0">
                        <dt class="font-medium">{{ __('Requester') }}</dt>
                        <dd>{{ $snapshots['requester_name'] }}</dd>
                    </div>
                    <div class="min-w-0">
                        <dt class="font-medium">{{ __('Affiliation') }}</dt>
                        <dd>{{ $snapshots['affiliation_name'] }}</dd>
                    </div>
                    <div class="min-w-0 sm:col-span-2">
                        <dt class="font-medium">{{ __('Purpose') }}</dt>
                        <dd class="whitespace-pre-wrap break-words">{{ $reservation->purpose }}</dd>
                    </div>
                </dl>

                <div>
                    @foreach ([
                        [__('Requester signature and date'), $snapshots['requester_name']],
                        [__('Adviser or department head signature and date'), $snapshots['adviser_or_head_name']],
                        [__('Authorized paper reviewer — signature and date'), null],
                    ] as [$label, $name])
                        <div class="letter-signature max-w-sm break-inside-avoid pt-10">
                            <div class="border-t border-gray-800 pt-1">
                                @if ($name !== null)<p class="font-medium">{{ $name }}</p>@endif
                                <p class="text-sm">{{ $label }}</p>
                            </div>
                        </div>
                    @endforeach
                </div>

                <p class="text-sm text-gray-600">{{ __('Provisional demonstration form. Saved names and schedule are preserved from submission; an authorized approver must record the decision separately.') }}</p>
            </article>
        </div>
    </div>

    <style>
        @media print {
            nav, header, .print-hidden { display: none !important; }
            body, body > .min-h-screen { background: white; }
            body > .min-h-screen { min-height: 0; }
            .room-letter-page, .room-letter-container, .room-letter-card { padding: 0; }
            .room-letter-card { box-shadow: none; border-radius: 0; color: black; }
            .room-letter-details { display: block; }
            .room-letter-details > div + div { margin-top: 0.5rem; }
            .room-letter-details dt { break-after: avoid; }
            .equipment-letter-card > :not([hidden]) ~ :not([hidden]) { margin-top: 0.75rem; }
            .equipment-letter-schedule, .letter-reference.grid, .equipment-letter-card .room-letter-details { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .equipment-letter-card .room-letter-details { gap: 0.5rem 1rem; }
            .equipment-letter-card .room-letter-details > div { margin-top: 0; }
            .equipment-letter-card .room-letter-details > div:last-child { grid-column: 1 / -1; }
            .equipment-letter-qr img { width: 30mm; height: 30mm; }
            .equipment-letter-qr figcaption { font-size: 8pt; line-height: 1.2; }
        }
    </style>
</x-app-layout>
