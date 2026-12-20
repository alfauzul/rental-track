<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Support\Access;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    public function home()
    {
        if (auth()->user() && Access::allows(auth()->user(), 'accounts')) {
            Billing::syncAllOncePerDay();
        }
        $fleet = DB::table('fleet_summary')->first();
        if ($fleet) {
            // Machines waiting for RI / PDI / PM after DEMOB count as In service, like the Fleet page (update-60).
            $ready = DB::table('machine_status')->where('ownership', 'own_fleet')->where('hidden', false)->where('in_fleet', true)
                ->where('on_rent', 0)->where('open_service', 0)->pluck('id');
            $waiting = count(\App\Support\Readiness::stages($ready));
            $fleet->rental_ready -= $waiting;
            $fleet->in_service += $waiting;
        }
        $today = DB::table('today_counts')->first();

        return view('pages.home', [
            'fleet' => $fleet ?? (object) ['own_fleet' => 0, 'rental_ready' => 0, 'on_rent' => 0, 'in_service' => 0],
            'today' => $today ?? (object) ['invoices_due' => 0, 'mobs_today' => 0, 'demobs_today' => 0],
        ]);
    }

    public function services()
    {
        return view('pages.services');
    }

    public function soon(string $section = 'This screen')
    {
        return view('pages.soon', ['title' => $section]);
    }
}
