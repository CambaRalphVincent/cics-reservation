<x-app-layout>
    @php
        $localTime = static fn (string $utc) => \App\Services\RoomBookingPolicy::utc($utc)->setTimezone('Asia/Manila');
        $timeFields = [
            'confirmed_at' => [__('Confirmed at (Manila)'), __('Not confirmed')],
            'withdrawn_at' => [__('Withdrawn at (Manila)'), __('Not withdrawn')],
        ];
        $stateColor = match ($state) {
            'confirmed' => 'bg-green-100 text-green-900',
            'pending' => 'bg-amber-100 text-amber-900',
            'review' => 'bg-red-100 text-red-900',
            default => 'bg-gray-100 text-gray-800',
        };
        $catalogState = match ((string) $affiliation->active) {
            '1' => __('Active'), '0' => __('Inactive'), default => __('Requires review'),
        };
        $textLink = 'inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4';
        $fieldClass = 'mt-1 block min-h-11 w-full rounded-md border-gray-400 bg-white focus:border-indigo-700 focus:ring-indigo-700';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto w-[min(70rem,calc(100%_-_clamp(2.25rem,10vw,8rem)))]">
            <a class="availability-back" href="{{ route('memberships.index', ['state' => $state === 'review' ? 'pending' : $state, ...$listQuery]) }}">
                <span aria-hidden="true">←</span> {{ __('Back to memberships') }}
            </a>

            <div class="mb-6 flex flex-wrap items-center gap-x-5 gap-y-2">
                <h1>{{ __('Review membership') }}</h1>
                <p class="inline-flex items-center rounded-full px-3 py-1 text-sm font-semibold {{ $stateColor }}">
                    <span class="sr-only">{{ __('Membership state') }} </span>{{ $state === 'review' ? __('Requires review') : __(ucfirst($state)) }}
                </p>
            </div>

            @if (session('status') === 'membership-created')
                <p class="dashboard-flash" role="status">{{ __('Pending membership added. Review the membership to confirm it.') }}</p>
            @elseif (session('status') === 'membership-recorded')
                <p class="dashboard-flash" role="status">{{ __('Membership decision recorded.') }}</p>
            @elseif (session('status') === 'membership-replayed')
                <p class="dashboard-flash" role="status">{{ __('This decision was already recorded.') }}</p>
            @endif

            <div class="grid items-start gap-6 border-y border-[#d8d8cf] py-6 lg:grid-cols-2 lg:gap-10">
                <section class="min-w-0" aria-labelledby="current-membership-heading">
                    <h2 id="current-membership-heading">{{ __('Membership details') }}</h2>
                    <dl class="mt-5 grid grid-cols-2 gap-x-5 gap-y-4 [&_dt]:text-sm [&_dt]:font-medium [&_dt]:text-gray-600 [&_dd]:mt-1 [&_dd]:break-words">
                        <div class="col-span-2 sm:col-span-1">
                            <dt>{{ __('Account') }}</dt>
                            <dd><strong class="font-semibold">{{ $target->name }}</strong><span class="block">{{ $target->email }}</span></dd>
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <dt>{{ __('Affiliation') }}</dt>
                            <dd><strong class="font-semibold">{{ $affiliation->name }}</strong><span class="block">{{ __(ucfirst($affiliation->kind)) }} · {{ $catalogState }}</span></dd>
                        </div>
                        <div><dt>{{ __('Email verification') }}</dt><dd>{{ $target->email_verified_at !== null ? __('Verified') : __('Unverified') }}</dd></div>
                        <div><dt>{{ __('Requester eligibility') }}</dt><dd>{{ __(ucfirst($target->eligibility_state)) }}</dd></div>
                        <div><dt>{{ __('Adviser or head') }}</dt><dd>{{ $affiliation->adviser_or_head_name }}</dd></div>
                        <div><dt>{{ __('Confirmed by') }}</dt><dd>{{ $membership->confirmer_name ?? __('Not confirmed') }}</dd></div>
                        @foreach ($timeFields as $field => [$label, $empty])
                            <div>
                                <dt>{{ $label }}</dt>
                                <dd>
                                    @if ($membership->$field !== null)
                                        @php $local = $localTime($membership->$field); @endphp
                                        <time datetime="{{ $local->toAtomString() }}">{{ $local->format('F j, Y \a\t g:i A') }}</time>
                                    @else
                                        {{ $empty }}
                                    @endif
                                </dd>
                            </div>
                        @endforeach
                    </dl>
                </section>

                <section class="min-w-0 rounded-lg border border-[#d8d8cf] bg-white p-5 sm:p-6" aria-labelledby="membership-decision-heading">
                    <h2 id="membership-decision-heading">{{ __('Membership decision') }}</h2>
                    @if ($useOldInput)
                        <x-input-error :messages="$errors->all()" role="alert" class="mt-3" />
                    @endif
                    @if ($staleForm)
                        <p class="availability-alert" role="alert">{{ __('Details changed after your review. Your entries are shown below. Reload the current details before saving.') }}</p>
                    @endif

                    @if (! $coherentSelection)
                        <p class="availability-alert" role="alert">{{ __('This membership, account or affiliation requires administrator review before membership changes.') }}</p>
                    @elseif ($isSelf)
                        <p class="mt-3">{{ __('Another authorized administrator must manage your own memberships.') }}</p>
                    @else
                        @if ($state === 'withdrawn')
                            <p class="mt-3">{{ __('This membership is withdrawn. Rejoining requires a new pending membership and confirmation.') }}</p>
                            @if ((string) $affiliation->active === '1')
                                <a href="{{ route('memberships.create', ['user_id' => $target->id, 'affiliation_id' => $affiliation->id, 'fresh' => 1, ...$listContext]) }}" class="{{ $textLink }}">{{ __('Review a new membership for this account and affiliation') }}</a>
                            @else
                                <p class="mt-2">{{ __('The affiliation must be active before adding a new membership.') }}</p>
                            @endif
                        @elseif ((string) $affiliation->active !== '1')
                            <p class="availability-alert">{{ __('This affiliation is inactive. Withdrawal is the available decision for this membership.') }}</p>
                        @endif

                        @if (in_array($state, ['pending', 'confirmed'], true) || $useOldInput)
                            <form method="post" action="{{ route('memberships.update', ['membership' => $membership->id, ...$listContext]) }}" class="mt-4 space-y-4">
                                @csrf
                                <input type="hidden" name="user_id" value="{{ $userId }}">
                                <input type="hidden" name="affiliation_id" value="{{ $affiliationId }}">
                                <input type="hidden" name="expected_identity_revision" value="{{ $expectedIdentityRevision }}">
                                <input type="hidden" name="expected_affiliation_revision" value="{{ $expectedAffiliationRevision }}">
                                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                                <div>
                                    <label class="font-semibold" for="action">{{ __('Decision') }}</label>
                                    <select id="action" name="action" class="{{ $fieldClass }}" required>
                                        <option value="" @selected($action === '')>{{ __('Choose a decision') }}</option>
                                        @if (! in_array($action, ['', 'confirm', 'withdraw'], true))
                                            <option value="{{ $action }}" selected disabled>{{ __('Choose a valid decision') }}</option>
                                        @endif
                                        <option value="confirm" @selected($action === 'confirm') @disabled(! $canConfirm)>{{ __('Confirm pending membership') }}</option>
                                        <option value="withdraw" @selected($action === 'withdraw') @disabled(! $canWithdraw)>{{ __('Withdraw membership') }}</option>
                                    </select>
                                </div>
                                <div>
                                    <label class="font-semibold" for="reason">{{ __('Evidence or decision reason') }}</label>
                                    <p id="reason-help" class="my-1 text-sm text-gray-600">{{ __('Use demo evidence only. Maximum 1,000 characters.') }}</p>
                                    <textarea id="reason" name="reason" rows="3" maxlength="1000" aria-describedby="reason-help" class="{{ $fieldClass }}" required>{{ $reason }}</textarea>
                                </div>
                                <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700 disabled:cursor-not-allowed disabled:opacity-50" @disabled(! $canConfirm && ! $canWithdraw)>{{ __('Record decision') }}</button>
                            </form>
                        @endif
                    @endif

                    <a href="{{ route('memberships.show', ['membership' => $membership->id, 'fresh' => 1, ...$listContext]) }}" class="{{ $textLink }} mt-2 text-sm">{{ __('Reload current details and start a new review') }}</a>
                </section>
            </div>

            <section class="mt-7" aria-labelledby="membership-history-heading">
                <h2 id="membership-history-heading">{{ __('Membership history') }}</h2>
                <p class="mt-2 text-gray-600">{{ __('Records for this account and affiliation, including earlier memberships.') }}</p>
                <ul class="mt-4 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf]">
                    @foreach ($history as $entry)
                        <li class="grid gap-3 py-4 lg:grid-cols-[minmax(8rem,1fr)_3fr]">
                            <div>
                                <p class="font-semibold">{{ ($entry->confirmed_by === null) !== ($entry->confirmed_at === null) ? __('Requires review') : ($entry->withdrawn_at !== null ? __('Withdrawn') : ($entry->confirmed_at === null ? __('Pending') : __('Confirmed'))) }}</p>
                                @if ((string) $entry->id === (string) $membership->id)
                                    <span class="text-sm text-gray-600">{{ __('Current record') }}</span>
                                @else
                                    <a href="{{ route('memberships.show', ['membership' => $entry->id, ...$listContext]) }}" class="{{ $textLink }} text-sm">{{ __('Review record') }}</a>
                                @endif
                            </div>
                            <dl class="grid gap-x-4 gap-y-2 sm:grid-cols-3 [&_dt]:text-sm [&_dt]:text-gray-600 [&_dd]:break-words">
                                <div><dt>{{ __('Confirmed by') }}</dt><dd>{{ $entry->confirmer_name ?? __('Not confirmed') }}</dd></div>
                                @foreach ($timeFields as $field => [$label, $empty])
                                    <div>
                                        <dt>{{ $label }}</dt>
                                        <dd>
                                            @if ($entry->$field !== null)
                                                @php $local = $localTime($entry->$field); @endphp
                                                <time datetime="{{ $local->toAtomString() }}">{{ $local->format('F j, Y \a\t g:i A') }}</time>
                                            @else
                                                {{ $empty }}
                                            @endif
                                        </dd>
                                    </div>
                                @endforeach
                            </dl>
                        </li>
                    @endforeach
                </ul>
                {{ $history->links() }}
            </section>
        </div>
    </div>
</x-app-layout>
