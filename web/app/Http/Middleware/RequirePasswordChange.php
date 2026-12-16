<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Signs out anyone an admin has set to inactive (or removed), straight away, on their next click.
 * People signed in with a temporary password must choose their own before using the app.
 */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next)
    {
        $me = $request->user();
        if ($me && ! $me->active) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login')->with('error', 'Your account is not active. Please contact an admin.');
        }
        if ($me && $me->must_change_password && ! $request->routeIs('password.*', 'logout')) {
            return redirect()->route('password.edit');
        }

        return $next($request);
    }
}
