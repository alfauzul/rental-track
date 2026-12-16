<?php

namespace App\Http\Controllers;

use App\Mail\SignInLink;
use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Sign-in by emailed link. Only people on the staff list (and active) get a link.
 * The link is single use, expires after 15 minutes, and only its SHA-256 hash is stored.
 */
class LoginController extends Controller
{
    private const MINUTES = 15;

    public function show(Request $request)
    {
        return view('auth.login', ['sent' => session('sent'), 'error' => session('error')]);
    }

    public function send(Request $request)
    {
        $email = Str::lower(trim((string) $request->input('email')));
        if ($email === '') {
            return back()->with('error', 'Enter your email address.');
        }
        $staff = Staff::where('email', $email)->where('active', true)->first();
        if (! $staff) {
            return back()->withInput()->with('error', 'This email is not on the Rental Track staff list. Ask an admin to add you.');
        }

        $token = Str::random(48);
        DB::table('login_tokens')->insert([
            'token_hash' => hash('sha256', $token),
            'staff_id' => $staff->id,
            'expires_at' => now()->addMinutes(self::MINUTES),
        ]);
        DB::table('login_tokens')->where('expires_at', '<', now()->subDay())->delete();

        Mail::to($staff->email)->send(new SignInLink($staff, route('login.confirm', $token), self::MINUTES));

        return back()->with('sent', $email);
    }

    /** Email scanners open links, so the GET only shows a button; the POST signs in. */
    public function confirm(string $token)
    {
        return $this->tokenRow($token)
            ? view('auth.confirm', ['token' => $token])
            : redirect()->route('login')->with('error', 'That sign-in link has expired or was already used. Send a new one.');
    }

    public function redeem(Request $request, string $token)
    {
        $row = $this->tokenRow($token);
        if (! $row) {
            return redirect()->route('login')->with('error', 'That sign-in link has expired or was already used. Send a new one.');
        }
        $used = DB::table('login_tokens')->where('token_hash', $row->token_hash)->whereNull('used_at')->update(['used_at' => now()]);
        $staff = Staff::where('id', $row->staff_id)->where('active', true)->first();
        if (! $used || ! $staff) {
            return redirect()->route('login')->with('error', 'That sign-in link has expired or was already used. Send a new one.');
        }

        Auth::login($staff);
        $request->session()->regenerate();
        $staff->forceFill(['last_login_at' => now()])->save();

        return redirect()->intended(route('home'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    private function tokenRow(string $token): ?object
    {
        return DB::table('login_tokens')
            ->where('token_hash', hash('sha256', $token))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->first();
    }
}
