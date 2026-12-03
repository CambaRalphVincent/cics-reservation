<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ isset($preview) ? __('Review equipment return') : __('Equipment return') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-5">
        <a class="underline text-indigo-700" href="{{ route('staff.equipment-returns.index') }}">{{ __('Assigned equipment returns') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        @php($remaining = $preview['outstanding_before'] ?? ($record->released_qty - $record->returned_good - $record->returned_damaged))
        @php($ordinaryQuantity = $remaining - $record->missing_qty)
        <dl class="space-y-3">
            <div><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-all">{{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dd></div>
            <div><dt class="font-medium">{{ __('Borrower at submission') }}</dt><dd>{{ $record->borrower }}</dd></div>
            <div><dt class="font-medium">{{ __('Equipment') }}</dt><dd>{{ $record->label }}</dd></div>
            <div><dt class="font-medium">{{ __('Released quantity') }}</dt><dd>{{ $record->released_qty }}</dd></div>
            @unless (isset($preview))
                <div><dt class="font-medium">{{ __('Returned in good condition') }}</dt><dd>{{ $record->returned_good }}</dd></div>
                <div><dt class="font-medium">{{ __('Returned damaged') }}</dt><dd>{{ $record->returned_damaged }}</dd></div>
            @endunless
            <div><dt class="font-medium">{{ __('Outstanding quantity') }}</dt><dd>{{ $remaining }}</dd></div>
            @if ($record->missing_qty > 0)
                <div><dt class="font-medium">{{ __('Reported missing') }}</dt><dd>{{ $record->missing_qty }}</dd></div>
            @endif
            <div><dt class="font-medium">{{ __('Due at (Manila)') }}</dt><dd>{{ \App\Services\RoomBookingPolicy::utc($record->due_at)->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
        </dl>

        @foreach ($problems ?? [] as $problem)<p class="text-red-700" role="alert">{{ $problem }}</p>@endforeach
        @if (isset($preview))
            <section aria-labelledby="receipt-preview" class="border-t pt-5 space-y-4">
                <h3 id="receipt-preview" class="font-semibold">{{ __('Receipt to record') }}</h3>
                <dl class="space-y-3">
                    <div><dt class="font-medium">{{ __('Received in good condition') }}</dt><dd>{{ $preview['good_qty'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Received damaged') }}</dt><dd>{{ $preview['damaged_qty'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Condition notes') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['input']['condition_notes'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Outstanding after this return') }}</dt><dd>{{ $preview['outstanding_after'] }}</dd></div>
                </dl>
                <form method="post" action="{{ route('staff.equipment-returns.store', $record->id) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="confirm_return" value="1" required>
                        <span>{{ __('I confirm the quantities and condition of the units received.') }}</span>
                    </label>
                    <div class="flex flex-wrap items-center gap-4">
                        <x-primary-button>{{ __('Record equipment return') }}</x-primary-button>
                        <a class="underline text-indigo-700" href="{{ route('staff.equipment-returns.show', $record->id) }}">{{ __('Enter different quantities') }}</a>
                    </div>
                </form>
            </section>
        @elseif ($record->closed_at === null && $ordinaryQuantity > 0)
            <form method="post" action="{{ route('staff.equipment-returns.preview', $record->id) }}" class="border-t pt-5 space-y-4">
                @csrf
                <div>
                    <label for="return-good" class="block font-medium">{{ __('Units received in good condition') }}</label>
                    <input id="return-good" name="good_qty" type="number" min="0" max="{{ $ordinaryQuantity }}" step="1" required value="{{ $draft['good_qty'] ?? 0 }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300">
                </div>
                <div>
                    <label for="return-damaged" class="block font-medium">{{ __('Units received damaged') }}</label>
                    <input id="return-damaged" name="damaged_qty" type="number" min="0" max="{{ $ordinaryQuantity }}" step="1" required value="{{ $draft['damaged_qty'] ?? 0 }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300">
                </div>
                <div>
                    <label for="condition-notes" class="block font-medium">{{ __('Condition notes') }}</label>
                    <textarea id="condition-notes" name="condition_notes" rows="3" maxlength="1000" required class="mt-1 block w-full rounded-md border-gray-300">{{ $draft['condition_notes'] ?? '' }}</textarea>
                </div>
                <x-primary-button>{{ __('Preview return') }}</x-primary-button>
            </form>
        @elseif ($remaining > 0 && $record->missing_qty > 0)
            <p>{{ __('All outstanding units are reported missing. Record each physical return against its missing issue.') }}</p>
        @elseif ($remaining === 0)
            <p>{{ $record->closed_at === null ? __('All released units have been received. The loan is open.') : __('This loan is closed.') }}</p>
        @endif
        @unless (isset($preview))
            @if ($record->canReviewRecovery)
                <a class="underline text-indigo-700" href="{{ route('staff.equipment-recoveries.show', $record->id) }}">{{ __('Recover missing equipment') }}</a>
            @endif
            @if ($record->canReviewDamage || $record->canReviewClosure)
                <div class="flex flex-wrap items-center gap-4">
                    @if ($record->canReviewDamage)
                        <a class="underline text-indigo-700" href="{{ route('staff.equipment-repairs.show', $record->id) }}">{{ __('Review damaged equipment') }}</a>
                    @endif
                    @if ($record->canReviewClosure)
                        <a class="underline text-indigo-700" href="{{ route('staff.equipment-closures.show', $record->id) }}">{{ __('Review loan closure') }}</a>
                    @endif
                </div>
            @endif
        @endunless
    </div></div>
</x-app-layout>
