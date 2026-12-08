<x-app-layout>
    @php
        $manila = static fn (string $timestamp) => \Carbon\CarbonImmutable::parse($timestamp, 'UTC')->setTimezone('Asia/Manila');
        $schedule = [
            __('Pick up') => $manila($preview['starts_at']),
            __('Return by') => $manila($preview['ends_at']),
        ];
        $deadlines = [
            __('Submit by') => $manila($preview['filing_deadline']),
            __('Expires if still pending') => $manila($preview['fixed_expiry']),
        ];
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <header>
                <p class="mb-2 font-semibold text-stone-600">{{ __('Review equipment request') }}</p>
                <h1>{{ $preview['snapshots']['resource_label'] }}</h1>
            </header>

            @if ($failure)
                <div class="availability-alert break-words" role="alert">
                    <ul class="list-disc space-y-1 ps-5">
                        @foreach ($failure as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-2">{{ __('These are the details from your earlier preview. Start a new preview to check availability again.') }}</p>
                </div>
            @endif

            <dl class="mt-6 grid gap-4 border-y border-[#d8d8cf] py-5 sm:grid-cols-2 sm:gap-8">
                <div>
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Quantity requested') }}</dt>
                    <dd class="mt-1 text-xl font-semibold tabular-nums">{{ trans_choice(':count unit|:count units', (int) $preview['input']['requested_qty']) }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Available at preview') }}</dt>
                    <dd class="mt-1 text-xl font-semibold tabular-nums">
                        {{ trans_choice(':count unit|:count units', $preview['available_qty']) }}
                        <span class="inline-block text-sm font-normal text-stone-600">{{ __('for the full loan period') }}</span>
                    </dd>
                </div>
            </dl>

            <section aria-labelledby="schedule-heading" class="pt-5">
                <h2 id="schedule-heading">{{ __('Schedule') }}</h2>
                <p class="mt-1 text-sm text-stone-600">{{ __('All times are in Manila time.') }}</p>
                <dl class="mt-3 grid gap-4 sm:grid-cols-2 sm:gap-8">
                    @foreach ($schedule as $label => $moment)
                        <div>
                            <dt class="text-sm font-semibold text-stone-600">{{ $label }}</dt>
                            <dd class="mt-1 font-medium"><time datetime="{{ $moment->toAtomString() }}">{{ $moment->format('l, j M Y · g:i A') }}</time></dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            <dl class="grid gap-4 py-5 sm:grid-cols-2 sm:gap-8">
                <div class="min-w-0">
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Affiliation') }}</dt>
                    <dd class="mt-1 break-words">{{ $preview['snapshots']['affiliation_name'] }}</dd>
                </div>
                <div class="min-w-0">
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Purpose') }}</dt>
                    <dd class="mt-1 whitespace-pre-wrap break-words">{{ $preview['input']['purpose'] }}</dd>
                </div>
            </dl>

            <section aria-labelledby="deadlines-heading" class="border-y border-[#d8d8cf] py-5">
                <h2 id="deadlines-heading">{{ __('Deadlines') }}</h2>
                <dl class="mt-3 grid gap-4 sm:grid-cols-2 sm:gap-8">
                    @foreach ($deadlines as $label => $moment)
                        <div>
                            <dt class="text-sm font-semibold text-stone-600">{{ $label }}</dt>
                            <dd class="mt-1"><time datetime="{{ $moment->toAtomString() }}">{{ $moment->format('D, j M Y · g:i A') }}</time></dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            <div class="mt-6 flex flex-wrap items-center gap-x-6 gap-y-3">
                @if (! $failure)
                    <p id="submit-help" class="w-full text-sm text-stone-700">{{ __('When you submit, we recheck your eligibility and equipment availability, then hold the requested units while you wait for approval.') }}</p>
                    <form method="post" action="{{ route('equipment-reservations.store') }}">
                        @csrf
                        @foreach ($preview['input'] + $preview['versions'] as $name => $value)
                            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                        @endforeach
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                        <button type="submit" aria-describedby="submit-help" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Submit equipment request') }}</button>
                    </form>
                @endif
                <a class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-2" href="{{ route('equipment-reservations.create', ['resource_id' => $preview['input']['resource_id']]) }}">{{ __('Start a new preview') }}</a>
            </div>
        </div>
    </div>
</x-app-layout>
