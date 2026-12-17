<?php

namespace App\Http\Controllers;

use App\Billing\Billing;
use App\Billing\MonthlyReport;
use App\Http\Controllers\Concerns\ListFilters;
use App\Models\BillingLine;
use App\Models\InvoiceLine;
use App\Models\Payment;
use App\Models\RentalJob;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/** Accounts: invoices, credit notes and payments lists, and recording invoice, payment and credit note on a billing line. */
class AccountsController extends Controller
{
    use ListFilters;

    /** Invoice tabs: All, then the four stages. */
    public const INVOICE_TABS = ['all' => 'All'] + InvoiceLine::STAGES;

    /** What an invoice line is dated by in the lists: its invoice date once invoiced, else the day it is due. */
    private const INVOICE_DATE = 'CASE WHEN invoiced THEN COALESCE(invoice_date, due_date) ELSE due_date END';

    /** Sortable columns of the Invoices list. */
    private const INVOICE_SORT = [
        'no' => 'invoice_no', 'date' => self::INVOICE_DATE, 'client' => 'client_name', 'machine' => 'machine_unit_id',
        'amount' => 'CASE WHEN invoiced THEN invoiced_amount ELSE amount_to_invoice END',
        'balance' => 'CASE WHEN payment_received THEN 0 WHEN invoiced THEN net_amount - paid_amount ELSE amount_to_invoice END',
        'status' => "FIELD(stage, 'to_be_invoiced', 'pending_payment', 'payment_overdue', 'payment_received')",
    ];

    public function index(Request $request)
    {
        Billing::syncAllOncePerDay();
        $tab = array_key_exists($request->query('tab'), self::INVOICE_TABS) ? $request->query('tab') : 'to_be_invoiced';
        $f = $this->filterValues($request);
        $flagged = $request->boolean('flagged');

        $base = fn () => $this->applyFilters(InvoiceLine::query(), $f, self::INVOICE_DATE, ['machine_unit_id', 'client_name', 'invoice_no', 'cn_no']);
        $lines = $base()->with('job')
            ->when($flagged, fn ($w) => $w->whereNotNull('flag_note')->whereNull('flag_ack_at')->orderByDesc('flag_at'),
                fn ($w) => $tab === 'all' ? $w->invoices() : $w->atStage($tab))
            ->tap(fn ($w) => $this->applySort($w, $request, self::INVOICE_SORT, fn ($w) => match (true) {
                $flagged => $w,
                $tab === 'all' => $w->orderByRaw(self::INVOICE_DATE.' DESC')->orderByDesc('id'),
                $tab === 'to_be_invoiced' => $w->orderBy('due_date')->orderBy('id'),
                $tab === 'payment_received' => $w->orderByDesc('payment_date')->orderByDesc('id'),
                default => $w->orderBy('payment_due_date')->orderBy('id'),
            }))
            ->paginate($f['per'])->withQueryString();

        $counts = [];
        foreach (array_keys(InvoiceLine::STAGES) as $stage) {
            $counts[$stage] = $base()->atStage($stage)
                ->selectRaw('COUNT(*) n, COALESCE(SUM(CASE WHEN invoiced THEN net_amount ELSE amount_to_invoice END), 0) total')->first();
        }
        $flagCount = InvoiceLine::whereNotNull('flag_note')->whereNull('flag_ack_at')->count();
        $clients = $this->clientNames();

        return view('accounts.index', compact('tab', 'f', 'lines', 'counts', 'flagged', 'flagCount', 'clients'));
    }

