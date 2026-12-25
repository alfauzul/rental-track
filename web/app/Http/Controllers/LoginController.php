<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use App\Support\Online;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * Email and password sign-in. Only active people on the staff list can sign in.
 * Signing in keeps the person signed in on that device for 30 days.
 * Five wrong tries for the same email from the same device locks that email for one minute.
 */
class LoginController extends Controller
{
    public function show()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        $email = Str::lower(trim($data['email']));
        $key = 'login:'.$email.'|'.$request->ip();

        if (RateLimiter::tooManyAttempts($key, 5)) {
            $seconds = RateLimiter::availableIn($key);

            return back()->withInput($request->only('email'))
                ->with('error', "Too many tries. Wait {$seconds} seconds and try again.");
        }

        $staff = Staff::where('email', $email)->where('active', true)->first();
        if (! $staff || ! $staff->password || ! Hash::check($data['password'], $staff->password)) {
            RateLimiter::hit($key, 60);

            return back()->withInput($request->only('email'))
                ->with('error', 'Wrong email or password. First time here, or forgot it? Tap "Forgot your password?" below.');
        }

        RateLimiter::clear($key);
        // Stays signed in on this device for 30 days (config/auth.php 'remember'), then asks again.
        Auth::login($staff, true);
        $request->session()->regenerate();
        $staff->forceFill(['last_login_at' => now()])->save();

        return $staff->must_change_password
            ? redirect()->route('password.edit')
            : redirect()->intended(route('home'));
    }

    public function logout(Request $request)
    {
        Online::leave($request->user());
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function editPassword(Request $request)
    {
        return view('auth.password', ['forced' => $request->user()->must_change_password]);
    }

    public function updatePassword(Request $request)
    {
        $me = $request->user();
        $request->validate([
            'current_password' => ['required', 'current_password'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(8)->letters()->numbers()],
        ], [
            'current_password.current_password' => 'Your current password is not right.',
            'password.different' => 'Choose a new password that is different from the current one.',
        ]);

        $me->forceFill(['password' => $request->input('password'), 'must_change_password' => false])->save();
        Auth::logoutOtherDevices($request->input('password'));
        $request->session()->regenerate();

        return redirect()->route('home')->with('status', 'Password changed.');
    }
}
