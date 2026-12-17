<?php

namespace App\Http\Controllers;

use App\Support\GoogleDrive;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Settings > Google Drive (admins) and opening Drive files for signed-in staff. */
class DriveController extends Controller
{
    public function edit()
    {
        return view('settings.drive', [
            'configured' => GoogleDrive::configured(), 'connected' => GoogleDrive::connected(),
            'account' => GoogleDrive::account(), 'redirect' => GoogleDrive::redirectUri(),
        ]);
    }

    public function connect(Request $request)
    {
        abort_unless(GoogleDrive::configured(), 404);
        $state = Str::random(40);
        $request->session()->put('drive_state', $state);

        return redirect()->away(GoogleDrive::authUrl($state));
    }

    public function callback(Request $request)
    {
        $state = $request->session()->pull('drive_state');
        if (! $state || ! hash_equals($state, (string) $request->query('state'))) {
            return redirect()->route('settings.drive')->with('error', 'The Google sign-in expired. Please try Connect again.');
        }
        if ($request->filled('error') || ! $request->filled('code')) {
            return redirect()->route('settings.drive')->with('error', 'Google Drive was not connected ('.($request->query('error') ?: 'no code').').');
        }
        try {
            GoogleDrive::connect($request->query('code'), $request->user()->name);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('settings.drive')->with('error', $e->getMessage());
        }

        return redirect()->route('settings.drive')->with('status', 'Google Drive connected.');
    }

    public function disconnect(Request $request)
    {
        GoogleDrive::disconnect($request->user()->name);

        return redirect()->route('settings.drive')->with('status', 'Google Drive disconnected. Uploaded files stay in Drive.');
    }

    /**
     * Opens a Drive file the app uploaded, so staff don't need their own Drive access.
     * Files the app can't see (e.g. older links) open on Google Drive instead.
     */
    public function show(string $id)
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{10,200}$/', $id), 404);
        try {
            $meta = GoogleDrive::connected() ? GoogleDrive::meta($id) : null;
            if (! $meta) {
                return redirect()->away(GoogleDrive::viewLink($id));
            }
            $body = GoogleDrive::download($id)->toPsrResponse()->getBody();
        } catch (\Throwable $e) {
            report($e);

            return redirect()->away(GoogleDrive::viewLink($id));
        }
        $name = str_replace(['"', "\r", "\n"], '', $meta['name'] ?? 'file');

        return response()->stream(function () use ($body) {
            while (! $body->eof()) {
                echo $body->read(65536);
                flush();
            }
        }, 200, array_filter([
            'Content-Type' => $meta['mimeType'] ?? 'application/octet-stream',
            'Content-Length' => $meta['size'] ?? null,
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=600',
        ]));
    }
}
