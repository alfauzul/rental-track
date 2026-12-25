<?php

namespace App\Http\Middleware;

use App\Support\Online;
use Closure;
use Illuminate\Http\Request;

/** Notes that the signed-in person is using the app (update-102). The page's own once-a-minute check says itself whether they are. */
class MarkActive
{
    public function handle(Request $request, Closure $next)
    {
        if ($request->user() && ! $request->routeIs('online')) {
            Online::touch($request->user());
        }

        return $next($request);
    }
}
