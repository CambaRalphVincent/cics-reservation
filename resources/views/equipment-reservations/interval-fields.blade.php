<p class="text-sm text-gray-600">{{ __('All times are in Manila time. On working weekdays, pick up between 8:00 AM and 4:59 PM and return between 8:00 AM and 5:00 PM. Return within three calendar days of pickup.') }}</p>
@foreach (['pickup' => __('Pickup'), 'due' => __('Return due')] as $prefix => $label)
    <fieldset class="space-y-2">
        <legend class="font-medium">{{ $label }}</legend>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div>
                <x-input-label for="{{ $prefix }}_date" :value="__('Date')" />
                <x-text-input id="{{ $prefix }}_date" name="{{ $prefix }}_date" type="date" :value="$field($prefix.'_date')" required class="mt-1 block w-full" />
            </div>
            <div>
                <x-input-label for="{{ $prefix }}_time" :value="__('Time')" />
                <x-text-input id="{{ $prefix }}_time" name="{{ $prefix }}_time" type="time" min="08:00" :max="$prefix === 'pickup' ? '16:59' : '17:00'" step="60" :value="$field($prefix.'_time')" required class="mt-1 block w-full" />
            </div>
        </div>
    </fieldset>
@endforeach
