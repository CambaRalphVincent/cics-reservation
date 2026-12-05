<x-app-layout>
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-gray-900">{{ $repair ? __('Equipment damage resolution') : __('Equipment loan closure') }}</h1>
    </x-slot>

    @php
        $routes = $repair ? 'staff.equipment-repairs.' : 'staff.equipment-closures.';
        $remaining = $record->released_qty - $record->returned_good - $record->returned_damaged;
        $primaryButton = 'inline-flex min-h-11 items-center justify-center rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700';
        $textLink = 'text-sm font-semibold text-indigo-700 underline underline-offset-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700';
    @endphp

    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <a class="{{ $textLink }}" href="{{ route($routes.'index') }}">
            {{ $repair ? __('Resolve damaged equipment') : __('Review equipment loan closures') }}
        </a>
        @if (session('status'))
            <p role="status" class="mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-900">{{ session('status') }}</p>
        @endif

        <div class="mt-4 grid items-start gap-6 lg:grid-cols-5">
            <section aria-labelledby="loan-equipment" class="min-w-0 rounded-xl border border-gray-200 bg-white shadow-sm lg:col-span-3">
                <div class="flex flex-wrap items-start justify-between gap-4 border-b border-gray-200 p-5 sm:px-6">
                    <div class="min-w-0">
                        <h2 id="loan-equipment" class="break-words text-2xl font-semibold text-gray-900">{{ $record->label }}</h2>
                        <dl class="mt-2 text-sm">
                            <dt class="font-medium text-gray-600">{{ __('Borrower at submission') }}</dt>
                            <dd class="break-words text-gray-900">{{ $record->borrower }}</dd>
                        </dl>
                    </div>
                    <dl class="text-sm">
                        <dt class="font-medium text-gray-600">{{ __('Loan status') }}</dt>
                        <dd class="mt-1 inline-block rounded-full bg-gray-100 px-3 py-1 font-semibold text-gray-900">{{ $record->closed_at === null ? __('Open') : __('Closed') }}</dd>
                    </dl>
                </div>

                <div class="space-y-5 p-5 sm:px-6">
                    <dl class="grid grid-cols-2 gap-4 rounded-lg bg-gray-50 p-4 text-sm">
                        <div>
                            <dt class="font-medium text-gray-600">{{ __('Outstanding quantity') }}</dt>
                            <dd class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ $remaining }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-600">{{ __('Unresolved condition issues') }}</dt>
                            <dd class="mt-1 text-2xl font-semibold tabular-nums text-gray-900">{{ $openCount }}</dd>
                        </div>
                    </dl>
                    <dl class="grid gap-4 text-sm sm:grid-cols-3">
                        <div class="min-w-0 sm:col-span-2">
                            <dt class="font-medium text-gray-600">{{ __('Reference') }}</dt>
                            <dd class="mt-1 break-all font-mono text-gray-900">{{ $record->public_reference }}</dd>
                            <dd class="text-gray-600">{{ __('Occurrence :number', ['number' => $record->sequence]) }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-600">{{ __('Released quantity') }}</dt>
                            <dd class="mt-1 tabular-nums text-gray-900">{{ $record->released_qty }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <div class="min-w-0 space-y-4 rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-6 lg:col-span-2">
                @foreach ($problems ?? [] as $problem)
                    <p role="alert" class="break-words rounded-lg bg-red-50 px-4 py-3 text-sm text-red-900">{{ $problem }}</p>
                @endforeach

                @if (isset($preview))
                    <section aria-labelledby="review-heading" class="space-y-4">
                        <h2 id="review-heading" class="text-lg font-semibold text-gray-900">{{ $repair ? __('Review damage resolution') : __('Confirm loan closure') }}</h2>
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
                        @endif
                        <form method="post" action="{{ route($routes.'store', $record->id) }}" class="space-y-4">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                            <label class="flex cursor-pointer items-start gap-3 rounded-lg bg-gray-50 p-4 text-sm leading-6 text-gray-900">
                                <input class="mt-1 rounded border-gray-300 text-indigo-700 focus:ring-indigo-700" type="checkbox" name="{{ $repair ? 'confirm_repair' : 'confirm_closure' }}" value="1" required>
                                <span>{{ $repair ? __('I confirm the listed units were verified fit for use.') : __('I confirm that every unit has been received and every condition issue has been resolved.') }}</span>
                            </label>
                            <div class="flex flex-wrap items-center gap-4">
                                <button type="submit" class="{{ $primaryButton }}">{{ $repair ? __('Record damage resolution') : __('Close equipment loan') }}</button>
                                <a class="{{ $textLink }}" href="{{ route($routes.'show', $record->id) }}">{{ __('Back to review') }}</a>
                            </div>
                        </form>
                    </section>
                @elseif ($record->closed_at !== null)
                    <h2 class="text-lg font-semibold text-gray-900">{{ __('Loan closed') }}</h2>
                    <dl class="text-sm">
                        <dt class="font-medium text-gray-600">{{ __('Closed at (Manila)') }}</dt>
                        <dd class="mt-1 tabular-nums text-gray-900">{{ \App\Services\RoomBookingPolicy::utc($record->closed_at)->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}</dd>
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
                    <h2 class="text-lg font-semibold text-gray-900">{{ __('Review loan closure') }}</h2>
                    <p class="text-sm leading-6 text-gray-700">{{ __('Closing the loan queues a closure notice for the borrower.') }}</p>
                    <form method="post" action="{{ route($routes.'preview', $record->id) }}">
                        @csrf
                        <button type="submit" class="{{ $primaryButton }}">{{ __('Preview loan closure') }}</button>
                    </form>
                @else
                    <h2 class="text-lg font-semibold text-gray-900">{{ __('Before closing this loan') }}</h2>
                    <ul class="list-disc space-y-2 ps-5 text-sm leading-6 text-gray-700">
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
</x-app-layout>
