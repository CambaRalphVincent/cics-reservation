<?php

namespace App\Http\Controllers;

use App\Http\Requests\ProfileUpdateRequest;
use App\Services\IdentityService;
use App\Services\VerificationDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redirect;
use Illuminate\View\View;

class ProfileController extends Controller
{
    /**
     * Display the user's profile form.
     */
    public function edit(Request $request): View
    {
        return view('profile.edit', [
            'user' => $request->user(),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, IdentityService $identity, VerificationDelivery $delivery): RedirectResponse
    {
        $data = $request->validated();
        $user = $identity->updateProfile(
            $request->user(), $data['name'], $data['email'], $data['expected_identity_revision'],
        );
        Auth::setUser($user);

        if ($user->wasChanged('email')) {
            DB::afterCommit(function () use ($user, $request, $delivery): void {
                if (! $delivery->send($user)) {
                    $request->session()->flash('verification_delivery_failed', true);
                }
            });
        }

        return Redirect::route('profile.edit')->with('status', 'profile-updated');
    }

    /**
     * Keep self-service deletion disabled until account-closure rules are defined.
     */
    public function destroy(): never
    {
        abort(403, 'Self-service account deletion is unavailable.');
    }
}
