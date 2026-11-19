<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('New room request') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        @php $draft = $draft ?? []; $field = static function ($name, $default = '') use ($draft) { $value = array_key_exists($name, $draft) ? $draft[$name] : old($name, $default); return is_string($value) ? $value : ''; }; @endphp
        <a class="underline text-indigo-700" href="{{ route('reservations.index') }}">{{ __('My reservations') }}</a>
        <p class="text-sm text-gray-600">{{ __('Request one room occurrence. All dates and times use Asia/Manila. Preview does not hold a room; availability is checked again when you submit.') }}</p>
        <x-input-error :messages="$errors->all()" />
        @foreach ($failure ?? [] as $message)<p class="text-red-700 text-sm" role="alert">{{ $message }}</p>@endforeach
        <form method="post" action="{{ route('reservations.preview') }}" class="space-y-5">
            @csrf
            <div><x-input-label for="resource_id" :value="__('Room')" /><select id="resource_id" name="resource_id" required class="mt-1 block w-full border-gray-300 rounded-md"><option value="">{{ __('Choose a room') }}</option>
                @if ($selectedResource && ! $resources->getCollection()->contains('id', $selectedResource->id))<option value="{{ $selectedResource->id }}" selected>{{ $selectedResource->label }}</option>@endif
                @foreach ($resources as $room)<option value="{{ $room->id }}" @selected($field('resource_id', request()->query('resource_id', '')) === (string) $room->id)>{{ $room->label }}</option>@endforeach</select></div>
            <div><x-input-label for="user_affiliation_id" :value="__('Confirmed affiliation')" /><select id="user_affiliation_id" name="user_affiliation_id" required class="mt-1 block w-full border-gray-300 rounded-md"><option value="">{{ __('Choose your affiliation') }}</option>
                @if ($selectedMembership && ! $memberships->getCollection()->contains('id', $selectedMembership->id))<option value="{{ $selectedMembership->id }}" selected>{{ $selectedMembership->name }} ({{ $selectedMembership->kind }})</option>@endif
                @foreach ($memberships as $membership)<option value="{{ $membership->id }}" @selected($field('user_affiliation_id') === (string) $membership->id)>{{ $membership->name }} ({{ $membership->kind }})</option>@endforeach</select>
            @if ($memberships->isEmpty())<p class="mt-2 text-sm text-gray-600">{{ __('No confirmed active affiliation appears on this page. An authorized administrator must confirm your membership before booking.') }}</p>@endif</div>
            <div><x-input-label for="date" :value="__('Date')" /><x-text-input type="date" id="date" name="date" :value="$field('date')" required class="mt-1 block w-full" /></div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4"><div><x-input-label for="start_time" :value="__('Start time')" /><x-text-input type="time" id="start_time" name="start_time" step="1800" :value="$field('start_time')" required class="mt-1 block w-full" /></div><div><x-input-label for="end_time" :value="__('End time')" /><x-text-input type="time" id="end_time" name="end_time" step="1800" :value="$field('end_time')" required class="mt-1 block w-full" /></div></div>
            <p class="text-sm text-gray-600">{{ __('Rooms operate Monday–Saturday, 07:00–19:00, for at most eight hours on one date. Start and end must be on the hour or half hour. Filing closes at 17:00 on the third preceding working day, excluding configured holidays.') }}</p>
            <div><x-input-label for="purpose" :value="__('Purpose')" /><textarea id="purpose" name="purpose" maxlength="2000" rows="4" required class="mt-1 block w-full border-gray-300 rounded-md">{{ $field('purpose') }}</textarea></div>
            <x-primary-button>{{ __('Preview room request') }}</x-primary-button>
        </form>
        <div class="space-y-4"><p class="text-sm text-gray-600">{{ __('More room or affiliation choices: changing pages starts a new form.') }}</p>{{ $resources->links() }}{{ $memberships->links() }}</div>
    </div></div></div>
</x-app-layout>
