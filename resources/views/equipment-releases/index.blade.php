<x-app-layout>
    @php
        $queueRoute = $noShow ? 'staff.equipment-no-shows.index' : 'staff.equipment-releases.index';
        $reviewRoute = $noShow ? 'staff.equipment-no-shows.show' : 'staff.equipment-releases.show';
        $pageTitle = $noShow ? __('Review closed pickup windows') : __('Assigned equipment pickups');
        $columns = 'md:grid-cols-[minmax(0,1.35fr)_minmax(8rem,0.55fr)_minmax(0,1fr)]';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route('dashboard') }}"><span aria-hidden="true">&larr;</span> {{ __('Back to dashboard') }}</a>
            <h1>{{ $pageTitle }}</h1>

            @unless ($noShow)
                <section aria-label="{{ __('Pickup lookup') }}" class="mt-6 overflow-hidden rounded-lg border border-[#d8d8cf] bg-white">
                    <form method="get" action="{{ route('staff.equipment-releases.index') }}" role="search" aria-label="{{ __('Find a pickup') }}" class="p-4 sm:p-5">
                        <label for="reservation-reference" class="block font-semibold">{{ __('Reservation reference') }}</label>
                        <p id="reference-hint" class="mt-1 text-sm text-stone-600">{{ __('Enter the full reference from the request letter to search all assigned pickups.') }}</p>
                        <div class="mt-3 flex flex-col items-start gap-2 sm:flex-row sm:items-center">
                            <input id="reservation-reference" name="reference" type="search" value="{{ $reference }}"
                                   aria-describedby="reference-hint" maxlength="36" autocomplete="off" autocapitalize="none" spellcheck="false" required
                                   class="min-h-11 w-full min-w-0 rounded-md border-stone-400 font-mono text-sm focus:border-indigo-700 focus:ring-indigo-700 sm:max-w-md">
                            <button type="submit" class="availability-button shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Find pickup') }}</button>
                        </div>
                    </form>

                    <form method="post" action="{{ route('staff.equipment-releases.scan') }}" data-equipment-qr-lookup hidden class="border-t border-[#d8d8cf] bg-stone-50 px-4 py-3 sm:px-5">
                        @csrf
                        <input type="hidden" name="lookup_token" value="" autocomplete="off">
                        <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                            <div class="flex flex-wrap gap-2">
                                <button type="button" data-camera-start aria-controls="equipment-qr-preview"
                                        class="min-h-11 rounded-md border border-indigo-300 bg-white px-4 py-2 text-sm font-semibold text-indigo-800 hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700 disabled:opacity-60">{{ __('Start camera') }}</button>
                                <button type="button" data-camera-stop aria-controls="equipment-qr-preview" disabled
                                        class="min-h-11 rounded-md border border-stone-400 bg-white px-4 py-2 text-sm font-semibold hover:bg-stone-100 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700 disabled:hidden">{{ __('Stop camera') }}</button>
                            </div>
                            <p role="status" class="text-sm text-stone-700">{{ __('Scan the QR code on the request letter.') }}</p>
                        </div>
                        <div id="equipment-qr-preview" data-camera-preview class="w-full max-w-sm overflow-hidden rounded-md [&:not(:empty)]:mt-3"></div>
                    </form>
                </section>
            @endunless

            <section aria-label="{{ $pageTitle }}" class="mt-8">
                @unless ($noShow)
                    <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                        <h2>{{ $reference === null ? __('Pickup queue') : ($window === 'due' ? __('Lookup results for pickups due now') : __('Lookup results')) }}</h2>
                        @if ($reference === null)
                            <nav aria-label="{{ __('Pickup window filter') }}" class="flex flex-wrap items-center gap-1">
                                @foreach (['all' => __('All assigned'), 'due' => __('Due now')] as $filter => $label)
                                    <a href="{{ route($queueRoute, $filter === 'due' ? ['window' => 'due'] : []) }}"
                                       @if ($window === $filter) aria-current="page" @endif
                                       class="inline-flex min-h-11 items-center border-b-2 px-3 text-sm font-semibold hover:bg-indigo-50 {{ $window === $filter ? 'border-indigo-700 bg-indigo-50 text-indigo-800' : 'border-transparent text-stone-700' }}">{{ $label }}</a>
                                @endforeach
                            </nav>
                        @else
                            <a href="{{ route($queueRoute) }}" class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4">{{ __('Show all assigned pickups') }}</a>
                        @endif
                    </div>
                @endunless

                @if ($occurrences->isNotEmpty())
                    <div aria-hidden="true" class="mt-3 hidden gap-x-5 border-y border-[#d8d8cf] py-3 text-sm font-semibold text-stone-600 md:grid {{ $columns }}">
                        <span>{{ __('Equipment') }}</span>
                        <span>{{ __('Approved quantity') }}</span>
                        <span>{{ __('Pickup window (Manila time)') }}</span>
                    </div>
                    <ul role="list" class="mt-3 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf] md:mt-0 md:border-t-0">
                        @foreach ($occurrences as $record)
                            @php
                                $pickup = \App\Services\RoomBookingPolicy::utc($record->starts_at)->setTimezone('Asia/Manila');
                                $due = \App\Services\RoomBookingPolicy::utc($record->ends_at);
                                $cutoff = \App\Services\EquipmentBookingPolicy::releaseCutoff($pickup, $due)->setTimezone('Asia/Manila');
                            @endphp
                            <li class="grid min-w-0 gap-y-3 py-4 md:items-start md:gap-x-5 {{ $columns }}">
                                <div class="min-w-0">
                                    <a href="{{ route($reviewRoute, $record->id) }}" aria-describedby="reference-{{ $record->id }} window-{{ $record->id }}"
                                       class="inline-flex min-h-11 max-w-full items-center gap-2 font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900">
                                        <span class="min-w-0 text-lg [overflow-wrap:anywhere]">{{ $record->label }}</span>
                                        <span aria-hidden="true">&rarr;</span>
                                    </a>
                                    <p id="reference-{{ $record->id }}" class="text-sm text-stone-600">
                                        <span>{{ __('Reference') }}</span>
                                        <span class="block font-mono [overflow-wrap:anywhere]">{{ $record->public_reference }}</span>
                                    </p>
                                </div>
                                <p class="md:pt-2">
                                    <span class="block text-sm text-stone-600 md:sr-only">{{ __('Approved quantity') }}</span>
                                    <strong class="font-semibold tabular-nums">{{ $record->requested_qty }}</strong>
                                </p>
                                <div id="window-{{ $record->id }}" class="md:pt-2">
                                    <span class="block text-sm text-stone-600 md:sr-only">{{ __('Pickup window (Manila time)') }}</span>
                                    <time class="block font-semibold" datetime="{{ $pickup->toAtomString() }}">{{ $pickup->format('D, j M Y') }}</time>
                                    <p class="text-sm tabular-nums">
                                        <time datetime="{{ $pickup->toAtomString() }}">{{ $pickup->format('g:i A') }}</time>
                                        {{ __('to') }} <time datetime="{{ $cutoff->toAtomString() }}">{{ $cutoff->format('g:i A') }}</time>
                                    </p>
                                    @if ($now->gte($cutoff))
                                        <span class="mt-2 inline-block rounded-full bg-stone-200 px-2.5 py-1 text-xs font-semibold text-stone-800">{{ __('Pickup window closed') }}</span>
                                    @endif
                                </div>
                            </li>
                        @endforeach
                    </ul>
                    @if ($occurrences->hasPages())
                        <div class="mt-5">{{ $occurrences->links() }}</div>
                    @endif
                @elseif (request()->isMethod('get') && request()->filled('cursor'))
                    <p class="mt-4 border-t border-[#d8d8cf] pt-5">{{ __('No pickups on this page.') }}</p>
                    <a href="{{ route($queueRoute, ['window' => $window === 'due' ? 'due' : null, 'reference' => $reference]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Back to first page') }}</a>
                @else
                    <p class="mt-4 border-t border-[#d8d8cf] py-5 text-stone-700">{{ $reference !== null ? __('No matching assigned pickup.') : __(match ($window) {
                        'closed' => 'No closed pickup windows await review.',
                        'due' => 'No assigned pickups are due now.',
                        default => 'No approved pickups to display for your assigned equipment.',
                    }) }}</p>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
