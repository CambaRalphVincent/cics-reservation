<x-app-layout>
    <x-slot name="header">
        <h1 class="text-2xl font-semibold tracking-tight text-gray-900">{{ __('Dashboard') }}</h1>
    </x-slot>

    @php
        $actor = auth()->user();
        $equipment = app(\App\Services\EquipmentDecisionAccess::class);
        $canReconcileShelf = $equipment->shortagePools($actor)?->exists();

        $sections = array_filter([
            'Request review' => array_filter([
                'staff.room-decisions.index' => app(\App\Services\RoomDecisionAccess::class)->canOpenQueue($actor) ? 'Review assigned room requests' : null,
                'staff.equipment-decisions.index' => $equipment->canOpenQueue($actor) ? 'Review assigned equipment requests' : null,
            ]),
            'Equipment custody' => array_filter([
                'staff.equipment-releases.index' => $equipment->releasablePools($actor)?->exists() ? 'Release assigned equipment' : null,
                'staff.equipment-returns.index' => $equipment->receivablePools($actor)?->exists() ? 'Receive assigned equipment returns' : null,
                'staff.equipment-closures.index' => $equipment->closablePools($actor)?->exists() ? 'Review equipment loan closures' : null,
                'staff.equipment-no-shows.index' => $equipment->noShowPools($actor)?->exists() ? 'Review closed pickup windows' : null,
                'staff.equipment-overdue.index' => $equipment->overduePools($actor)?->exists() ? 'View overdue equipment' : null,
                'staff.equipment-missing.index' => $equipment->missingPools($actor)?->exists() ? 'Record missing equipment' : null,
                'staff.equipment-recoveries.index' => $equipment->recoverablePools($actor)?->exists() ? 'Recover missing equipment' : null,
                'staff.equipment-repairs.index' => $equipment->conditionPools($actor)?->exists() ? 'Resolve damaged equipment' : null,
                'staff.equipment-receipt-corrections.index' => $equipment->correctablePools($actor)?->exists() ? 'Correct equipment receipts' : null,
                'staff.equipment-shortages.index' => $canReconcileShelf ? 'Review equipment shortages' : null,
                'staff.equipment-shelf-counts.index' => $canReconcileShelf ? 'Reconcile equipment shelf counts' : null,
            ]),
            'Administration' => array_filter([
                'rooms.index' => app(\App\Services\CurrentAdministrativeAccess::class)->allows($actor, 'resource.manage') ? 'Manage room catalog' : null,
                'eligibility.index' => app(\App\Services\EligibilityAccess::class)->allows($actor) ? 'Review requester eligibility' : null,
                'affiliations.index' => app(\App\Services\AffiliationAccess::class)->allows($actor) ? 'Manage affiliation catalog' : null,
                'memberships.index' => app(\App\Services\MembershipAccess::class)->allows($actor) ? 'Manage memberships' : null,
            ]),
        ]);
    @endphp

    <div class="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
        @foreach (['room_decision_status', 'equipment_decision_status', 'equipment_release_status'] as $flashKey)
            @if (session($flashKey))
                <p class="rounded-lg border border-green-200 bg-green-50 px-4 py-3 text-sm text-green-800" role="status">{{ session($flashKey) }}</p>
            @endif
        @endforeach

        <section aria-labelledby="your-reservations" class="rounded-xl bg-indigo-950 p-5 text-white shadow-sm sm:p-7">
            <h2 id="your-reservations" class="text-2xl font-semibold tracking-tight">{{ __('Your reservations') }}</h2>
            @if ($actor->eligibility_state === 'pending')
                <p class="mt-3 flex flex-wrap items-center gap-2 text-sm">
                    {{ __('Requester eligibility') }}
                    <strong class="rounded-md bg-amber-100 px-2 py-1 text-amber-900">{{ __('Pending approval') }}</strong>
                </p>
            @endif
            <p class="mt-2 max-w-2xl text-sm leading-6 text-indigo-100">
                @if ($actor->eligibility_state === 'confirmed')
                    {{ __('Your email is verified and your eligibility is confirmed.') }}
                @elseif ($actor->eligibility_state === 'withdrawn')
                    {{ __('Your eligibility is withdrawn. New reservations are unavailable. Existing records are retained.') }}
                @elseif ($actor->eligibility_state === 'pending')
                    {{ __('Your email is verified. You can check availability while an administrator reviews your eligibility.') }}
                @else
                    {{ __('Your account eligibility requires administrator review.') }}
                @endif
            </p>
            <ul class="mt-5 grid gap-3 sm:grid-cols-3">
                @foreach (['availability.rooms' => 'View room availability', 'availability.equipment' => 'View equipment availability', 'reservations.index' => 'My reservations'] as $routeName => $label)
                    <li>
                        <a href="{{ route($routeName) }}" class="flex h-full items-center justify-between gap-3 rounded-lg bg-white px-4 py-3 font-semibold text-indigo-900 hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-white">
                            {{ __($label) }} <span aria-hidden="true">&rarr;</span>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>

        @foreach ($sections as $title => $links)
            <section aria-labelledby="work-section-{{ $loop->index }}" class="rounded-xl border border-gray-200 bg-white p-5 shadow-sm sm:p-7">
                <h2 id="work-section-{{ $loop->index }}" class="text-xl font-semibold tracking-tight text-gray-900">{{ __($title) }}</h2>
                <ul class="mt-4 grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    @foreach ($links as $routeName => $label)
                        <li>
                            <a href="{{ route($routeName) }}" class="flex h-full items-center justify-between gap-3 rounded-lg border border-gray-200 px-4 py-3 text-sm font-semibold text-indigo-800 hover:border-indigo-300 hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">
                                {{ __($label) }} <span aria-hidden="true">&rarr;</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
    </div>
</x-app-layout>
