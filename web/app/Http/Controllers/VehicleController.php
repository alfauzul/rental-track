<?php

namespace App\Http\Controllers;

use App\Models\Driver;
use App\Models\Movement;
use App\Models\Vehicle;
use App\Support\GoogleDrive;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Lorries that move machines: list with photos, details with drivers and trips, add, edit, delete (update-59). */
class VehicleController extends Controller
{
    public const MAX_PHOTOS = 4;

    private const SORT = ['plate', 'type', 'tonne', 'trips', 'last'];

    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', '')) ?: null;
        $type = trim((string) $request->query('type', '')) ?: null;

        $trips = DB::table('movements')->whereNull('deleted_at')->whereNotNull('vehicle_id')->groupBy('vehicle_id')
            ->select('vehicle_id')->selectRaw('COUNT(*) trips, MAX(COALESCE(DATE(done_at), planned_date)) last_trip');
        $list = Vehicle::live()->leftJoinSub($trips, 't', 't.vehicle_id', '=', 'vehicles.id')
            ->select('vehicles.*', DB::raw('COALESCE(t.trips, 0) trips'), 't.last_trip')
            ->when($type, fn ($w) => $w->where('vehicle_type', $type))
            ->when($q, fn ($w) => $w->where(fn ($w) => $w->where('plate_no', 'like', "%{$q}%")->orWhere('vehicle_type', 'like', "%{$q}%")
                ->orWhereRaw("REPLACE(plate_no, ' ', '') LIKE ?", ['%'.str_replace(' ', '', $q).'%'])));
        $sort = in_array($request->query('sort'), self::SORT, true) ? $request->query('sort') : null;
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $list = match ($sort) {
            'type' => $list->orderByRaw('vehicle_type IS NULL')->orderBy('vehicle_type', $dir)->orderBy('plate_no'),
            'tonne' => $list->orderByRaw('tonne IS NULL')->orderBy('tonne', $dir),
            'trips' => $list->orderBy('trips', $dir)->orderBy('plate_no'),
            'last' => $list->orderByRaw('t.last_trip IS NULL')->orderBy('t.last_trip', $dir),
            'plate' => $list->orderBy('plate_no', $dir),
            default => $list->orderByRaw('t.last_trip IS NULL')->orderByDesc('t.last_trip')->orderBy('plate_no'),
        };
        $vehicles = $list->get();
        $drivers = Driver::live()->whereNotNull('plate_no')->orderBy('name')->get()->groupBy(fn ($d) => Vehicle::plateKey($d->plate_no));

