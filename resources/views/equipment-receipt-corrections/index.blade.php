<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Correct equipment receipts') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm">
        <ul class="divide-y">
            @forelse ($records as $record)
                <li class="py-4">
                    <a class="underline text-indigo-700 break-words" href="{{ route('staff.equipment-receipt-corrections.show', $record->id) }}">
                        {{ $record->label }} · {{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}
                    </a>
                    <p>{{ $record->closed_at === null ? __('Open loan') : __('Closed loan') }}</p>
                </li>
            @empty
                <li class="py-4">{{ __('No receipts are eligible for correction in your assigned pools.') }}</li>
            @endforelse
        </ul>
        {{ $records->links() }}
    </div></div>
</x-app-layout>
