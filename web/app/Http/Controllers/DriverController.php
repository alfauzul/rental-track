<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\Movement;
use App\Models\Vehicle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Drivers who move machines to and from site: list, details with their trips, add, edit, delete (update-59). */
class DriverController extends Controller
{
    private const SORT = ['name', 'company', 'plate', 'trips', 'last'];

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', '')) ?: null;
        $company = trim((string) $request->query('company', '')) ?: null;

        $trips = DB::table('movements')->whereNull('deleted_at')->whereNotNull('driver_id')->groupBy('driver_id')
            ->select('driver_id')->selectRaw('COUNT(*) trips, MAX(COALESCE(DATE(done_at), planned_date)) last_trip');
        $list = Driver::live()->leftJoinSub($trips, 't', 't.driver_id', '=', 'drivers.id')
            ->select('drivers.*', DB::raw('COALESCE(t.trips, 0) trips'), 't.last_trip')
            ->when($company, fn ($w) => $w->where('company', $company))
            ->when($q, fn ($w) => $w->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%")
                ->orWhere('plate_no', 'like', "%{$q}%")->orWhere('company', 'like', "%{$q}%")->orWhere('ic_number', 'like', "%{$q}%")));
        $sort = in_array($request->query('sort'), self::SORT, true) ? $request->query('sort') : null;
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $list = match ($sort) {
            'company' => $list->orderByRaw('company IS NULL')->orderBy('company', $dir)->orderBy('name'),
            'plate' => $list->orderBy('plate_no', $dir),
            'trips' => $list->orderBy('trips', $dir)->orderBy('name'),
            'last' => $list->orderByRaw('t.last_trip IS NULL')->orderBy('t.last_trip', $dir),
            'name' => $list->orderBy('name', $dir),
            // Default: the drivers used most recently first.
            default => $list->orderByRaw('t.last_trip IS NULL')->orderByDesc('t.last_trip')->orderBy('name'),
        };
        $drivers = $list->get();
        $plates = Vehicle::live()->get()->keyBy(fn ($v) => Vehicle::plateKey($v->plate_no));

        return view('drivers.index', [
            'drivers' => $drivers, 'q' => $q, 'company' => $company, 'companies' => $this->companies(), 'plates' => $plates,
            // Names typed on MOB/DEMOB that are not in the list yet, to add with one tap.
            'typed' => Movement::whereNull('deleted_at')->whereNull('driver_id')->whereNotNull('driver_name')
                ->groupBy('driver_name')->selectRaw('driver_name name, COUNT(*) n')->orderByDesc('n')->limit(20)->get(),
        ]);
    }

    public function show(Driver $driver)
    {
        abort_if($driver->deleted_at, 404);
        $trips = $driver->movements()->with(['job.client', 'machine', 'vehicle'])
            ->orderByRaw('COALESCE(DATE(done_at), planned_date) DESC')->paginate(30);

        return view('drivers.show', ['driver' => $driver, 'trips' => $trips, 'vehicle' => $driver->vehicle(),
            'total' => $driver->movements()->count()]);
    }

    public function create(Request $request)
    {
        return view('drivers.form', ['d' => new Driver(['name' => $request->query('name')]), ...$this->lists()]);
    }

    public function edit(Driver $driver)
    {
        abort_if($driver->deleted_at, 404);

        return view('drivers.form', ['d' => $driver, ...$this->lists()]);
    }

    public function store(Request $request)
    {
        $driver = Driver::create($this->validated($request));
        $linked = $this->linkTyped($driver);

        return redirect()->route('drivers.show', $driver)->with('status', $driver->name.' added.'
            .($linked ? ' '.$linked.' earlier '.($linked === 1 ? 'trip' : 'trips').' with this name now point to this driver.' : ''));
    }

    public function update(Request $request, Driver $driver)
    {
        abort_if($driver->deleted_at, 404);
        $driver->update($this->validated($request));

        return redirect()->route('drivers.show', $driver)->with('status', 'Saved.');
    }

    /** Past trips keep the driver; the driver just leaves the pick list. */
    public function destroy(Driver $driver)
    {
        $driver->update(['deleted_at' => now()]);

        return redirect()->route('drivers')->with('status', $driver->name.' removed from the driver list.');
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'ic_number' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'plate_no' => ['nullable', 'string', 'max:255'],
            'company' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ]);
        $data['name'] = mb_strtoupper(trim($data['name']));
        if (! empty($data['plate_no'])) {
            $data['plate_no'] = mb_strtoupper(trim($data['plate_no']));
        }

        return $data;
    }

    /** Trips where this name was typed in (driver not in the list then) now link to the driver. */
    private function linkTyped(Driver $driver): int
    {
        return Movement::whereNull('driver_id')->whereRaw('LOWER(TRIM(driver_name)) = ?', [mb_strtolower($driver->name)])
            ->update(['driver_id' => $driver->id, 'driver_name' => null]);
    }

    private function companies()
    {
        return Driver::live()->whereNotNull('company')->distinct()->orderBy('company')->pluck('company');
    }

    private function lists(): array
    {
        return ['companies' => $this->companies(), 'plates' => Vehicle::live()->orderBy('plate_no')->pluck('plate_no')];
    }
}
