<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Dashboard') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white overflow-hidden shadow-sm sm:rounded-lg">
                <div class="p-6 text-gray-900">
                    @if (auth()->user()->eligibility_state === 'confirmed')
                        {{ __('Your email is verified and your eligibility is confirmed.') }}
                    @elseif (auth()->user()->eligibility_state === 'withdrawn')
                        {{ __('Your eligibility is withdrawn. New reservations are unavailable. Existing records are retained.') }}
                    @elseif (auth()->user()->eligibility_state === 'pending')
                        {{ __('Your email is verified. Administrator eligibility confirmation is pending; email verification alone does not permit new reservations.') }}
                    @else
                        {{ __('Your account eligibility requires administrator review.') }}
                    @endif

                    <p class="mt-4"><a href="{{ route('availability.rooms') }}" class="text-sm underline text-indigo-700">{{ __('View room availability') }}</a></p>
                    <p class="mt-4"><a href="{{ route('availability.equipment') }}" class="text-sm underline text-indigo-700">{{ __('View equipment availability') }}</a></p>
                    <p class="mt-4"><a href="{{ route('reservations.index') }}" class="text-sm underline text-indigo-700">{{ __('My reservations') }}</a></p>
                    @if (session('room_decision_status'))
                        <p class="mt-4 text-green-700" role="status">{{ session('room_decision_status') }}</p>
                    @endif
                    @if (app(\App\Services\RoomDecisionAccess::class)->canOpenQueue(auth()->user()))
                        <p class="mt-4"><a href="{{ route('staff.room-decisions.index') }}" class="text-sm underline text-indigo-700">{{ __('Review assigned room requests') }}</a></p>
                    @endif
                    @if (session('equipment_decision_status'))
                        <p class="mt-4 text-green-700" role="status">{{ session('equipment_decision_status') }}</p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->canOpenQueue(auth()->user()))
                        <p class="mt-4"><a href="{{ route('staff.equipment-decisions.index') }}" class="text-sm underline text-indigo-700">{{ __('Review assigned equipment requests') }}</a></p>
                    @endif
                    @if (session('equipment_release_status'))
                        <p class="mt-4 text-green-700" role="status">{{ session('equipment_release_status') }}</p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->releasablePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-releases.index') }}" class="text-sm underline text-indigo-700">{{ __('Release assigned equipment') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->shortagePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-shortages.index') }}" class="text-sm underline text-indigo-700">{{ __('Review equipment shortages') }}</a></p>
                        <p class="mt-4"><a href="{{ route('staff.equipment-shelf-counts.index') }}" class="text-sm underline text-indigo-700">{{ __('Reconcile equipment shelf counts') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->overduePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-overdue.index') }}" class="text-sm underline text-indigo-700">{{ __('View overdue equipment') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->receivablePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-returns.index') }}" class="text-sm underline text-indigo-700">{{ __('Receive assigned equipment returns') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->missingPools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-missing.index') }}" class="text-sm underline text-indigo-700">{{ __('Record missing equipment') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->recoverablePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-recoveries.index') }}" class="text-sm underline text-indigo-700">{{ __('Recover missing equipment') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->conditionPools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-repairs.index') }}" class="text-sm underline text-indigo-700">{{ __('Resolve damaged equipment') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->correctablePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-receipt-corrections.index') }}" class="text-sm underline text-indigo-700">{{ __('Correct equipment receipts') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->closablePools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-closures.index') }}" class="text-sm underline text-indigo-700">{{ __('Review equipment loan closures') }}</a></p>
                    @endif
                    @if (app(\App\Services\EquipmentDecisionAccess::class)->noShowPools(auth()->user())?->exists())
                        <p class="mt-4"><a href="{{ route('staff.equipment-no-shows.index') }}" class="text-sm underline text-indigo-700">{{ __('Review closed pickup windows') }}</a></p>
                    @endif
                    @if (app(\App\Services\CurrentAdministrativeAccess::class)->allows(auth()->user(), 'resource.manage'))
                        <p class="mt-4"><a href="{{ route('rooms.index') }}" class="text-sm underline text-indigo-700">{{ __('Manage room catalog') }}</a></p>
                    @endif

                    @if (app(\App\Services\EligibilityAccess::class)->allows(auth()->user()))
                        <p class="mt-4">
                            <a href="{{ route('eligibility.index') }}" class="text-sm underline text-indigo-700">
                                {{ __('Review requester eligibility') }}
                            </a>
                        </p>
                    @endif

                    @if (app(\App\Services\AffiliationAccess::class)->allows(auth()->user()))
                        <p class="mt-4">
                            <a href="{{ route('affiliations.index') }}" class="text-sm underline text-indigo-700">
                                {{ __('Manage affiliation catalog') }}
                            </a>
                        </p>
                    @endif
                    @if (app(\App\Services\MembershipAccess::class)->allows(auth()->user()))
                        <p class="mt-4">
                            <a href="{{ route('memberships.index') }}" class="text-sm underline text-indigo-700">
                                {{ __('Manage memberships') }}
                            </a>
                        </p>
                    @endif
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
