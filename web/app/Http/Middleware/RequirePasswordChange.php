<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** People signed in with a temporary password must choose their own before using the app. */
class RequirePasswordChange
{
    public function handle(Request $request, Closure $next)
    {
        $me = $request->user();
        if ($me && $me->must_change_password && ! $request->routeIs('password.*', 'logout')) {
            return redirect()->route('password.edit');
        }

        return $next($request);
    }
}