        return view('vehicles.index', [
            'vehicles' => $vehicles, 'q' => $q, 'type' => $type, 'types' => $this->types(), 'drivers' => $drivers,
            'typed' => Movement::whereNull('deleted_at')->whereNull('vehicle_id')->whereNotNull('vehicle_no')
                ->groupBy('vehicle_no')->selectRaw('vehicle_no plate, COUNT(*) n')->orderByDesc('n')->limit(20)->get(),
        ]);
    }

    public function show(Vehicle $vehicle)
    {
        abort_if($vehicle->deleted_at, 404);
        $trips = $vehicle->movements()->with(['job.client', 'machine', 'driver'])
            ->orderByRaw('COALESCE(DATE(done_at), planned_date) DESC')->paginate(30);

        return view('vehicles.show', ['vehicle' => $vehicle, 'trips' => $trips, 'drivers' => $vehicle->drivers(),
            'total' => $vehicle->movements()->count()]);
    }

    public function create(Request $request)
    {
        return view('vehicles.form', ['v' => new Vehicle(['plate_no' => $request->query('plate')]), 'types' => $this->types()]);
    }

    public function edit(Vehicle $vehicle)
    {
        abort_if($vehicle->deleted_at, 404);

        return view('vehicles.form', ['v' => $vehicle, 'types' => $this->types()]);
    }

    public function store(Request $request)
    {
        $vehicle = Vehicle::create($this->validated($request, null));
        $linked = Movement::whereNull('vehicle_id')->whereRaw("UPPER(REPLACE(vehicle_no, ' ', '')) = ?", [Vehicle::plateKey($vehicle->plate_no)])
            ->update(['vehicle_id' => $vehicle->id, 'vehicle_no' => null]);
        $error = $this->savePhotos($request, $vehicle);
        $msg = $vehicle->plate_no.' added.'.($linked ? ' '.$linked.' earlier '.($linked === 1 ? 'trip' : 'trips').' with this plate now point to this vehicle.' : '');

        return $error
            ? redirect()->route('vehicles.edit', $vehicle)->with('error', $vehicle->plate_no.' was added, but '.$error)
            : redirect()->route('vehicles.show', $vehicle)->with('status', $msg);
    }

    public function update(Request $request, Vehicle $vehicle)
    {
        abort_if($vehicle->deleted_at, 404);
        $vehicle->update($this->validated($request, $vehicle));
        if ($error = $this->savePhotos($request, $vehicle)) {
            return redirect()->route('vehicles.edit', $vehicle)->with('error', 'Details saved, but '.$error);
        }

        return redirect()->route('vehicles.show', $vehicle)->with('status', 'Saved.');
    }

    /** Past trips keep the vehicle; it just leaves the pick list. */
    public function destroy(Vehicle $vehicle)
    {
        $vehicle->update(['deleted_at' => now()]);

        return redirect()->route('vehicles')->with('status', $vehicle->plate_no.' removed from the vehicle list.');
    }

    private function validated(Request $request, ?Vehicle $vehicle): array
    {
        $request->merge(['plate_no' => mb_strtoupper(preg_replace('/\s+/', ' ', trim((string) $request->input('plate_no'))))]);
        $data = $request->validate([
            'plate_no' => ['required', 'string', 'max:255', Rule::unique('vehicles', 'plate_no')->whereNull('deleted_at')->ignore($vehicle?->id)],
            'vehicle_type' => ['nullable', 'string', 'max:255'],
            'tonne' => ['nullable', 'numeric', 'min:0', 'max:999'],
            'dimension' => ['nullable', 'string', 'max:255'],
            'photos' => ['nullable', 'array', 'max:'.self::MAX_PHOTOS],
            'photos.*' => ['image', 'max:15360'],
            'remove_photos' => ['nullable', 'array'],
        ], ['plate_no.unique' => 'This lorry is already in the list.', 'photos.*.image' => 'Photos must be pictures (JPG or PNG).',
            'photos.max' => 'Up to '.self::MAX_PHOTOS.' photos.']);
        // Photos ticked for removal go now; new uploads are added after saving.
        $keep = array_values(array_diff($vehicle?->image_urls ?? [], $data['remove_photos'] ?? []));
        if (count($keep) + count($data['photos'] ?? []) > self::MAX_PHOTOS) {
            throw \Illuminate\Validation\ValidationException::withMessages(['photos' => 'A vehicle keeps up to '.self::MAX_PHOTOS.' photos. Remove one first, or pick fewer.']);
        }
        unset($data['photos'], $data['remove_photos']);
        $data['image_urls'] = $keep ?: null;

        return $data;
    }

    private function savePhotos(Request $request, Vehicle $vehicle): ?string
    {
        $files = $request->file('photos') ?? [];
        if (! $files) {
            return null;
        }
        if (! GoogleDrive::connected()) {
            return 'the photos were not uploaded: Google Drive is not connected.';
        }
        $urls = $vehicle->image_urls ?? [];
        try {
            $folder = GoogleDrive::vehicleFolder($vehicle->plate_no);
            foreach (array_values($files) as $i => $file) {
                $name = $vehicle->plate_no.' - '.now()->format('Y-m-d His').'-'.($i + 1).'.'.strtolower($file->getClientOriginalExtension() ?: $file->extension());
                $urls[] = GoogleDrive::viewLink(GoogleDrive::upload($file, $name, $folder));
                $vehicle->update(['image_urls' => $urls]);
            }
        } catch (\Throwable $e) {
            report($e);

            return 'a photo upload to Google Drive failed: '.$e->getMessage();
        }

        return null;
    }

    private function types()
    {
        return collect(Vehicle::TYPES)->merge(Vehicle::live()->whereNotNull('vehicle_type')->distinct()->pluck('vehicle_type'))->unique()->values();
    }
}
