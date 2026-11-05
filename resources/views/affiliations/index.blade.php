<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">{{ __('Affiliation catalog') }}</h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <p class="text-sm text-gray-600">{{ __('Maintain synthetic organizations, departments and adviser or head names. Catalog changes do not confirm memberships or requester eligibility.') }}</p>
                <a href="{{ route('affiliations.create') }}" class="block text-sm underline text-indigo-700">{{ __('Create affiliation') }}</a>

                <form method="get" action="{{ route('affiliations.index') }}" class="flex flex-wrap items-end gap-4">
                    <div>
                        <x-input-label for="state" :value="__('Catalog state')" />
                        <select id="state" name="state" class="mt-1 border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            <option value="inactive" @selected($state === 'inactive')>{{ __('Inactive') }}</option>
                            <option value="active" @selected($state === 'active')>{{ __('Active') }}</option>
                        </select>
                    </div>
                    <x-primary-button>{{ __('Show affiliations') }}</x-primary-button>
                </form>

                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead>
                            <tr class="border-b">
                                <th scope="col" class="py-3 pe-4">{{ __('Name') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Kind') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Adviser or head') }}</th>
                                <th scope="col" class="py-3">{{ __('Review') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($affiliations as $affiliation)
                                <tr class="border-b">
                                    <td class="py-3 pe-4 break-words">{{ $affiliation->name }}</td>
                                    <td class="py-3 pe-4">{{ ucfirst($affiliation->kind) }}</td>
                                    <td class="py-3 pe-4 break-words">{{ $affiliation->adviser_or_head_name }}</td>
                                    <td class="py-3">
                                        <a href="{{ route('affiliations.show', ['affiliation' => $affiliation->id]) }}" class="underline text-indigo-700">
                                            {{ __('Review affiliation') }}<span class="sr-only">: {{ $affiliation->name }}</span>
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="4" class="py-4 text-gray-600">{{ __('No affiliations in this state.') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $affiliations->links() }}
            </div>
        </div>
    </div>
</x-app-layout>
