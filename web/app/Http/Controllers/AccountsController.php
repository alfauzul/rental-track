<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Billing\MonthlyReport;
use App\Models\BillingLine;
use App\Models\InvoiceLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/** Accounts: the four invoice lists, and recording invoice, payment and credit note on a billing line. */
class AccountsController extends Controller
{
    public function index(Request $request)
    {
        Billing::syncAllOncePerDay();
        $tab = array_key_exists($request->query('tab'), InvoiceLine::STAGES) ? $request->query('tab') : 'to_be_invoiced';
        $q = trim((string) $request->query('q'));

        $lines = InvoiceLine::with('job')->atStage($tab)
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('machine_unit_id', 'like', "%$q%")
                ->orWhere('client_name', 'like', "%$q%")->orWhere('invoice_no', 'like', "%$q%")->orWhere('cn_no', 'like', "%$q%")))
            ->when($tab === 'to_be_invoiced', fn ($w) => $w->orderBy('due_date')->orderBy('id'))
            ->when(in_array($tab, ['pending_payment', 'payment_overdue'], true), fn ($w) => $w->orderBy('payment_due_date')->orderBy('id'))
            ->when($tab === 'payment_received', fn ($w) => $w->orderByDesc('payment_date')->orderByDesc('id'))
            ->paginate(30)->withQueryString();

        $counts = [];
        foreach (['to_be_invoiced', 'pending_payment', 'payment_overdue'] as $stage) {
            $counts[$stage] = InvoiceLine::atStage($stage)
                ->selectRaw('COUNT(*) n, COALESCE(SUM(CASE WHEN invoiced THEN invoiced_amount ELSE amount_to_invoice END), 0) total')->first();
        }

        return view('accounts.index', compact('tab', 'q', 'lines', 'counts'));
    }

    public function show(int $line)
    {
        $l = InvoiceLine::with('job.client', 'job.machine')->findOrFail($line);

        return view('accounts.show', ['l' => $l]);
    }

    /** The monthly report (same columns as the one accounts sent from Glide), for any month. */
    public function report(Request $request)
    {
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month'))
            ? CarbonImmutable::parse($request->query('month').'-01')
            : CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth();
        if (! class_exists(\ZipArchive::class)) {
            return back()->with('error', 'The server cannot make Excel files yet: ask your host to turn on the PHP "zip" extension.');
        }
        $path = MonthlyReport::build($month);

        return response()->download($path, MonthlyReport::fileName($month))->deleteFileAfterSend();
    }

    public function invoice(Request $request, BillingLine $line)
    {
        abort_if($line->deleted_at, 404);
        $data = $request->validate([
            'invoice_no' => ['required', 'string', 'max:255'],
            'invoice_date' => ['required', 'date'],
            'invoiced_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'payment_term_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ], ['invoice_no.required' => 'Enter the invoice number.', 'invoiced_amount.required' => 'Enter the invoiced amount.']);
        $line->update($data + [
            'invoiced' => true, 'invoiced_by' => $request->user()->name, 'updated_by' => $request->user()->name,
            'invoice_updated_at' => now(), 'invoice_first_at' => $line->invoice_first_at ?? now(),
        ]);

        return back()->with('status', 'Invoice '.$data['invoice_no'].' recorded.');
    }

    public function payment(Request $request, BillingLine $line)
    {
        abort_if($line->deleted_at || ! $line->invoiced, 404);
        $data = $request->validate([
            'payment_date' => ['required', 'date'],
            'payment_remarks' => ['nullable', 'string', 'max:2000'],
        ]);
        $line->update($data + ['payment_received' => true, 'payment_received_by' => $request->user()->name, 'updated_by' => $request->user()->name, 'payment_updated_at' => now()]);

        return back()->with('status', 'Payment recorded.');
    }

    public function creditNote(Request $request, BillingLine $line)
    {
        abort_if($line->deleted_at || ! $line->invoiced, 404);
        $data = $request->validate([
            'cn_no' => ['required', 'string', 'max:255'],
            'cn_date' => ['required', 'date'],
            'cn_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ], ['cn_no.required' => 'Enter the credit note number.']);
        $line->update($data + ['cn_issued' => true, 'updated_by' => $request->user()->name]);

        return back()->with('status', 'Credit note '.$data['cn_no'].' recorded.');
    }

    /** Takes back a step recorded by mistake: the payment, the credit note, or the invoice (only once no payment is recorded). */
    public function clear(Request $request, BillingLine $line, string $what)
    {
        abort_if($line->deleted_at, 404);
        $by = ['updated_by' => $request->user()->name];
        switch ($what) {
            case 'payment':
                $line->update(['payment_received' => false, 'payment_date' => null, 'payment_received_by' => null, 'payment_updated_at' => null] + $by);
                break;
            case 'cn':
                $line->update(['cn_issued' => false, 'cn_no' => null, 'cn_date' => null, 'cn_amount' => null] + $by);
                break;
            case 'invoice':
                if ($line->payment_received) {
                    return back()->with('error', 'Clear the payment first.');
                }
                $line->update(['invoiced' => false, 'invoice_no' => null, 'invoice_date' => null, 'invoiced_amount' => null, 'invoiced_by' => null, 'invoice_updated_at' => null] + $by);
                break;
            default:
                abort(404);
        }

        return back()->with('status', 'Cleared.');
    }
}
