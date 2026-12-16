<?php

namespace App\Http\Controllers;

use App\Models\Staff;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;

/**
 * First admin password, without SSH: works only while ADMIN_SETUP_KEY is set in .env
 * and no admin has a password yet. After that the page is gone (404).
 */
class SetupController extends Controller
{
    private function open(): bool
    {
        return filled(config('app.admin_setup_key'))
            && ! Staff::where('role', 'admin')->whereNotNull('password')->exists();
    }

    public function show()
    {
        abort_unless($this->open(), 404);

        return view('auth.setup');
    }

    public function store(Request $request)
    {
        abort_unless($this->open(), 404);
        $data = $request->validate([
            'key' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'confirmed', Password::min(8)->letters()->numbers()],
        ]);
        if (! hash_equals((string) config('app.admin_setup_key'), $data['key'])) {
            return back()->withInput($request->only('email'))->withErrors(['key' => 'The setup key is not right.']);
        }
        $admin = Staff::where('email', Str::lower(trim($data['email'])))->where('role', 'admin')->where('active', true)->first();
        if (! $admin) {
            return back()->withInput($request->only('email'))->withErrors(['email' => 'This email is not an active admin on the staff list.']);
        }
        $admin->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();

        return redirect()->route('login')->with('status', 'Admin password set. Sign in, then remove ADMIN_SETUP_KEY from .env.');
    }
}
