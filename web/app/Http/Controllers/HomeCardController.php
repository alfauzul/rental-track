<?php

namespace App\Http\Controllers;

use App\Hr\Hr;
use App\Support\HomeCards;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** Announcement cards on Home (update-97): opened by everyone, added and removed by admins in Settings > Home cards. A card can carry a file to read and download (update-123). */
class HomeCardController extends Controller
{
    public function index()
    {
        return view('settings.home-cards', ['cards' => HomeCards::all(), 'maxMb' => HomeCards::maxMb(), 'maxPostMb' => HomeCards::maxPostMb()]);
    }

    /** Rules for the file a card carries. */
    private function attachRules(string $need): array
    {
        return ['bail', $need, 'file', 'max:'.HomeCards::maxMb() * 1024, function (string $field, mixed $file, Closure $fail) {
            if (! $file instanceof UploadedFile || ! HomeCards::fits($file)) {
                $fail('The file to open must be a PDF, a JPG, PNG or WebP picture, or a Word, Excel or PowerPoint file.');
            }
        }];
    }

    private function attachMessages(): array
    {
        return ['attach.required' => 'Choose the file to attach.', 'attach.max' => 'The file to open is too big ('.HomeCards::maxMb().' MB at most).',
            'attach.uploaded' => 'The file to open did not upload. It may be too big.'];
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'file' => ['bail', 'required', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:'.HomeCards::maxMb() * 1024],
            'attach' => $this->attachRules('nullable'),
            'title' => ['required', 'string', 'max:80'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:today', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ], $this->attachMessages() + [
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
        HomeCards::add($data['file'], $data['title'], $data['from'] ?? null, $data['until'] ?? null, $request->user()->name, $data['attach'] ?? null);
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

    /** Attaches a file to a card that is already there, or replaces the one it has. */
    public function attach(Request $request, string $id)
    {
        $data = $request->validate(['attach' => $this->attachRules('required')], $this->attachMessages());
        $card = HomeCards::find($id);
        if (! $card) {
            return redirect()->route('settings.cards')->with('error', 'That card is no longer there.');
        }
        $name = $data['attach']->getClientOriginalName();
        HomeCards::attach($id, $data['attach'], $request->user()->name);
        Hr::audit((int) $request->user()->id, 'home_card_file_added', 'settings', null, $card['title'].': '.$name);

        return redirect()->route('settings.cards')->with('status', 'File attached to "'.$card['title'].'".');
    }

    public function detach(Request $request, string $id)
    {
        $card = HomeCards::find($id);
        if (! empty($card['file'])) {
            HomeCards::attach($id, null, $request->user()->name);
            Hr::audit((int) $request->user()->id, 'home_card_file_removed', 'settings', null, $card['title'].': '.$card['file']['name']);
        }

        return redirect()->route('settings.cards')->with('status', 'File removed. Tapping the card now shows the card itself.');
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
    public function show(Request $request, string $id)
    {
        $card = HomeCards::find($id);
        abort_unless($card && $file = HomeCards::file($card), 404);

        return $this->send($file, $card['title'].'.'.pathinfo($file, PATHINFO_EXTENSION), $card['mime'], $request->boolean('download'));
    }

    /** The file a card carries, to read in the app or to download. A new file gets a new key, so browsers may keep it. */
    public function file(Request $request, string $id, string $key)
    {
        $card = HomeCards::find($id);
        abort_unless($card && ($card['file']['key'] ?? null) === $key && $file = HomeCards::attachment($card), 404);
        $mime = HomeCards::FILE_TYPES[$card['file']['ext']];
        $reads = $mime === 'application/pdf' || str_starts_with($mime, 'image/');

        return $this->send($file, $card['file']['name'], $mime, ! $reads || $request->boolean('download'));
    }

    private function send(string $path, string $name, string $mime, bool $download)
    {
        return response()->download($path, str_replace(['/', '\\'], '-', $name), ['Content-Type' => $mime, 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=2592000, immutable'], $download ? 'attachment' : 'inline');
    }
}
