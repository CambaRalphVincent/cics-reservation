<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('New equipment request') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        <a class="underline text-indigo-700" href="{{ route('availability.equipment') }}">{{ __('Equipment availability') }}</a>
        @foreach ($failure ?? [] as $message)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@endforeach
        @php $field = static fn (string $name): string => is_string($draft[$name] ?? null) ? $draft[$name] : ''; @endphp
        <form method="post" action="{{ route('equipment-reservations.preview') }}" class="space-y-5">
            @csrf
            <div>
                <x-input-label for="resource_id" :value="__('Equipment type')" />
                <select id="resource_id" name="resource_id" required class="mt-1 block w-full border-gray-300 rounded-md">
                    <option value="">{{ __('Choose equipment') }}</option>
                    @if ($selectedResource && ! $resources->getCollection()->contains('id', $selectedResource->id))
                        <option value="{{ $selectedResource->id }}" selected>{{ $selectedResource->label }}</option>
                    @endif
                    @foreach ($resources as $resource)
                        <option value="{{ $resource->id }}" @selected($field('resource_id') === (string) $resource->id)>{{ $resource->label }}</option>
                    @endforeach
                </select>
            </div>
            <div>
                <x-input-label for="user_affiliation_id" :value="__('Confirmed affiliation')" />
                <select id="user_affiliation_id" name="user_affiliation_id" required class="mt-1 block w-full border-gray-300 rounded-md">
                    <option value="">{{ __('Choose your affiliation') }}</option>
                    @if ($selectedMembership && ! $memberships->getCollection()->contains('id', $selectedMembership->id))
                        <option value="{{ $selectedMembership->id }}" selected>{{ $selectedMembership->name }} ({{ $selectedMembership->kind }})</option>
                    @endif
                    @foreach ($memberships as $membership)
                        <option value="{{ $membership->id }}" @selected($field('user_affiliation_id') === (string) $membership->id)>{{ $membership->name }} ({{ $membership->kind }})</option>
                    @endforeach
                </select>
                @if ($memberships->isEmpty() && ! $selectedMembership)<p class="mt-1 text-sm text-gray-600">{{ __('A confirmed membership in an active affiliation is required to borrow equipment.') }}</p>@endif
            </div>
            <div>
                <x-input-label for="requested_qty" :value="__('Requested quantity')" />
                <x-text-input id="requested_qty" name="requested_qty" type="number" min="1" step="1" :value="$field('requested_qty')" required class="mt-1 block w-full" />
            </div>
            @include('equipment-reservations.interval-fields')
            <p class="text-sm text-gray-600">{{ __('File by 17:00 on the third working day before pickup. Previewing checks the quantity available for the whole borrowing interval.') }}</p>
            <div>
                <x-input-label for="purpose" :value="__('Purpose')" />
                <textarea id="purpose" name="purpose" required maxlength="2000" rows="3" class="mt-1 block w-full border-gray-300 rounded-md">{{ $field('purpose') }}</textarea>
            </div>
            <x-primary-button>{{ __('Preview equipment request') }}</x-primary-button>
        </form>
        {{ $resources->links() }}
        {{ $memberships->links() }}
    </div></div></div>
</x-app-layout>
