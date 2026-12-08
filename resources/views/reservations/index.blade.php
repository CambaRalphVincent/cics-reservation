<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto w-[min(70rem,calc(100%_-_clamp(2.25rem,10vw,8rem)))]">
            <header class="flex flex-wrap items-center justify-between gap-x-8 gap-y-4">
                <h1>{{ __('My reservations') }}</h1>
                @if ($canStartRequest)
                    <div class="flex flex-wrap gap-2">
                        <a class="availability-button" href="{{ route('reservations.create') }}">{{ __('New room request') }}</a>
                        <a class="inline-flex min-h-11 items-center rounded-md border border-indigo-700 px-4 py-2 font-semibold text-indigo-700 hover:bg-indigo-50" href="{{ route('equipment-reservations.create') }}">{{ __('New equipment request') }}</a>
                    </div>
                @endif
            </header>

            @unless ($canStartRequest)
                <p class="dashboard-note">{{ __('You can view your saved requests. To make a new request, you need a verified email, confirmed requester eligibility, and a confirmed membership in an active department or organization.') }}</p>
            @endunless
            <nav class="mt-3 flex flex-wrap gap-x-6" aria-label="{{ __('Check availability') }}">
                <a class="dashboard-secondary" href="{{ route('availability.rooms') }}">{{ __('Room availability') }} <span aria-hidden="true">&rarr;</span></a>
                <a class="dashboard-secondary" href="{{ route('availability.equipment') }}">{{ __('Equipment availability') }} <span aria-hidden="true">&rarr;</span></a>
            </nav>

            <div class="mt-6 border-t border-[#d8d8cf] sm:mt-8">
                @if ($reservations->isEmpty())
                    <p class="border-b border-[#d8d8cf] py-8 text-lg">{{ __('You have no saved reservations.') }}</p>
                @else
                    <div aria-hidden="true" class="hidden grid-cols-[minmax(0,1fr)_10rem_12rem] gap-x-5 border-b border-[#d8d8cf] px-3 py-3 text-sm font-semibold text-stone-600 md:grid">
                        <span>{{ __('Room or equipment') }}</span>
                        <span>{{ __('Status') }}</span>
                        <span>{{ __('Submitted (Manila)') }}</span>
                    </div>
                    <ul aria-label="{{ __('Saved reservations') }}" class="divide-y divide-[#d8d8cf] border-b border-[#d8d8cf]">
                        @foreach ($reservations as $reservation)
                            @php
                                $saved = json_decode($reservation->snapshots, true, 512, JSON_THROW_ON_ERROR);
                                $isEquipment = ($saved['resource_kind'] ?? null) === 'equipment';
                                $state = $reservation->decision_state;
                                if ($state === 'pending' && \App\Services\RoomBookingPolicy::utc($reservation->fixed_expiry)->lte(now()->utc())) {
                                    $state = 'expired';
                                }
                                $statusColor = match ($state) {
                                    'approved' => 'bg-green-100 text-green-900',
                                    'pending' => 'bg-amber-100 text-amber-900',
                                    'rejected' => 'bg-red-100 text-red-900',
                                    default => 'bg-gray-100 text-gray-800',
                                };
                                $submitted = \App\Services\RoomBookingPolicy::utc($reservation->submitted_at)->setTimezone('Asia/Manila');
                            @endphp
                            <li class="grid gap-y-2 px-3 py-4 md:grid-cols-[minmax(0,1fr)_10rem_12rem] md:items-center md:gap-x-5">
                                <a class="group grid min-h-11 min-w-0 content-center gap-1 rounded-sm" href="{{ route('reservations.show', ['reservation' => $reservation->id]) }}">
                                    <span class="flex flex-wrap items-baseline gap-x-3 gap-y-1">
                                        <span class="text-lg font-semibold text-indigo-700 [overflow-wrap:anywhere] group-hover:underline">
                                            {{ $saved['resource_label'] }} <span aria-hidden="true">&rarr;</span>
                                        </span>
                                        <span class="text-sm text-stone-700">
                                            @if ($isEquipment)
                                                {{ __('Equipment') }} &middot; {{ trans_choice(':count unit|:count units', $reservation->requested_qty, ['count' => $reservation->requested_qty]) }}
                                            @else
                                                {{ __('Room') }}
                                            @endif
                                        </span>
                                    </span>
                                    <span class="text-sm text-stone-600">
                                        {{ __('Reference') }} <span class="font-mono text-xs [overflow-wrap:anywhere]">{{ $reservation->public_reference }}</span>
                                    </span>
                                </a>
                                <div>
                                    <span class="sr-only">{{ __('Status') }}</span>
                                    <span class="inline-block rounded-full px-3 py-1 text-sm font-semibold {{ $statusColor }}">{{ $state === 'pending' ? __('Pending approval') : __(ucfirst($state)) }}</span>
                                </div>
                                <div class="text-sm tabular-nums text-stone-700">
                                    <span class="md:sr-only">{{ __('Submitted (Manila)') }}</span>
                                    <time datetime="{{ $submitted->toIso8601String() }}">
                                        <span class="whitespace-nowrap">{{ $submitted->format('M j, Y') }}</span>
                                        &middot; <span class="whitespace-nowrap">{{ $submitted->format('g:i A') }}</span>
                                    </time>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($reservations->hasPages())
                    <div class="mt-6">{{ $reservations->links() }}</div>
                @endif
            </div>
        </div>
    </div>
</x-app-layout>
