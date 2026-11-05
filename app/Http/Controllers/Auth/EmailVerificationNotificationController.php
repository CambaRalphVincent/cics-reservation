<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\VerificationDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmailVerificationNotificationController extends Controller
{
    public function store(Request $request, VerificationDelivery $delivery): RedirectResponse
    {
        $user = $request->user()->fresh();

        if ($user->hasVerifiedEmail()) {
            return redirect()->intended(route('dashboard', absolute: false));
        }

        DB::afterCommit(function () use ($user, $request, $delivery): void {
            if ($delivery->send($user)) {
                $request->session()->flash('status', 'verification-link-sent');
            } else {
                $request->session()->flash('verification_delivery_failed', true);
            }
        });

        return back();
    }
}
