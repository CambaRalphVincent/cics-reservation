<x-app-layout>
    @php
        $manila = static fn (string $time) => \App\Services\RoomBookingPolicy::utc($time)->setTimezone('Asia/Manila');
        $requestUrl = route('reservations.show', ['reservation' => $reservation->id]);
        $statusLabel = $state === 'pending' ? __('Pending approval') : __(ucfirst($state));
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <h1>{{ __('Review cancellation') }}</h1>

            <section aria-labelledby="cancel-resource" class="mt-6 border-y border-[#d8d8cf] py-5">
                <h2 id="cancel-resource">
                    {{ $snapshots['resource_label'] }}
                    @if ($isEquipment)
                        <span class="inline-block font-sans text-lg font-medium"><span aria-hidden="true">·</span> {{ trans_choice(':count unit|:count units', (int) $reservation->requested_qty) }}</span>
                    @endif
                </h2>
                <p class="mt-2 text-sm font-semibold text-stone-700"><span class="sr-only">{{ __('Reservation status') }} </span>{{ $statusLabel }}</p>

                <h3 class="mt-5 font-semibold">{{ __('Schedule (Manila time)') }}</h3>
                @foreach ($occurrences as $occurrence)
                    @php
                        $start = $manila($occurrence->starts_at);
                        $end = $manila($occurrence->ends_at);
                    @endphp
                    <div class="mt-2">
                        @if ($loop->count > 1)
                            <p class="mb-1 text-sm font-semibold">{{ __('Occurrence :number', ['number' => $occurrence->sequence]) }}</p>
                        @endif
                        @if ($isEquipment)
                            <dl class="grid gap-x-6 gap-y-2 sm:grid-cols-2">
                                @foreach ([__('Pick up') => $start, __('Return by') => $end] as $label => $moment)
                                    <div>
                                        <dt class="text-sm text-stone-600">{{ $label }}</dt>
                                        <dd><time datetime="{{ $moment->toAtomString() }}">{{ $moment->format('D, j M Y · g:i A') }}</time></dd>
                                    </div>
                                @endforeach
                            </dl>
                        @else
                            <p><time datetime="{{ $start->toAtomString() }}">{{ $start->format('D, j M Y · g:i A') }}</time> – <time datetime="{{ $end->toAtomString() }}">{{ $end->format($start->isSameDay($end) ? 'g:i A' : 'D, j M Y · g:i A') }}</time></p>
                        @endif
                    </div>
                @endforeach

                <dl class="mt-4 text-sm">
                    <dt class="font-semibold text-stone-600">{{ __('Request reference') }}</dt>
                    <dd class="mt-1 break-all font-mono">{{ $reservation->public_reference }}</dd>
                </dl>
            </section>

            @if ($failure || $requiresFreshReview || ! $canCancel)
                <div id="cancellation-notice" role="alert" class="availability-alert space-y-2 break-words">
                    @if ($failure)
                        <ul class="list-disc space-y-1 ps-5">
                            @foreach ($failure as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if (! $canCancel)
                        <p>{{ __('This request is not currently eligible for cancellation.') }}</p>
                    @elseif ($requiresFreshReview)
                        <p>{{ __('Start a fresh review before confirming. You’ll need to enter the reason again.') }}</p>
                        <a class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-2" href="{{ route('reservations.cancel-preview', ['reservation' => $reservation->id, 'fresh' => 1]) }}">{{ __('Reload current details') }}</a>
                    @endif
                </div>
            @endif

            @if ($canCancel)
                <form method="post" action="{{ route('reservations.cancel', ['reservation' => $reservation->id]) }}" class="mt-6 space-y-4">
                    @csrf
                    <input type="hidden" name="expected_version" value="{{ $expectedVersion }}">
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                    <p id="cancel-effect" class="max-w-prose text-stone-700">
                        @if ($isEquipment)
                            {{ trans_choice('Cancelling releases the hold on this unit for this borrowing period.|Cancelling releases the hold on these :count units for this borrowing period.', (int) $reservation->requested_qty) }}
                        @else
                            {{ __('Cancelling releases the room for this time slot.') }}
                        @endif
                        {{ __('You can still see the cancellation in My reservations.') }}
                    </p>
                    <div>
                        <label for="reason" class="block font-semibold">{{ __('Cancellation reason') }} <span class="text-sm font-normal text-stone-600">{{ __('(required)') }}</span></label>
                        <textarea id="reason" name="reason" rows="3" maxlength="1000" required @readonly($requiresFreshReview)
                                  @if ($failure) aria-describedby="cancellation-notice" @endif
                                  class="mt-2 block w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 read-only:bg-stone-100">{{ $reason }}</textarea>
                    </div>
                    <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                        <a class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-2" href="{{ $requestUrl }}">{{ __('Keep request') }}</a>
                        <button type="submit" @disabled($requiresFreshReview) aria-describedby="cancel-effect"
                                class="inline-flex min-h-11 items-center rounded-md bg-red-700 px-4 py-2 font-semibold text-white hover:bg-red-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-red-700 disabled:cursor-not-allowed disabled:bg-stone-500">{{ __('Confirm cancellation') }}</button>
                    </div>
                </form>
            @else
                <a class="availability-back mt-4 font-semibold" href="{{ $requestUrl }}"><span aria-hidden="true">←</span> {{ __('Back to request') }}</a>
            @endif
        </div>
    </div>
</x-app-layout>
