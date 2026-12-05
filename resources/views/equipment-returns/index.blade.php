<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Assigned equipment returns') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-6">
        <form method="get" action="{{ route('staff.equipment-returns.index') }}" role="search" class="space-y-2">
            <x-input-label for="reservation-reference" :value="__('Reservation reference from the request letter')" />
            <div class="flex flex-wrap items-center gap-3">
                <x-text-input id="reservation-reference" name="reference" type="search" :value="$reference"
                    maxlength="36" autocomplete="off" spellcheck="false" required class="w-full sm:w-96" />
                <x-primary-button>{{ __('Find return') }}</x-primary-button>
                @if ($reference !== null)
                    <a href="{{ route('staff.equipment-returns.index') }}" class="text-indigo-700 underline">{{ __('Show all assigned returns') }}</a>
                @endif
            </div>
        </form>

        <ul class="divide-y">
            @forelse ($records as $record)
                <li class="py-4 space-y-1">
                    <a class="underline text-indigo-700 break-all" href="{{ route('staff.equipment-returns.show', $record->id) }}">
                        {{ $record->label }} · {{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}
                    </a>
                    <p>{{ __('Outstanding quantity') }} · {{ $record->released_qty - $record->returned_good - $record->returned_damaged }}</p>
                    <p>{{ __('Due at (Manila)') }} · {{ \App\Services\RoomBookingPolicy::utc($record->due_at)->setTimezone('Asia/Manila')->format('d M Y H:i') }}</p>
                </li>
            @empty
                <li class="py-4">{{ __($reference === null ? 'No outstanding equipment returns for your assigned pools.' : 'No matching outstanding return.') }}</li>
            @endforelse
        </ul>
        {{ $records->links() }}
    </div></div>
</x-app-layout>
