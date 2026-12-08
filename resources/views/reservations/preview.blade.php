<x-app-layout>
    @php
        $manila = static fn (string $timestamp) => \Carbon\CarbonImmutable::parse($timestamp, 'UTC')->setTimezone('Asia/Manila');
        $start = $manila($preview['starts_at']);
        $end = $manila($preview['ends_at']);
        $deadlines = [
            __('Submit by') => $manila($preview['filing_deadline']),
            __('Expires if still pending') => $manila($preview['fixed_expiry']),
        ];
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <header>
                <p class="mb-2 font-semibold text-stone-600">{{ __('Review room request') }}</p>
                <h1>{{ $preview['snapshots']['resource_label'] }}</h1>
                <p class="mt-3 text-lg font-medium">
                    <time datetime="{{ $start->toDateString() }}">{{ $start->format('l, j M Y') }}</time>
                    <span aria-hidden="true">·</span>
                    <span class="inline-block"><time datetime="{{ $start->toAtomString() }}">{{ $start->format('g:i A') }}</time> – <time datetime="{{ $end->toAtomString() }}">{{ $end->format('g:i A') }}</time></span>
                    <span class="inline-block text-base text-stone-600">{{ __('(Manila time)') }}</span>
                </p>
            </header>

            @if ($failure)
                <div class="availability-alert break-words" role="alert">
                    <ul class="list-disc space-y-1 ps-5">
                        @foreach ($failure as $message)
                            <li>{{ $message }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-2">{{ __('This page retains your earlier review. Start a new preview to review changed information.') }}</p>
                </div>
            @endif

            <dl class="mt-7 grid gap-5 border-t border-[#d8d8cf] py-5 sm:grid-cols-2 sm:gap-8">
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
                <h2 id="deadlines-heading">{{ __('Deadlines') }} <span class="inline-block font-sans text-sm font-normal tracking-normal text-stone-600">{{ __('(Manila time)') }}</span></h2>
                <dl class="mt-3 grid gap-4 sm:grid-cols-2 sm:gap-8">
                    @foreach ($deadlines as $label => $moment)
                        <div>
                            <dt class="text-sm font-semibold text-stone-600">{{ $label }}</dt>
                            <dd class="mt-1"><time datetime="{{ $moment->toAtomString() }}">{{ $moment->format('D, j M Y · g:i A') }}</time></dd>
                        </div>
                    @endforeach
                </dl>
            </section>

            <form method="post" action="{{ route('reservations.store') }}" class="mt-6">
                @csrf
                @foreach ($preview['input'] as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                @foreach ($preview['versions'] as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                <p id="submit-help" class="text-sm text-stone-700">{{ __('Submitting places a temporary hold on the room while your request awaits approval.') }}</p>
                <div class="mt-3 flex flex-wrap items-center gap-x-6 gap-y-2">
                    <button type="submit" aria-describedby="submit-help" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Submit room request') }}</button>
                    <a class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-2" href="{{ route('reservations.create', ['resource_id' => $preview['input']['resource_id']]) }}">{{ __('Start a new preview') }}</a>
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
