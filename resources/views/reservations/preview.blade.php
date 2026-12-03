<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Review room request') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        @foreach ($failure as $message)<p class="text-red-700 text-sm" role="alert">{{ $message }}</p>@endforeach
        @if ($failure)<p class="text-sm text-gray-600">{{ __('This page retains your earlier review. Start a new preview to review changed information.') }}</p>@endif
        <dl class="space-y-3">
            <div><dt class="font-medium">{{ __('Room') }}</dt><dd>{{ $preview['snapshots']['resource_label'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Affiliation') }}</dt><dd>{{ $preview['snapshots']['affiliation_name'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Schedule (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($preview['starts_at'], 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($preview['ends_at'], 'UTC')->setTimezone('Asia/Manila')->format('H:i') }}</dd></div>
            <div><dt class="font-medium">{{ __('Purpose') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['input']['purpose'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Filing deadline (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($preview['filing_deadline'], 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
            <div><dt class="font-medium">{{ __('Pending expiry (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($preview['fixed_expiry'], 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
        </dl>
        <p class="text-sm text-gray-600">{{ __('Submitting creates a Pending hold, not approval. The server will check your current eligibility, membership, timetable, room availability and pending-request limit again.') }}</p>
        <form method="post" action="{{ route('reservations.store') }}" class="space-y-4">
            @csrf
            @foreach ($preview['input'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            @foreach ($preview['versions'] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            <x-primary-button>{{ __('Submit Pending request') }}</x-primary-button>
        </form>
        <a class="block underline text-indigo-700" href="{{ route('reservations.create', ['resource_id' => $preview['input']['resource_id']]) }}">{{ __('Start a new preview') }}</a>
    </div></div></div>
</x-app-layout>
