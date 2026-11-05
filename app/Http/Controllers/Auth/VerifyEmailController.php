<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\VerifyEmailRequest;
use App\Services\IdentityService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;

class VerifyEmailController extends Controller
{
    public function __invoke(VerifyEmailRequest $request, IdentityService $identity): RedirectResponse
    {
        $user = $identity->verifyEmail(
            $request->user(),
            (string) $request->route('hash'),
            $request->query('email_revision'),
        );
        Auth::setUser($user);

        return redirect()->intended(route('dashboard', absolute: false).'?verified=1');
    }
}
