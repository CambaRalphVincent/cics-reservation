@php
    $kind = $decisionKind ?? 'room';
    $isEquipment = $kind === 'equipment';
    $searchQuery = $search === '' ? [] : ['q' => $search];
    $filters = ['state' => $state, ...$searchQuery];
    $returnQuery = [...$filters, 'queue_cursor' => $requests->cursor()?->encode()];
    $manila = static fn ($time) => \App\Services\RoomBookingPolicy::utc($time)->setTimezone('Asia/Manila');
@endphp
<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route('dashboard') }}"><span aria-hidden="true">&larr;</span> {{ __('Back to dashboard') }}</a>
            <h1>{{ $kind === 'equipment' ? __('Assigned equipment requests') : __('Assigned room requests') }}</h1>

            <nav aria-label="{{ __('Request status') }}" class="mt-7 grid grid-cols-2 gap-1 border-b border-[#d8d8cf] sm:flex sm:flex-wrap">
                @foreach ($states as $option)
                    <a href="{{ route("staff.{$kind}-decisions.index", ['state' => $option, ...$searchQuery]) }}" @if ($state === $option) aria-current="page" @endif
                       class="inline-flex min-h-11 items-center justify-center border-b-2 px-3 py-2 font-semibold hover:bg-indigo-50 {{ $state === $option ? 'border-indigo-700 bg-indigo-50 text-indigo-800' : 'border-transparent text-stone-700' }}">
                        {{ $option === 'all' ? __('All statuses') : __(ucfirst($option)) }}
                    </a>
                @endforeach
            </nav>

            <form role="search" aria-label="{{ __('Assigned requests') }}" method="get" action="{{ route("staff.{$kind}-decisions.index") }}"
                  class="flex flex-wrap items-end gap-3 border-b border-[#d8d8cf] py-4">
                <input type="hidden" name="state" value="{{ $state }}">
                <div class="w-full min-w-0 sm:w-auto sm:flex-1">
                    <label for="request-search" class="block font-semibold">{{ $isEquipment ? __('Search by equipment, requester, or reference') : __('Search by room, requester, or reference') }}</label>
                    <input id="request-search" type="search" name="q" maxlength="255" value="{{ $search }}" aria-describedby="search-hint"
                           class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                </div>
                <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Search') }}</button>
                @if ($search !== '')
                    <a href="{{ route("staff.{$kind}-decisions.index", ['state' => $state]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Clear search') }}</a>
                @endif
                <p id="search-hint" class="w-full text-sm text-stone-600">{{ __('Enter part of a name or paste the full request reference.') }}</p>
            </form>

            @if ($requests->isNotEmpty())
                <ul role="list" aria-label="{{ __('Requests') }}" class="divide-y divide-[#d8d8cf] border-b border-[#d8d8cf]">
                    @foreach ($requests as $record)
                        @php $saved = json_decode($record->snapshots, true, 512, JSON_THROW_ON_ERROR); @endphp
                        <li class="grid min-w-0 gap-y-3 py-5 md:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)] md:gap-x-8">
                            <div class="min-w-0">
                                <a href="{{ route("staff.{$kind}-decisions.show", ['reservation' => $record->id, ...$returnQuery]) }}" aria-describedby="requester-{{ $record->id }} request-reference-{{ $record->id }}"
                                   class="inline-flex min-h-11 max-w-full items-center gap-2 rounded-sm text-lg font-semibold text-indigo-700 underline underline-offset-4 hover:text-indigo-900">
                                    <span class="min-w-0 [overflow-wrap:anywhere]">{{ $saved['resource_label'] }}</span><span aria-hidden="true">&rarr;</span>
                                </a>
                                @if ($state === 'all')
                                    <span class="inline-block rounded-full bg-stone-100 px-2 py-1 text-xs font-semibold text-stone-800">{{ __(ucfirst($record->effective_state)) }}</span>
                                @endif
                                <dl class="space-y-1 text-sm [overflow-wrap:anywhere]">
                                    <div id="requester-{{ $record->id }}">
                                        <dt class="inline text-stone-600">{{ __('Requested by') }}</dt>
                                        <dd class="inline font-medium">{{ $saved['requester_name'] }}</dd>
                                    </div>
                                    <div>
                                        <dt class="inline text-stone-600">{{ __('Affiliation') }}</dt>
                                        <dd class="inline">{{ $saved['affiliation_name'] }}</dd>
                                    </div>
                                </dl>
                            </div>
                            <dl class="min-w-0 space-y-2 text-sm md:pt-2">
                                <div>
                                    <dt class="text-stone-600">{{ $isEquipment ? __('Pickup and return (Manila time)') : __('Requested schedule (Manila time)') }}</dt>
                                    @forelse ($schedules->get($record->id, []) as $occurrence)
                                        @php
                                            $start = $manila($occurrence->starts_at);
                                            $end = $manila($occurrence->ends_at);
                                        @endphp
                                        <dd class="font-semibold">
                                            @if ($isEquipment)<span>{{ __('Pick up') }}</span>@endif
                                            <time datetime="{{ $start->toAtomString() }}">{{ $start->format('D, j M Y · g:i A') }}</time>
                                            {{ $isEquipment ? __('· Return by') : __('to') }}
                                            <time datetime="{{ $end->toAtomString() }}">{{ $end->format($start->isSameDay($end) ? 'g:i A' : 'D, j M Y · g:i A') }}</time>
                                            @if (in_array($occurrence->state, ['excluded', 'cancelled'], true) && $occurrence->state !== $record->effective_state)
                                                <span class="font-normal">({{ __(ucfirst($occurrence->state)) }})</span>
                                            @endif
                                        </dd>
                                    @empty
                                        <dd>{{ __('Schedule unavailable') }}</dd>
                                    @endforelse
                                </div>
                                @if ($record->effective_state === 'pending')
                                    @php $expiry = $manila($record->fixed_expiry); @endphp
                                    <div>
                                        <dt class="text-stone-600">{{ __('Hold expires (Manila time)') }}</dt>
                                        <dd class="font-semibold"><time datetime="{{ $expiry->toAtomString() }}">{{ $expiry->format('D, j M Y · g:i A') }}</time></dd>
                                    </div>
                                @endif
                                <div id="request-reference-{{ $record->id }}">
                                    <dt class="text-stone-600">{{ __('Reference') }}</dt>
                                    <dd class="font-mono text-sm [overflow-wrap:anywhere]">{{ $record->public_reference }}</dd>
                                </div>
                            </dl>
                        </li>
                    @endforeach
                </ul>
                @if ($requests->hasPages())
                    <div class="mt-5">{{ $requests->links() }}</div>
                @endif
            @elseif ($requests->cursor())
                <p class="mt-6 font-semibold">{{ __('No requests on this page.') }}</p>
                <a href="{{ route("staff.{$kind}-decisions.index", $filters) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Back to first page') }}</a>
            @elseif ($search !== '')
                <p class="mt-6 font-semibold">{{ $state === 'all' ? __('No assigned requests match your search.') : __('No :state requests match your search.', ['state' => $state]) }}</p>
            @elseif ($state === 'all')
                <p class="mt-6 font-semibold">{{ $isEquipment ? __('No requests for your assigned equipment.') : __('No requests for your assigned rooms.') }}</p>
            @else
                <p class="mt-6 font-semibold">{{ $kind === 'equipment'
                    ? __('No :state requests for your assigned equipment.', ['state' => $state])
                    : __('No :state requests for your assigned rooms.', ['state' => $state]) }}</p>
            @endif
        </div>
    </div>
</x-app-layout>
