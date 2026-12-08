@php
    $kind = $decisionKind ?? 'room';
    $isEquipment = $kind === 'equipment';
    $manila = static fn ($value) => \App\Services\RoomBookingPolicy::utc($value)->setTimezone('Asia/Manila');
    $statusClass = match ($state) {
        'pending' => 'bg-amber-50 text-amber-900',
        'approved' => 'bg-emerald-50 text-emerald-800',
        'rejected' => 'bg-red-50 text-red-800',
        default => 'bg-stone-200 text-stone-800',
    };
    $showForm = $canDecide || $failure;
    $locked = $stale || ! $canDecide;
    $freshUrl = route("staff.{$kind}-decisions.show", ['reservation' => $reservation->id, 'fresh' => 1, ...$queueFilters, 'queue_cursor' => $queueCursor]);
@endphp
<x-app-layout>
    <div class="availability-page">
        <div class="availability-content mx-auto max-w-5xl px-4 sm:px-6 lg:px-8">
            <a class="availability-back" href="{{ route("staff.{$kind}-decisions.index", [...$queueFilters, 'cursor' => $queueCursor]) }}">
                <span aria-hidden="true">&larr;</span> {{ $isEquipment ? __('Assigned equipment requests') : __('Assigned room requests') }}
            </a>
            <header class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <h1 class="min-w-0"><span class="sr-only">{{ $isEquipment ? __('Equipment request for') : __('Room request for') }} </span>{{ $snapshots['resource_label'] }}</h1>
                <span class="rounded-full px-3 py-1 text-sm font-semibold {{ $statusClass }}">{{ $state === 'pending' ? __('Pending approval') : __(ucfirst($state)) }}</span>
            </header>
            <p class="mt-2 text-sm text-stone-600">{{ __('Request reference') }} <span class="font-mono [overflow-wrap:anywhere]">{{ $reservation->public_reference }}</span></p>
            @if (session('status'))
                <p class="dashboard-flash mt-4" role="status">{{ session('status') }}</p>
            @endif

            <section aria-labelledby="schedule-heading" class="mt-6 border-y border-[#d8d8cf] bg-white px-4 py-4 sm:px-6">
                <h2 id="schedule-heading">{{ __('Schedule') }} <span class="whitespace-nowrap font-sans text-sm font-normal tracking-normal text-stone-600">{{ __('Manila time') }}</span></h2>
                <div class="mt-3 flex flex-wrap items-start gap-x-10 gap-y-4">
                    <ul role="list" class="min-w-0 space-y-3">
                        @foreach ($occurrences as $occurrence)
                            @php
                                $start = $manila($occurrence->starts_at);
                                $end = $manila($occurrence->ends_at);
                            @endphp
                            <li>
                                @if ($isEquipment)
                                    <dl class="flex flex-wrap gap-x-8 gap-y-2">
                                        <div><dt class="text-sm text-stone-600">{{ __('Pick up') }}</dt><dd class="font-semibold"><time datetime="{{ $start->toAtomString() }}">{{ $start->format('D, j M Y · g:i A') }}</time></dd></div>
                                        <div><dt class="text-sm text-stone-600">{{ __('Return by') }}</dt><dd class="font-semibold"><time datetime="{{ $end->toAtomString() }}">{{ $end->format('D, j M Y · g:i A') }}</time></dd></div>
                                    </dl>
                                @else
                                    <p class="font-semibold">
                                        <time datetime="{{ $start->toAtomString() }}">{{ $start->format('D, j M Y · g:i A') }}</time>
                                        {{ __('to') }} <time datetime="{{ $end->toAtomString() }}">{{ $end->format($start->isSameDay($end) ? 'g:i A' : 'D, j M Y · g:i A') }}</time>
                                    </p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                    @if ($isEquipment || $state === 'pending')
                        <dl class="flex flex-wrap gap-x-8 gap-y-3 text-sm">
                            @if ($isEquipment)
                                <div><dt class="text-stone-600">{{ __('Requested quantity') }}</dt><dd class="font-semibold">{{ trans_choice(':count unit|:count units', $reservation->requested_qty) }}</dd></div>
                            @endif
                            @if ($state === 'pending')
                                @php($expiry = $manila($reservation->fixed_expiry))
                                <div><dt class="text-stone-600">{{ __('Pending hold expires') }}</dt><dd class="font-semibold"><time datetime="{{ $expiry->toAtomString() }}">{{ $expiry->format('D, j M Y · g:i A') }}</time></dd></div>
                            @endif
                        </dl>
                    @endif
                </div>
            </section>

            <div @class(['mt-6 grid gap-6 lg:gap-10', 'lg:grid-cols-[minmax(0,0.85fr)_minmax(0,1.15fr)]' => $showForm])>
                <section aria-labelledby="request-details" class="min-w-0">
                    <h2 id="request-details">{{ __('Submitted details') }}</h2>
                    <dl class="mt-4 grid gap-x-6 gap-y-4 sm:grid-cols-2 [overflow-wrap:anywhere]">
                        <div><dt class="text-sm text-stone-600">{{ __('Requester') }}</dt><dd class="font-semibold">{{ $snapshots['requester_name'] }}</dd></div>
                        <div><dt class="text-sm text-stone-600">{{ __('Affiliation') }}</dt><dd>{{ $snapshots['affiliation_name'] }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-sm text-stone-600">{{ __('Adviser or department head') }}</dt><dd>{{ $snapshots['adviser_or_head_name'] }}</dd></div>
                        <div class="sm:col-span-2"><dt class="text-sm text-stone-600">{{ __('Purpose') }}</dt><dd class="whitespace-pre-wrap">{{ $reservation->purpose }}</dd></div>
                    </dl>
                    @if (! $showForm && $state === 'pending')
                        <p class="mt-4 text-sm text-stone-600">{{ __('This request is available to view only.') }}</p>
                    @endif
                </section>

                @if ($showForm)
                    <section aria-labelledby="decision-heading" class="min-w-0 border-t border-[#d8d8cf] pt-5 lg:border-s lg:border-t-0 lg:ps-8 lg:pt-0">
                        <h2 id="decision-heading">{{ __('Review decision') }}</h2>
                        @if ($failure || $stale)
                            <div role="alert" class="availability-alert [overflow-wrap:anywhere]">
                                <p class="font-semibold">{{ $stale ? __('This review is out of date.') : __('Check your decision details.') }}</p>
                                @if ($failure)
                                    <ul class="mt-1 list-disc ps-5 text-sm">
                                        @foreach ($failure as $error)<li>{{ $error }}</li>@endforeach
                                    </ul>
                                @endif
                                @if ($locked)
                                    <a href="{{ $freshUrl }}" class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4">{{ __('Start a new review') }}</a>
                                @endif
                            </div>
                        @endif
                        <form method="post" action="{{ route("staff.{$kind}-decisions.update", $reservation->id) }}" class="mt-4"
                              x-data="{ decision: @js($form['decision'] ?? '') }">
                            @csrf
                            @foreach ($revisionFields as $field)
                                <input type="hidden" name="{{ $field }}" value="{{ $form[$field] ?? '' }}">
                            @endforeach
                            <input type="hidden" name="idempotency_key" value="{{ $form['idempotency_key'] ?? '' }}">
                            <fieldset @disabled($locked) class="min-w-0 space-y-4">
                                <legend class="sr-only">{{ __('Choose a decision') }}</legend>
                                <div class="grid gap-2 sm:grid-cols-2">
                                    @foreach (['approve' => __('Approve request'), 'reject' => __('Reject request')] as $value => $label)
                                        <label class="flex min-h-11 items-center gap-2 rounded-md border border-stone-400 px-3 py-2 font-semibold has-[:checked]:border-indigo-700 has-[:checked]:bg-indigo-50 focus-within:outline focus-within:outline-2 focus-within:outline-indigo-700">
                                            <input type="radio" name="decision" value="{{ $value }}" x-model="decision" required @checked(($form['decision'] ?? '') === $value)
                                                   class="border-stone-500 text-indigo-700 focus:ring-indigo-700">
                                            {{ $label }}
                                        </label>
                                    @endforeach
                                </div>
                                <label class="flex min-h-11 items-start gap-3">
                                    <input type="checkbox" name="paper_reviewed" value="1" x-bind:required="decision === 'approve'" @checked(($form['paper_reviewed'] ?? '') === '1')
                                           class="mt-1 rounded border-stone-500 text-indigo-700 focus:ring-indigo-700">
                                    <span>{{ __('I reviewed the signed paper for this request.') }} <span class="block text-sm text-stone-600">{{ __('Required for approval.') }}</span></span>
                                </label>
                                <div>
                                    <label for="reason" class="font-semibold">{{ __('Reason for the requester') }}</label>
                                    <p id="reason-help" class="mt-1 text-sm text-stone-600">{{ __('Required for rejection. The requester can read this reason. Up to 1,000 characters.') }}</p>
                                    <textarea id="reason" name="reason" rows="3" maxlength="1000" x-bind:required="decision === 'reject'" aria-describedby="reason-help"
                                              class="mt-2 block w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">{{ $form['reason'] ?? '' }}</textarea>
                                </div>
                                <button type="submit" @disabled($locked) class="availability-button disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Record decision') }}</button>
                            </fieldset>
                        </form>
                        @unless ($locked)
                            <a href="{{ $freshUrl }}" class="mt-1 inline-flex min-h-11 items-center text-sm text-indigo-700 underline underline-offset-4">{{ __('Start a new review') }}</a>
                        @endunless
                    </section>
                @endif
            </div>
            <div class="mt-7 min-w-0 border-t border-[#d8d8cf] pt-5 [overflow-wrap:anywhere]">
                @include('reservations.history', ['requesterHistory' => true])
            </div>
        </div>
    </div>
</x-app-layout>
