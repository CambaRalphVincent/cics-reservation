<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Reconcile an equipment shelf count') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-5">
        <nav class="flex flex-wrap gap-4">
            <a class="underline text-indigo-700" href="{{ route('staff.equipment-shelf-counts.index') }}">{{ __('Back to assigned pools') }}</a>
            <a class="underline text-indigo-700" href="{{ route('staff.equipment-shortages.index', ['resource_id' => $pool->id]) }}">{{ __('Review affected reservations') }}</a>
        </nav>
        @if (session('status'))<p role="status" class="text-green-700">{{ session('status') }}</p>@endif
        <h3 class="font-semibold text-lg">{{ $pool->label }} @if ($pool->retired_at !== null)<span class="text-sm">{{ __('(Retired)') }}</span>@endif</h3>
        <dl class="grid gap-3 sm:grid-cols-2">
            <div><dt class="font-medium">{{ __('Catalog total') }}</dt><dd>{{ $pool->total_qty }}</dd></div>
            <div><dt class="font-medium">{{ __('Outstanding on loans') }}</dt><dd>{{ $stock['outstanding_qty'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Unavailable on hand') }}</dt><dd>{{ $pool->unavailable_on_hand }}</dd></div>
            <div><dt class="font-medium">{{ __('Temporary shelf shortage') }}</dt><dd>{{ $stock['shortage_qty'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Expected usable units on shelf') }}</dt><dd>{{ $stock['expected_qty'] }}</dd></div>
        </dl>
        @foreach ($problems ?? [] as $problem)<p role="alert" class="text-red-700">{{ $problem }}</p>@endforeach

        @if (isset($preview))
            <section class="border-t pt-5 space-y-4">
                <h3 class="font-semibold">{{ __('Review shelf count') }}</h3>
                <dl class="grid gap-3 sm:grid-cols-2">
                    <div><dt class="font-medium">{{ __('Usable units counted') }}</dt><dd>{{ $preview['counted_qty'] }}</dd></div>
                    <div><dt class="font-medium">{{ __('Temporary shortage after confirmation') }}</dt><dd>{{ $preview['shortage_after'] }}</dd></div>
                    <div class="sm:col-span-2"><dt class="font-medium">{{ __('Staff-only reason') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['input']['reason'] }}</dd></div>
                    <div class="sm:col-span-2"><dt class="font-medium">{{ __('Staff-only evidence reference') }}</dt><dd class="break-words">{{ $preview['input']['evidence_ref'] }}</dd></div>
                </dl>
                @if ($preview['shortage_after'] < $preview['shortage_before'])
                    <p>{{ __('You verified that the recovered units are physically present and usable.') }}</p>
                @endif
                <form method="post" action="{{ route('staff.equipment-shelf-counts.store', $pool->id) }}" class="space-y-4">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                    <label class="flex items-start gap-2"><input type="checkbox" name="confirm_shelf_count" value="1" required>
                        <span>{{ __('I confirm the count and the resulting temporary shortage.') }}</span></label>
                    <div class="flex flex-wrap gap-4 items-center">
                        <x-primary-button>{{ __('Record shelf count') }}</x-primary-button>
                        <a class="underline text-indigo-700" href="{{ route('staff.equipment-shelf-counts.show', $pool->id) }}">{{ __('Start a new count') }}</a>
                    </div>
                </form>
            </section>
        @elseif ($stock['expected_qty'] < 0)
            <p role="alert">{{ __('The physical stock balances need review before a shelf count can be recorded.') }}</p>
        @else
            <form method="post" action="{{ route('staff.equipment-shelf-counts.preview', $pool->id) }}" class="border-t pt-5 space-y-4">
                @csrf
                <div>
                    <label for="counted-qty" class="block font-medium">{{ __('Usable units physically counted') }}</label>
                    <p id="count-hint" class="text-sm text-gray-600">{{ __('Include usable units reserved for pickup that are still on the shelf. A discrepancy adjusts the quantity available to book.') }}</p>
                    <input id="counted-qty" name="counted_qty" type="number" min="0" step="1" required aria-describedby="count-hint" value="{{ $draft['counted_qty'] ?? '' }}" class="mt-1 w-full sm:w-36 rounded-md border-gray-300">
                </div>
                @if ($stock['shortage_qty'] > 0)
                    <label class="flex items-start gap-2"><input type="checkbox" name="verified_recovery" value="1">
                        <span>{{ __('For a higher count, I verified that previously unaccounted-for units are physically present and usable.') }}</span></label>
                @endif
                <div><label for="count-reason" class="block font-medium">{{ __('Staff-only reason for the discrepancy') }}</label>
                    <textarea id="count-reason" name="reason" maxlength="1000" required rows="3" class="mt-1 w-full rounded-md border-gray-300">{{ $draft['reason'] ?? '' }}</textarea></div>
                <div><label for="count-evidence" class="block font-medium">{{ __('Staff-only evidence reference') }}</label>
                    <input id="count-evidence" name="evidence_ref" maxlength="255" required value="{{ $draft['evidence_ref'] ?? '' }}" class="mt-1 w-full rounded-md border-gray-300"></div>
                <x-primary-button>{{ __('Preview shelf count') }}</x-primary-button>
            </form>
        @endif
    </div></div>
</x-app-layout>
