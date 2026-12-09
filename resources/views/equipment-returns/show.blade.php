<x-app-layout>
    @php
        $remaining = $preview['outstanding_before'] ?? ($record->released_qty - $record->returned_good - $record->returned_damaged);
        $reportedMissing = $preview['missing_before'] ?? $record->missing_qty;
        $ordinaryQuantity = $remaining - $reportedMissing;
        $canEnterReturn = $record->closed_at === null && $ordinaryQuantity > 0;
        $due = \App\Services\RoomBookingPolicy::utc($record->due_at)->setTimezone('Asia/Manila');
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route('staff.equipment-returns.index') }}">
                <span aria-hidden="true">&larr;</span> {{ __('Assigned equipment returns') }}
            </a>
            <header>
                <p class="mb-1 text-sm font-semibold text-stone-600">{{ isset($preview) ? __('Review equipment return') : __('Equipment return') }}</p>
                <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                    <h1 class="min-w-0">{{ $record->label }}</h1>
                    <span class="rounded-full bg-stone-200 px-3 py-1 text-sm font-semibold text-stone-800">
                        <span class="sr-only">{{ __('Loan status') }}</span>
                        {{ $record->closed_at === null ? __('Open loan') : __('Closed loan') }}
                    </span>
                </div>
            </header>
            @if (session('status'))
                <p role="status" class="dashboard-flash mt-4">{{ session('status') }}</p>
            @endif

            <dl class="mt-5 grid gap-x-6 gap-y-3 border-y border-[#d8d8cf] py-4 sm:grid-cols-2 lg:grid-cols-[minmax(0,0.9fr)_minmax(0,1.2fr)_minmax(0,0.95fr)]">
                <div>
                    <dt class="text-sm text-stone-600">{{ __('Borrower at submission') }}</dt>
                    <dd class="mt-1 font-semibold [overflow-wrap:anywhere]">{{ $record->borrower }}</dd>
                </div>
                <div class="min-w-0">
                    <dt class="text-sm text-stone-600">{{ __('Reservation reference') }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dt>
                    <dd class="mt-1 font-mono text-sm [overflow-wrap:anywhere]">{{ $record->public_reference }}</dd>
                </div>
                <div>
                    <dt class="text-sm text-stone-600">{{ __('Due back (Manila time)') }}</dt>
                    <dd class="mt-1 font-semibold tabular-nums"><time datetime="{{ $due->toAtomString() }}">{{ $due->format('D, j M Y · g:i A') }}</time></dd>
                </div>
            </dl>

            <div class="mt-6 grid items-start gap-6 md:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)] lg:gap-10">
                <section aria-labelledby="outstanding-heading" class="min-w-0 pt-1">
                    <h2 id="outstanding-heading">{{ __('Outstanding quantity') }}</h2>
                    <p class="mt-3 flex flex-wrap items-baseline gap-x-2">
                        <strong class="text-5xl font-semibold tabular-nums text-indigo-700">{{ $remaining }}</strong>
                        <span class="text-stone-600">{{ __('of :count released', ['count' => $record->released_qty]) }}</span>
                    </p>
                    @if (! isset($preview) || $reportedMissing > 0)
                        <dl class="mt-5 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf]">
                            @unless (isset($preview))
                                <div class="flex items-baseline justify-between gap-3 py-2">
                                    <dt>{{ __('Returned in good condition') }}</dt><dd class="font-semibold tabular-nums">{{ $record->returned_good }}</dd>
                                </div>
                                <div class="flex items-baseline justify-between gap-3 py-2">
                                    <dt>{{ __('Returned damaged') }}</dt><dd class="font-semibold tabular-nums">{{ $record->returned_damaged }}</dd>
                                </div>
                            @endunless
                            @if ($reportedMissing > 0)
                                <div class="flex items-baseline justify-between gap-3 py-2">
                                    <dt>{{ __('Reported missing') }}</dt><dd class="font-semibold tabular-nums">{{ $reportedMissing }}</dd>
                                </div>
                            @endif
                        </dl>
                    @endif
                </section>

                <section aria-labelledby="return-action" class="min-w-0 rounded-lg border border-[#d8d8cf] bg-white p-4 sm:p-6">
                    <h2 id="return-action">{{ isset($preview) ? __('Review receipt') : ($canEnterReturn ? __('This receipt') : __('Return status')) }}</h2>
                    @if (! empty($problems))
                        <ul role="alert" class="mt-4 list-disc space-y-1 border-s-[3px] border-red-700 bg-red-50 py-3 ps-8 pe-3 text-sm text-red-900 [overflow-wrap:anywhere]">
                            @foreach ($problems as $problem)<li>{{ $problem }}</li>@endforeach
                        </ul>
                    @endif

                    @if (isset($preview))
                        <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3">
                            <div class="col-span-2 border-s-[3px] border-indigo-700 bg-indigo-50 px-4 py-3">
                                <dt class="text-sm font-semibold text-indigo-900">{{ __('Outstanding after this return') }}</dt>
                                <dd class="mt-1 text-3xl font-semibold tabular-nums">{{ $preview['outstanding_after'] }}</dd>
                            </div>
                            <div><dt class="text-sm text-stone-600">{{ __('Received in good condition') }}</dt><dd class="font-semibold tabular-nums">{{ $preview['good_qty'] }}</dd></div>
                            <div><dt class="text-sm text-stone-600">{{ __('Received damaged') }}</dt><dd class="font-semibold tabular-nums">{{ $preview['damaged_qty'] }}</dd></div>
                            <div class="col-span-2"><dt class="text-sm text-stone-600">{{ __('Condition notes') }}</dt><dd class="mt-1 whitespace-pre-wrap [overflow-wrap:anywhere]">{{ $preview['input']['condition_notes'] }}</dd></div>
                        </dl>
                        <form method="post" action="{{ route('staff.equipment-returns.store', $record->id) }}" class="mt-4 space-y-3 border-t border-[#d8d8cf] pt-4">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                            <label class="flex min-h-11 cursor-pointer items-start gap-3">
                                <input type="checkbox" name="confirm_return" value="1" required class="mt-1 rounded border-stone-500 text-indigo-700 focus:ring-indigo-700">
                                <span>{{ __('I confirm the quantities and condition of the units received.') }}</span>
                            </label>
                            <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                                <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Record equipment return') }}</button>
                                <a class="inline-flex min-h-11 items-center text-sm font-semibold text-indigo-700 underline underline-offset-4" href="{{ route('staff.equipment-returns.show', $record->id) }}">{{ __('Enter different quantities') }}</a>
                            </div>
                        </form>
                    @elseif ($canEnterReturn)
                        <form method="post" action="{{ route('staff.equipment-returns.preview', $record->id) }}" class="mt-4 space-y-4">
                            @csrf
                            <fieldset class="min-w-0" aria-describedby="quantity-hint">
                                <legend class="font-semibold">{{ __('Units received') }}</legend>
                                <p id="quantity-hint" class="mt-1 text-sm text-stone-600">
                                    {{ trans_choice('Enter 1 unit in total.|Enter between 1 and :count units in total.', $ordinaryQuantity) }}
                                    @if ($reportedMissing > 0) {{ __('Use recovery for units reported missing.') }} @endif
                                </p>
                                <div class="mt-3 grid grid-cols-2 gap-3">
                                    <div>
                                        <label for="return-good" class="text-sm font-semibold">{{ __('Good condition') }}</label>
                                        <input id="return-good" name="good_qty" type="number" min="0" max="{{ $ordinaryQuantity }}" step="1" required value="{{ $draft['good_qty'] ?? 0 }}"
                                               class="mt-1 block min-h-11 w-full rounded-md border-stone-400 tabular-nums focus:border-indigo-700 focus:ring-indigo-700">
                                    </div>
                                    <div>
                                        <label for="return-damaged" class="text-sm font-semibold">{{ __('Damaged') }}</label>
                                        <input id="return-damaged" name="damaged_qty" type="number" min="0" max="{{ $ordinaryQuantity }}" step="1" required value="{{ $draft['damaged_qty'] ?? 0 }}"
                                               class="mt-1 block min-h-11 w-full rounded-md border-stone-400 tabular-nums focus:border-indigo-700 focus:ring-indigo-700">
                                    </div>
                                </div>
                            </fieldset>
                            <div>
                                <label for="condition-notes" class="font-semibold">{{ __('Condition notes') }}</label>
                                <p id="notes-hint" class="mt-1 text-sm text-stone-600">{{ __('Describe the units you received. Up to 1,000 characters.') }}</p>
                                <textarea id="condition-notes" name="condition_notes" rows="3" maxlength="1000" required aria-describedby="notes-hint"
                                          class="mt-2 block w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">{{ $draft['condition_notes'] ?? '' }}</textarea>
                            </div>
                            <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Preview return') }}</button>
                        </form>
                    @elseif ($record->closed_at !== null)
                        <p class="mt-3">{{ __('This loan is closed.') }}</p>
                    @elseif ($remaining > 0 && $reportedMissing > 0)
                        <p class="mt-3">{{ __('All outstanding units are reported missing. Record each physical return against its missing issue.') }}</p>
                    @elseif ($remaining === 0)
                        <p class="mt-3">{{ __('All released units have been received. The loan is open.') }}</p>
                    @endif

                    @if (! isset($preview) && ($record->canReviewRecovery || $record->canReviewDamage || $record->canReviewClosure))
                        <div class="mt-4 flex flex-wrap gap-x-4 border-t border-[#d8d8cf] pt-2 text-sm font-semibold text-indigo-700">
                            @if ($record->canReviewRecovery)
                                <a class="inline-flex min-h-11 items-center underline underline-offset-4" href="{{ route('staff.equipment-recoveries.show', $record->id) }}">{{ __('Recover missing equipment') }}</a>
                            @endif
                            @if ($record->canReviewDamage)
                                <a class="inline-flex min-h-11 items-center underline underline-offset-4" href="{{ route('staff.equipment-repairs.show', $record->id) }}">{{ __('Review damaged equipment') }}</a>
                            @endif
                            @if ($record->canReviewClosure)
                                <a class="inline-flex min-h-11 items-center underline underline-offset-4" href="{{ route('staff.equipment-closures.show', $record->id) }}">{{ __('Review loan closure') }}</a>
                            @endif
                        </div>
                    @endif
                </section>
            </div>
        </div>
    </div>
</x-app-layout>
