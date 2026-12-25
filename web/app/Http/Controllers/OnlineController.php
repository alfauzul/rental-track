<?php

namespace App\Http\Controllers;

use App\Support\Online;
use Illuminate\Http\Request;

/** Called once a minute by js/online.js from every open page: "active" = the page was used since the last call (update-102). */
class OnlineController extends Controller
{
    public function __invoke(Request $request)
    {
        if ($request->boolean('active')) {
            Online::touch($request->user());
        }
        $people = Online::people($request->user());

        return response()->json(['count' => $people->count(), 'html' => view('components.online-people', ['people' => $people])->render()])
            ->header('Cache-Control', 'no-store');
    }
}
