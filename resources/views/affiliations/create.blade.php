<x-app-layout>
    @php
        $formErrors = $useOldInput ? $errors->getBag('default')->getMessages() : [];
        $errorTargets = ['kind' => 'kind-organization', 'name' => 'name', 'adviser_or_head_name' => 'adviser_or_head_name', 'reason' => 'reason'];
        $fieldClass = 'mt-2 block min-h-11 w-full rounded-md border-stone-400 focus:border-indigo-700 focus:ring-indigo-700 aria-[invalid=true]:border-red-700';
    @endphp

    <div class="availability-page">
        <div class="availability-content mx-auto max-w-3xl px-4 sm:px-6 lg:px-8">
            <a href="{{ route('affiliations.index', $listQuery) }}" class="availability-back">
                <span aria-hidden="true">←</span> {{ __('Back to affiliations') }}
            </a>
            <h1>{{ __('Create affiliation') }}</h1>

            @if ($formErrors)
                <div role="alert" class="mt-6 border-l-2 border-red-700 bg-red-50 px-4 py-3">
                    <p class="font-semibold">{{ __('Check the affiliation details') }}</p>
                    <ul class="mt-1 list-disc space-y-1 ps-5 text-sm [overflow-wrap:anywhere]">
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
                </div>
            @endif

            <form method="post" action="{{ route('affiliations.store', $listQuery) }}" class="mt-7 space-y-6 border-t border-[#d8d8cf] pt-6">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">

                <fieldset class="min-w-0" aria-describedby="kind-help{{ isset($formErrors['kind']) ? ' kind-error' : '' }}">
                    <legend class="font-semibold">{{ __('Affiliation type') }}</legend>
                    <p id="kind-help" class="mt-1 text-sm text-stone-600">{{ __('This choice is permanent once you create the affiliation.') }}</p>
                    <div class="mt-2 grid gap-3 sm:grid-cols-2">
                        @foreach (['organization' => __('Organization'), 'department' => __('Department')] as $value => $typeLabel)
                            <label for="kind-{{ $value }}" class="flex min-h-11 cursor-pointer items-center gap-3 rounded-md border border-stone-400 bg-white px-4 py-2 hover:border-indigo-700 has-[:checked]:border-indigo-700 has-[:checked]:bg-indigo-50 focus-within:ring-2 focus-within:ring-indigo-700 focus-within:ring-offset-2">
                                <input type="radio" id="kind-{{ $value }}" name="kind" value="{{ $value }}" required @checked($kind === $value)
                                       aria-invalid="{{ isset($formErrors['kind']) ? 'true' : 'false' }}" class="shrink-0 text-indigo-700 focus:ring-indigo-700">
                                <span class="font-medium">{{ $typeLabel }}</span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div class="min-w-0">
                        <label for="name" class="block font-semibold">{{ __('Affiliation name') }}</label>
                        <input type="text" id="name" name="name" value="{{ $name }}" required maxlength="160" class="{{ $fieldClass }}"
                               aria-invalid="{{ isset($formErrors['name']) ? 'true' : 'false' }}" aria-describedby="name-help{{ isset($formErrors['name']) ? ' name-error' : '' }}">
                        <p id="name-help" class="mt-1 text-sm text-stone-600">{{ __('Use a fictional name, such as Demo Computing Society.') }}</p>
                    </div>
                    <div class="min-w-0">
                        <label for="adviser_or_head_name" class="block font-semibold">{{ __('Adviser or department head') }}</label>
                        <input type="text" id="adviser_or_head_name" name="adviser_or_head_name" value="{{ $adviserOrHeadName }}" required maxlength="160" class="{{ $fieldClass }}"
                               aria-invalid="{{ isset($formErrors['adviser_or_head_name']) ? 'true' : 'false' }}" aria-describedby="signatory-help{{ isset($formErrors['adviser_or_head_name']) ? ' adviser_or_head_name-error' : '' }}">
                        <p id="signatory-help" class="mt-1 text-sm text-stone-600">{{ __('Use a fictional name for the organization’s adviser or the department’s head.') }}</p>
                    </div>
                </div>

                <div>
                    <label for="reason" class="block font-semibold">{{ __('Reason for adding this affiliation') }}</label>
                    <textarea id="reason" name="reason" rows="3" maxlength="1000" required class="{{ $fieldClass }} resize-y"
                              aria-invalid="{{ isset($formErrors['reason']) ? 'true' : 'false' }}" aria-describedby="reason-help{{ isset($formErrors['reason']) ? ' reason-error' : '' }}">{{ $reason }}</textarea>
                    <p id="reason-help" class="mt-1 text-sm text-stone-600">{{ __('Your reason is saved in the audit log. Use up to 1,000 characters of demo information and leave out credentials and personal documents.') }}</p>
                </div>

                <p class="border-l-2 border-indigo-700 bg-indigo-50 px-4 py-3 text-sm text-stone-800">
                    <strong class="block font-semibold">{{ __('New affiliations start inactive') }}</strong>
                    {{ __('After saving, review the affiliation and activate it when it’s ready to use.') }}
                </p>

                <div class="flex flex-wrap items-center gap-x-5 gap-y-2">
                    <button type="submit" class="availability-button focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-700">{{ __('Create inactive affiliation') }}</button>
                    @if ($useOldInput)
                        <a href="{{ route('affiliations.create', ['fresh' => 1, ...$listQuery]) }}" class="inline-flex min-h-11 items-center text-indigo-700 underline underline-offset-4">{{ __('Start with a blank form') }}</a>
                    @endif
                </div>
            </form>
        </div>
    </div>
</x-app-layout>
