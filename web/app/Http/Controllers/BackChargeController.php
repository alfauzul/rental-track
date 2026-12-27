<?php

namespace App\Http\Controllers;

use App\Support\Notify;
use App\Http\Controllers\Concerns\ListFilters;
use App\Models\BackCharge;
use App\Support\JobPicker;
use App\Support\Money;
use Illuminate\Support\Arr;
use Illuminate\Http\Request;

/** Back charges: charges to the client on top of the rental (repairs, fuel, extra MOB...). */
class BackChargeController extends Controller
{
    use ListFilters;

    private const DATE = 'COALESCE(b.invoice_date, DATE(b.created_at))';

    public function index(Request $request)
    {
        $tab = array_key_exists($request->query('tab'), BackCharge::LISTS) ? $request->query('tab') : 'all';
        $f = $this->filterValues($request);
        // Glide left client and machine blank on some rows: take them from the job.
        $base = fn () => $this->applyFilters(
            BackCharge::from('back_charges as b')
                ->leftJoin('rental_jobs as j', 'j.id', '=', 'b.job_id')
                ->leftJoin('clients as c', 'c.id', '=', 'j.client_id')
                ->leftJoin('machines as m', 'm.id', '=', 'j.machine_id')
                ->whereNull('b.deleted_at'),
            $f, self::DATE, [...(Money::can() ? ['b.sales_remarks'] : []), 'b.invoice_no', 'b.client_name', 'c.name', 'b.machine_unit_id', 'm.unit_id'], 'c.name');
        $lists = ['all' => fn ($w) => $w, 'to_issue' => fn ($w) => $w->where('b.issued', false), 'issued' => fn ($w) => $w->where('b.issued', true)];
        $rows = $lists[$tab]($base())
            ->select('b.*', 'c.name as job_client', 'c.id as job_client_id', 'm.unit_id as job_unit')
            ->tap(fn ($w) => $this->applySort($w, $request, Arr::except([
                'no' => 'b.invoice_no', 'date' => self::DATE, 'client' => 'COALESCE(c.name, b.client_name)', 'machine' => 'COALESCE(m.unit_id, b.machine_unit_id)',
                'remarks' => 'b.sales_remarks', 'amount' => 'b.amount', 'status' => 'b.issued',
            ], Money::can() ? [] : ['remarks', 'amount']), fn ($w) => $w->orderByRaw('b.issued')->orderByRaw(self::DATE.' DESC')->orderByDesc('b.id'), 'b.id'))
            ->paginate($f['per'])->withQueryString();
        $counts = [];
        foreach ($lists as $key => $scope) {
            $counts[$key] = $scope($base())->selectRaw('COUNT(*) n, COALESCE(SUM(b.amount), 0) total')->first();
        }
        $clients = BackCharge::from('back_charges as b')->join('rental_jobs as j', 'j.id', '=', 'b.job_id')->join('clients as c', 'c.id', '=', 'j.client_id')
            ->whereNull('b.deleted_at')->distinct()->orderBy('c.name')->pluck('c.name');

        return view('back-charges.index', compact('tab', 'f', 'rows', 'counts', 'clients'));
    }

    public function show(BackCharge $charge)
    {
        abort_if($charge->deleted_at, 404);
        $charge->load('job.client', 'job.machine');

        return view('back-charges.show', ['b' => $charge]);
    }

    public function create(Request $request)
    {
        $job = JobPicker::find($request->query('job'));

        return view('back-charges.form', ['b' => new BackCharge(['issued' => false]), 'job' => $job, 'jobs' => $job ? collect() : JobPicker::options()]);
    }

