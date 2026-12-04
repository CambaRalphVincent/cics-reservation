<section @class(['border-t pt-5' => ! ($requesterHistory ?? false)]) aria-labelledby="reservation-history">
    @if ($requesterHistory ?? false)
        <h2 id="reservation-history" class="text-lg font-semibold text-gray-900">{{ __('History') }}</h2>
    @else
        <h3 id="reservation-history" class="font-semibold">{{ __('History') }}</h3>
    @endif
    <ul class="divide-y">
        @forelse ($history as $event)
            <li class="py-3 text-sm">
                @if ($requesterHistory ?? false)
                    <p class="font-semibold text-gray-900">{{ \App\Services\RoomReservationHistory::requesterLabel($event->event_type) }}</p>
                @endif
                <span class="text-gray-600">{{ \Carbon\CarbonImmutable::parse($event->recorded_at, 'UTC')->setTimezone('Asia/Manila')->format('d M Y H:i:s') }}
                    @if ($requesterHistory ?? false)
                        {{ __('Manila') }}
                    @else
                        · {{ $event->event_type }}
                    @endif
                    · {{ $event->decision_actor_name ?? $event->actor_name ?? ($event->actor_id === null ? __('System') : __('Account #:id', ['id' => $event->actor_id])) }}
                </span>
                @if (in_array($event->event_type, ['equipment.returned', 'equipment.missing-recovered'], true) && isset($event->receipt_good, $event->receipt_damaged))
                    <p>{{ __('Received in good condition: :good · Received damaged: :damaged', ['good' => $event->receipt_good, 'damaged' => $event->receipt_damaged]) }}</p>
                @endif
                @if ($event->event_type === 'equipment.missing-observed' && isset($event->observed_qty))
                    <p>{{ __('Units reported missing') }} · {{ $event->observed_qty }}</p>
                @endif
                @if (in_array($event->event_type, ['equipment.missing-observed', 'equipment.missing-recovered'], true) && isset($event->missing_after))
                    <p>{{ __('Still reported missing on this loan') }} · {{ $event->missing_after }}</p>
                @endif
                @if ($event->event_type === 'equipment.receipt-corrected' && isset($event->original_receipt_id, $event->good_before, $event->corrected_good_qty, $event->outstanding_after))
                    <p>{{ __('Receipt #:id: good units corrected from :before to :after.', ['id' => $event->original_receipt_id, 'before' => $event->good_before, 'after' => $event->corrected_good_qty]) }}</p>
                    <p>{{ __('Outstanding after correction') }} · {{ $event->outstanding_after }}</p>
                    @if (in_array($event->reopened, [true, 1, '1', 'true'], true))
                        <p>{{ __('Loan reopened.') }}</p>
                    @endif
                @endif
                @if ($event->event_type === 'equipment.damage-resolved' && isset($event->restored_qty))
                    <p>{{ __('Units restored to usable stock') }} · {{ $event->restored_qty }}
                        @if (($event->condition_action ?? null) === 'inspection') · {{ __('Inspection') }}
                        @elseif (($event->condition_action ?? null) === 'repair') · {{ __('Repair') }}
                        @endif
                    </p>
                @endif
                @if ($event->reason !== null)<p class="mt-1 break-words">{{ $event->reason }}</p>@endif
            </li>
        @empty
            <li class="py-3">{{ __('No recorded events.') }}</li>
        @endforelse
    </ul>
    {{ $history->links() }}
</section>
