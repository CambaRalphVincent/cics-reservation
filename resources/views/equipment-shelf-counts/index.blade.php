<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Reconcile equipment shelf counts') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm">
        <h3 class="font-semibold">{{ __('Assigned equipment pools') }}</h3>
        <ul class="divide-y">
            @forelse ($pools as $pool)
                <li class="py-3">
                    <a class="underline text-indigo-700 break-words" href="{{ route('staff.equipment-shelf-counts.show', $pool->id) }}">{{ $pool->label }}</a>
                    @if ($pool->retired_at !== null)<span>{{ __('(Retired)') }}</span>@endif
                </li>
            @empty
                <li class="py-3">{{ __('No assigned equipment pools on this page.') }}</li>
            @endforelse
        </ul>
        {{ $pools->links() }}
    </div></div>
</x-app-layout>
