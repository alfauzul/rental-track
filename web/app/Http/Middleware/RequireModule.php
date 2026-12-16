<?php

namespace App\Http\Middleware;

use App\Support\Access;
use Closure;
use Illuminate\Http\Request;

/** Route guard by module access level, e.g. ->middleware('module:rental,edit'). */
class RequireModule
{
    public function handle(Request $request, Closure $next, string $module, string $level = 'view')
    {
        abort_unless($request->user() && Access::allows($request->user(), $module, $level), 403);

        return $next($request);
    }
}
