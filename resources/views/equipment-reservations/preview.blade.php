<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ __('Review equipment request') }}</h2></x-slot>
    <div class="py-10"><div class="max-w-3xl mx-auto sm:px-6 lg:px-8"><div class="bg-white p-6 shadow-sm sm:rounded-lg space-y-6">
        @foreach ($failure as $message)<p role="alert" class="text-sm text-red-700">{{ $message }}</p>@endforeach
        @php $local = static fn (string $stamp): string => \Carbon\CarbonImmutable::parse($stamp, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i'); @endphp
        <dl class="space-y-3">
            <div><dt class="font-medium">{{ __('Equipment type') }}</dt><dd>{{ $preview['snapshots']['resource_label'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Requested quantity') }}</dt><dd>{{ $preview['input']['requested_qty'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Available throughout your interval at preview') }}</dt><dd>{{ $preview['available_qty'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Affiliation') }}</dt><dd>{{ $preview['snapshots']['affiliation_name'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Pickup (Manila)') }}</dt><dd>{{ $local($preview['starts_at']) }}</dd></div>
            <div><dt class="font-medium">{{ __('Return due (Manila)') }}</dt><dd>{{ $local($preview['ends_at']) }}</dd></div>
            <div><dt class="font-medium">{{ __('Purpose') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $preview['input']['purpose'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Filing deadline (Manila)') }}</dt><dd>{{ $local($preview['filing_deadline']) }}</dd></div>
            <div><dt class="font-medium">{{ __('Pending expiry (Manila)') }}</dt><dd>{{ $local($preview['fixed_expiry']) }}</dd></div>
        </dl>
        @if (! $failure)
            <p class="text-sm text-gray-600">{{ __('Submitting rechecks your eligibility and the pool, then holds the requested quantity pending approval.') }}</p>
            <form method="post" action="{{ route('equipment-reservations.store') }}">
                @csrf
                @foreach ($preview['input'] + $preview['versions'] as $name => $value)
                    <input type="hidden" name="{{ $name }}" value="{{ $value }}">
                @endforeach
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <x-primary-button>{{ __('Submit Pending request') }}</x-primary-button>
            </form>
        @endif
        <a class="inline-block underline text-indigo-700" href="{{ route('equipment-reservations.create', ['resource_id' => $preview['input']['resource_id']]) }}">{{ __('Start a new preview') }}</a>
    </div></div></div>
</x-app-layout>
