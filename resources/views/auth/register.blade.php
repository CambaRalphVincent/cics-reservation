@extends('layouts.public')

@section('title', __('Register'))

@push('page-styles')
    <style>
        .register-panel .auth-heading h1 {
            margin-top: .5rem; font-size: clamp(2.2rem, 3.6vw, 3.2rem); letter-spacing: -.025em;
        }
        .register-panel .auth-form { border: 0; padding: 0; }
        .register-audience { margin-top: 1rem; color: var(--muted); max-width: 43ch; }
        .registration-steps { margin: 1.5rem 0 .85rem; padding-inline-start: 1.6rem; }
        .registration-steps li { margin-block: .5rem; padding-inline-start: .25rem; }
        .registration-steps li::marker { color: var(--accent); font-weight: 650; }
        .staff-note { color: var(--muted); font-size: .875rem; }
        .register-panel .submit-button { margin-top: .65rem; }
    </style>
@endpush

@section('content')
    <section class="auth-panel register-panel" aria-labelledby="register-heading">
        <div class="auth-heading">
            <p class="college">{{ __('College of Informatics and Computing Sciences') }}</p>
            <h1 id="register-heading">{{ __('Create an account') }}</h1>
            <p class="register-audience">{{ __('For CICS faculty, staff, and officers of recognized student organizations.') }}</p>
            <ol class="registration-steps">
                <li>{{ __('Register with your full name and email.') }}</li>
                <li>{{ __('Open the link in your email to verify your address.') }}</li>
                <li>{{ __('Wait for an administrator to confirm your eligibility.') }}</li>
                <li>{{ __('Use a confirmed department or organization membership to request a room or borrow equipment.') }}</li>
            </ol>
            <p class="staff-note">{{ __('Staff access is assigned separately.') }}</p>
        </div>

        <div>
            <form class="auth-form" data-account-form method="POST" action="{{ route('register') }}">
                @csrf

                <div class="field">
                    <label for="name">{{ __('Full name') }}</label>
                    <input id="name" name="name" type="text" value="{{ old('name') }}" required maxlength="255" autocomplete="name"
                        @if ($errors->has('name')) aria-invalid="true" aria-describedby="name-error" @endif>
                    <x-input-error id="name-error" class="field-error" :messages="$errors->get('name')" />
                </div>

                <div class="field">
                    <label for="email">{{ __('Email') }}</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" required maxlength="255" autocomplete="email" autocapitalize="none"
                        aria-describedby="email-hint{{ $errors->has('email') ? ' email-error' : '' }}"
                        @if ($errors->has('email')) aria-invalid="true" @endif>
                    <p class="field-hint" id="email-hint">{{ __('Use a lowercase email address you can check.') }}</p>
                    <x-input-error id="email-error" class="field-error" :messages="$errors->get('email')" />
                </div>

                <div class="field">
                    <label id="password-label" for="password">{{ __('Password') }}</label>
                    <div class="password-control">
                        <input id="password" name="password" type="password" required minlength="8" autocomplete="new-password"
                            aria-describedby="password-hint{{ $errors->has('password') ? ' password-error' : '' }}"
                            @if ($errors->has('password')) aria-invalid="true" @endif>
                        <button type="button" class="password-toggle" aria-controls="password"
                            aria-labelledby="visibility-action password-label" data-hide="{{ __('Hide') }}" hidden>
                            <span id="visibility-action">{{ __('Show') }}</span>
                        </button>
                    </div>
                    <p class="field-hint" id="password-hint">{{ __('Use at least 8 characters.') }}</p>
                    <x-input-error id="password-error" class="field-error" :messages="$errors->get('password')" />
                </div>

                <button class="submit-button" type="submit" data-pending="{{ __('Creating account…') }}">{{ __('Register') }}</button>
            </form>

            <p class="account-prompt">
                {{ __('Already have an account?') }}
                <a class="text-link" href="{{ route('login') }}">{{ __('Log in') }}</a>
            </p>
        </div>
    </section>
@endsection
