<?php

namespace App\Http\Controllers\Auth;

use App\Events\UserRegistered;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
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
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'lowercase', 'email', 'max:255', 'unique:'.User::class],
            'mobile' => ['required', 'string', 'regex:/^\+?[0-9]{9,15}$/D'],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        $user = User::create([
            'name' => $request->name,
            'email' => $request->email,
            'mobile' => $request->mobile,
            'password' => Hash::make($request->password),
        ]);

	    $user->assignRole('seller');

        event(new UserRegistered($user));
        // SEC-01: sends the branded verification email (immediately) via Laravel's listener.
        event(new Registered($user));
        // Tells the team (support@socialeaz.com) about the new customer, with their details.
        \App\Services\Notifications\Emitters\SignupNotifications::registered($user);

        Auth::login($user);
        // The welcome modal: shown once, on the first app page after the email is confirmed.
        app(\App\Services\Onboarding\WelcomeExperience::class)->arm($user);

        // The optional website / profile for the growth report. Kept as typed; a mistake is corrected
        // on the report page, so nothing about it can stop a registration.
        rescue(fn () => app(\App\Services\Growth\GrowthAnalyzer::class)->remember($user, $request->input('business_url')));

        // The account stays locked until the email is confirmed (EnsureEmailIsVerified). The
        // verification link then continues to onboarding (connect a social account first).
        return redirect()->route('verification.notice')
            ->with('just_registered', true)
            ->with('ga_events', [['sign_up', ['method' => 'email']]]);
    }
}
