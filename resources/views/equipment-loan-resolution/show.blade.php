<x-app-layout>
    @php
        $routes = $repair ? 'staff.equipment-repairs.' : 'staff.equipment-closures.';
        $received = $record->returned_good + $record->returned_damaged;
        $remaining = $record->released_qty - $received;
        $primaryButton = 'availability-button justify-center focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700';
        $textLink = 'inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route($routes.'index') }}">
                <span aria-hidden="true">&larr;</span> {{ $repair ? __('Resolve damaged equipment') : __('Equipment loan closures') }}
            </a>

            <header>
                <p class="mb-1 text-sm font-semibold text-stone-600">{{ $repair ? __('Equipment damage resolution') : __('Equipment loan closure') }}</p>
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

            <dl class="mt-5 grid gap-x-6 gap-y-3 border-y border-[#d8d8cf] py-4 sm:grid-cols-2">
                <div class="min-w-0">
                    <dt class="text-sm text-stone-600">{{ __('Borrower at submission') }}</dt>
                    <dd class="mt-1 font-semibold [overflow-wrap:anywhere]">{{ $record->borrower }}</dd>
                </div>
                <div class="min-w-0">
                    <dt class="text-sm text-stone-600">{{ __('Reservation reference') }} &middot; {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dt>
                    <dd class="mt-1 font-mono text-sm [overflow-wrap:anywhere]">{{ $record->public_reference }}</dd>
                </div>
            </dl>

            <div class="mt-6 grid items-start gap-6 md:grid-cols-[minmax(0,.9fr)_minmax(0,1.1fr)] lg:gap-10">
                <section aria-labelledby="received-heading" class="min-w-0 pt-1">
                    <h2 id="received-heading">{{ __('Units received') }}</h2>
                    <p class="mt-3 flex flex-wrap items-baseline gap-x-2">
                        <strong class="text-5xl font-semibold tabular-nums text-indigo-700">{{ $received }}</strong>
                        <span class="text-stone-600">{{ __('of :count released', ['count' => $record->released_qty]) }}</span>
                    </p>
                    <dl class="mt-5 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf]">
                        <div class="flex items-baseline justify-between gap-3 py-2.5">
                            <dt>{{ __('Outstanding quantity') }}</dt>
                            <dd class="font-semibold tabular-nums">{{ $remaining }}</dd>
                        </div>
                        <div class="flex items-baseline justify-between gap-3 py-2.5">
                            <dt>{{ __('Unresolved condition issues') }}</dt>
                            <dd class="font-semibold tabular-nums">{{ $openCount }}</dd>
                        </div>
                    </dl>
                </section>

                <div class="min-w-0 space-y-4 rounded-lg border border-[#d8d8cf] bg-white p-4 sm:p-6">
                    @if (! empty($problems))
                        <ul role="alert" class="list-disc space-y-1 border-s-[3px] border-red-700 bg-red-50 py-3 ps-8 pe-3 text-sm text-red-900 [overflow-wrap:anywhere]">
                            @foreach ($problems as $problem)<li>{{ $problem }}</li>@endforeach
                        </ul>
                    @endif

                    @if (isset($preview))
                        <section aria-labelledby="review-heading" class="space-y-4">
                            <h2 id="review-heading">{{ $repair ? __('Review damage resolution') : __('Confirm loan closure') }}</h2>
                            @if ($repair)
                                <dl class="space-y-3">
                                    <div><dt class="font-medium">{{ __('Damage issue') }}</dt><dd>#{{ $preview['issue_id'] }}</dd></div>
                                    <div><dt class="font-medium">{{ __('Work completed') }}</dt><dd>{{ $preview['action'] === 'inspection' ? __('Inspection') : __('Repair') }}</dd></div>
                                    <div><dt class="font-medium">{{ __('Units restored to usable stock') }}</dt><dd>{{ $preview['restored_qty'] }}</dd></div>
                                    <div><dt class="font-medium">{{ __('Units still unresolved for this issue') }}</dt><dd>{{ $preview['remaining_issue_qty'] }}</dd></div>
                                    <div><dt class="font-medium">{{ __('Pool units still unavailable after recording') }}</dt><dd>{{ $preview['unavailable_after'] }}</dd></div>
                                    <div><dt class="font-medium">{{ __('Reason') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['reason'] }}</dd></div>
                                    <div><dt class="font-medium">{{ __('Evidence reference') }}</dt><dd class="break-words">{{ $preview['evidence_ref'] }}</dd></div>
                                </dl>
                            @else
                                <p class="text-stone-700">{{ __('Confirming closes this loan and queues a closure email for the borrower.') }}</p>
                            @endif
                            <form method="post" action="{{ route($routes.'store', $record->id) }}" class="space-y-4">
                                @csrf
                                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                                <label class="flex min-h-11 cursor-pointer items-start gap-3 rounded-md border border-stone-300 bg-stone-50 p-3 leading-6">
                                    <input class="mt-1 rounded border-stone-500 text-indigo-700 focus:ring-indigo-700" type="checkbox" name="{{ $repair ? 'confirm_repair' : 'confirm_closure' }}" value="1" required>
                                    <span>{{ $repair ? __('I confirm the listed units were verified fit for use.') : __('I confirm that every unit has been received and every condition issue has been resolved.') }}</span>
                                </label>
                                <div class="flex flex-wrap items-center gap-4">
                                    <button type="submit" class="{{ $primaryButton }}">{{ $repair ? __('Record damage resolution') : __('Close equipment loan') }}</button>
                                    <a class="{{ $textLink }}" href="{{ route($routes.'show', $record->id) }}">{{ __('Back to review') }}</a>
                                </div>
                            </form>
                        </section>
                    @elseif ($record->closed_at !== null)
                        @php($closedAt = \App\Services\RoomBookingPolicy::utc($record->closed_at)->setTimezone('Asia/Manila'))
                        <h2>{{ __('Loan closed') }}</h2>
                        <dl class="text-sm">
                            <dt class="font-medium text-gray-600">{{ __('Closed at (Manila)') }}</dt>
                            <dd class="mt-1 font-semibold tabular-nums"><time datetime="{{ $closedAt->toAtomString() }}">{{ $closedAt->format('d M Y H:i:s') }}</time></dd>
                        </dl>
                    @elseif ($repair)
                        @if ($issues->isNotEmpty())
                            <form method="post" action="{{ route($routes.'preview', $record->id) }}" class="space-y-4">
                                @csrf
                                <fieldset class="space-y-2">
                                    <legend class="font-medium">{{ __('Select a damage issue') }}</legend>
                                    @foreach ($issues as $issue)
                                        <label class="flex items-start gap-2">
                                            <input type="radio" name="issue_id" value="{{ $issue->id }}" required @checked((string) ($draft['issue_id'] ?? '') === (string) $issue->id)>
                                            <span>{{ __('Issue #:id', ['id' => $issue->id]) }} · {{ __(':count units unresolved', ['count' => $issue->opened_qty - $issue->resolved_qty]) }}
                                                · {{ \App\Services\RoomBookingPolicy::utc($issue->opened_at)->setTimezone('Asia/Manila')->format('d M Y H:i') }} Manila
                                                @if ($issue->condition_notes)<span class="block text-sm break-words">{{ $issue->condition_notes }}</span>@endif
                                            </span>
                                        </label>
                                    @endforeach
                                </fieldset>
                                <div>
                                    <label for="resolution-action" class="block font-medium">{{ __('Work completed') }}</label>
                                    <select id="resolution-action" name="action" required class="mt-1 max-w-full rounded-md border-gray-300">
                                        <option value="">{{ __('Select the work completed') }}</option>
                                        <option value="inspection" @selected(($draft['action'] ?? '') === 'inspection')>{{ __('Inspection verified fitness for use') }}</option>
                                        <option value="repair" @selected(($draft['action'] ?? '') === 'repair')>{{ __('Repair completed and tested') }}</option>
                                    </select>
                                </div>
                                <div>
                                    <label for="resolution-quantity" class="block font-medium">{{ __('Units verified fit for use') }}</label>
                                    <input id="resolution-quantity" type="number" min="1" step="1" name="quantity" required value="{{ $draft['quantity'] ?? '' }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300">
                                </div>
                                <div>
                                    <label for="resolution-reason" class="block font-medium">{{ __('Reason') }}</label>
                                    <textarea id="resolution-reason" name="reason" maxlength="1000" rows="3" required class="mt-1 w-full rounded-md border-gray-300">{{ $draft['reason'] ?? '' }}</textarea>
                                </div>
                                <div>
                                    <label for="resolution-evidence" class="block font-medium">{{ __('Inspection or repair evidence reference') }}</label>
                                    <input id="resolution-evidence" name="evidence_ref" maxlength="255" required value="{{ $draft['evidence_ref'] ?? '' }}" class="mt-1 w-full rounded-md border-gray-300">
                                </div>
                                <button type="submit" class="{{ $primaryButton }}">{{ __('Preview damage resolution') }}</button>
                            </form>
                        @else
                            <p>{{ __('No open damage issues on this page.') }}</p>
                        @endif
                        {{ $issues->links() }}
                        @if ($canReviewClosure)
                            <a class="{{ $textLink }}" href="{{ route('staff.equipment-closures.show', $record->id) }}">{{ __('Review loan closure') }}</a>
                        @endif
                    @elseif ($remaining === 0 && $openCount === 0)
                        <h2>{{ empty($problems) ? __('Ready for closure review') : __('Review loan closure') }}</h2>
                        <p class="text-stone-700">{{ __('Review the details on the next screen. Confirming closure queues an email for the borrower.') }}</p>
                        <form method="post" action="{{ route($routes.'preview', $record->id) }}">
                            @csrf
                            <button type="submit" class="{{ $primaryButton }}">{{ __('Preview loan closure') }}</button>
                        </form>
                    @else
                        <h2>{{ __('Before closing this loan') }}</h2>
                        <ul class="list-disc space-y-2 border-s-[3px] border-amber-600 bg-amber-50 py-3 ps-8 pe-3 text-amber-950">
                            @if ($remaining > 0)
                                <li>{{ __('Receive the outstanding equipment before closing this loan.') }}</li>
                            @endif
                            @if ($openCount > 0)
                                <li>{{ __('Resolve the open condition issues before closing this loan.') }}</li>
                            @endif
                        </ul>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
