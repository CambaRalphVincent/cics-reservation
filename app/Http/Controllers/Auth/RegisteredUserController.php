<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\IdentityService;
use App\Services\VerificationDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): View
    {
        return view('auth.register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws ValidationException
     */
    public function store(Request $request, IdentityService $identity, VerificationDelivery $delivery): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'password' => [
                'required',
                Rule::when($request->has('password_confirmation'), 'confirmed'),
                Rules\Password::defaults(),
            ],
        ]);

        $user = $identity->register($request->name, $request->email, $request->password);
        DB::afterCommit(function () use ($user, $request, $delivery): void {
            Auth::login($user);

            if (! $delivery->send($user, registration: true)) {
                $request->session()->flash('verification_delivery_failed', true);
            }
        });

        return redirect()->route('verification.notice');
    }
}
