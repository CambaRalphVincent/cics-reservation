<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        VerifyEmail::createUrlUsing(static fn (User $user): string => URL::temporarySignedRoute(
            'verification.verify',
            now()->addMinutes(config('auth.verification.expire', 60)),
            [
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
                'email_revision' => (string) $user->email_revision,
            ],
        ));

        RateLimiter::for('identity-registration', static fn (Request $request) => Limit::perMinute(6)->by('registration:'.$request->ip()));
        RateLimiter::for('identity-profile', static fn (Request $request) => Limit::perMinute(6)->by('profile:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('eligibility-read', static fn (Request $request) => Limit::perMinute(60)->by('eligibility-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('eligibility-write', static fn (Request $request) => Limit::perMinute(6)->by('eligibility-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('affiliation-read', static fn (Request $request) => Limit::perMinute(60)->by('affiliation-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('affiliation-write', static fn (Request $request) => Limit::perMinute(6)->by('affiliation-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('membership-read', static fn (Request $request) => Limit::perMinute(60)->by('membership-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('membership-write', static fn (Request $request) => Limit::perMinute(6)->by('membership-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('room-read', static fn (Request $request) => Limit::perMinute(60)->by('room-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('room-write', static fn (Request $request) => Limit::perMinute(6)->by('room-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('reservation-read', static fn (Request $request) => Limit::perMinute(60)->by('reservation-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('reservation-write', static fn (Request $request) => Limit::perMinute(6)->by('reservation-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('room-decision-read', static fn (Request $request) => Limit::perMinute(60)->by('room-decision-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('room-decision-write', static fn (Request $request) => Limit::perMinute(6)->by('room-decision-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('equipment-release-read', static fn (Request $request) => Limit::perMinute(60)->by('equipment-release-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('equipment-release-write', static fn (Request $request) => Limit::perMinute(6)->by('equipment-release-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('equipment-return-read', static fn (Request $request) => Limit::perMinute(60)->by('equipment-return-read:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('equipment-return-write', static fn (Request $request) => Limit::perMinute(6)->by('equipment-return-write:'.$request->user()->getAuthIdentifier()));
        RateLimiter::for('availability-read', static fn (Request $request) => Limit::perMinute(60)->by('availability-read:'.$request->user()->getAuthIdentifier()));
    }
}
