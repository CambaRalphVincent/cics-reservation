<x-app-layout>
    @php
        $pickerQuery = [...$listContext, ...request()->only('users_cursor', 'affiliations_cursor')];
        if ($accountSearch !== '') {
            $pickerQuery['account_search'] = $accountSearch;
        }
    @endphp
    <div class="availability-page">
        <div class="availability-content mx-auto w-[min(70rem,calc(100%_-_clamp(2.25rem,10vw,8rem)))]">
            <a class="availability-back" href="{{ route('memberships.index', $listQuery) }}"><span aria-hidden="true">←</span> {{ __('Back to memberships') }}</a>
            <h1>{{ __('Add membership') }}</h1>
            @if ($target === null || $affiliation === null)
                <p class="availability-lead">{{ __('Choose an account and an active department or organization. A new membership starts pending.') }}</p>
            @endif

            @if ($useOldInput)
                <x-input-error :messages="$errors->all()" class="mt-5" role="alert" />
                @if ($staleForm)
                    <p class="availability-alert" role="alert">{{ __('The account or affiliation changed after your review. Reload the current details before adding this membership.') }}</p>
                @endif
                <a class="availability-back" href="{{ route('memberships.create', [...$pickerQuery, 'user_id' => $userId, 'affiliation_id' => $affiliationId, 'fresh' => 1]) }}">{{ __('Reload current details and start a new review') }}</a>
            @endif

            @if ($target !== null || $affiliation !== null)
                <dl class="mt-5 grid gap-x-8 gap-y-2 border-y border-[#d8d8cf] pt-1 pb-4 sm:grid-cols-2">
                    @if ($target !== null)
                        <div class="min-w-0">
                            <dt class="flex items-center justify-between gap-2 text-sm font-semibold text-stone-600">
                                <span>{{ __('Selected account') }}</span>
                                <a class="inline-flex min-h-11 shrink-0 items-center px-2 text-indigo-700 hover:underline" href="{{ route('memberships.create', [...$pickerQuery, 'affiliation_id' => $affiliationId, 'fresh' => 1]) }}">{{ __('Change account') }}</a>
                            </dt>
                            <dd>
                                <strong class="block break-words text-lg">{{ $target->name }}</strong>
                                <span class="block [overflow-wrap:anywhere]">{{ $target->email }}</span>
                            </dd>
                        </div>
                    @endif
                    @if ($affiliation !== null)
                        <div class="min-w-0">
                            <dt class="flex items-center justify-between gap-2 text-sm font-semibold text-stone-600">
                                <span>{{ __('Selected affiliation') }}</span>
                                <a class="inline-flex min-h-11 shrink-0 items-center px-2 text-indigo-700 hover:underline" href="{{ route('memberships.create', [...$pickerQuery, 'user_id' => $userId, 'fresh' => 1]) }}">{{ __('Change affiliation') }}</a>
                            </dt>
                            <dd>
                                <strong class="block break-words text-lg">{{ $affiliation->name }}</strong>
                                <span class="block">{{ ucfirst($affiliation->kind) }} · {{ (string) $affiliation->active === '1' ? __('Active') : ((string) $affiliation->active === '0' ? __('Inactive') : __('Requires review')) }}</span>
                            </dd>
                        </div>
                    @endif
                </dl>
            @endif

            @if ($target === null || $affiliation === null)
                @php
                    $choosingAccount = $target === null;
                    $choices = $choosingAccount ? $users : $affiliations;
                @endphp
                <section class="mt-8 max-w-2xl" aria-labelledby="choice-heading">
                    <h2 id="choice-heading">{{ $choosingAccount ? __('Choose an account') : __('Choose an affiliation') }}</h2>
                    @if ($choosingAccount)
                        @php
                            $searchContext = [...$listContext, ...request()->only('affiliations_cursor')];
                            if ($affiliation !== null) {
                                $searchContext['affiliation_id'] = $affiliationId;
                            }
                        @endphp
                        <form method="get" action="{{ route('memberships.create') }}" role="search" aria-labelledby="account-search-label" class="mt-4">
                            @foreach ($searchContext as $key => $value)
                                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                            @endforeach
                            <input type="hidden" name="fresh" value="1">
                            <label id="account-search-label" for="account-search" class="block font-semibold">{{ __('Search by name or email') }}</label>
                            <div class="mt-2 flex flex-wrap items-center gap-2">
                                <input id="account-search" name="account_search" type="search" value="{{ $accountSearch }}" maxlength="255"
                                       class="min-h-11 w-full min-w-0 rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 sm:w-auto sm:flex-1">
                                <button class="availability-button" type="submit">{{ __('Search') }}</button>
                                @if ($accountSearch !== '')
                                    <a class="inline-flex min-h-11 items-center px-2 font-semibold text-indigo-700 hover:underline" href="{{ route('memberships.create', [...$searchContext, 'fresh' => 1]) }}">{{ __('Clear search') }}</a>
                                @endif
                            </div>
                        </form>
                        @if ($users->isNotEmpty())
                            <ul class="mt-5 divide-y divide-[#d8d8cf] border-y border-[#d8d8cf]" aria-label="{{ __('Accounts') }}">
                                @foreach ($users as $user)
                                    <li>
                                        <a href="{{ route('memberships.create', [...$pickerQuery, ...$searchContext, 'user_id' => $user->id, 'fresh' => 1]) }}"
                                           class="group flex min-h-11 items-center justify-between gap-4 rounded-sm px-3 py-3 hover:bg-indigo-50 focus-visible:bg-indigo-50">
                                            <span class="min-w-0 [overflow-wrap:anywhere]">
                                                <strong class="block font-semibold">{{ $user->name }}</strong>
                                                <span class="block text-sm text-stone-600">{{ $user->email }}</span>
                                            </span>
                                            <span class="shrink-0 font-semibold text-indigo-700 group-hover:underline">{{ __('Select') }} <span aria-hidden="true">&rarr;</span></span>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="mt-5">{{ $accountSearch !== '' ? __('No accounts match your search.') : __('No accounts available.') }}</p>
                        @endif
                    @elseif ($affiliations->isNotEmpty())
                        <form class="mt-4" method="get" action="{{ route('memberships.create') }}">
                            @foreach ($pickerQuery as $key => $value)
                                <input type="hidden" name="{{ $key }}" value="{{ $value }}">
                            @endforeach
                            <input type="hidden" name="user_id" value="{{ $userId }}">
                            <input type="hidden" name="fresh" value="1">
                            <label for="membership-choice" class="block font-semibold">{{ __('Active department or organization') }}</label>
                            <select id="membership-choice" name="affiliation_id" required class="mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700">
                                <option value="">{{ __('Select affiliation') }}</option>
                                @foreach ($affiliations as $option)
                                    <option value="{{ $option->id }}">{{ $option->name }} — {{ ucfirst($option->kind) }}</option>
                                @endforeach
                            </select>
                            <button class="availability-button mt-5" type="submit">{{ __('Continue') }}</button>
                        </form>
                    @else
                        <p class="mt-3">{{ __('No active affiliations available.') }}</p>
                    @endif
                    @if ($choices->hasPages())
                        <div class="mt-6">
                            <p class="mb-2 text-sm">{{ $choosingAccount ? __('Browse more accounts') : __('Browse more affiliations') }}</p>
                            {{ $choices->links() }}
                        </div>
                    @endif
                </section>
            @else
                <section class="mt-6 max-w-2xl" aria-labelledby="review-membership-heading">
                    <h2 id="review-membership-heading">{{ __('Review membership') }}</h2>
                    <dl class="mt-3 flex flex-wrap gap-x-8 gap-y-2">
                        <div><dt class="text-sm text-stone-600">{{ __('Email verification') }}</dt><dd class="font-medium">{{ $target->email_verified_at !== null ? __('Verified') : __('Unverified') }}</dd></div>
                        <div><dt class="text-sm text-stone-600">{{ __('Requester eligibility') }}</dt><dd class="font-medium">{{ ucfirst($target->eligibility_state) }}</dd></div>
                    </dl>
                    @if ($isSelf)
                        <p class="availability-alert" role="alert">{{ __('Another authorized administrator must manage your own memberships.') }}</p>
                    @elseif (! $coherentSelection)
                        <p class="availability-alert" role="alert">{{ __('The selected account or affiliation requires administrator review before membership changes.') }}</p>
                    @elseif ((string) $affiliation->active !== '1')
                        <p class="availability-alert" role="alert">{{ __('This affiliation is inactive. Choose an active affiliation to add a membership.') }}</p>
                    @elseif ($openMembership !== null)
                        <p class="availability-alert">{{ __('This account already has a pending or confirmed membership in this affiliation.') }} <a href="{{ route('memberships.show', ['membership' => $openMembership->id, ...$listContext]) }}" class="font-semibold text-indigo-700 underline">{{ __('Review existing membership') }}</a></p>
                    @endif
                    <form method="post" action="{{ route('memberships.store', $listContext) }}" class="mt-4">
                        @csrf
                        <input type="hidden" name="user_id" value="{{ $userId }}">
                        <input type="hidden" name="affiliation_id" value="{{ $affiliationId }}">
                        <input type="hidden" name="expected_identity_revision" value="{{ $expectedIdentityRevision }}">
                        <input type="hidden" name="expected_affiliation_revision" value="{{ $expectedAffiliationRevision }}">
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                        <label for="reason" class="block font-semibold">{{ __('Reason for adding the membership') }}</label>
                        <p id="reason-help" class="mt-1 text-sm text-stone-600">{{ __('Use a demonstration reason, up to 1,000 characters. Keep credentials and personal documents private.') }}</p>
                        <textarea id="reason" name="reason" rows="3" maxlength="1000" aria-describedby="reason-help" class="mt-2 block w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700" required>{{ $reason }}</textarea>
                        <button type="submit" @disabled(! $canCreate) class="availability-button mt-4 disabled:cursor-not-allowed disabled:opacity-50">{{ __('Add pending membership') }}</button>
                    </form>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
