<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-800 leading-tight">
            {{ __('Requester eligibility') }}
        </h2>
    </x-slot>

    <div class="py-12">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8">
            <div class="bg-white shadow-sm sm:rounded-lg p-6 space-y-6">
                <p class="text-sm text-gray-600">
                    {{ __('Review synthetic account evidence before confirming or withdrawing requester eligibility. Email verification and affiliation confirmation remain separate.') }}
                </p>

                <form method="get" action="{{ route('eligibility.index') }}" class="flex flex-wrap items-end gap-4">
                    <div>
                        <x-input-label for="state" :value="__('Eligibility state')" />
                        <select id="state" name="state" class="mt-1 border-gray-300 rounded-md shadow-sm focus:border-indigo-500 focus:ring-indigo-500">
                            @foreach (['ready' => __('Ready for review'), 'pending' => __('All pending'), 'confirmed' => __('Confirmed'), 'withdrawn' => __('Withdrawn')] as $value => $label)
                                <option value="{{ $value }}" @selected($state === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <x-primary-button>{{ __('Show accounts') }}</x-primary-button>
                </form>

                @if ($state === 'ready')
                    <p class="text-sm text-gray-600">{{ __('Verified accounts waiting for your eligibility review. Your own account is excluded.') }}</p>
                @endif

                <div class="overflow-x-auto">
                    <table class="min-w-full text-left text-sm">
                        <thead>
                            <tr class="border-b">
                                <th scope="col" class="py-3 pe-4">{{ __('Name') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Email') }}</th>
                                <th scope="col" class="py-3 pe-4">{{ __('Email verified') }}</th>
                                <th scope="col" class="py-3">{{ __('Review') }}</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($users as $user)
                                <tr class="border-b">
                                    <td class="py-3 pe-4">{{ $user->name }}</td>
                                    <td class="py-3 pe-4 break-all">{{ $user->email }}</td>
                                    <td class="py-3 pe-4">{{ $user->hasVerifiedEmail() ? __('Yes') : __('No') }}</td>
                                    <td class="py-3">
                                        <a href="{{ route('eligibility.show', ['user' => $user->getKey()]) }}" class="underline text-indigo-700">
                                            {{ __('Review account') }}<span class="sr-only">: {{ $user->name }}</span>
                                        </a>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="4" class="py-4 text-gray-600">{{ __('No accounts in this state.') }}</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>

                {{ $users->links() }}
            </div>
        </div>
    </div>
</x-app-layout>
