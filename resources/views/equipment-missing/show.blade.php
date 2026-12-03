<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ $recovery ? __('Recover missing equipment') : __('Record missing equipment') }}</h2></x-slot>

    @php
        $routes = $recovery ? 'staff.equipment-recoveries.' : 'staff.equipment-missing.';
        $outstanding = $record->released_qty - $record->returned_good - $record->returned_damaged;
        $unflagged = $outstanding - $record->missing_qty;
    @endphp
    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-5">
        <a class="underline text-indigo-700" href="{{ route($routes.'index') }}">{{ __('Back to assigned loans') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        <dl class="grid gap-3 sm:grid-cols-2">
            <div class="sm:col-span-2"><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-words">{{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dd></div>
            <div><dt class="font-medium">{{ __('Borrower at submission') }}</dt><dd>{{ $record->borrower }}</dd></div>
            <div><dt class="font-medium">{{ __('Equipment') }}</dt><dd>{{ $record->label }}</dd></div>
            <div><dt class="font-medium">{{ __('Outstanding quantity') }}</dt><dd>{{ $preview['outstanding_before'] ?? $outstanding }}</dd></div>
            <div><dt class="font-medium">{{ __('Reported missing') }}</dt><dd>{{ $preview['missing_before'] ?? $record->missing_qty }}</dd></div>
        </dl>
        @foreach ($problems ?? [] as $problem)<p role="alert" class="text-red-700">{{ $problem }}</p>@endforeach

        @if (isset($preview))
            <section class="border-t pt-5 space-y-4">
                <h3 class="font-semibold">{{ $recovery ? __('Review physical recovery') : __('Review missing observation') }}</h3>
                <dl class="space-y-2">
                    @if ($recovery)
                        <div><dt class="font-medium">{{ __('Missing issue') }}</dt><dd>#{{ $preview['input']['issue_id'] }}</dd></div>
                        <div><dt class="font-medium">{{ __('Received in good condition') }}</dt><dd>{{ $preview['good_qty'] }}</dd></div>
                        <div><dt class="font-medium">{{ __('Received damaged') }}</dt><dd>{{ $preview['damaged_qty'] }}</dd></div>
                    @else
                        <div><dt class="font-medium">{{ __('Units to flag') }}</dt><dd>{{ $preview['input']['quantity'] }}</dd></div>
                    @endif
                    <div><dt class="font-medium">{{ $recovery ? __('Condition notes') : __('Reason') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['input'][$recovery ? 'condition_notes' : 'reason'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Staff evidence reference') }}</dt><dd class="break-words">{{ $preview['input']['evidence_ref'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Outstanding after confirmation') }}</dt><dd>{{ $preview['outstanding_after'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Reported missing after confirmation') }}</dt><dd>{{ $preview['missing_after'] }}</dd></div>
                </dl>
                <form method="post" action="{{ route($routes.'store', $record->id) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="{{ $recovery ? 'confirm_recovery' : 'confirm_missing' }}" value="1" required>
                        <span>{{ $recovery ? __('I confirm physical receipt of these units against the selected missing issue.') : __('I confirm these units are missing from this loan.') }}</span>
                    </label>
                    <div class="flex flex-wrap items-center gap-4">
                        <x-primary-button>{{ $recovery ? __('Record recovery') : __('Record missing observation') }}</x-primary-button>
                        <a class="underline text-indigo-700" href="{{ route($routes.'show', $record->id) }}">{{ __('Back to review') }}</a>
                    </div>
                </form>
            </section>
        @elseif ($record->closed_at !== null)
            <p>{{ __('This loan is closed.') }}</p>
        @elseif ($recovery ? $issues->isNotEmpty() : $unflagged > 0)
            <form method="post" action="{{ route($routes.'preview', $record->id) }}" class="border-t pt-5 space-y-4">
                @csrf
                @if ($recovery)
                    <fieldset class="space-y-2">
                        <legend class="font-medium">{{ __('Select the missing issue for these units') }}</legend>
                        @foreach ($issues as $issue)
                            <label class="flex items-start gap-2">
                                <input type="radio" name="issue_id" value="{{ $issue->id }}" required @checked((string) ($draft['issue_id'] ?? '') === (string) $issue->id)>
                                <span>{{ __('Issue #:id', ['id' => $issue->id]) }} · {{ __(':count still missing', ['count' => $issue->opened_qty - $issue->recovered_qty]) }}
                                    · {{ \App\Services\RoomBookingPolicy::utc($issue->opened_at)->setTimezone('Asia/Manila')->format('d M Y H:i') }} Manila
                                    @if ($issue->evidence_ref)<span class="block text-sm break-words">{{ $issue->evidence_ref }}</span>@endif
                                </span>
                            </label>
                        @endforeach
                    </fieldset>
                    <div><label for="recovered-good" class="block font-medium">{{ __('Units received in good condition') }}</label>
                        <input id="recovered-good" name="good_qty" type="number" min="0" max="{{ $record->missing_qty }}" step="1" required value="{{ $draft['good_qty'] ?? 0 }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300"></div>
                    <div><label for="recovered-damaged" class="block font-medium">{{ __('Units received damaged') }}</label>
                        <input id="recovered-damaged" name="damaged_qty" type="number" min="0" max="{{ $record->missing_qty }}" step="1" required value="{{ $draft['damaged_qty'] ?? 0 }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300"></div>
                @else
                    <div><label for="missing-qty" class="block font-medium">{{ __('Newly missing units (up to :count)', ['count' => $unflagged]) }}</label>
                        <input id="missing-qty" name="quantity" type="number" min="1" max="{{ $unflagged }}" step="1" required value="{{ $draft['quantity'] ?? '' }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300"></div>
                @endif
                <div><label for="missing-notes" class="block font-medium">{{ $recovery ? __('Condition notes for the borrower') : __('Reason for the borrower') }}</label>
                    <textarea id="missing-notes" name="{{ $recovery ? 'condition_notes' : 'reason' }}" maxlength="1000" required rows="3" class="mt-1 w-full rounded-md border-gray-300">{{ $draft[$recovery ? 'condition_notes' : 'reason'] ?? '' }}</textarea></div>
                <div><label for="missing-evidence" class="block font-medium">{{ __('Staff evidence reference') }}</label>
                    <input id="missing-evidence" name="evidence_ref" maxlength="255" required value="{{ $draft['evidence_ref'] ?? '' }}" class="mt-1 w-full rounded-md border-gray-300"></div>
                <x-primary-button>{{ $recovery ? __('Preview recovery') : __('Preview missing observation') }}</x-primary-button>
            </form>
            @if ($recovery){{ $issues->links() }}@endif
        @else
            <p>{{ $recovery ? __('This loan has no open missing issues.') : __('All outstanding units on this loan are already accounted for as missing, or have been received.') }}</p>
        @endif
    </div></div>
</x-app-layout>
