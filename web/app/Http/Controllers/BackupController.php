<?php

namespace App\Http\Controllers;

use App\Backup\Backup;
use App\Support\GoogleDrive;

/** Settings > Backup (admins). The files are opened on Google Drive only: they hold HR records, which not every admin may see here. */
class BackupController extends Controller
{
    public function index()
    {
        return view('settings.backup', ['connected' => GoogleDrive::connected(), 'account' => GoogleDrive::account(),
            'status' => Backup::status(), 'running' => Backup::running(), 'problem' => Backup::problem()]);
    }

    /** Runs after the page has been sent; the page then shows how it went. */
    public function run()
    {
        abort_unless(GoogleDrive::connected(), 404);
        if (! Backup::running()) {
            ignore_user_abort(true);
            app()->terminating(function () {
                try {
                    Backup::run();
                } catch (\Throwable $e) {
                    report($e);
                }
            });
        }

        return redirect()->route('settings.backup', ['started' => 1]);
    }
}
