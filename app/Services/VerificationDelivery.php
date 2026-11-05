<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class VerificationDelivery
{
    // Call after commit. A delivery failure cannot undo an already saved identity.
    public function send(User $user, bool $registration = false): bool
    {
        $user = $user->fresh();

        try {
            if ($registration) {
                event(new Registered($user));
            } elseif (! $user->hasVerifiedEmail()) {
                $user->sendEmailVerificationNotification();
            }
        } catch (TransportExceptionInterface $exception) {
            // Transport messages may contain credentials, recipients or signed URLs.
            Log::warning('Verification email delivery failed; the account can retry.', [
                'user_id' => $user->getKey(),
                'exception_type' => $exception::class,
            ]);

            return false;
        }

        return true;
    }
}
