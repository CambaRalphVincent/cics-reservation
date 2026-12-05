<x-app-layout>
    <x-slot name="header">
        <h1 class="text-xl font-semibold text-gray-900">{{ isset($preview) ? __('Review equipment return') : __('Equipment return') }}</h1>
    </x-slot>

    @php
        $remaining = $preview['outstanding_before'] ?? ($record->released_qty - $record->returned_good - $record->returned_damaged);
        $reportedMissing = $preview['missing_before'] ?? $record->missing_qty;
        $ordinaryQuantity = $remaining - $reportedMissing;
        $canEnterReturn = $record->closed_at === null && $ordinaryQuantity > 0;
    @endphp

    <div class="mx-auto max-w-7xl px-4 py-6 sm:px-6 lg:px-8">
        <a class="text-sm font-semibold text-indigo-700 underline underline-offset-4 focus-visible:outline-indigo-700" href="{{ route('staff.equipment-returns.index') }}">{{ __('Assigned equipment returns') }}</a>
        @if (session('status'))
            <p role="status" class="mt-4 rounded-lg bg-green-50 px-4 py-3 text-sm font-medium text-green-900">{{ session('status') }}</p>
        @endif

        <div class="mt-4 grid items-start gap-6 lg:grid-cols-5">
            <section aria-labelledby="return-equipment" class="min-w-0 overflow-hidden rounded-xl border border-gray-200 bg-white shadow-sm lg:col-span-3">
                <div class="flex flex-wrap items-start justify-between gap-4 border-b border-gray-200 px-5 py-5 sm:px-6">
                    <div class="min-w-0">
                        <h2 id="return-equipment" class="break-words text-2xl font-semibold text-gray-900">{{ $record->label }}</h2>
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
                <div class="space-y-5 p-5 sm:p-6">
                    <div class="space-y-4">
                        <dl class="rounded-lg bg-indigo-50 px-4 py-3">
                            <dt class="text-sm font-semibold text-indigo-900">{{ __('Outstanding quantity') }}</dt>
                            <dd class="mt-1 text-3xl font-semibold tabular-nums text-gray-900">{{ $remaining }}</dd>
                        </dl>
                        <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-3">
                            <div><dt class="text-gray-600">{{ __('Released quantity') }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $record->released_qty }}</dd></div>
                            @unless (isset($preview))
                                <div><dt class="text-gray-600">{{ __('Returned in good condition') }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $record->returned_good }}</dd></div>
                                <div><dt class="text-gray-600">{{ __('Returned damaged') }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $record->returned_damaged }}</dd></div>
                            @endunless
                            @if ($reportedMissing > 0)
                                <div><dt class="text-gray-600">{{ __('Reported missing') }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $reportedMissing }}</dd></div>
                            @endif
                        </dl>
                    </div>
                    <dl class="grid gap-4 border-t border-gray-200 pt-4 text-sm sm:grid-cols-2">
                        <div>
                            <dt class="font-medium text-gray-600">{{ __('Reference') }}</dt>
                            <dd class="mt-1"><span class="break-all font-mono">{{ $record->public_reference }}</span> · {{ __('Occurrence :number', ['number' => $record->sequence]) }}</dd>
                        </div>
                        <div>
                            <dt class="font-medium text-gray-600">{{ __('Due at (Manila)') }}</dt>
                            <dd class="mt-1">{{ \App\Services\RoomBookingPolicy::utc($record->due_at)->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd>
                        </div>
                    </dl>
                </div>
            </section>

            <section aria-labelledby="return-action" class="min-w-0 space-y-4 rounded-xl border border-gray-200 bg-white p-5 text-gray-900 shadow-sm sm:p-6 lg:col-span-2">
                @if (isset($preview))
                    <h2 id="return-action" class="text-lg font-semibold">{{ __('Receipt to record') }}</h2>
                @elseif ($canEnterReturn)
                    <h2 id="return-action" class="text-lg font-semibold">{{ __('This return') }}</h2>
                @else
                    <h2 id="return-action" class="text-lg font-semibold">{{ __('Return status') }}</h2>
                @endif

                @if (! empty($problems))
                    <ul role="alert" class="space-y-1 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-900">
                        @foreach ($problems as $problem)
                            <li>{{ $problem }}</li>
                        @endforeach
                    </ul>
                @endif

                @if (isset($preview))
                    <dl class="grid grid-cols-2 gap-4 text-sm">
                        <div class="col-span-2 rounded-lg bg-indigo-50 px-4 py-3">
                            <dt class="font-semibold text-indigo-900">{{ __('Outstanding after this return') }}</dt>
                            <dd class="mt-1 text-3xl font-semibold tabular-nums">{{ $preview['outstanding_after'] }}</dd>
                        </div>
                        <div><dt class="text-gray-600">{{ __('Received in good condition') }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $preview['good_qty'] }}</dd></div>
                        <div><dt class="text-gray-600">{{ __('Received damaged') }}</dt><dd class="mt-1 text-lg font-semibold tabular-nums">{{ $preview['damaged_qty'] }}</dd></div>
                        <div class="col-span-2">
                            <dt class="font-medium text-gray-600">{{ __('Condition notes') }}</dt>
                            <dd class="mt-1 whitespace-pre-wrap break-words">{{ $preview['input']['condition_notes'] }}</dd>
                        </div>
                    </dl>
                    <form method="post" action="{{ route('staff.equipment-returns.store', $record->id) }}" class="space-y-4 border-t border-gray-200 pt-4">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                        <label class="flex items-start gap-3 text-sm">
                            <input type="checkbox" name="confirm_return" value="1" required class="mt-0.5 rounded border-gray-400 text-indigo-700 focus:ring-indigo-700">
                            <span>{{ __('I confirm the quantities and condition of the units received.') }}</span>
                        </label>
                        <div class="flex flex-wrap items-center gap-4">
                            <button type="submit" class="min-h-11 rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Record equipment return') }}</button>
                            <a class="text-sm font-semibold text-indigo-700 underline underline-offset-4 focus-visible:outline-indigo-700" href="{{ route('staff.equipment-returns.show', $record->id) }}">{{ __('Enter different quantities') }}</a>
                        </div>
                    </form>
                @elseif ($canEnterReturn)
                    <form method="post" action="{{ route('staff.equipment-returns.preview', $record->id) }}" class="space-y-4">
                        @csrf
                        @if ($reportedMissing > 0)
                            <p class="text-sm text-gray-700">{{ __('You can record up to :count on this receipt. Reported missing units are received through recovery.', ['count' => $ordinaryQuantity]) }}</p>
                        @endif
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label for="return-good" class="block text-sm font-medium">{{ __('Units received in good condition') }}</label>
                                <input id="return-good" name="good_qty" type="number" min="0" max="{{ $ordinaryQuantity }}" step="1" required value="{{ $draft['good_qty'] ?? 0 }}" class="mt-1 block w-full rounded-lg border-gray-300 tabular-nums focus:border-indigo-700 focus:ring-indigo-700">
                            </div>
                            <div>
                                <label for="return-damaged" class="block text-sm font-medium">{{ __('Units received damaged') }}</label>
                                <input id="return-damaged" name="damaged_qty" type="number" min="0" max="{{ $ordinaryQuantity }}" step="1" required value="{{ $draft['damaged_qty'] ?? 0 }}" class="mt-1 block w-full rounded-lg border-gray-300 tabular-nums focus:border-indigo-700 focus:ring-indigo-700">
                            </div>
                        </div>
                        <div>
                            <label for="condition-notes" class="block text-sm font-medium">{{ __('Condition notes') }}</label>
                            <textarea id="condition-notes" name="condition_notes" rows="3" maxlength="1000" required class="mt-1 block w-full rounded-lg border-gray-300 focus:border-indigo-700 focus:ring-indigo-700">{{ $draft['condition_notes'] ?? '' }}</textarea>
                        </div>
                        <button type="submit" class="min-h-11 rounded-lg bg-indigo-700 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-800 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Preview return') }}</button>
                    </form>
                @elseif ($remaining > 0 && $reportedMissing > 0)
                    <p class="text-sm text-gray-700">{{ __('All outstanding units are reported missing. Record each physical return against its missing issue.') }}</p>
                @elseif ($remaining === 0)
                    <p class="text-sm text-gray-700">{{ $record->closed_at === null ? __('All released units have been received. The loan is open.') : __('This loan is closed.') }}</p>
                @endif

                @if (! isset($preview) && ($record->canReviewRecovery || $record->canReviewDamage || $record->canReviewClosure))
                    <div class="flex flex-wrap items-center gap-4 border-t border-gray-200 pt-4 text-sm font-semibold text-indigo-700">
                        @if ($record->canReviewRecovery)
                            <a class="underline underline-offset-4 focus-visible:outline-indigo-700" href="{{ route('staff.equipment-recoveries.show', $record->id) }}">{{ __('Recover missing equipment') }}</a>
                        @endif
                        @if ($record->canReviewDamage)
                            <a class="underline underline-offset-4 focus-visible:outline-indigo-700" href="{{ route('staff.equipment-repairs.show', $record->id) }}">{{ __('Review damaged equipment') }}</a>
                        @endif
                        @if ($record->canReviewClosure)
                            <a class="underline underline-offset-4 focus-visible:outline-indigo-700" href="{{ route('staff.equipment-closures.show', $record->id) }}">{{ __('Review loan closure') }}</a>
                        @endif
                    </div>
                @endif
            </section>
        </div>
    </div>
</x-app-layout>
