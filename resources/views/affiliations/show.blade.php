<x-app-layout>
    @php
        $active = (string) $affiliation->active === '1';
        $status = $coherentCatalog ? ($active ? __('Active') : __('Inactive')) : __('Requires review');
        $signatory = match ($affiliation->kind) {
            'organization' => __('Organization adviser'),
            'department' => __('Department head'),
            default => __('Adviser or department head'),
        };
        $notice = session('affiliation_status_target') === (string) $affiliation->id ? session('status') : null;
        $activating = $stateAction === 'activate';
        $activationBlocked = $activating && $activationRestricted;
        $stateHeading = $activating ? __('Activate affiliation') : __('Deactivate affiliation');
        $editOpen = $useUpdateInput || (request()->boolean('fresh') && request()->boolean('edit'));
        $formErrors = $useOldInput ? $errors->getBag('default')->getMessages() : [];
        $errorTargets = match (true) {
            ! $coherentCatalog => [],
            $useUpdateInput => ['name' => 'name', 'adviser_or_head_name' => 'adviser_or_head_name', 'reason' => 'update-reason'],
            $useStateInput && ! $activationBlocked => ['reason' => 'state-reason'],
            default => [],
        };
        $fieldClass = 'mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 aria-[invalid=true]:border-red-700';
        $summaryClass = 'min-h-11 cursor-pointer py-2 font-semibold text-indigo-700 hover:underline hover:underline-offset-4';
        $buttonClass = 'inline-flex min-h-11 items-center rounded-md px-4 py-2 font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <a href="{{ route('affiliations.index', ['state' => $active ? 'active' : 'inactive', ...$listQuery]) }}" class="availability-back">
                <span aria-hidden="true">←</span> {{ __('Back to affiliations') }}
            </a>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2">
                <h1 class="min-w-0">{{ $affiliation->name }}</h1>
                <span class="rounded-full px-3 py-1 text-sm font-semibold {{ $coherentCatalog && $active ? 'bg-emerald-100 text-emerald-900' : 'bg-stone-200 text-stone-800' }}">
                    <span class="sr-only">{{ __('Affiliation status') }} </span>{{ $status }}
                </span>
            </div>

            @if ($notice === 'affiliation-created')
                <p role="status" class="dashboard-flash mt-4 [overflow-wrap:anywhere]">{{ __(':name was created.', ['name' => $affiliation->name]) }}</p>
            @elseif ($notice === 'affiliation-recorded')
                <p role="status" class="dashboard-flash mt-4">{{ __('Affiliation change saved.') }}</p>
            @elseif ($notice === 'affiliation-replayed')
                <p role="status" class="dashboard-flash mt-4">{{ __('This change was already recorded.') }}</p>
            @endif

            <dl class="mt-6 grid gap-4 border-y border-[#d8d8cf] py-5 sm:grid-cols-2">
                <div class="min-w-0">
                    <dt class="text-sm font-semibold text-stone-600">{{ __('Affiliation type') }}</dt>
                    <dd class="mt-1 [overflow-wrap:anywhere]">{{ ucfirst((string) $affiliation->kind) }}</dd>
                </div>
                <div class="min-w-0">
                    <dt class="text-sm font-semibold text-stone-600">{{ $signatory }}</dt>
                    <dd class="mt-1 [overflow-wrap:anywhere]">{{ $affiliation->adviser_or_head_name }}</dd>
                </div>
            </dl>

            @if ($useOldInput)
                <div role="alert" class="mt-5 border-l-2 border-amber-700 bg-amber-50 px-4 py-3 [overflow-wrap:anywhere]">
                    <p class="font-semibold">{{ $staleForm ? __('Reload the saved details before making a change.') : __('Check the affiliation change') }}</p>
                    @if ($formErrors)
                        <ul class="mt-1 list-disc space-y-1 ps-5 text-sm">
                            @foreach ($formErrors as $field => $messages)
                                <li id="{{ $field }}-error">
                                    @if (isset($errorTargets[$field]))
                                        <a href="#{{ $errorTargets[$field] }}" class="underline underline-offset-4">{{ implode(' ', $messages) }}</a>
                                    @else
                                        {{ implode(' ', $messages) }}
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <a href="{{ route('affiliations.show', ['affiliation' => $affiliation->id, ...$listQuery, 'fresh' => 1, ...($useUpdateInput ? ['edit' => 1] : [])]) }}"
                       class="mt-1 inline-flex min-h-11 items-center text-sm font-semibold text-indigo-700 underline underline-offset-4">{{ __('Reload saved details and start again') }}</a>
                </div>
            @endif

            @if (! $coherentCatalog)
                <p role="alert" class="availability-alert">{{ __('This catalog record requires administrator review before it can be changed.') }}</p>
            @else
                <details class="border-b border-[#d8d8cf] py-3" @if (($activating && ! $editOpen) || $useStateInput) open @endif>
                    <summary class="{{ $summaryClass }}">{{ $stateHeading }}</summary>
                    @if ($activationBlocked)
                        <p class="mb-2 text-stone-700">{{ __('You have a confirmed current membership in this affiliation. Another authorized administrator must activate it.') }}</p>
                    @else
                        <p class="mt-1 text-sm text-stone-700">{{ $activating
                            ? __('Once active, eligible requesters can use their confirmed membership in this affiliation when booking.')
                            : __('While inactive, this affiliation cannot be used for new requests. Its memberships and history are kept for reactivation.') }}</p>
                        <form method="post" action="{{ route('affiliations.update', ['affiliation' => $affiliation->id, ...$listQuery]) }}" class="mb-2 mt-4 space-y-4">
                            @csrf
                            <input type="hidden" name="action" value="{{ $stateAction }}">
                            <input type="hidden" name="expected_revision" value="{{ $expectedRevision }}">
                            <input type="hidden" name="idempotency_key" value="{{ $stateKey }}">
                            <div>
                                <label for="state-reason" class="block font-semibold">{{ $activating ? __('Reason for activation') : __('Reason for deactivation') }}</label>
                                <textarea id="state-reason" name="reason" rows="2" maxlength="1000" required class="{{ $fieldClass }} resize-y"
                                          aria-invalid="{{ $useStateInput && isset($formErrors['reason']) ? 'true' : 'false' }}"
                                          aria-describedby="state-reason-help{{ $useStateInput && isset($formErrors['reason']) ? ' reason-error' : '' }}">{{ $stateReason }}</textarea>
                                <p id="state-reason-help" class="mt-1 text-sm text-stone-600">{{ __('Use demo information for the audit log. Maximum 1,000 characters.') }}</p>
                            </div>
                            <button type="submit" @disabled($staleForm) class="{{ $buttonClass }} {{ $activating ? 'bg-indigo-700 hover:bg-indigo-800' : 'bg-red-700 hover:bg-red-800' }}">{{ $stateHeading }}</button>
                        </form>
                    @endif
                </details>

                <details class="border-b border-[#d8d8cf] py-3" @if ($editOpen) open @endif>
                    <summary class="{{ $summaryClass }}">{{ __('Edit details') }}</summary>
                    <form method="post" action="{{ route('affiliations.update', ['affiliation' => $affiliation->id, ...$listQuery]) }}" class="mb-2 mt-3 space-y-5">
                        @csrf
                        <input type="hidden" name="action" value="update">
                        <input type="hidden" name="expected_revision" value="{{ $expectedRevision }}">
                        <input type="hidden" name="idempotency_key" value="{{ $updateKey }}">
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div class="min-w-0">
                                <label for="name" class="block font-semibold">{{ __('Affiliation name') }}</label>
                                <input type="text" id="name" name="name" value="{{ $name }}" maxlength="160" required class="{{ $fieldClass }}"
                                       aria-invalid="{{ $useUpdateInput && isset($formErrors['name']) ? 'true' : 'false' }}" @if ($useUpdateInput && isset($formErrors['name'])) aria-describedby="name-error" @endif>
                            </div>
                            <div class="min-w-0">
                                <label for="adviser_or_head_name" class="block font-semibold">{{ $signatory }}</label>
                                <input type="text" id="adviser_or_head_name" name="adviser_or_head_name" value="{{ $adviserOrHeadName }}" maxlength="160" required class="{{ $fieldClass }}"
                                       aria-invalid="{{ $useUpdateInput && isset($formErrors['adviser_or_head_name']) ? 'true' : 'false' }}" @if ($useUpdateInput && isset($formErrors['adviser_or_head_name'])) aria-describedby="adviser_or_head_name-error" @endif>
                            </div>
                        </div>
                        <div>
                            <label for="update-reason" class="block font-semibold">{{ __('Reason for editing') }}</label>
                            <textarea id="update-reason" name="reason" rows="3" maxlength="1000" required class="{{ $fieldClass }} resize-y"
                                      aria-invalid="{{ $useUpdateInput && isset($formErrors['reason']) ? 'true' : 'false' }}"
                                      aria-describedby="update-reason-help{{ $useUpdateInput && isset($formErrors['reason']) ? ' reason-error' : '' }}">{{ $updateReason }}</textarea>
                            <p id="update-reason-help" class="mt-1 text-sm text-stone-600">{{ __('Use fictional names and a demo reason. Leave out credentials and personal documents. Maximum 1,000 characters for the reason.') }}</p>
                        </div>
                        <button type="submit" @disabled($staleForm) class="{{ $buttonClass }} bg-indigo-700 hover:bg-indigo-800">{{ __('Save details') }}</button>
                    </form>
                </details>
            @endif
        </div>
    </div>
</x-app-layout>
