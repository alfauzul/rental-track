<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ListFilters;
use App\Models\BackCharge;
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
            $f, self::DATE, ['b.invoice_no', 'b.sales_remarks', 'b.client_name', 'c.name', 'b.machine_unit_id', 'm.unit_id'], 'c.name');
        $lists = ['all' => fn ($w) => $w, 'to_issue' => fn ($w) => $w->where('b.issued', false), 'issued' => fn ($w) => $w->where('b.issued', true)];
        $rows = $lists[$tab]($base())
            ->select('b.*', 'c.name as job_client', 'm.unit_id as job_unit')
            ->tap(fn ($w) => $this->applySort($w, $request, [
                'no' => 'b.invoice_no', 'date' => self::DATE, 'client' => 'COALESCE(c.name, b.client_name)', 'machine' => 'COALESCE(m.unit_id, b.machine_unit_id)',
                'remarks' => 'b.sales_remarks', 'amount' => 'b.amount', 'status' => 'b.issued',
            ], fn ($w) => $w->orderByRaw('b.issued')->orderByRaw(self::DATE.' DESC')->orderByDesc('b.id'), 'b.id'))
            ->paginate($f['per'])->withQueryString();
        $counts = [];
        foreach ($lists as $key => $scope) {
            $counts[$key] = $scope($base())->selectRaw('COUNT(*) n, COALESCE(SUM(b.amount), 0) total')->first();
        }
        $clients = BackCharge::from('back_charges as b')->join('rental_jobs as j', 'j.id', '=', 'b.job_id')->join('clients as c', 'c.id', '=', 'j.client_id')
            ->whereNull('b.deleted_at')->distinct()->orderBy('c.name')->pluck('c.name');

        return view('back-charges.index', compact('tab', 'f', 'rows', 'counts', 'clients'));
    }
}
