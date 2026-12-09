<x-app-layout>
    @if ($repair)
        <x-slot name="header">
            <h2 class="font-semibold text-xl text-gray-800">{{ __('Resolve damaged equipment') }}</h2>
        </x-slot>

        <div class="py-10 px-4"><div class="max-w-4xl mx-auto bg-white p-6 rounded-lg shadow-sm">
            <ul class="divide-y">
                @forelse ($records as $record)
                    <li class="py-4 space-y-1">
                        <a class="underline text-indigo-700 break-all" href="{{ route('staff.equipment-repairs.show', $record->id) }}">
                            {{ $record->label }} · {{ $record->public_reference }} · {{ __('Occurrence :number', ['number' => $record->sequence]) }}
                        </a>
                        <p>{{ __('Damage awaiting inspection or repair') }}</p>
                    </li>
                @empty
                    <li class="py-4">{{ __('No damaged equipment awaits resolution in your assigned pools.') }}</li>
                @endforelse
            </ul>
            {{ $records->links() }}
        </div></div>
    @else
        @php
            $columns = 'md:grid-cols-[minmax(0,1.5fr)_minmax(6rem,.55fr)_minmax(0,1fr)_6.75rem]';
        @endphp
        <div class="availability-page">
            <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
                <a class="availability-back" href="{{ route('dashboard') }}"><span aria-hidden="true">&larr;</span> {{ __('Back to dashboard') }}</a>
                <h1>{{ __('Equipment loan closures') }}</h1>
                <p class="mt-3 max-w-2xl text-stone-700">{{ __('Review fully received loans in your assigned pools. A loan can close once all condition issues are resolved.') }}</p>

                @if ($records->isNotEmpty())
                    <div aria-hidden="true" class="mt-8 hidden gap-x-5 border-y border-[#d8d8cf] py-3 text-sm font-semibold text-stone-600 md:grid {{ $columns }}">
                        <span>{{ __('Equipment') }}</span>
                        <span>{{ __('Units received') }}</span>
                        <span>{{ __('Closure status') }}</span>
                    </div>
                    <ul role="list" aria-label="{{ __('Loans awaiting closure') }}" class="mt-6 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf] md:mt-0 md:border-t-0">
                        @foreach ($records as $record)
                            <li class="grid min-w-0 gap-x-5 gap-y-3 py-5 {{ $columns }}">
                                <div class="min-w-0">
                                    <p id="equipment-{{ $record->id }}" class="text-lg font-semibold [overflow-wrap:anywhere]">{{ $record->label }}</p>
                                    <p id="reference-{{ $record->id }}" class="mt-1 text-sm text-stone-600">
                                        {{ __('Occurrence :number', ['number' => $record->sequence]) }} &middot; {{ __('Reference') }}
                                        <span class="block font-mono [overflow-wrap:anywhere]">{{ $record->public_reference }}</span>
                                    </p>
                                </div>
                                <p>
                                    <span class="block text-sm text-stone-600 md:sr-only">{{ __('Units received') }}</span>
                                    <span class="font-semibold tabular-nums">{{ __(':received of :released', ['received' => $record->returned_good + $record->returned_damaged, 'released' => $record->released_qty]) }}</span>
                                </p>
                                <div>
                                    <span class="sr-only">{{ __('Closure status') }}</span>
                                    @if ($record->open_issues > 0)
                                        <span class="inline-block rounded-full bg-amber-50 px-2.5 py-1 text-sm font-semibold text-amber-900">{{ __('Awaiting condition resolution') }}</span>
                                        <p class="mt-1 text-sm text-stone-600">{{ trans_choice('1 unresolved issue|:count unresolved issues', $record->open_issues, ['count' => $record->open_issues]) }}</p>
                                    @else
                                        <span class="inline-block rounded-full bg-emerald-50 px-2.5 py-1 text-sm font-semibold text-emerald-800">{{ __('Ready for closure review') }}</span>
                                    @endif
                                </div>
                                <a href="{{ route('staff.equipment-closures.show', $record->id) }}" aria-describedby="equipment-{{ $record->id }} reference-{{ $record->id }}"
                                   class="inline-flex min-h-11 items-center gap-1.5 justify-self-start self-start whitespace-nowrap font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900">
                                    {{ __('Review loan') }} <span aria-hidden="true">&rarr;</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                    @if ($records->hasPages())
                        <div class="mt-5">{{ $records->links() }}</div>
                    @endif
                @else
                    <div class="mt-8 border-y border-[#d8d8cf] py-5">
                        @if (request()->filled('cursor'))
                            <p class="font-semibold">{{ __('No loans on this page.') }}</p>
                            <a href="{{ route('staff.equipment-closures.index') }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Back to first page') }}</a>
                        @else
                            <p class="font-semibold">{{ __('No fully received loans await closure in your assigned pools.') }}</p>
                            <p class="mt-1 text-sm text-stone-600">{{ __('A loan appears here after its final unit is received.') }}</p>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    @endif
</x-app-layout>
