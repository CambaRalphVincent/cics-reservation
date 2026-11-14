<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Affiliation memberships') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <p class="text-sm text-gray-600">{{ __('Review membership confirmations separately from email verification and requester eligibility. A confirmed membership alone does not make an account ready to reserve.') }}</p>
                <a href="{{ route('memberships.create') }}" class="block text-sm underline text-indigo-700">{{ __('Add membership') }}</a>

                <form method="get" action="{{ route('memberships.index') }}" class="flex flex-wrap items-end gap-4">
                    <div>
                        <x-input-label for="state" :value="__('Membership state')" />
                        <select id="state" name="state" class="mt-1 border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="pending" @selected($state === 'pending')>{{ __('Pending') }}</option>
                            <option value="confirmed" @selected($state === 'confirmed')>{{ __('Confirmed') }}</option>
                            <option value="withdrawn" @selected($state === 'withdrawn')>{{ __('Withdrawn') }}</option>
                        </select>
                    </div>
                    <x-primary-button>{{ __('Show memberships') }}</x-primary-button>
                </form>

                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead><tr class="border-b">
                            <th scope="col" class="py-3 pe-4">{{ __('Account') }}</th>
                            <th scope="col" class="py-3 pe-4">{{ __('Affiliation') }}</th>
                            <th scope="col" class="py-3 pe-4">{{ __('Membership') }}</th>
                            <th scope="col" class="py-3 pe-4">{{ __('Catalog state') }}</th>
                            <th scope="col" class="py-3">{{ __('Review') }}</th>
                        </tr></thead>
                        <tbody>
                            @forelse ($memberships as $membership)
                                <tr class="border-b">
                                    <td class="py-3 pe-4 break-words">{{ $membership->member_name }}<span class="block text-gray-600">{{ $membership->member_email }}</span></td>
                                    <td class="py-3 pe-4 break-words">{{ $membership->affiliation_name }}<span class="block text-gray-600">{{ ucfirst($membership->kind) }}</span></td>
                                    <td class="py-3 pe-4">{{ ucfirst($state) }}</td>
                                    <td class="py-3 pe-4">{{ (string) $membership->active === '1' ? __('Active') : ((string) $membership->active === '0' ? __('Inactive') : __('Requires review')) }}</td>
                                    <td class="py-3"><a href="{{ route('memberships.show', ['membership' => $membership->id]) }}" class="underline text-indigo-700">{{ __('Review membership') }}<span class="sr-only">: {{ $membership->member_name }}, {{ $membership->affiliation_name }}</span></a></td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="py-4 text-gray-600">{{ __('No memberships in this state.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                {{ $memberships->links() }}
            </div>
        </div>
    </div>
</x-app-layout>