    public function store(Request $request)
    {
        $data = $this->validated($request, true);
        $job = JobPicker::find($data['job']);
        if (! $job) {
            return back()->withInput()->withErrors(['job' => 'No rental job '.$data['job'].'. Type the job no., e.g. RJ-00123.']);
        }
        $job->loadMissing('client', 'machine');
        unset($data['job']);
        $b = BackCharge::create($data + [
            'job_id' => $job->id, 'client_name' => $job->client?->name, 'machine_unit_id' => $job->machine?->unit_id,
            'created_by' => $request->user()->name, 'created_at' => now(),
        ] + $this->issuedBy($data, null, $request));

        if ($b->issued) {
            self::notifyIssued($b, $request);
        }

        return redirect()->route('back-charges.show', $b)->with('status', 'Backcharge added.');
    }

    public function edit(BackCharge $charge)
    {
        abort_if($charge->deleted_at, 404);

        return view('back-charges.form', ['b' => $charge->load('job.client', 'job.machine'), 'job' => $charge->job, 'jobs' => collect()]);
    }

    public function update(Request $request, BackCharge $charge)
    {
        abort_if($charge->deleted_at, 404);
        $data = $this->validated($request, false);
        $wasIssued = (bool) $charge->issued;
        $charge->update($data + ['updated_by' => $request->user()->name, 'updated_at' => now()] + $this->issuedBy($data, $charge, $request));

        if ($charge->issued && ! $wasIssued) {
            self::notifyIssued($charge, $request);
        }

        return redirect()->route('back-charges.show', $charge)->with('status', 'Backcharge saved.');
    }

    public function destroy(Request $request, BackCharge $charge)
    {
        abort_if($charge->deleted_at, 404);
        if ($charge->issued) {
            return back()->with('error', 'This backcharge is already invoiced. Set Invoiced? to No first if the invoice was never sent.');
        }
        $charge->update(['deleted_at' => now(), 'updated_by' => $request->user()->name, 'updated_at' => now()]);
        $job = $charge->job && ! $charge->job->deleted_at ? $charge->job : null;
        Notify::accountsDeleted('Backcharge', $charge, $charge->job, (float) $charge->amount,
            $job ? route('rental.show', $job) : route('back-charges'), $request->user());

        return redirect()->route($charge->job_id ? 'rental.show' : 'back-charges', $charge->job_id ? [$charge->job_id] : [])->with('status', 'Backcharge deleted.');
    }

    private function validated(Request $request, bool $creating): array
    {
        $issued = $request->input('issued') === '1';
        // Without Accounts access an existing backcharge's amount and remarks are not shown, so they stay as they are (update-105).
        $keep = ! $creating && ! Money::can();
        $data = $request->validate(Arr::except([
            'job' => [$creating ? 'required' : 'prohibited', 'string', 'max:40'],
            'amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'sales_remarks' => ['required', 'string', 'max:4000'],
            'issued' => ['required', 'in:0,1'],
            'invoice_no' => [$issued ? 'required' : 'nullable', 'string', 'max:255'],
            'invoice_date' => [$issued ? 'required' : 'nullable', 'date'],
        ], $keep ? ['amount', 'sales_remarks'] : []), [
            'job.required' => 'Choose the rental job.', 'sales_remarks.required' => 'Say what is charged and why.',
            'invoice_no.required' => 'Enter the invoice number.', 'invoice_date.required' => 'Enter the invoice date.',
        ]);
        $data['issued'] = $issued;

        return $data;
    }

    /** Who issued it: set when it is first marked invoiced. */
    private function issuedBy(array $data, ?BackCharge $was, Request $request): array
    {
        if (! $data['issued']) {
            return ['issued_by' => null];
        }

        return ['issued_by' => $was?->issued ? $was->issued_by : $request->user()->name];
    }

    private static function notifyIssued(BackCharge $b, Request $request): void
    {
        Notify::send('accounts', 'Backcharge '.($b->invoice_no ?: '').' for '.($b->machine_unit_id ?: 'a machine').' issued by '.$request->user()->name,
            trim(($b->client_name ?? '').' · RM '.number_format((float) $b->amount, 2), ' ·'),
            route('back-charges.show', $b), $request->user());
    }
}
