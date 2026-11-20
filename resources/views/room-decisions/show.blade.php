@php($kind = $decisionKind ?? 'room')
<x-app-layout>
    <x-slot name="header"><h2 class="font-semibold text-xl text-gray-800">{{ $kind === 'equipment' ? __('Review equipment request') : __('Review room request') }}</h2></x-slot>

    <div class="py-10 px-4"><div class="max-w-3xl mx-auto bg-white p-6 rounded-lg shadow-sm space-y-6">
        <a class="underline text-indigo-700" href="{{ route("staff.{$kind}-decisions.index") }}">{{ $kind === 'equipment' ? __('Assigned equipment requests') : __('Assigned room requests') }}</a>
        @if (session('status'))<p class="text-green-700" role="status">{{ session('status') }}</p>@endif
        <dl class="space-y-3">
            <div><dt class="font-medium">{{ __('Reference') }}</dt><dd class="break-all">{{ $reservation->public_reference }}</dd></div>
            <div><dt class="font-medium">{{ __('Status') }}</dt><dd>{{ ucfirst($state) }}</dd></div>
            <div><dt class="font-medium">{{ __('Requester') }}</dt><dd>{{ $snapshots['requester_name'] }}</dd></div>
            <div><dt class="font-medium">{{ $kind === 'equipment' ? __('Equipment and affiliation at submission') : __('Room and affiliation at submission') }}</dt><dd>{{ $snapshots['resource_label'] }} — {{ $snapshots['affiliation_name'] }}</dd></div>
            @if ($kind === 'equipment')
                <div><dt class="font-medium">{{ __('Requested quantity') }}</dt><dd>{{ $reservation->requested_qty }}</dd></div>
            @endif
            <div><dt class="font-medium">{{ __('Adviser or department head') }}</dt><dd>{{ $snapshots['adviser_or_head_name'] }}</dd></div>
            <div><dt class="font-medium">{{ __('Purpose') }}</dt><dd class="whitespace-pre-wrap break-words">{{ $reservation->purpose }}</dd></div>
            <div><dt class="font-medium">{{ $kind === 'equipment' ? __('Pickup – return due (Manila)') : __('Schedule (Manila)') }}</dt>
                @foreach ($occurrences as $occurrence)
                    <dd>{{ \Carbon\CarbonImmutable::parse($occurrence->starts_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }} – {{ \Carbon\CarbonImmutable::parse($occurrence->ends_at, 'UTC')->setTimezone('Asia/Manila')->format($kind === 'equipment' ? 'd M Y H:i' : 'H:i') }}</dd>
                @endforeach
            </div>
            @if ($state === 'pending')
                <div><dt class="font-medium">{{ __('Pending hold expires (Manila)') }}</dt><dd>{{ \Carbon\CarbonImmutable::parse($reservation->fixed_expiry, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i') }}</dd></div>
            @endif
        </dl>
        @foreach ($failure as $error)<p class="text-red-700" role="alert">{{ $error }}</p>@endforeach
        @if ($canDecide || $failure)
            @if ($stale)
                <p role="alert">{{ __('Start a new review before submitting another decision.') }}</p>
            @endif
            <form method="post" action="{{ route("staff.{$kind}-decisions.update", $reservation->id) }}" class="space-y-4 border-t pt-5">
                @csrf
                @foreach ($revisionFields as $field)
                    <input type="hidden" name="{{ $field }}" value="{{ $form[$field] ?? '' }}">
                @endforeach
                <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] ?? '' }}">
                <div>
                    <x-input-label for="decision" :value="__('Decision')" />
                    <select id="decision" name="decision" required class="mt-1 rounded-md border-gray-300">
                        <option value="">{{ __('Select a decision') }}</option>
                        <option value="approve" @selected(($form['decision'] ?? '') === 'approve')>{{ __('Approve') }}</option>
                        <option value="reject" @selected(($form['decision'] ?? '') === 'reject')>{{ __('Reject') }}</option>
                    </select>
                </div>
                <label class="flex items-start gap-2">
                    <input type="checkbox" name="paper_reviewed" value="1" @checked(($form['paper_reviewed'] ?? '') === '1')>
                    <span>{{ __('I reviewed the signed paper for this request (required for approval).') }}</span>
                </label>
                <div>
                    <x-input-label for="reason" :value="__('Reason visible to requester (required for rejection)')" />
                    <textarea id="reason" name="reason" maxlength="1000" rows="3" class="mt-1 w-full rounded-md border-gray-300">{{ $form['reason'] ?? '' }}</textarea>
                </div>
                <x-primary-button :disabled="$stale || ! $canDecide">{{ __('Record decision') }}</x-primary-button>
            </form>
            <a class="block underline text-indigo-700" href="{{ route("staff.{$kind}-decisions.show", ['reservation' => $reservation->id, 'fresh' => 1]) }}">{{ __('Start a new review') }}</a>
        @endif
        @include('reservations.history')
    </div></div>
</x-app-layout>
