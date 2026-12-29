@extends('layouts.app', ['title' => $l->credit_for_id ? 'Credit note' : 'Invoice'])
@php
  use App\Models\InvoiceLine;
  use App\Models\RentalJob;
  $job = $l->job;
  $canEdit = Gate::allows('module', ['accounts', 'edit']);
  $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '–';
  $money = fn ($v) => number_format((float) $v, 2);
  $isCredit = (bool) $l->credit_for_id;
  $balance = $l->balance();
  $paid = (float) $l->paid_amount;
  $tag = match (true) {
    $isCredit => $l->cn_no ? ['CN issued', 'green'] : ['CN to issue', 'orange'],
    ! $l->invoiced => ['To invoice', 'blue'],
    (bool) $l->payment_received => ['Paid', 'green'],
    $paid > 0 => ['Partially paid', 'orange'],
    $l->stage === 'payment_overdue' => ['Overdue', 'red'],
    default => ['Awaiting payment', 'orange'],
  };
  $list = $isCredit ? ['Credit Notes', route('credit-notes')] : ['Invoices', route('accounts', ['tab' => $l->stage, 'jobs' => $job?->mmhe ? 'mmhe' : null])];
  // MMHE job with steps still to do: "Record invoice" shows a message instead (zul 23 Dec, update-75).
  $mmheBlocked = $canEdit && ! $isCredit && ! $l->invoiced && $job?->mmheBlocksInvoice();
  $title = $isCredit ? 'View Credit Note' : 'View Invoice';
  $amount = $isCredit ? abs((float) $l->amount_to_invoice) : (float) ($l->invoiced ? ($l->invoiced_amount ?? $l->amount_to_invoice) : $l->amount_to_invoice);
  $period = $l->period_start ? $d($l->period_start).' – '.$d($l->period_end) : '';
  if ($l->glide_row_id && $l->due_date && ! $isCredit && in_array($l->rental_type, ['monthly', 'weekly'], true)) {
    // Glide lines carry the job's dates; the billed period starts on the due date.
    $ps = \Carbon\CarbonImmutable::parse($l->due_date);
    $period = $d($ps).' – '.$d($l->rental_type === 'monthly' ? $ps->addMonthsNoOverflow(1)->subDay() : $ps->addDays(6));
  }
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head :title="$title" :back="$list[1]" :trail="[$list]" :tag="$tag">
      @if ($canEdit)
        @if ($isCredit)
          <a class="btn {{ $l->cn_no ? 'ghost' : '' }} small" href="{{ route('accounts.edit', $l->id) }}"><x-icon name="pencil" :size="16" color="currentColor" />{{ $l->cn_no ? 'Edit' : 'Record credit note' }}</a>
        @elseif (! $l->invoiced)
          <form method="post" action="{{ route('accounts.destroy', $l->id) }}" class="inline" data-ask="{{ $l->deleteQuestion() }}" onsubmit="return confirm(this.dataset.ask)">@csrf @method('DELETE')<button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Delete</button></form>
          <a class="btn small" href="{{ route('accounts.edit', $l->id) }}" @if ($mmheBlocked) onclick="document.getElementById('dlg-mmhe').showModal(); return false;" @endif><x-icon name="pencil" :size="16" color="currentColor" />Record invoice</a>
        @else
          <form method="post" action="{{ route('accounts.destroy', $l->id) }}" class="inline" data-ask="{{ $l->deleteQuestion() }}" onsubmit="return confirm(this.dataset.ask)">@csrf @method('DELETE')<button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Delete</button></form>
          <a class="btn ghost small" href="{{ route('accounts.edit', $l->id) }}"><x-icon name="pencil" :size="16" color="currentColor" />Edit</a>
          @if ($balance > 0)<a class="btn small" href="{{ route('accounts.payment.new', $l->id) }}"><x-icon name="pay" :size="16" color="#fff" />Add Payment</a>@endif
        @endif
      @endif
    </x-acc-head>
    <x-flash />
    @if ($mmheBlocked)
      @php $steps = $job->mmheSteps(); @endphp
      <dialog id="dlg-mmhe" class="sheet" aria-labelledby="mmhe-msg">
        <div class="form">
          <h2 id="mmhe-msg">Invoice cannot be issued until all steps for CPC claim have been completed.</h2>
          <p class="muted" style="margin:0">{{ $job->mmhe_project ?: $job->number() }} · {{ $l->machine_unit_id }}: {{ $steps->doneCount() }} of {{ count($steps::STEPS) }} steps done. Next: {{ $steps->nextStep() }}.</p>
          <div class="form-actions plain">
            <button class="btn ghost" type="button" onclick="this.closest('dialog').close()">Close</button>
            <a class="btn" href="{{ route('mmhe.show', $job) }}">View MMHE status</a>
          </div>
        </div>
      </dialog>
      @if (session('mmhe_blocked'))<script>document.getElementById('dlg-mmhe').showModal();</script>@endif
    @endif
    @if ($l->flag_note)
      @if ($l->needsAttention())
        <div class="notice flag-banner flag-row">
          <span><strong>Check this {{ $l->invoiced ? 'invoice' : 'line' }}.</strong> {{ $l->flag_note }}@if ($l->invoiced) It may need amending.@endif</span>
          @if ($canEdit)
            <form method="post" action="{{ route('accounts.ack', $l->id) }}" class="inline">@csrf<button class="btn small" type="submit">Acknowledge</button></form>
          @endif
        </div>
      @else
        <p class="notice">{{ $l->flag_note }} Acknowledged by {{ $l->flag_ack_by }} on {{ $l->flag_ack_at->format('j M Y') }}.</p>
      @endif
    @endif
    @foreach ($credits as $c)
      <a class="notice flag-row cn-link" href="{{ route('credit-notes.show', $c->id) }}">
        <span><strong>Credit note {{ $c->cn_no ? $c->cn_no : 'to issue' }}:</strong> RM {{ number_format(abs((float) $c->amount_to_invoice), 2) }} for {{ $d($c->period_start) }} – {{ $d($c->period_end) }}</span>
        <span>Open ›</span>
      </a>
    @endforeach

    <div class="acc-card doc">
      <nav class="u-tabs doc-tabs" aria-label="Sections">
        <a href="#client">Client & Job</a><a href="#info">{{ $isCredit ? 'Credit Note' : 'Invoice' }} Info</a><a href="#items">Items</a>@unless ($isCredit)<a href="#payments">Payment Received</a>@endunless
      </nav>

      <section class="doc-sec" id="client">
        <div><h2>Client & Job</h2><p>Who is billed, and for which rental job.</p></div>
        <dl class="ro-grid">
          <div><dt>Client</dt><dd>@if ($job?->client_id)<a @href('clients.show', $job->client_id)>{{ $l->client_name ?: $job->client?->name }}</a>@else{{ $l->client_name ?: '–' }}@endif</dd></div>
          <div><dt>Rental job</dt><dd>@if ($job)<a @href('rental.show', $job)>{{ $job->number() }}</a> · {{ RentalJob::day($job->start_date) }} – {{ $job->end_date ? RentalJob::day($job->end_date) : '–' }}@else – @endif</dd></div>
          <div><dt>Machine</dt><dd>{{ $l->machine_unit_id ?: '–' }}@if ($job?->machine) · {{ $job->machine->model }}@endif</dd></div>
          <div><dt>Sales PIC</dt><dd>{{ $job?->sales_pic ?: '–' }}</dd></div>
          @if ($job?->site_name)<div class="span-2"><dt>Site</dt><dd>{{ $job->site_name }}</dd></div>@endif
        </dl>
      </section>

      <section class="doc-sec" id="info">
        @if ($isCredit)
          <div><h2>Credit Note Info</h2><p>Credit for the days not used after an early end date.</p></div>
          <dl class="ro-grid">
            <div><dt>CN no.</dt><dd>{{ $l->cn_no ?: 'Not issued yet' }}</dd></div>
            <div><dt>CN date</dt><dd>{{ $d($l->cn_date) }}</dd></div>
            <div><dt>For invoice</dt><dd>@if ($creditFor)<a href="{{ route('accounts.show', $creditFor->id) }}">{{ $creditFor->invoice_no ?: '#'.$creditFor->id }}</a> · RM {{ $money($creditFor->invoiced_amount) }}@else – @endif</dd></div>
            <div><dt>Days not used</dt><dd>{{ $d($l->period_start) }} – {{ $d($l->period_end) }}</dd></div>
            @if ($l->remarks)<div class="span-2"><dt>Remarks</dt><dd>{{ $l->remarks }}</dd></div>@endif
          </dl>
        @else
          <div><h2>Invoice Info</h2><p>Invoice number, dates and payment term.</p></div>
          <dl class="ro-grid">
            <div><dt>Invoice no.</dt><dd>{{ $l->invoice_no ?: 'Not invoiced yet' }}@if (! $l->invoiced && $l->invoice_no) <span class="st orange">Not issued</span>@endif</dd></div>
            <div><dt>Invoice date</dt><dd>{{ $d($l->invoice_date) }}</dd></div>
            <div><dt>Due to invoice</dt><dd>{{ $d($l->due_date) }}</dd></div>
            <div><dt>Payment term</dt><dd>{{ $l->payment_term_days !== null ? $l->payment_term_days.' days' : 'Not set' }}@if ($l->invoiced && $l->payment_due_date) · pay by {{ $d($l->payment_due_date) }}@endif</dd></div>
            <div><dt>Invoiced by</dt><dd>{{ $l->invoiced_by ?: '–' }}</dd></div>
            <div><dt>Credit note</dt><dd>@if ($l->cn_issued)<a href="{{ route('credit-notes.show', $l->id) }}">{{ $l->cn_no ?: 'CN' }}</a> · {{ $d($l->cn_date) }} · RM {{ $money($l->cn_amount) }}@else – @endif</dd></div>
            @if ($l->remarks)<div class="span-2"><dt>Remarks</dt><dd>{{ $l->remarks }}</dd></div>@endif
          </dl>
        @endif
      </section>

      <section class="doc-sec wide-sec" id="items">
        <h2>Items</h2>
        <div class="table-wrap flat">
          <table class="jobs ledger">
            <thead><tr><th style="width:32px"></th><th>Item</th><th class="wide">Period</th><th class="num wide">Rate (RM)</th><th class="num">Amount (RM)</th></tr></thead>
            <tbody>
              <tr>
                <td class="muted">1</td>
                <td>{{ $isCredit ? 'Credit: rental not used' : 'Rental' }} · {{ $l->machine_unit_id ?: '–' }}<small>{{ $job?->machine?->model }} · {{ RentalJob::TYPES[$l->rental_type] ?? ucfirst((string) $l->rental_type) }}</small><small class="only-narrow">{{ $period }}</small></td>
                <td class="wide nowrap">{{ $period ?: '–' }}</td>
                <td class="num wide nowrap">{{ $l->rate !== null ? $money($l->rate).' / '.(RentalJob::PER[$l->rental_type] ?? '–') : '–' }}</td>
                <td class="num nowrap">{{ $money($amount) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <table class="totals">
          <tr><th>Sub Total</th><td>RM</td><td>{{ $money($amount) }}</td></tr>
          @if (! $isCredit && $l->cn_issued)<tr><th>Credit note <a href="{{ route('credit-notes.show', $l->id) }}">{{ $l->cn_no }}</a></th><td>RM</td><td>-{{ $money($l->cn_amount) }}</td></tr>@endif
          <tr class="total"><th>TOTAL</th><td>RM</td><td>{{ $money($isCredit ? $amount : ($l->invoiced ? $l->net_amount : $amount)) }}</td></tr>
          @unless ($isCredit)
            @if ($l->invoiced)
              <tr><th>Paid</th><td>RM</td><td>{{ $money($paid) }}</td></tr>
              <tr class="total"><th>Balance</th><td>RM</td><td>{{ $money($balance) }}</td></tr>
            @endif
          @endunless
        </table>
      </section>

      @unless ($isCredit)
        <section class="doc-sec wide-sec" id="payments">
          <div class="sec-head"><div><h2>Payment Received</h2><p>Payments received for this invoice.</p></div>
            @if ($canEdit && $l->invoiced && $balance > 0)<a class="btn ghost small" href="{{ route('accounts.payment.new', $l->id) }}">+ Payment</a>@endif
          </div>
          <div class="table-wrap flat">
            <table class="jobs ledger">
              <thead><tr><th style="width:32px"></th><th>Date</th><th class="num">Amount (RM)</th><th>Reference no.</th><th class="wide">Remarks</th><th class="wide">Recorded by</th>@if ($canEdit)<th class="act"></th>@endif</tr></thead>
              <tbody>
                @forelse ($l->payments as $i => $p)
                  <tr>
                    <td class="muted">{{ $i + 1 }}</td>
                    <td class="nowrap">{{ $d($p->payment_date) }}</td>
                    <td class="num nowrap">{{ $money($p->amount) }}</td>
                    <td>{{ $p->reference ?: '–' }}</td>
                    <td class="wide">{{ $p->remarks ?: '–' }}</td>
                    <td class="wide nowrap muted">{{ $p->created_by ?: '–' }}<small>{{ $p->created_at?->format('d/m/Y g:i a') }}</small></td>
                    @if ($canEdit)
                      <td class="act"><form method="post" action="{{ route('accounts.payment.destroy', [$l->id, $p->id]) }}" onsubmit="return confirm('Remove this payment of RM {{ $money($p->amount) }}?')">@csrf @method('DELETE')<button class="icon-del" type="submit" aria-label="Remove payment" title="Remove payment"><x-icon name="trash" :size="16" color="currentColor" /></button></form></td>
                    @endif
                  </tr>
                @empty
                  <tr><td colspan="7" class="muted empty">{{ $l->invoiced ? 'No payment recorded yet.' : 'Payments can be added once the invoice is issued.' }}</td></tr>
                @endforelse
              </tbody>
              @if ($l->payments->count())
                <tfoot><tr><th></th><th>TOTAL @if ($l->payment_received)<span class="paid-ok" title="Fully paid">✓</span>@endif</th><th class="num">{{ $money($paid) }}</th><th colspan="4"></th></tr></tfoot>
              @endif
            </table>
          </div>
        </section>
      @endunless
    </div>
  </div>
@endsection
