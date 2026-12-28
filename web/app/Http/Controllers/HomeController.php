<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Support\Access;
use App\Support\Availability;
use App\Support\Shortcuts;
use App\Support\SideMenu;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class HomeController extends Controller
{
    public function home()
    {
        if (auth()->user() && Access::allows(auth()->user(), 'accounts')) {
            Billing::syncAllOncePerDay();
        }
        // The same status per machine as the Fleet page, which follows Settings > Service.
        $day = CarbonImmutable::today();
        $staff = auth()->user();
        $states = ! Access::allows($staff, 'master') ? null : Availability::check($day, $day, null, null, 'own_fleet')->filter(fn ($r) => $r->machine->in_fleet)->countBy('state');
        $fleet = $states === null ? null : (object) ['own_fleet' => $states->sum(), 'rental_ready' => $states['ready'] ?? 0, 'on_rent' => $states['rented'] ?? 0, 'in_service' => $states['service'] ?? 0];
        $today = DB::table('today_counts')->first();

        return view('pages.home', [
            'fleet' => $fleet, // its cards open Fleet, so only people with Fleet access get them (update-126)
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
