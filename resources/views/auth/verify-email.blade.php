<x-guest-layout>
    <div class="mb-4 text-sm text-gray-600">
        {{ __('Verify your current email address using its verification link. You can request another link below or correct the address in your profile. Administrator eligibility confirmation is also required before new reservations.') }}
    </div>

    @if (session('verification_delivery_failed'))
        <div class="mb-4 text-sm text-red-600" role="alert">
            {{ __('Your account was saved, but the verification email could not be sent. Please try resending it.') }}
        </div>
    @endif

    <a href="{{ route('profile.edit') }}" class="underline text-sm text-gray-600 hover:text-gray-900">
        {{ __('Correct my email address') }}
    </a>

    @if (session('status') == 'verification-link-sent')
        <div class="mb-4 font-medium text-sm text-green-600">
            {{ __('A new verification link has been sent to your current email address.') }}
        </div>
    @endif

    <div class="mt-4 flex items-center justify-between">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf

            <div>
                <x-primary-button>
                    {{ __('Resend Verification Email') }}
                </x-primary-button>
            </div>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf

            <button type="submit" class="underline text-sm text-gray-600 hover:text-gray-900 rounded-md focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-indigo-500">
                {{ __('Log Out') }}
            </button>
        </form>
    </div>
</x-guest-layout>
