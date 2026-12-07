@extends('layouts.public')

@section('title', __('Log in'))

@push('page-styles')
    <style>
        body { min-height: 100vh; min-height: 100svh; display: flex; flex-direction: column; }
        main.wrap { flex: 1; display: grid; align-items: center; padding-block: clamp(1.5rem, 4vh, 3rem); }
        .login-panel { width: min(100%, 26.625rem); margin-inline: auto; }
        .login-heading { margin-bottom: 1.5rem; }
        .login-heading h1 { margin-top: .45rem; font-size: clamp(2.2rem, 4vw, 3.4rem); letter-spacing: -.02em; }
        .login-form { border: 0; padding: 0; gap: 1rem; }
        .password-label-row { display: flex; flex-wrap: wrap; align-items: baseline; justify-content: space-between; gap: .25rem .8rem; margin-bottom: .35rem; }
        .password-label-row label { margin: 0; }
        .recovery-link { color: var(--muted); font-size: .9rem; min-height: 24px; text-decoration: underline; text-underline-offset: .2em; }
        .login-form .remember { justify-self: start; }
    </style>
@endpush

@section('content')
    <section class="login-panel" aria-labelledby="login-heading">
        <div class="login-heading">
            <p class="college">{{ __('College of Informatics and Computing Sciences') }}</p>
            <h1 id="login-heading">{{ __('Log in') }}</h1>
        </div>

        <form class="auth-form login-form" data-account-form method="POST" action="{{ route('login') }}">
            @csrf

            @if (session('status'))
                <p class="status" role="status">{{ session('status') }}</p>
            @endif

            <div class="field">
                <label for="email">{{ __('Email') }}</label>
                <input id="email" name="email" type="email" value="{{ old('email') }}" required autofocus autocomplete="username"
                    aria-describedby="email-hint{{ $errors->has('email') ? ' email-error' : '' }}"
                    @if ($errors->has('email')) aria-invalid="true" @endif>
                <p class="field-hint" id="email-hint">{{ __('Use the email address you registered with.') }}</p>
                <x-input-error id="email-error" class="field-error" :messages="$errors->get('email')" />
            </div>

            <div class="field">
                <div class="password-label-row">
                    <label id="password-label" for="password">{{ __('Password') }}</label>
                    @if (Route::has('password.request'))
                        <a class="recovery-link" href="{{ route('password.request') }}">{{ __('Forgot your password?') }}</a>
                    @endif
                </div>
                <div class="password-control">
                    <input id="password" name="password" type="password" required autocomplete="current-password"
                        @if ($errors->has('password')) aria-invalid="true" aria-describedby="password-error" @endif>
                    <button type="button" class="password-toggle" aria-controls="password"
                        aria-labelledby="visibility-action password-label" data-hide="{{ __('Hide') }}" hidden>
                        <span id="visibility-action">{{ __('Show') }}</span>
                    </button>
                </div>
                <x-input-error id="password-error" class="field-error" :messages="$errors->get('password')" />
            </div>

            <label class="remember" for="remember_me">
                <input id="remember_me" type="checkbox" name="remember" @checked(old('remember'))>
                {{ __('Remember me') }}
            </label>

            <button class="submit-button" type="submit" data-pending="{{ __('Logging in…') }}">{{ __('Log in') }}</button>
        </form>

        @if (Route::has('register'))
            <p class="account-prompt">
                {{ __("Don't have an account?") }}
                <a class="text-link" href="{{ route('register') }}">{{ __('Register') }}</a>
            </p>
        @endif
    </section>
@endsection
