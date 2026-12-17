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

        $flagged = $request->boolean('flagged');
        $lines = InvoiceLine::with('job')
            ->when($flagged, fn ($w) => $w->whereNotNull('flag_note')->whereNull('flag_ack_at')->orderByDesc('flag_at'),
                fn ($w) => $w->atStage($tab))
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

        $flagCount = InvoiceLine::whereNotNull('flag_note')->whereNull('flag_ack_at')->count();

        return view('accounts.index', compact('tab', 'q', 'lines', 'counts', 'flagged', 'flagCount'));
    }

    /** Credit notes on their own page: CNs still to issue, and CNs issued. */
    public function creditNotes(Request $request)
    {
        Billing::syncAllOncePerDay();
        $cn = array_key_exists($request->query('cn'), InvoiceLine::CN_LISTS) ? $request->query('cn') : 'to_issue';
        $q = trim((string) $request->query('q'));
        $lines = InvoiceLine::with('job')->creditNotes($cn)
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('machine_unit_id', 'like', "%$q%")
                ->orWhere('client_name', 'like', "%$q%")->orWhere('invoice_no', 'like', "%$q%")->orWhere('cn_no', 'like', "%$q%")))
            ->when($cn === 'issued', fn ($w) => $w->orderByDesc('cn_date')->orderByDesc('id'), fn ($w) => $w->orderBy('due_date')->orderBy('id'))
            ->paginate(30)->withQueryString();
        // Invoice numbers of the invoices that the app's credit lines credit.
        $creditedNos = InvoiceLine::whereIn('id', $lines->pluck('credit_for_id')->filter())->pluck('invoice_no', 'id');
        $counts = [];
        foreach (array_keys(InvoiceLine::CN_LISTS) as $list) {
            $counts[$list] = InvoiceLine::creditNotes($list)
                ->selectRaw('COUNT(*) n, COALESCE(SUM(COALESCE(cn_amount, ABS(amount_to_invoice))), 0) total')->first();
        }

        return view('credit-notes.index', compact('cn', 'q', 'lines', 'counts', 'creditedNos'));
    }

    public function show(int $line)
    {
        $l = InvoiceLine::with('job.client', 'job.machine')->findOrFail($line);
        // Credit notes made for this invoice (early end), so accounts can go from one to the other.
        $credits = InvoiceLine::where('credit_for_id', $l->id)->orderBy('id')->get();

        return view('accounts.show', ['l' => $l, 'credits' => $credits]);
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

    /**
     * Saves the invoice details. "Invoiced? No" keeps them as a draft (the invoice is made but not yet
     * issued to the customer): the line stays in To invoice. "Yes" moves it on to awaiting payment.
     */
    public function invoice(Request $request, BillingLine $line)
    {
        abort_if($line->deleted_at, 404);
        $issued = $request->input('invoiced') === '1';
        $data = $request->validate([
            'invoiced' => ['required', 'in:0,1'],
            'invoice_no' => [$issued ? 'required' : 'nullable', 'string', 'max:255'],
            'invoice_date' => [$issued ? 'required' : 'nullable', 'date'],
            'invoiced_amount' => [$issued ? 'required' : 'nullable', 'numeric', 'min:0', 'max:99999999'],
            'payment_term_days' => ['nullable', 'integer', 'min:0', 'max:365'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], [
            'invoiced.required' => 'Choose Yes or No for Invoiced?',
            'invoice_no.required' => 'Enter the invoice number.', 'invoiced_amount.required' => 'Enter the invoiced amount.',
            'invoice_date.required' => 'Enter the invoice date.',
        ]);
        if (! $issued && $line->payment_received) {
            return back()->withInput()->with('error', 'A payment is recorded on this line. Clear the payment first.');
        }

        $line->update(array_merge($data, [
            'invoiced' => $issued, 'invoiced_by' => $request->user()->name, 'updated_by' => $request->user()->name,
            'invoice_updated_at' => now(),
            'invoice_first_at' => $line->invoice_first_at ?? ($issued ? now() : null),
        ]));

        return back()->with('status', $issued
            ? 'Invoice '.$data['invoice_no'].' recorded as issued.'
            : 'Saved. Not issued yet, so it stays in To invoice.');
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
        abort_if($line->deleted_at || (! $line->invoiced && ! $line->credit_for_id), 404);
        $data = $request->validate([
            'cn_no' => ['required', 'string', 'max:255'],
            'cn_date' => ['required', 'date'],
            'cn_amount' => ['required', 'numeric', 'min:0', 'max:99999999'],
        ], ['cn_no.required' => 'Enter the credit note number.']);
        $values = $data + ['cn_issued' => true, 'updated_by' => $request->user()->name];
        if ($line->credit_for_id) {
            // A credit-note line (early end date): the CN goes on the invoice it credits, so its net amount is right.
            $invoice = BillingLine::whereNull('deleted_at')->findOrFail($line->credit_for_id);
            $invoice->update($values);
        }
        $line->update($values);

        return back()->with('status', 'Credit note '.$data['cn_no'].' recorded.');
    }

    /** Accounts have seen a flagged line (e.g. machine swapped) and dealt with it: the highlight goes. */
    public function acknowledge(Request $request, BillingLine $line)
    {
        abort_if(! $line->flag_note, 404);
        $line->update(['flag_ack_at' => now(), 'flag_ack_by' => $request->user()->name]);

        return back()->with('status', 'Acknowledged.');
    }

    /**
     * Deletes a line not issued yet (e.g. the replacement machine's line after a swap, when the invoice
     * already issued for the old machine is kept). The billing engine will not make it again.
     */
    public function destroy(Request $request, BillingLine $line)
    {
        abort_if($line->deleted_at, 404);
        if ($line->invoiced) {
            return back()->with('error', 'This invoice is already issued. Set Invoiced? to No first if it was never sent.');
        }
        $line->update(['deleted_at' => now(), 'deleted_by' => $request->user()->name, 'updated_by' => $request->user()->name]);

        return redirect()->route('accounts', ['flagged' => $line->flag_note && ! $line->flag_ack_at ? 1 : null])
            ->with('status', 'Billing line for '.$line->machine_unit_id.' deleted.');
    }

    /** Takes back a step recorded by mistake: the payment or the credit note. (An invoice is taken back with Invoiced? No.) */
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
            default:
                abort(404);
        }

        return back()->with('status', 'Cleared.');
    }
}
