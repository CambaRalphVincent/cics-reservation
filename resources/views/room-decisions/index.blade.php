@php($kind = $decisionKind ?? 'room')
<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ $kind === 'equipment' ? __('Assigned equipment requests') : __('Assigned room requests') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-5xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-6">
        <form method="get" action="{{ route("staff.{$kind}-decisions.index") }}" class="flex flex-wrap items-end gap-4">
            <div>
                <x-input-label for="state" :value="__('Request status')" />
                <select id="state" name="state" class="mt-1 rounded-md border-gray-300">
                    @foreach ($states as $option)
                        <option value="{{ $option }}" @selected($state === $option)>{{ ucfirst($option) }}</option>
                    @endforeach
                </select>
            </div>
            <x-primary-button>{{ __('Show requests') }}</x-primary-button>
        </form>
        <ul class="divide-y">
            @forelse ($requests as $record)
                @php($saved = json_decode($record->snapshots, true, 512, JSON_THROW_ON_ERROR))
                <li class="py-4 space-y-1">
                    <a class="underline text-indigo-700 break-all" href="{{ route("staff.{$kind}-decisions.show", $record->id) }}">
                        {{ $saved['resource_label'] }} · {{ $record->public_reference }}
                    </a>
                    <p>{{ $saved['requester_name'] }} · {{ $saved['affiliation_name'] }}</p>
                </li>
            @empty
                <li class="py-4">{{ $kind === 'equipment' ? __('No assigned equipment requests in this state.') : __('No assigned room requests in this state.') }}</li>
            @endforelse
        </ul>
        {{ $requests->links() }}
    </div></div>
</x-app-layout>