    /** Credit notes: CNs still to issue, and CNs issued. */
    public function creditNotes(Request $request)
    {
        Billing::syncAllOncePerDay();
        $cn = array_key_exists($request->query('cn'), InvoiceLine::CN_LISTS) ? $request->query('cn') : 'all';
        $f = $this->filterValues($request);
        $base = fn () => $this->applyFilters(InvoiceLine::query(), $f, 'COALESCE(cn_date, due_date)', ['machine_unit_id', 'client_name', 'invoice_no', 'cn_no']);
        $lines = $base()->with('job')->creditNotes($cn)
            ->tap(fn ($w) => $this->applySort($w, $request, [
                'no' => 'cn_no', 'date' => 'COALESCE(cn_date, due_date)', 'client' => 'client_name', 'invoice' => 'invoice_no',
                'machine' => 'machine_unit_id', 'amount' => 'COALESCE(cn_amount, ABS(amount_to_invoice))',
                'status' => 'CASE WHEN credit_for_id IS NULL THEN cn_issued ELSE cn_no IS NOT NULL END',
            ], fn ($w) => $cn === 'to_issue' ? $w->orderBy('due_date')->orderBy('id')
                : $w->orderByRaw('cn_no IS NOT NULL')->orderByRaw('COALESCE(cn_date, due_date) DESC')->orderByDesc('id')))
            ->paginate($f['per'])->withQueryString();
        // Invoice numbers of the invoices that the app's credit lines credit.
        $creditedNos = InvoiceLine::whereIn('id', $lines->pluck('credit_for_id')->filter())->pluck('invoice_no', 'id');
        $counts = [];
        foreach (array_keys(InvoiceLine::CN_LISTS) as $list) {
            $counts[$list] = $base()->creditNotes($list)
                ->selectRaw('COUNT(*) n, COALESCE(SUM(COALESCE(cn_amount, ABS(amount_to_invoice))), 0) total')->first();
        }
        $clients = $this->clientNames();

        return view('credit-notes.index', compact('cn', 'f', 'lines', 'counts', 'creditedNos', 'clients'));
    }

    /** Payment records, newest first. */
    public function payments(Request $request)
    {
        $tabs = ['all' => 'All', 'this_month' => 'This month', 'last_month' => 'Last month'];
        $tab = array_key_exists($request->query('tab'), $tabs) ? $request->query('tab') : 'all';
        $f = $this->filterValues($request);
        $monthOf = fn ($key) => match ($key) {
            'this_month' => CarbonImmutable::today()->startOfMonth(),
            'last_month' => CarbonImmutable::today()->subMonthNoOverflow()->startOfMonth(),
            default => null,
        };
        $base = fn ($key) => $this->applyFilters(
            Payment::from('payments as p')->join('invoice_status as l', 'l.id', '=', 'p.line_id')->whereNull('p.deleted_at'),
            $f, 'p.payment_date', ['l.machine_unit_id', 'l.client_name', 'l.invoice_no', 'p.reference'], 'l.client_name')
            ->when($monthOf($key), fn ($w, $m) => $w->whereBetween('p.payment_date', [$m->toDateString(), $m->endOfMonth()->toDateString()]));
        $rows = $base($tab)
            ->select('p.*', 'l.invoice_no', 'l.client_name', 'l.machine_unit_id', 'l.job_id')
            ->tap(fn ($w) => $this->applySort($w, $request, [
                'no' => 'l.invoice_no', 'date' => 'p.payment_date', 'client' => 'l.client_name', 'machine' => 'l.machine_unit_id',
                'amount' => 'p.amount', 'reference' => 'p.reference', 'by' => 'p.created_by',
            ], fn ($w) => $w->orderByDesc('p.payment_date')->orderByDesc('p.id'), 'p.id'))
            ->paginate($f['per'])->withQueryString();
        $jobs = RentalJob::whereIn('id', $rows->pluck('job_id')->filter()->unique())->get()->keyBy('id');
        $counts = [];
        foreach (array_keys($tabs) as $key) {
            $counts[$key] = $base($key)->selectRaw('COUNT(*) n, COALESCE(SUM(p.amount), 0) total')->first();
        }
        $clients = $this->clientNames();

        return view('payments.index', compact('tab', 'tabs', 'f', 'rows', 'jobs', 'counts', 'clients'));
    }

    /** @return Collection<int, string> */
    private function clientNames()
    {
        return InvoiceLine::whereNotNull('client_name')->where('client_name', '!=', '')->distinct()->orderBy('client_name')->pluck('client_name');
    }

