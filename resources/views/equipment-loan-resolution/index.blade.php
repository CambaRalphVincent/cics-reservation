<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800">{{ $repair ? __('Resolve damaged equipment') : __('Review equipment loan closures') }}</h2>
    </x-slot>

    <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm">
        <ul class="divide-y">
            @forelse ($records as $record)
                <li class="py-4 space-y-1">
                    <a class="underline text-indigo-700 break-all" href="{{ route($repair ? 'staff.equipment-repairs.show' : 'staff.equipment-closures.show', $record->id) }}">
                        {{ $record->label }} · {{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}
                    </a>
                    @if ($repair)
                        <p>{{ __('Damage awaiting inspection or repair') }}</p>
                    @else
                        <p>{{ $record->open_issues > 0 ? __('Awaiting condition resolution') : __('Ready for closure review') }}</p>
                    @endif
                </li>
            @empty
                <li class="py-4">{{ $repair ? __('No damaged equipment awaits resolution in your assigned pools.') : __('No fully received loans await closure in your assigned pools.') }}</li>
            @endforelse
        </ul>
        {{ $records->links() }}
    </div></div>
</x-app-layout>
