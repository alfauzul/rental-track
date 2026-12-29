<?php

namespace App\Http\Controllers;

use App\Hr\ClockFile;
use App\Hr\Hr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Uploading the attendance clock's Excel report (update-152): admins and Service Supervisors, gate upload-clock. */
class ClockFileController extends Controller
{
    public function index(Request $request)
    {
        $uploads = DB::table('hr_clock_uploads')->orderByDesc('id')->limit(10)->get();

        return view('hr.clock-file', ['uploads' => $uploads, 'last' => $uploads->first(), 'result' => json_decode($uploads->first()->result ?? 'null', true),
            'back' => Hr::isMember($request->user()) ? route('hr.attendance') : route('home')]);
    }

    public function store(Request $request)
    {
        $request->validate(['file' => ['required', 'file', 'max:5120', 'extensions:xlsx']],
            ['file.required' => 'Choose the Excel file first.', 'file.max' => 'The file must be under 5 MB.', 'file.uploaded' => 'The file could not be uploaded. It must be under 5 MB.',
                'file.extensions' => 'Upload the Excel file (.xlsx) of the attendance clock.']);
        try {
            ClockFile::import($request->file('file'), $request->user()->name);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['file' => $e->getMessage()]);
        }

        return redirect()->route('clock-file')->with('status', 'File uploaded. The attendance now shows in the timesheets.');
    }
}
