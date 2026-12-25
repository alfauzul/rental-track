<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use App\Support\HomeCards;
use Illuminate\Http\Request;

/** Announcement cards on Home (update-97): opened by everyone, added and removed by admins in Settings > Home cards. */
class HomeCardController extends Controller
{
    public function index()
    {
        return view('settings.home-cards', ['cards' => HomeCards::all(), 'maxMb' => HomeCards::maxMb()]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'file' => ['bail', 'required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.HomeCards::maxMb() * 1024],
            'title' => ['required', 'string', 'max:80'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ], [
            'file.required' => 'Choose a picture or PDF for the card.',
            'file.mimes' => 'Use a JPG, PNG or WebP picture, or a PDF.',
            'file.max' => 'That file is too big ('.HomeCards::maxMb().' MB at most).',
            'file.uploaded' => 'The file did not upload. It may be too big.',
            'title.required' => 'Give the card a title.',
            'until.after_or_equal' => 'The last day cannot be before today or before the first day.',
        ]);
        if (count(HomeCards::all()) >= HomeCards::MAX) {
            return back()->withInput()->with('error', 'There are already '.HomeCards::MAX.' cards. Remove one first.');
        }
        HomeCards::add($data['file'], $data['title'], $data['from'] ?? null, $data['until'] ?? null, $request->user()->name);
        Hr::audit((int) $request->user()->id, 'home_card_added', 'settings', null, $data['title']);

        return redirect()->route('settings.cards')->with('status', 'Card "'.$data['title'].'" added.');
    }

    /** One place earlier or later on Home (update-98). */
    public function move(Request $request, string $id)
    {
        $data = $request->validate(['to' => ['required', 'in:earlier,later']]);
        HomeCards::move($id, $data['to'] === 'earlier' ? -1 : 1, $request->user()->name);

        return redirect()->to(route('settings.cards').'#cards');
    }

    public function destroy(Request $request, string $id)
    {
        if ($card = HomeCards::find($id)) { // already gone = nothing to do
            HomeCards::remove($card, $request->user()->name);
            Hr::audit((int) $request->user()->id, 'home_card_removed', 'settings', null, $card['title']);
        }

        return redirect()->route('settings.cards')->with('status', 'Card removed.');
    }

    /** The picture or PDF of a card. A card's file never changes, so browsers may keep it. */
    public function show(string $id)
    {
        $card = HomeCards::find($id);
        abort_unless($card && is_file(HomeCards::path($card)), 404);

        return response()->file(HomeCards::path($card), ['Content-Type' => $card['mime'], 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=2592000, immutable']);
    }
}
