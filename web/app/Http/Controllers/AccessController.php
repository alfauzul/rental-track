<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use Illuminate\Http\Request;

class AccessController extends Controller
{
    /** The old Team access page: links and bookmarks to it open the staff list instead (update-85). */
    public function team(Request $request)
    {
        return redirect()->route(Hr::isAdmin($request->user()) ? 'hr.admin' : 'settings.staff');
    }
}
