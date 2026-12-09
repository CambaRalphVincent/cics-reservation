<x-app-layout>
    @php
        $routes = $noShow ? 'staff.equipment-no-shows' : 'staff.equipment-releases';
        $reviewUrl = route($routes.'.show', $record->id);
        $opensAt = $noShow ? $cutoff : $pickup;
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route($routes.'.index') }}">
                <span aria-hidden="true">&larr;</span> {{ $noShow ? __('Review closed pickup windows') : __('Assigned equipment pickups') }}
            </a>
            <header>
                <p class="mb-1 text-sm font-semibold text-stone-600">{{ $noShow ? __('Equipment pickup review') : __('Equipment handover') }}</p>
                <h1>{{ $record->label }}</h1>
            </header>
            @if (session('status'))
                <p role="status" class="dashboard-flash mt-4">{{ session('status') }}</p>
            @endif

            <dl class="mt-5 grid grid-cols-2 gap-x-6 gap-y-4 border-y border-[#d8d8cf] py-4 md:grid-cols-[minmax(0,1fr)_minmax(0,0.65fr)_minmax(0,1.35fr)]">
                <div>
                    <dt class="text-sm text-stone-600">{{ __('Borrower at submission') }}</dt>
                    <dd class="mt-1 font-semibold [overflow-wrap:anywhere]">{{ $record->borrower }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-stone-600">{{ __('Approved quantity') }}</dt>
                    <dd class="mt-1 font-semibold tabular-nums">{{ trans_choice(':count unit|:count units', $record->requested_qty) }}</dd>
                </div>
                <div class="col-span-2 min-w-0 md:col-span-1">
                    <dt class="text-sm text-stone-600">{{ __('Reservation reference') }}</dt>
                    <dd class="mt-1 font-mono text-sm [overflow-wrap:anywhere]">{{ $record->public_reference }}</dd>
                </div>
            </dl>

            <div class="mt-6 grid items-start gap-6 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)]">
                <section aria-label="{{ __('Pickup status') }}" class="min-w-0 rounded-lg border border-[#d8d8cf] bg-white p-4 sm:p-6">
                    @if ($record->released_at !== null)
                        @php($releasedAt = \App\Services\RoomBookingPolicy::utc($record->released_at)->setTimezone('Asia/Manila'))
                        <h2>{{ __('Released') }}</h2>
                        <dl class="mt-4 space-y-3">
                            <div><dt class="text-sm text-stone-600">{{ __('Quantity handed over') }}</dt><dd class="font-semibold">{{ trans_choice(':count unit|:count units', $record->released_qty) }}</dd></div>
                            <div><dt class="text-sm text-stone-600">{{ __('Released at (Manila time)') }}</dt><dd><time datetime="{{ $releasedAt->toAtomString() }}">{{ $releasedAt->format('D, j M Y · g:i A') }}</time></dd></div>
                        </dl>
                    @elseif ($record->no_show_at !== null)
                        @php($recordedAt = \App\Services\RoomBookingPolicy::utc($record->no_show_at)->setTimezone('Asia/Manila'))
                        <h2>{{ __('Uncollected') }}</h2>
                        <dl class="mt-4 space-y-3">
                            <div><dt class="text-sm text-stone-600">{{ __('Recorded at (Manila time)') }}</dt><dd><time datetime="{{ $recordedAt->toAtomString() }}">{{ $recordedAt->format('D, j M Y · g:i:s A') }}</time></dd></div>
                            <div><dt class="text-sm text-stone-600">{{ __('Reason') }}</dt><dd class="whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $record->no_show_reason }}</dd></div>
                        </dl>
                    @elseif (! $problems)
                        @if ($now->lt($opensAt))
                            <h2>{{ $noShow ? __('Awaiting pickup cutoff') : __('Awaiting pickup') }}</h2>
                            <p class="mt-3">{{ $noShow ? __('The pickup window closes on') : __('The pickup window opens on') }}
                                <time class="font-semibold" datetime="{{ $opensAt->toAtomString() }}">{{ $opensAt->format('D, j M Y \a\t g:i A') }}</time> {{ __('(Manila time).') }}</p>
                            <a href="{{ $reviewUrl }}" class="mt-2 inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4">{{ __('Refresh pickup status') }}</a>
                        @elseif (! $noShow && $now->gte($cutoff))
                            <h2>{{ __('Pickup window closed') }}</h2>
                            <p class="mt-3">{{ __('The deadline to hand over this equipment has passed.') }}</p>
                        @else
                            <h2>{{ $noShow ? __('Review missed pickup') : __('Pickup window open') }}</h2>
                            <form method="post" action="{{ route($routes.'.store', $record->id) }}" class="mt-4 space-y-4">
                                @csrf
                                @foreach ($form as $name => $value)
                                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                                @endforeach
                                @if ($noShow)
                                    <div>
                                        <label for="no-show-reason" class="font-semibold">{{ __('Reason the pickup was uncollected') }}</label>
                                        <p id="reason-hint" class="mt-1 text-sm text-stone-600">{{ __('The borrower can read this reason. Up to 1,000 characters.') }}</p>
                                        <textarea id="no-show-reason" name="reason" rows="3" required maxlength="1000" aria-describedby="reason-hint"
                                                  class="mt-2 block w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700"></textarea>
                                    </div>
                                @else
                                    <label class="flex min-h-11 cursor-pointer items-start gap-3">
                                        <input type="checkbox" name="confirm_release" value="1" required
                                               class="mt-1 rounded border-stone-500 text-indigo-700 focus:ring-indigo-700">
                                        <span>{{ __('I confirm handover of the full approved quantity (:quantity) to this borrower.', ['quantity' => $record->requested_qty]) }}</span>
                                    </label>
                                @endif
                                <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">
                                    {{ $noShow ? __('Record as uncollected') : __('Record full handover') }}
                                </button>
                            </form>
                        @endif
                    @endif
                    @if ($problems)
                        <div role="alert" class="border-s-[3px] border-amber-700 ps-4 [overflow-wrap:anywhere]">
                            <h2>{{ __('Review required') }}</h2>
                            <ul class="mt-2 list-disc space-y-1 ps-5">
                                @foreach ($problems as $problem)<li>{{ $problem }}</li>@endforeach
                            </ul>
                        </div>
                        <a href="{{ $reviewUrl }}" class="mt-2 inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4">
                            {{ $noShow ? __('Review current pickup details') : __('Review current handover details') }}
                        </a>
                    @endif
                </section>

                <section aria-labelledby="schedule-heading" class="min-w-0 px-1 py-2 sm:px-4 md:py-4">
                    <h2 id="schedule-heading">{{ __('Schedule') }} <span class="whitespace-nowrap font-sans text-sm font-normal tracking-normal text-stone-600">{{ __('Manila time') }}</span></h2>
                    <dl class="mt-4 space-y-4">
                        <div>
                            <dt class="text-sm text-stone-600">{{ __('Pickup window') }}</dt>
                            <dd class="mt-1 font-semibold tabular-nums">
                                <time datetime="{{ $pickup->toAtomString() }}">{{ $pickup->format('D, j M Y · g:i A') }}</time>
                                {{ __('to') }} <time datetime="{{ $cutoff->toAtomString() }}">{{ $cutoff->format('g:i A') }}</time>
                            </dd>
                        </div>
                        <div>
                            <dt class="text-sm text-stone-600">{{ __('Return due') }}</dt>
                            <dd class="mt-1 font-semibold tabular-nums"><time datetime="{{ $due->toAtomString() }}">{{ $due->format('D, j M Y · g:i A') }}</time></dd>
                        </div>
                    </dl>
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
