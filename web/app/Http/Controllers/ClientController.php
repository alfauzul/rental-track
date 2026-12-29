<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\InvoiceLine;
use App\Models\RentalJob;
use App\Support\Access;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Clients: list, details with every rental job, add, edit and delete (update-59). */
class ClientController extends Controller
{
    public const TABS = ['all' => 'All', 'on_rent' => 'On rent now', 'recent' => 'Rented in last 12 months', 'no_jobs' => 'No jobs yet'];

    /** Suggested customer types; any other text is kept as typed. */
    public const TYPES = ['End User', 'Cross Rented', 'Contractor', 'Supplier', 'Logistics'];

    private const SORT = ['name', 'type', 'jobs', 'on_rent', 'last'];

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), self::TABS) ? $request->query('tab') : 'all';
        $q = trim((string) $request->query('q', '')) ?: null;
        $type = trim((string) $request->query('type', '')) ?: null;

        $out = RentalJob::onRentNow()->pluck('id')->all() ?: [0];
        $in = implode(',', array_fill(0, count($out), '?'));
        $stats = DB::table('rental_jobs')->whereNull('deleted_at')->where('status', '!=', 'cancelled')
            ->groupBy('client_id')->select('client_id')
            ->selectRaw('COUNT(*) jobs, MAX(start_date) last_start')
            ->selectRaw("SUM(id IN ({$in})) on_rent", $out);
        $base = Client::live()->leftJoinSub($stats, 's', 's.client_id', '=', 'clients.id')
            ->select('clients.*', DB::raw('COALESCE(s.jobs, 0) jobs'), DB::raw('COALESCE(s.on_rent, 0) on_rent'), 's.last_start')
            ->when($type, fn ($w) => $w->where('customer_type', $type))
            ->when($q, fn ($w) => $w->where(fn ($w) => $w->where('name', 'like', "%{$q}%")->orWhere('pic_name', 'like', "%{$q}%")
                ->orWhere('phone', 'like', "%{$q}%")->orWhere('email', 'like', "%{$q}%")->orWhere('city', 'like', "%{$q}%")
                ->orWhere('sales_pic', 'like', "%{$q}%")));

        $counts = [
            'all' => (clone $base)->count(),
            'on_rent' => (clone $base)->where('s.on_rent', '>', 0)->count(),
            'recent' => (clone $base)->where('s.last_start', '>=', now()->subYear()->toDateString())->count(),
            'no_jobs' => (clone $base)->whereNull('s.jobs')->count(),
        ];
        $list = match ($tab) {
            'on_rent' => $base->where('s.on_rent', '>', 0),
            'recent' => $base->where('s.last_start', '>=', now()->subYear()->toDateString()),
            'no_jobs' => $base->whereNull('s.jobs'),
            default => $base,
        };
        $sort = in_array($request->query('sort'), self::SORT, true) ? $request->query('sort') : null;
        $dir = $request->query('dir') === 'desc' ? 'desc' : 'asc';
        $list = match ($sort) {
            'type' => $list->orderBy('customer_type', $dir)->orderBy('name'),
            'jobs' => $list->orderBy('jobs', $dir)->orderBy('name'),
            'on_rent' => $list->orderBy('on_rent', $dir)->orderBy('name'),
            'last' => $list->orderByRaw('s.last_start IS NULL')->orderBy('s.last_start', $dir),
            'name' => $list->orderBy('name', $dir),
            // Default: clients on rent first, then the latest job.
            default => $list->orderByDesc('on_rent')->orderByRaw('s.last_start IS NULL')->orderByDesc('s.last_start')->orderBy('name'),
        };

        return view('clients.index', [
            'clients' => $list->paginate(50)->withQueryString(), 'tab' => $tab, 'q' => $q, 'type' => $type, 'counts' => $counts,
            'types' => $this->types(),
        ]);
    }

    public function show(Request $request, Client $client)
    {
        abort_if($client->deleted_at, 404);
        $jobs = $client->jobs()->with(['machine.serviceDue', 'client', 'movements'])->orderByDesc('start_date')->paginate(50);
        $stats = $client->jobs()->where('status', 'confirmed')
            ->selectRaw('COUNT(*) n, MIN(start_date) first_start')->first();
        $stats->on_rent = RentalJob::onRentNow()->where('client_id', $client->id)->count();
        $billed = Access::allows($request->user(), 'accounts')
            ? InvoiceLine::whereIn('job_id', $client->jobs()->select('id'))->where('invoiced', true)
                ->selectRaw('COALESCE(SUM(net_amount), 0) total, COALESCE(SUM(CASE WHEN payment_received THEN 0 ELSE net_amount END), 0) unpaid')->first()
            : null;

        return view('clients.show', compact('client', 'jobs', 'stats', 'billed'));
    }

    public function create(Request $request)
    {
        return view('clients.form', ['c' => new Client(['name' => $request->query('name')]), 'types' => $this->types(), 'salesPics' => $this->salesPics()]);
    }

    public function edit(Client $client)
    {
        abort_if($client->deleted_at, 404);

        return view('clients.form', ['c' => $client, 'types' => $this->types(), 'salesPics' => $this->salesPics()]);
    }

    public function store(Request $request)
    {
        $client = Client::create($this->validated($request, null));

        return redirect()->route('clients.show', $client)->with('status', $client->name.' added.');
    }

    public function update(Request $request, Client $client)
    {
        abort_if($client->deleted_at, 404);
        $client->update($this->validated($request, $client));

        return redirect()->route('clients.show', $client)->with('status', 'Saved.');
    }

    /** Only a client without rental jobs can be deleted, so no job loses its client. */
    public function destroy(Request $request, Client $client)
    {
        abort_if($client->deleted_at, 404);
        $n = $client->jobs()->count();
        if ($n) {
            return back()->with('error', $client->name.' has '.$n.' rental '.($n === 1 ? 'job' : 'jobs').', so it cannot be deleted.');
        }
        $client->update(['deleted_at' => now(), 'deleted_by' => $request->user()->email]);

        return redirect()->route('clients')->with('status', $client->name.' deleted.');
    }

    private function validated(Request $request, ?Client $client): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255',
                Rule::unique('clients', 'name')->whereNull('deleted_at')->ignore($client?->id)],
            'customer_type' => ['nullable', 'string', 'max:255'],
            'pic_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'city' => ['nullable', 'string', 'max:255'],
            'state' => ['nullable', 'string', 'max:255'],
            'sales_pic' => ['nullable', 'string', 'max:255'],
            'payment_term_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'notes' => ['nullable', 'string', 'max:5000'],
        ], ['name.unique' => 'There is already a client with this name.', 'email.email' => 'This is not an email address.']);
        $data['name'] = trim($data['name']);
        // Full address is rebuilt from the parts, so the Glide one-line address is replaced once the parts are filled in.
        $parts = array_filter([$data['address_line1'] ?? null, $data['address_line2'] ?? null,
            trim(($data['postcode'] ?? '').' '.($data['city'] ?? '')), $data['state'] ?? null]);
        if ($parts) {
            $data['full_address'] = implode(', ', $parts);
        }

        return $data;
    }

    private function types()
    {
        return collect(self::TYPES)->merge(Client::live()->whereNotNull('customer_type')->distinct()->pluck('customer_type'))->unique()->values();
    }

    private function salesPics()
    {
        return DB::table('rental_jobs')->whereNotNull('sales_pic')->distinct()->orderBy('sales_pic')->pluck('sales_pic')
            ->merge(Client::live()->whereNotNull('sales_pic')->distinct()->pluck('sales_pic'))->unique()->sort()->values();
    }
}
