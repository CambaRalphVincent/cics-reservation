<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800">{{ $repair ? __('Equipment damage resolution') : __('Equipment loan closure') }}</h2>
    </x-slot>

    @php
        $routes = $repair ? 'staff.equipment-repairs.' : 'staff.equipment-closures.';
        $remaining = $record->released_qty - $record->returned_good - $record->returned_damaged;
    @endphp
    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-5">
        <a class="underline text-indigo-700" href="{{ route($routes.'index') }}">
            {{ $repair ? __('Resolve damaged equipment') : __('Review equipment loan closures') }}
        </a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif

        <dl class="grid gap-3 sm:grid-cols-2">
            <div class="sm:col-span-2"><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-all">{{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dd></div>
            <div><dt class="font-medium">{{ __('Borrower at submission') }}</dt><dd>{{ $record->borrower }}</dd></div>
            <div><dt class="font-medium">{{ __('Equipment') }}</dt><dd>{{ $record->label }}</dd></div>
            <div><dt class="font-medium">{{ __('Released quantity') }}</dt><dd>{{ $record->released_qty }}</dd></div>
            <div><dt class="font-medium">{{ __('Outstanding quantity') }}</dt><dd>{{ $remaining }}</dd></div>
            <div><dt class="font-medium">{{ __('Unresolved condition issues') }}</dt><dd>{{ $openCount }}</dd></div>
            <div><dt class="font-medium">{{ __('Loan status') }}</dt><dd>{{ $record->closed_at === null ? __('Open') : __('Closed') }}</dd></div>
        </dl>
        @foreach ($problems ?? [] as $problem)<p class="text-red-700" role="alert">{{ $problem }}</p>@endforeach

        @if (isset($preview))
            <section class="border-t pt-5 space-y-4">
                <h3 class="font-semibold">{{ $repair ? __('Review damage resolution') : __('Confirm loan closure') }}</h3>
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
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="{{ $repair ? 'confirm_repair' : 'confirm_closure' }}" value="1" required>
                        <span>{{ $repair ? __('I confirm the listed units were verified fit for use.') : __('I confirm that every unit has been received and every condition issue has been resolved.') }}</span>
                    </label>
                    <div class="flex flex-wrap items-center gap-4">
                        <x-primary-button>{{ $repair ? __('Record damage resolution') : __('Close equipment loan') }}</x-primary-button>
                        <a class="underline text-indigo-700" href="{{ route($routes.'show', $record->id) }}">{{ __('Back to review') }}</a>
                    </div>
                </form>
            </section>
        @elseif ($record->closed_at !== null)
            <p>{{ __('Loan closed') }} · {{ \App\Services\RoomBookingPolicy::utc($record->closed_at)->setTimezone('Asia/Manila')->format('d M Y H:i:s') }} Manila</p>
        @elseif ($repair)
            @if ($issues->isNotEmpty())
                <form method="post" action="{{ route($routes.'preview', $record->id) }}" class="border-t pt-5 space-y-4">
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
                        <select id="resolution-action" name="action" required class="mt-1 rounded-md border-gray-300">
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
                    <x-primary-button>{{ __('Preview damage resolution') }}</x-primary-button>
                </form>
            @else
                <p>{{ __('No open damage issues on this page.') }}</p>
            @endif
            {{ $issues->links() }}
            @if ($canReviewClosure)
                <a class="underline text-indigo-700" href="{{ route('staff.equipment-closures.show', $record->id) }}">{{ __('Review loan closure') }}</a>
            @endif
        @elseif ($remaining === 0 && $openCount === 0)
            <form method="post" action="{{ route($routes.'preview', $record->id) }}" class="border-t pt-5">
                @csrf
                <x-primary-button>{{ __('Preview loan closure') }}</x-primary-button>
            </form>
        @else
            <p>{{ __('The loan can close after all units are received and all condition issues are resolved.') }}</p>
        @endif
    </div></div>
</x-app-layout>
