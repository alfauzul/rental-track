<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Models\RentalJob;
use App\Support\Access;
use App\Support\Shortcuts;
use App\Support\SideMenu;
use Illuminate\Http\Request;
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
            // Rental ended but DEMOB not done: still On rental until it is (zul 25 Dec, update-94).
            $late = DB::table('machine_status')->where('ownership', 'own_fleet')->where('hidden', false)->where('in_fleet', true)
                ->where('on_rent', 0)->whereIn('id', RentalJob::awaitingDemob()->pluck('machine_id'))->pluck('open_service', 'id');
            $fleet->on_rent += $late->count();
            $fleet->in_service -= $late->filter()->count();
            $fleet->rental_ready -= $late->reject(fn ($open) => $open)->count();
            // Machines waiting for RI / PDI / PM after DEMOB count as In service, like the Fleet page (update-60).
            $ready = DB::table('machine_status')->where('ownership', 'own_fleet')->where('hidden', false)->where('in_fleet', true)
                ->where('on_rent', 0)->where('open_service', 0)->whereNotIn('id', $late->keys())->pluck('id');
            $waiting = count(\App\Support\Readiness::stages($ready));
            $fleet->rental_ready -= $waiting;
            $fleet->in_service += $waiting;
        }
        $today = DB::table('today_counts')->first();

        return view('pages.home', [
            'fleet' => $fleet ?? (object) ['own_fleet' => 0, 'rental_ready' => 0, 'on_rent' => 0, 'in_service' => 0],
            'today' => $today ?? (object) ['invoices_due' => 0, 'mobs_today' => 0, 'demobs_today' => 0],
            // The cards open Service pages, so only people with Service access get them.
            'overdue' => Access::allows(auth()->user(), 'service') ? ServiceController::overdueCounts() : null,
            'favourites' => Shortcuts::favouritesFor(auth()->user()),
        ]);
    }

    /** Pick and order your own "My favourites" tiles (update-63). */
    public function favourites()
    {
        $staff = auth()->user();
        $choices = Shortcuts::choices($staff);
        $chosen = array_values(array_filter(Shortcuts::keysFor($staff), fn ($k) => isset($choices[$k])));

        return view('pages.favourites', ['choices' => $choices, 'chosen' => $chosen, 'max' => Shortcuts::MAX]);
    }

    public function saveFavourites(Request $request)
    {
        $staff = auth()->user();
        if ($request->boolean('reset')) {
            $staff->forceFill(['home_favourites' => null])->save();

            return redirect()->route('home')->with('status', 'My favourites are back to the standard set.');
        }
        $keys = Shortcuts::clean($staff, (array) $request->input('keys', []));
        $staff->forceFill(['home_favourites' => json_encode($keys)])->save();

        return redirect()->route('home')->with('status', 'My favourites saved.');
    }

    /** Order your own side menu and choose what it shows (update-91). */
    public function menu()
    {
        return view('pages.menu', ['items' => SideMenu::editable(auth()->user()), 'own' => SideMenu::isOwn(auth()->user())]);
    }

    public function saveMenu(Request $request)
    {
        $staff = auth()->user();
        if ($request->boolean('reset')) {
            SideMenu::resetOwn($staff);

            return redirect()->route('menu')->with('status', 'Your side menu is back to the default.');
        }
        SideMenu::saveOwn($staff, $request->input('order'), $request->input('hidden'));

        return redirect()->route('menu')->with('status', 'Side menu saved.');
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
