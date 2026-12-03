<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ $recovery ? __('Recover missing equipment') : __('Record missing equipment') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm">
        <ul class="divide-y">
            @forelse ($records as $record)
                <li class="py-4 space-y-1">
                    <a class="underline text-indigo-700" href="{{ route($recovery ? 'staff.equipment-recoveries.show' : 'staff.equipment-missing.show', $record->id) }}">
                        {{ $record->label }} · {{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}
                    </a>
                    <p>{{ __('Outstanding quantity') }} · {{ $record->released_qty - $record->returned_good - $record->returned_damaged }}</p>
                    <p>{{ __('Reported missing') }} · {{ $record->missing_qty }}</p>
                </li>
            @empty
                <li class="py-4">{{ $recovery ? __('No missing units await recovery in your assigned pools.') : __('No unflagged units are outstanding in your assigned pools.') }}</li>
            @endforelse
        </ul>
        {{ $records->links() }}
    </div></div>
</x-app-layout>
