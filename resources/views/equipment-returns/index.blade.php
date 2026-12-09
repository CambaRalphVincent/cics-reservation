<x-app-layout>
    @php
        $columns = 'md:grid-cols-[minmax(0,1.35fr)_minmax(8rem,0.55fr)_minmax(0,1fr)]';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route('dashboard') }}"><span aria-hidden="true">&larr;</span> {{ __('Back to dashboard') }}</a>
            <h1>{{ __('Assigned equipment returns') }}</h1>

            <section aria-label="{{ __('Return lookup') }}" class="mt-6 overflow-hidden rounded-lg border border-[#d8d8cf] bg-white">
                <form method="get" action="{{ route('staff.equipment-returns.index') }}" role="search" aria-label="{{ __('Find a return') }}" class="p-4 sm:p-5">
                    <label for="reservation-reference" class="block font-semibold">{{ __('Reservation reference') }}</label>
                    <p id="reference-hint" class="mt-1 text-sm text-stone-600">{{ __('Enter the full reference from the request letter to find an outstanding return.') }}</p>
                    <div class="mt-3 flex flex-col items-start gap-2 sm:flex-row sm:items-center">
                        <input id="reservation-reference" name="reference" type="search" value="{{ $reference }}"
                               aria-describedby="reference-hint" maxlength="36" autocomplete="off" autocapitalize="none" spellcheck="false" required
                               class="min-h-11 w-full min-w-0 rounded-md border-stone-400 font-mono text-sm focus:border-indigo-700 focus:ring-indigo-700 sm:max-w-md">
                        <button type="submit" class="availability-button shrink-0 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Find return') }}</button>
                    </div>
                </form>

                <form method="post" action="{{ route('staff.equipment-returns.scan') }}" data-equipment-qr-lookup hidden class="border-t border-[#d8d8cf] bg-stone-50 px-4 py-3 sm:px-5">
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

            <section aria-labelledby="return-queue" class="mt-8">
                <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
                    <h2 id="return-queue">{{ $reference === null ? __('Outstanding returns') : __('Lookup results') }}</h2>
                    @if ($reference !== null)
                        <a href="{{ route('staff.equipment-returns.index') }}" class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4">{{ __('Show all assigned returns') }}</a>
                    @endif
                </div>

                @if ($records->isNotEmpty())
                    <div aria-hidden="true" class="mt-3 hidden gap-x-5 border-y border-[#d8d8cf] py-3 text-sm font-semibold text-stone-600 md:grid {{ $columns }}">
                        <span>{{ __('Equipment') }}</span>
                        <span>{{ __('Units outstanding') }}</span>
                        <span>{{ __('Due back (Manila time)') }}</span>
                    </div>
                    <ul role="list" class="mt-3 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf] md:mt-0 md:border-t-0">
                        @foreach ($records as $record)
                            @php
                                $outstanding = $record->released_qty - $record->returned_good - $record->returned_damaged;
                                $due = \App\Services\RoomBookingPolicy::utc($record->due_at)->setTimezone('Asia/Manila');
                            @endphp
                            <li class="grid min-w-0 gap-y-3 py-4 md:items-start md:gap-x-5 {{ $columns }}">
                                <div class="min-w-0">
                                    <a href="{{ route('staff.equipment-returns.show', $record->id) }}" aria-describedby="return-reference-{{ $record->id }}"
                                       class="inline-flex min-h-11 max-w-full items-center gap-2 font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900">
                                        <span class="min-w-0 text-lg [overflow-wrap:anywhere]">{{ $record->label }}</span>
                                        <span aria-hidden="true">&rarr;</span>
                                    </a>
                                    <p id="return-reference-{{ $record->id }}" class="text-sm text-stone-600">
                                        {{ __('Occurrence :number', ['number' => $record->sequence]) }} &middot; {{ __('Reference') }}
                                        <span class="block font-mono [overflow-wrap:anywhere]">{{ $record->public_reference }}</span>
                                    </p>
                                </div>
                                <p class="md:pt-2">
                                    <span class="block text-sm text-stone-600 md:sr-only">{{ __('Units outstanding') }}</span>
                                    <strong class="font-semibold tabular-nums">{{ __(':outstanding of :released', ['outstanding' => $outstanding, 'released' => $record->released_qty]) }}</strong>
                                </p>
                                <p class="md:pt-2">
                                    <span class="block text-sm text-stone-600 md:sr-only">{{ __('Due back (Manila time)') }}</span>
                                    <time datetime="{{ $due->toAtomString() }}" class="tabular-nums">
                                        <span class="block font-semibold">{{ $due->format('D, j M Y') }}</span>
                                        <span class="text-sm">{{ $due->format('g:i A') }}</span>
                                    </time>
                                </p>
                            </li>
                        @endforeach
                    </ul>
                    @if ($records->hasPages())
                        <div class="mt-5">{{ $records->links() }}</div>
                    @endif
                @else
                    <div class="mt-4 border-y border-[#d8d8cf] py-5">
                        @if (request()->isMethod('get') && request()->filled('cursor'))
                            <p class="font-semibold">{{ __('No returns on this page.') }}</p>
                            <a href="{{ route('staff.equipment-returns.index', ['reference' => $reference]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Back to first page') }}</a>
                        @elseif ($reference !== null)
                            <p class="font-semibold">{{ __('No matching outstanding return.') }}</p>
                            <p class="mt-1 text-sm text-stone-600">{{ __('Check the reference on the request letter or scan its QR code again.') }}</p>
                        @else
                            <p class="font-semibold">{{ __('No outstanding equipment returns for your assigned pools.') }}</p>
                            <p class="mt-1 text-sm text-stone-600">{{ __('After pickup, this queue shows how many units are still due for each loan.') }}</p>
                        @endif
                    </div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
