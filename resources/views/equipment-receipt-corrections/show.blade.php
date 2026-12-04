<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Correct an equipment receipt') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-5">
        <a class="underline text-indigo-700" href="{{ route('staff.equipment-receipt-corrections.index') }}">{{ __('Back to assigned loans') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        <dl class="grid gap-3 sm:grid-cols-2">
            <div class="sm:col-span-2"><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-words">{{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dd></div>
            <div><dt class="font-medium">{{ __('Equipment') }}</dt><dd>{{ $record->label }}</dd></div>
            <div><dt class="font-medium">{{ __('Loan status') }}</dt><dd>{{ $record->closed_at === null ? __('Open') : __('Closed') }}</dd></div>
            <div><dt class="font-medium">{{ __('Outstanding quantity') }}</dt><dd>{{ $preview['outstanding_before'] ?? $record->released_qty - $record->returned_good - $record->returned_damaged }}</dd></div>
        </dl>

        @foreach ($problems ?? [] as $problem)<p role="alert" class="text-red-700">{{ $problem }}</p>@endforeach
        @if (isset($preview))
            <section class="border-t pt-5 space-y-4">
                <h3 class="font-semibold">{{ __('Review receipt correction') }}</h3>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div class="sm:col-span-2"><dt class="font-medium">{{ __('Original receipt') }}</dt><dd>#{{ $preview['receipt_id'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Current good units on this receipt') }}</dt><dd>{{ $preview['good_before'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Corrected good units on this receipt') }}</dt><dd>{{ $preview['corrected_good_qty'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Outstanding after confirmation') }}</dt><dd>{{ $preview['outstanding_after'] }}</dd></div>
                    <div class="sm:col-span-2"><dt class="font-medium">{{ __('Reason visible to the borrower') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['input']['reason'] }}</dd></div>
                    <div class="sm:col-span-2"><dt class="font-medium">{{ __('Staff-only evidence reference') }}</dt><dd class="break-words">{{ $preview['input']['evidence_ref'] }}</dd></div>
                </dl>
                @if ($preview['reopened'])<p>{{ __('Confirming this correction will reopen the loan.') }}</p>@endif
                <form method="post" action="{{ route('staff.equipment-receipt-corrections.store', $record->id) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="confirm_correction" value="1" required>
                        <span>{{ __('I confirm the corrected quantity and the outstanding balance shown above.') }}</span>
                    </label>
                    <div class="flex flex-wrap items-center gap-4">
                        <x-primary-button>{{ __('Record receipt correction') }}</x-primary-button>
                        <a class="underline text-indigo-700" href="{{ route('staff.equipment-receipt-corrections.show', $record->id) }}">{{ __('Back to receipts') }}</a>
                    </div>
                </form>
            </section>
        @elseif ($receipts->isNotEmpty())
            <form method="post" action="{{ route('staff.equipment-receipt-corrections.preview', ['occurrence' => $record->id, 'cursor' => request()->query('cursor')]) }}" class="border-t pt-5 space-y-4">
                @csrf
                <fieldset class="space-y-2">
                    <legend class="font-medium">{{ __('Select the receipt that counted too many good units') }}</legend>
                    @foreach ($receipts as $receipt)
                        <label class="flex items-start gap-2">
                            <input type="radio" name="receipt_id" value="{{ $receipt->id }}" required @checked((string) ($draft['receipt_id'] ?? '') === (string) $receipt->id)>
                            <span>{{ __('Receipt #:id', ['id' => $receipt->id]) }} · {{ \App\Services\RoomBookingPolicy::utc($receipt->recorded_at)->setTimezone('Asia/Manila')->format('d M Y H:i:s') }} Manila
                                <span class="block">{{ __('Good units originally recorded') }} · {{ $receipt->good_delta }} · {{ __('Current good units') }} · {{ $receipt->effective_good_qty }}</span>
                            </span>
                        </label>
                    @endforeach
                </fieldset>
                <div>
                    <label for="corrected-good" class="block font-medium">{{ __('Corrected number of good units on this receipt') }}</label>
                    <p id="corrected-good-hint" class="text-sm text-gray-600">{{ __('Enter how many good units were actually received, including zero. This must be less than the current good units on the selected receipt.') }}</p>
                    <input id="corrected-good" name="corrected_good_qty" type="number" min="0" step="1" required aria-describedby="corrected-good-hint" value="{{ $draft['corrected_good_qty'] ?? '' }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300">
                </div>
                <div><label for="correction-reason" class="block font-medium">{{ __('Reason visible to the borrower') }}</label>
                    <textarea id="correction-reason" name="reason" maxlength="1000" required rows="3" class="mt-1 w-full rounded-md border-gray-300">{{ $draft['reason'] ?? '' }}</textarea></div>
                <div><label for="correction-evidence" class="block font-medium">{{ __('Staff-only evidence reference') }}</label>
                    <input id="correction-evidence" name="evidence_ref" maxlength="255" required value="{{ $draft['evidence_ref'] ?? '' }}" class="mt-1 w-full rounded-md border-gray-300"></div>
                <x-primary-button>{{ __('Preview receipt correction') }}</x-primary-button>
            </form>
        @else
            <p>{{ __('No receipts are eligible for correction on this page.') }}</p>
        @endif
        @unless (isset($preview)){{ $receipts->links() }}@endunless
    </div></div>
</x-app-layout>
