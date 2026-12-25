<?php

namespace App\Http\Controllers;

use App\Hr\HrFiles;
use App\Support\GlideMove;
use App\Support\GoogleDrive;
use App\Support\ServerFiles;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** Settings > Google Drive (admins), moving the old Glide documents there, and opening Drive files for signed-in staff. */
class DriveController extends Controller
{
    public function edit()
    {
        return view('settings.drive', [
            'configured' => GoogleDrive::configured(), 'connected' => GoogleDrive::connected(),
            'account' => GoogleDrive::account(), 'redirect' => GoogleDrive::redirectUri(),
            'glide' => GoogleDrive::connected() ? $this->glide() : null,
            'waiting' => array_map('count', ServerFiles::waiting()),
        ]);
    }

    /** What is left in Glide, or null before the update-93 SQL has been run. */
    private function glide(): ?array
    {
        if (! GlideMove::ready()) {
            return null;
        }
        GlideMove::collect();

        return GlideMove::stats() + ['problems' => GlideMove::problems()];
    }

    /** The page calls this again and again while it is open; each call moves files for some seconds. */
    public function moveGlide()
    {
        abort_unless(GlideMove::ready(), 404);
        try {
            GlideMove::work(20);
        } catch (\Throwable $e) {
            report($e);

            return response()->json(GlideMove::stats() + ['message' => $e->getMessage()], 502);
        }

        return response()->json(GlideMove::stats());
    }

    /** Sends the files that are only on the server (update-101). */
    public function sendServerFiles()
    {
        try {
            $done = ServerFiles::sendAll(40);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->route('settings.drive')->with('error', $e->getMessage());
        }
        $files = fn (int $n) => $n.' file'.($n === 1 ? '' : 's');

        return redirect()->route('settings.drive')->with(
            $done['problems'] ? 'error' : 'status',
            $files($done['sent']).' moved to Google Drive.'
                .($done['left'] ? ' '.$files($done['left']).' still on the server.'.($done['problems'] ? '' : ' Press the button again to go on.') : '')
                .($done['problems'] ? ' '.implode(' ', array_slice($done['problems'], 0, 5)) : ''));
    }

    public function retryGlide()
    {
        abort_unless(GlideMove::ready(), 404);
        GlideMove::retry();

        return redirect()->route('settings.drive', ['go' => 1]);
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
    public function show(Request $request, string $id)
    {
        abort_unless(preg_match('/^[A-Za-z0-9_-]{10,200}$/', $id) && ! HrFiles::isAttachment($id), 404);
        try {
            $meta = GoogleDrive::connected() ? GoogleDrive::meta($id) : null;
            if (! $meta) {
                return redirect()->away(GoogleDrive::viewLink($id));
            }
            $size = (int) ($meta['size'] ?? 0);
            $range = str_starts_with($meta['mimeType'] ?? '', 'video/') ? $this->videoPart((string) $request->header('Range'), $size) : null;
            $body = GoogleDrive::download($id, $range ? "bytes=$range[0]-$range[1]" : null)->toPsrResponse()->getBody();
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
        }, $range ? 206 : 200, array_filter([
            'Content-Type' => $meta['mimeType'] ?? 'application/octet-stream',
            'Content-Length' => $range ? $range[1] - $range[0] + 1 : ($meta['size'] ?? null),
            'Content-Range' => $range ? "bytes $range[0]-$range[1]/$size" : null,
            'Accept-Ranges' => str_starts_with($meta['mimeType'] ?? '', 'video/') ? 'bytes' : null,
            'Content-Disposition' => 'inline; filename="'.$name.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=600',
        ]));
    }

    /**
     * Phones play a video by asking for parts of it (iPhones play nothing otherwise). At most 4 MB goes out per request,
     * so one viewer does not hold the server. null = send the whole file. @return array{int, int}|null first and last byte
     */
    private function videoPart(string $header, int $size): ?array
    {
        if ($size < 1 || ! preg_match('/^bytes=(\d*)-(\d*)$/', $header, $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        [$from, $to] = $m[1] === '' ? [max(0, $size - (int) $m[2]), $size - 1] : [(int) $m[1], $m[2] === '' ? $size - 1 : (int) $m[2]];
        $to = min($to, $size - 1, $from + 4 * 1024 * 1024 - 1);

        return $from <= $to ? [$from, $to] : null;
    }
}
