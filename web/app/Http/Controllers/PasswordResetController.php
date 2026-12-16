<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * "Forgot your password?": also how staff sign in the first time.
 * Active people on the staff list get an emailed link (valid 60 minutes) to set a password.
 * The page says the same thing whether or not the email is on the list.
 */
class PasswordResetController extends Controller
{
    private const SENT = 'If this email is on the Rental Track staff list, a link to set your password is on its way. Check your inbox (and spam folder). The link works for 60 minutes.';

    public function request()
    {
        return view('auth.forgot');
    }

    public function email(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);
        $email = Str::lower(trim($request->input('email')));
        try {
            $status = Password::sendResetLink(['email' => $email, 'active' => 1]);
        } catch (\Throwable $e) {
            report($e); // written to storage/logs/laravel.log for the admin
            if ($staff = Staff::where('email', $email)->first()) {
                Password::deleteToken($staff);
            }

            return back()->withInput()->with('error', 'The email could not be sent right now. Please try again later, or ask an admin for a temporary password.');
        }

        if ($status === Password::RESET_THROTTLED) {
            return back()->withInput()->with('error', 'A link was just sent. Wait a minute before asking again.');
        }

        return back()->with('status', self::SENT);
    }

    public function edit(Request $request, string $token)
    {
        return view('auth.reset', ['token' => $token, 'email' => $request->query('email')]);
    }

    public function update(Request $request)
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', PasswordRule::min(8)->letters()->numbers()],
        ]);

        $status = Password::reset(
            ['email' => Str::lower(trim($request->input('email'))), 'active' => 1] + $request->only('password', 'password_confirmation', 'token'),
            function (Staff $staff, string $password) {
                $staff->forceFill(['password' => $password, 'must_change_password' => false])->save();
                event(new PasswordReset($staff));
            }
        );

        return $status === Password::PASSWORD_RESET
            ? redirect()->route('login')->with('status', 'Password saved. Sign in with your new password.')
            : back()->withInput($request->only('email'))->with('error', 'This link has expired or was already used. Ask for a new one from "Forgot your password?".');
    }
}
