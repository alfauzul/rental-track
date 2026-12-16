<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\InvoiceLine;
use App\Support\Access;
use Illuminate\Http\Request;

/** A client and every rental job done with them. */
class ClientController extends Controller
{
    public function show(Request $request, Client $client)
    {
        abort_if($client->deleted_at, 404);
        $jobs = $client->jobs()->with(['machine.serviceDue', 'client'])->orderByDesc('start_date')->paginate(50);
        $stats = $client->jobs()->where('status', 'confirmed')
            ->selectRaw('COUNT(*) n, MIN(start_date) first_start, SUM(start_date <= CURRENT_DATE AND end_date >= CURRENT_DATE) on_rent')->first();
        $billed = Access::allows($request->user(), 'accounts')
            ? InvoiceLine::whereIn('job_id', $client->jobs()->select('id'))->where('invoiced', true)
                ->selectRaw('COALESCE(SUM(net_amount), 0) total, COALESCE(SUM(CASE WHEN payment_received THEN 0 ELSE net_amount END), 0) unpaid')->first()
            : null;

        return view('clients.show', compact('client', 'jobs', 'stats', 'billed'));
    }
}