    /** The invoice, to read: details, amounts, and the payments received. */
    public function show(int $line)
    {
        $l = InvoiceLine::with('job.client', 'job.machine', 'payments')->findOrFail($line);
        // Credit notes made for this invoice (early end), and for a credit line the invoice it credits.
        $credits = InvoiceLine::where('credit_for_id', $l->id)->orderBy('id')->get();
        $creditFor = $l->credit_for_id ? InvoiceLine::find($l->credit_for_id) : null;

        return view('accounts.show', compact('l', 'credits', 'creditFor'));
    }

    /** Record or change the invoice and credit note. */
    public function edit(int $line)
    {
        $l = InvoiceLine::with('job.client', 'job.machine')->findOrFail($line);
        $creditFor = $l->credit_for_id ? InvoiceLine::find($l->credit_for_id) : null;

        return view('accounts.edit', compact('l', 'creditFor'));
    }

    public function paymentForm(int $line)
    {
        $l = InvoiceLine::with('job.client')->findOrFail($line);
        abort_unless($l->invoiced && ! $l->credit_for_id, 404);
        if ($l->balance() <= 0) {
            return redirect()->route('accounts.show', $l->id)->with('status', 'This invoice is fully paid.');
        }

        return view('accounts.payment', compact('l'));
    }

    public function storePayment(Request $request, BillingLine $line)
    {
        abort_if($line->deleted_at || ! $line->invoiced || $line->credit_for_id, 404);
        $balance = InvoiceLine::findOrFail($line->id)->balance();
        $data = $request->validate([
            'payment_date' => ['required', 'date', 'before_or_equal:'.today()->addDays(7)->toDateString()],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:'.max(0.01, $balance)],
            'reference' => ['nullable', 'string', 'max:255'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ], ['amount.max' => 'The amount is more than the balance of RM '.number_format($balance, 2).'.']);
        Payment::create($data + ['line_id' => $line->id, 'created_by' => $request->user()->name, 'created_at' => now()]);
        $line->refreshPaid($request->user()->name);

        return redirect()->route('accounts.show', $line->id)->with('status', 'Payment of RM '.number_format((float) $data['amount'], 2).' recorded.'
            .($line->payment_received ? ' The invoice is fully paid.' : ''));
    }

    public function destroyPayment(Request $request, BillingLine $line, Payment $payment)
    {
        abort_if((int) $payment->line_id !== (int) $line->id || $payment->deleted_at, 404);
        $payment->update(['deleted_at' => now(), 'deleted_by' => $request->user()->name]);
        $line->refreshPaid($request->user()->name);

        return redirect()->route('accounts.show', $line->id)->with('status', 'Payment removed.');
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
        if (! $issued && Payment::where('line_id', $line->id)->whereNull('deleted_at')->exists()) {
            return back()->withInput()->with('error', 'A payment is recorded on this invoice. Remove the payment first.');
        }

        $line->update(array_merge($data, [
            'invoiced' => $issued, 'invoiced_by' => $request->user()->name, 'updated_by' => $request->user()->name,
            'invoice_updated_at' => now(),
            'invoice_first_at' => $line->invoice_first_at ?? ($issued ? now() : null),
        ]));

        $line->refreshPaid($request->user()->name);

        return redirect()->route('accounts.show', $line->id)->with('status', $issued
            ? 'Invoice '.$data['invoice_no'].' recorded as issued.'
            : 'Saved. Not issued yet, so it stays in To invoice.');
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
            $invoice->refreshPaid($request->user()->name);
        }
        $line->update($values);
        if (! $line->credit_for_id) {
            $line->refreshPaid($request->user()->name);
        }

        return redirect()->route('accounts.show', $line->id)->with('status', 'Credit note '.$data['cn_no'].' recorded.');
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
        abort_unless($what === 'cn', 404);
        $line->update(['cn_issued' => false, 'cn_no' => null, 'cn_date' => null, 'cn_amount' => null] + $by);
        $line->refreshPaid($request->user()->name);

        return redirect()->route('accounts.show', $line->id)->with('status', 'Credit note cleared.');
    }
}
