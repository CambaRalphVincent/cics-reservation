@php
    $requestForm = $requestForm ?? false;
    $labelClass = $requestForm ? 'block font-semibold' : 'block text-sm font-medium text-gray-700';
    $periods = [
        'pickup' => [__('Pick up'), __('Pickup date'), __('Pickup time')],
        'due' => [__('Return by'), __('Return by (date)'), __('Return by (time)')],
    ];
    $hints = [
        'pickup' => __('Choose when you’ll collect the equipment. Pickup hours are 8:00 AM to 4:59 PM on working weekdays.'),
        'due' => __('Bring the equipment back by the date and time you choose. Return hours are 8:00 AM to 5:00 PM on working weekdays.'),
    ];
@endphp
@unless ($requestForm)
    <p id="equipment-filing-deadline" class="text-sm text-gray-600">{{ __('All times are in Manila time. To request equipment, submit by 5:00 PM on the third working day before pickup.') }}</p>
@endunless
@foreach ($periods as $prefix => [$legend, $dateLabel, $timeLabel])
    <fieldset @class(['min-w-0', 'space-y-2' => ! $requestForm])>
        <legend class="{{ $requestForm ? 'sr-only' : 'font-medium' }}">{{ $legend }}</legend>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <div class="min-w-0">
                <label for="{{ $prefix }}_date" class="{{ $labelClass }}">{{ $requestForm ? $dateLabel : __('Date') }}</label>
                <x-text-input id="{{ $prefix }}_date" name="{{ $prefix }}_date" type="date" :value="$field($prefix.'_date')" required
                              :class="$controlClass ?? 'mt-1 block w-full'"
                              :aria-describedby="$prefix === 'pickup' ? 'pickup-hint equipment-filing-deadline' : 'due-hint equipment-return-limit'" />
            </div>
            <div class="min-w-0">
                <label for="{{ $prefix }}_time" class="{{ $labelClass }}">{{ $requestForm ? $timeLabel : __('Time') }}</label>
                <x-text-input id="{{ $prefix }}_time" name="{{ $prefix }}_time" type="time" min="08:00" :max="$prefix === 'pickup' ? '16:59' : '17:00'" step="60" :value="$field($prefix.'_time')" required
                              :class="$controlClass ?? 'mt-1 block w-full'" :aria-describedby="$prefix.'-hint'" />
            </div>
        </div>
        @unless ($requestForm)
            <p id="{{ $prefix }}-hint" class="text-sm text-stone-600">{{ $hints[$prefix] }}</p>
        @endunless
    </fieldset>
@endforeach

@if ($requestForm)
    <div class="space-y-1 text-sm text-stone-600">
        @foreach ($hints as $prefix => $hint)
            <p id="{{ $prefix }}-hint">{{ $hint }}</p>
        @endforeach
    </div>
@endif

<div id="equipment-return-limit" class="col-span-full max-w-prose border-l-2 border-indigo-700 pl-3 text-sm text-stone-700">
    <p class="font-semibold text-stone-900">{{ __('Return within 3 calendar days of pickup') }}</p>
    <p class="mt-1">{{ __('You can return equipment the same day. The day after pickup is day 1. Weekends and holidays count.') }}</p>
    <p class="mt-1">{{ __('For a Friday pickup, the latest return is Monday at 5:00 PM if the office is open. If Monday is closed all day, return on Friday or choose a later pickup.') }}</p>
</div>
