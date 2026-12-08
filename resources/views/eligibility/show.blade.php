<x-app-layout>
    @php
        $state = $target->eligibility_state;
        $knownState = in_array($state, ['pending', 'confirmed', 'withdrawn'], true);
        $eligibleStatus = match ($state) {
            'pending' => __('Eligibility pending'),
            'confirmed' => __('Eligibility confirmed'),
            'withdrawn' => __('Eligibility withdrawn'),
            default => __('Eligibility needs review'),
        };
        $statusClass = match ($state) {
            'pending' => 'bg-amber-50 text-amber-900',
            'confirmed' => 'bg-emerald-50 text-emerald-800',
            default => 'bg-stone-200 text-stone-800',
        };
        $formErrors = $useOldInput ? $errors->getBag('default')->getMessages() : [];
        $needsReload = $staleForm || isset($formErrors['expected_identity_revision']) || isset($formErrors['idempotency_key']);
        $freshUrl = route('eligibility.show', ['user' => $target->getKey(), ...$listQuery, 'fresh' => 1]);
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-4xl px-4 sm:px-6 lg:px-8">
            <a href="{{ route('eligibility.index', $listQuery ?: ['state' => $knownState ? $state : 'pending']) }}" class="availability-back">
                <span aria-hidden="true">←</span> {{ __('Back to requester eligibility') }}
            </a>
            <header class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <h1 class="min-w-0">{{ $target->name }}</h1>
                <span class="rounded-full px-3 py-1 text-sm font-semibold {{ $statusClass }}">{{ $eligibleStatus }}</span>
            </header>

            @if (session('status') === 'eligibility-recorded')
                <p role="status" class="dashboard-flash mt-4">{{ __('Eligibility decision recorded.') }}</p>
            @elseif (session('status') === 'eligibility-replayed')
                <p role="status" class="dashboard-flash mt-4">{{ __('This decision was already recorded.') }}</p>
            @endif

            <dl class="mt-6 flex flex-wrap gap-x-12 gap-y-4 border-y border-[#d8d8cf] py-5">
                <div class="min-w-0">
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Email address') }}</dt>
                    <dd class="mt-1 [overflow-wrap:anywhere]">{{ $target->email }}</dd>
                </div>
                <div>
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Email verification') }}</dt>
                    <dd class="mt-1">{{ $target->hasVerifiedEmail() ? __('Email verified') : __('Email unverified') }}</dd>
                </div>
                @if ($target->eligibility_confirmed_at)
                    @php($confirmedAt = \Carbon\CarbonImmutable::parse($target->eligibility_confirmed_at, 'UTC')->setTimezone('Asia/Manila'))
                    <div>
                        <dt class="text-sm font-semibold text-stone-600">{{ __('Eligibility confirmed at (Manila time)') }}</dt>
                        <dd class="mt-1">
                            <time datetime="{{ $confirmedAt->toAtomString() }}">{{ $confirmedAt->format('j M Y · g:i:s A') }}</time>
                        </dd>
                    </div>
                @endif
            </dl>

            @if ($isSelf)
                <p class="availability-alert">{{ __('Another authorized administrator must review your eligibility.') }}</p>
            @elseif (! $knownState)
                <p role="alert" class="availability-alert">{{ __('This account needs an identity review before an administrator can record an eligibility decision.') }}</p>
            @else
                <section aria-labelledby="decision-heading" class="mt-6">
                    <h2 id="decision-heading">{{ __('Eligibility decision') }}</h2>
                    <p class="mt-2 max-w-2xl text-sm text-stone-700">{{ __('Review the demo evidence for this account. Email verification, affiliation confirmation, and staff permissions are handled separately.') }}</p>

                    @if ($needsReload || $formErrors)
                        <div role="alert" class="availability-alert [overflow-wrap:anywhere]">
                            <p class="font-semibold">{{ $needsReload ? __('Reload this account before recording a decision.') : __('Check the decision details.') }}</p>
                            @if ($formErrors)
                                <ul class="mt-1 list-disc space-y-1 ps-5 text-sm">
                                    @foreach ($formErrors as $field => $messages)
                                        <li id="error-{{ $field }}">
                                            @if (! $needsReload && $field === 'reason')
                                                <a href="#reason" class="underline underline-offset-4">{{ implode(' ', $messages) }}</a>
                                            @else
                                                {{ implode(' ', $messages) }}
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            @endif
                            @if ($needsReload)
                                <p class="mt-1 text-sm">{{ __('Your previous input is shown below. Reload to start a fresh review with the current account details.') }}</p>
                                <a class="inline-flex min-h-11 items-center font-semibold text-indigo-700 underline underline-offset-4" href="{{ $freshUrl }}">{{ __('Reload account') }}</a>
                            @endif
                        </div>
                    @endif

                    <form method="post" action="{{ route('eligibility.update', ['user' => $target->getKey(), ...$listQuery]) }}" class="mt-5 space-y-5">
                        @csrf
                        <input type="hidden" name="expected_identity_revision" value="{{ $expectedIdentityRevision }}">
                        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                        <fieldset class="min-w-0">
                            <legend class="sr-only">{{ __('Choose an eligibility decision') }}</legend>
                            <div class="grid gap-3 sm:grid-cols-2">
                                @foreach (['confirm' => __('Confirm eligibility'), 'withdraw' => __('Withdraw eligibility')] as $value => $label)
                                    @php($alreadyApplied = $value === 'confirm' ? $state === 'confirmed' : $state === 'withdrawn')
                                    <label for="decision-{{ $value }}" class="flex min-w-0 items-start gap-3 rounded-md border border-stone-400 px-4 py-3 has-[:checked]:border-indigo-700 has-[:checked]:bg-indigo-50 focus-within:outline focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-indigo-700 {{ $alreadyApplied || $needsReload ? 'bg-stone-100' : 'cursor-pointer hover:border-indigo-700' }}">
                                        <input type="radio" id="decision-{{ $value }}" name="decision" value="{{ $value }}" required @checked($decision === $value) @disabled($alreadyApplied || $needsReload)
                                               aria-labelledby="label-{{ $value }}" aria-describedby="help-{{ $value }}{{ isset($formErrors['decision']) ? ' error-decision' : '' }}"
                                               aria-invalid="{{ isset($formErrors['decision']) ? 'true' : 'false' }}" class="mt-1 shrink-0 border-stone-500 text-indigo-700 focus:ring-indigo-700">
                                        <span>
                                            <span id="label-{{ $value }}" class="block font-semibold">{{ $label }}</span>
                                            <span id="help-{{ $value }}" class="mt-1 block text-sm text-stone-700">
                                                @if ($alreadyApplied)
                                                    {{ $value === 'confirm' ? __('Eligibility is already confirmed.') : __('Eligibility is already withdrawn.') }}
                                                @elseif ($value === 'confirm')
                                                    {{ __('Accept the evidence that the requester is a faculty member, staff member, or officer.') }}
                                                @else
                                                    {{ __('Block new reservation requests. The requester keeps access to their existing reservations.') }}
                                                @endif
                                            </span>
                                        </span>
                                    </label>
                                @endforeach
                            </div>
                        </fieldset>

                        <div>
                            <label for="reason" class="block font-semibold">{{ __('Reason for this decision') }}</label>
                            <p id="reason-help" class="mt-1 text-sm text-stone-600">{{ __('Summarize the demo evidence and why it supports your decision. Leave out personal documents and credentials. Maximum 1,000 characters.') }}</p>
                            <textarea id="reason" name="reason" rows="3" maxlength="1000" required @readonly($needsReload)
                                      aria-describedby="reason-help{{ isset($formErrors['reason']) ? ' error-reason' : '' }}" aria-invalid="{{ isset($formErrors['reason']) ? 'true' : 'false' }}"
                                      class="mt-2 block w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 aria-[invalid=true]:border-red-700">{{ $reason }}</textarea>
                        </div>
                        <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                            <button type="submit" @disabled($needsReload) class="availability-button disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Record decision') }}</button>
                            @unless ($needsReload)
                                <a href="{{ $freshUrl }}" class="inline-flex min-h-11 items-center text-sm text-indigo-700 underline underline-offset-4">{{ __('Start a fresh review') }}</a>
                            @endunless
                        </div>
                    </form>
                </section>
            @endif
        </div>
    </div>
</x-app-layout>
