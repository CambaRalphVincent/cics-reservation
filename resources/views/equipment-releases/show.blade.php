<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __($noShow ? 'Equipment pickup review' : 'Equipment handover') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-5">
        <a class="underline text-indigo-700" href="{{ route($noShow ? 'staff.equipment-no-shows.index' : 'staff.equipment-releases.index') }}">{{ __($noShow ? 'Review closed pickup windows' : 'Assigned equipment pickups') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        <dl class="space-y-3">
            <div><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-all">{{ $record->public_reference }}</dd></div>
            <div><dt class="font-medium">{{ __('Borrower at submission') }}</dt><dd>{{ $record->borrower }}</dd></div>
            <div><dt class="font-medium">{{ __('Equipment') }}</dt><dd>{{ $record->label }}</dd></div>
            <div><dt class="font-medium">{{ __('Approved quantity') }}</dt><dd>{{ $record->requested_qty }}</dd></div>
            <div><dt class="font-medium">{{ __('Pickup window (Manila)') }}</dt><dd>{{ __('Opens :start · Closes :end', ['start' => $pickup->format('d M Y H:i'), 'end' => $cutoff->format('H:i')]) }}</dd></div>
            <div><dt class="font-medium">{{ __('Return due (Manila)') }}</dt><dd>{{ $due->format('d M Y H:i') }}</dd></div>
            @if ($record->released_at !== null)
                <div><dt class="font-medium">{{ __('Released') }}</dt><dd>{{ trans_choice('{1} :count unit|[2,*] :count units', $record->released_qty) }} · {{ \Carbon\CarbonImmutable::parse($record->released_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }} {{ __('Manila') }}</dd></div>
            @endif
            @if ($record->no_show_at !== null)
                <div><dt class="font-medium">{{ __('Pickup outcome') }}</dt><dd>{{ __('Uncollected') }} · {{ \App\Services\RoomBookingPolicy::utc($record->no_show_at)->setTimezone('Asia/Manila')->format('d M Y H:i:s') }} Manila</dd></div>
                <div><dt class="font-medium">{{ __('Reason') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $record->no_show_reason }}</dd></div>
            @endif
        </dl>

        @foreach ($problems as $problem)<p class="text-red-700" role="alert">{{ $problem }}</p>@endforeach
        @if ($problems)
            <a class="block text-indigo-700 underline" href="{{ route($noShow ? 'staff.equipment-no-shows.show' : 'staff.equipment-releases.show', $record->id) }}">{{ __($noShow ? 'Review current pickup details' : 'Review current handover details') }}</a>
        @elseif ($record->released_at === null && $record->no_show_at === null)
            @if ($noShow && $now->gte($cutoff))
                <form method="post" action="{{ route('staff.equipment-no-shows.store', $record->id) }}" class="border-t pt-5 space-y-4">
                    @csrf
                    @foreach ($form as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <label for="no-show-reason" class="block font-medium">{{ __('Reason the pickup was uncollected') }}</label>
                    <textarea id="no-show-reason" name="reason" rows="3" required maxlength="1000" class="block w-full rounded-md border-gray-300"></textarea>
                    <x-primary-button>{{ __('Record as uncollected') }}</x-primary-button>
                </form>
            @elseif ($noShow)
                <p>{{ __('You can record an uncollected pickup when the pickup window closes.') }}</p>
            @elseif ($now->lt($pickup))
                <p>{{ __('The pickup window has not opened. Refresh this page at pickup.') }}</p>
            @elseif ($now->gte($cutoff))
                <p>{{ __('The pickup window has closed.') }}</p>
            @else
                <form method="post" action="{{ route('staff.equipment-releases.store', $record->id) }}" class="border-t pt-5 space-y-4">
                    @csrf
                    @foreach ($form as $name => $value)
                        <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                    @endforeach
                    <label class="flex items-start gap-2">
                        <input type="checkbox" name="confirm_release" value="1" required>
                        <span>{{ __('I confirm handover of the full approved quantity (:quantity) to this borrower.', ['quantity' => $record->requested_qty]) }}</span>
                    </label>
                    <x-primary-button>{{ __('Record full handover') }}</x-primary-button>
                </form>
            @endif
        @endif
    </div></div>
</x-app-layout>
