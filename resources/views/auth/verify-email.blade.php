@extends('layouts.public')

@section('title', session('verification_delivery_failed') ? __('Resend your verification email') : __('Check your email'))

@push('page-styles')
    <style>
        .verification-panel .auth-heading h1 { font-size: clamp(2.2rem, 3.6vw, 3.2rem); letter-spacing: -.025em; }
        .verification-panel .auth-form { border: 0; padding: 0; }
        .verification-address { overflow-wrap: anywhere; }
        .eligibility-status { display: block; margin-bottom: .2rem; }
    </style>
@endpush

@section('content')
    <section class="auth-panel verification-panel" aria-labelledby="verification-heading">
        <div class="auth-heading">
            <p class="college">{{ __('College of Informatics and Computing Sciences') }}</p>
            <h1 id="verification-heading">@yield('title')</h1>
            <p class="auth-intro">
                {{ __('Account email') }}<br>
                <strong class="verification-address">{{ auth()->user()->email }}</strong>
            </p>
        </div>

        <div class="auth-form">
            @if (session('verification_delivery_failed'))
                <p class="field-error" role="alert">{{ __('Your account was saved, but the verification email could not be sent. Please try resending it.') }}</p>
            @else
                @if (session('status') === 'verification-link-sent')
                    <p class="status" role="status">{{ __('A new verification link has been sent to your current email address.') }}</p>
                @endif
                <p>{{ __('Open the verification email and follow the link to verify this address.') }}</p>
            @endif

            <p>
                @switch(auth()->user()->eligibility_state)
                    @case('pending')
                        <strong class="eligibility-status">{{ __('Pending approval') }}</strong>
                        {{ __('You can check availability after verifying your email. An administrator must confirm your eligibility before you can submit a request.') }}
                        @break
                    @case('confirmed')
                        {{ __('An administrator has confirmed your requester eligibility.') }}
                        @break
                    @case('withdrawn')
                        {{ __('Your requester eligibility was withdrawn. New reservations are unavailable.') }}
                        @break
                    @default
                        {{ __('Your requester eligibility needs administrator review.') }}
                @endswitch
            </p>

            <form method="POST" action="{{ route('verification.send') }}">
                @csrf
                <button type="submit" class="submit-button">{{ __('Resend verification email') }}</button>
            </form>
            <div class="form-options">
                <a class="text-link" href="{{ route('profile.edit') }}">{{ __('Correct my email address') }}</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="button">{{ __('Log out') }}</button>
                </form>
            </div>
        </div>
    </section>
@endsection
