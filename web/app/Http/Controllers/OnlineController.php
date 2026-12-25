<?php

namespace App\Http\Controllers;

use App\Support\Online;
use Illuminate\Http\Request;

class OnlineController extends Controller
{
    /** My Team, opened from Profile: who to call, and who is using the app now (update-103). */
    public function team(Request $request)
    {
        return view('pages.team', ['people' => Online::team($request->user())]);
    }

    /** Called once a minute by js/online.js from every open page: "active" = the page was used since the last call (update-102). */
    public function __invoke(Request $request)
    {
        if ($request->boolean('active')) {
            Online::touch($request->user());
        }
        $ids = Online::ids();

        return response()->json(['count' => $ids->count(), 'ids' => $ids])->header('Cache-Control', 'no-store');
    }
}
