@unless ($showScheduleHints ?? false)
    <p class="text-sm text-gray-600">{{ __('All times are in Manila time. On working weekdays, pick up between 8:00 AM and 4:59 PM and return between 8:00 AM and 5:00 PM. Return within three calendar days of pickup.') }}</p>
@endunless
@foreach (['pickup' => __('Pickup'), 'due' => __('Return due')] as $prefix => $label)
    <fieldset class="min-w-0 space-y-2" @if ($showScheduleHints ?? false) aria-describedby="{{ $prefix }}-hint" @endif>
        <legend class="font-medium">{{ $label }}</legend>
        @if ($showScheduleHints ?? false)
            <p id="{{ $prefix }}-hint" class="text-sm text-stone-600">
                {{ $prefix === 'pickup'
                    ? __('Pick up on a working weekday between 8:00 AM and 4:59 PM.')
                    : __('Return on a working weekday between 8:00 AM and 5:00 PM, within three calendar days of pickup.') }}
            </p>
        @endif
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="min-w-0">
                <x-input-label for="{{ $prefix }}_date" :value="__('Date')" />
                <x-text-input id="{{ $prefix }}_date" name="{{ $prefix }}_date" type="date" :value="$field($prefix.'_date')" required :class="$controlClass ?? 'mt-1 block w-full'" />
            </div>
            <div class="min-w-0">
                <x-input-label for="{{ $prefix }}_time" :value="__('Time')" />
                <x-text-input id="{{ $prefix }}_time" name="{{ $prefix }}_time" type="time" min="08:00" :max="$prefix === 'pickup' ? '16:59' : '17:00'" step="60" :value="$field($prefix.'_time')" required :class="$controlClass ?? 'mt-1 block w-full'" />
            </div>
        </div>
    </fieldset>
@endforeach
