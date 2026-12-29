@extends('layouts.app', ['title' => 'Edit invoice'])
@php
  use App\Models\InvoiceLine;
  use App\Models\RentalJob;
  $job = $l->job;
  $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '–';
  $money = fn ($v) => $v === null ? '–' : number_format((float) $v, 2);
  $view = route('accounts.show', $l->id);
  $issued = old('invoiced', $l->invoiced ? '1' : ($l->invoice_no ? '0' : '1'));
  $from = $l->manual ? 'Added by hand.' : ($l->glide_row_id ? 'From Glide.' : "Made by the app's billing rules. Until it is invoiced it follows changes to the job.");
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head :title="$l->invoiced ? 'Edit Invoice' : 'Record Invoice'" :back="$view" :trail="[['Invoices', route('accounts')], [$l->invoice_no ?: $l->machine_unit_id, $view]]" />
    <x-flash />
    <form id="delete-invoice" method="post" action="{{ route('accounts.destroy', $l->id) }}" data-ask="{{ $l->deleteQuestion() }}" onsubmit="return confirm(this.dataset.ask)">@csrf @method('DELETE')</form>
    @if ($sameNo->isNotEmpty())
      <dialog id="dlg-same-no" class="sheet" aria-labelledby="same-no-title">
        <div class="form">
          <h2 id="same-no-title">Invoice {{ old('invoice_no') }} is already used on this job</h2>
          @foreach ($sameNo as $o)
            <p style="margin:10px 0 0">{{ $o->invoiced ? 'Issued invoice' : 'To invoice entry' }} dated {{ $d($o->invoiced ? ($o->invoice_date ?? $o->due_date) : $o->due_date) }}, RM {{ $money($o->invoiced ? ($o->invoiced_amount ?? $o->amount_to_invoice) : $o->amount_to_invoice) }}. <a href="{{ route('accounts.show', $o->id) }}" style="text-decoration:underline;font-weight:600">Open it</a></p>
          @endforeach
          <p class="muted" style="margin:10px 0 16px">Nothing is saved yet.{{ $l->invoiced ? '' : ' If that invoice already covers this period, delete this entry instead, so it is not counted twice.' }}</p>
          <div class="form-actions plain" style="flex-wrap:wrap">
            <button class="btn ghost" type="button" autofocus onclick="this.closest('dialog').close()">Change no.</button>
            <button class="btn ghost" type="submit" form="invoice-form" name="same_no_ok" value="1">Save anyway</button>
            @if (! $l->invoiced)<button class="btn danger" type="submit" form="delete-invoice">Delete this entry</button>@endif
          </div>
        </div>
      </dialog>
      <script>document.getElementById('dlg-same-no').showModal();</script>
    @endif
    <form id="invoice-form" method="post" action="{{ route('accounts.invoice', $l->id) }}" class="acc-card doc" novalidate>
      @csrf
      <section class="doc-sec">
        <div><h2>Billing</h2><p>{{ $from }}</p></div>
        <dl class="ro-grid">
          <div><dt>Client</dt><dd>{{ $l->client_name ?: '–' }}</dd></div>
          <div><dt>Rental job</dt><dd>@if ($job)<a @href('rental.show', $job)>{{ $job->number() }}</a> · {{ $l->machine_unit_id }}@else{{ $l->machine_unit_id ?: '–' }}@endif</dd></div>
          <div><dt>Period</dt><dd>{{ $l->period_start ? $d($l->period_start).' – '.$d($l->period_end) : '–' }}</dd></div>
          <div><dt>Due to invoice</dt><dd>{{ $d($l->due_date) }}</dd></div>
          <div><dt>Rate (RM)</dt><dd>{{ $l->rate !== null ? $money($l->rate).' / '.(RentalJob::PER[$l->rental_type] ?? '–') : '–' }}</dd></div>
          <div><dt>To invoice (RM)</dt><dd><strong>{{ $money($l->amount_to_invoice) }}</strong></dd></div>
        </dl>
      </section>
      <section class="doc-sec">
        <div><h2>Invoice</h2><p>Number, date and amount as on the invoice sent to the client. Choose No if it is made but not yet sent; it stays in To invoice.</p></div>
        <div class="ro-grid form-grid">
          <div class="field span-2">Invoiced?
            <div class="seg yes-no" role="radiogroup" aria-label="Invoiced?">
              <label><input type="radio" name="invoiced" value="1" @checked($issued === '1')><span>Yes, issued</span></label>
              <label><input type="radio" name="invoiced" value="0" @checked($issued === '0')><span>No, not yet</span></label>
            </div>
            @error('invoiced')<small class="err">{{ $message }}</small>@enderror
          </div>
          <label class="field"><span><i class="req">*</i> Invoice no.</span><input name="invoice_no" value="{{ old('invoice_no', $l->invoice_no) }}" autocomplete="off" placeholder="e.g. TIV1226/001">@error('invoice_no')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field"><span><i class="req">*</i> Invoice date</span><input type="date" name="invoice_date" value="{{ old('invoice_date', ($l->invoice_date ?? today())->format('Y-m-d')) }}">@error('invoice_date')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field"><span><i class="req">*</i> Amount (RM)</span><input type="number" step="0.01" min="0" name="invoiced_amount" value="{{ old('invoiced_amount', $l->invoiced_amount ?? $l->amount_to_invoice) }}">@error('invoiced_amount')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field">Payment term (days)<input type="number" min="0" max="365" name="payment_term_days" value="{{ old('payment_term_days', $l->payment_term_days ?? $job?->client?->payment_term_days ?? 30) }}">@error('payment_term_days')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field span-2">Remarks<textarea name="remarks" rows="2" maxlength="2000" placeholder="e.g. RENTAL PERIOD: 16/12/2026 TO 15/01/2027 (1 MONTH)">{{ old('remarks', $l->remarks) }}</textarea></label>
        </div>
      </section>
      @if ($l->invoiced)
        <section class="doc-sec">
          <div><h2>Credit Note</h2><p>Credit notes are entered on their own page.</p></div>
          <div class="ro-grid">
            @if ($l->cn_issued)
              <div class="ro-one span-2"><span class="lbl">Credit note</span><div class="ro-val"><a href="{{ route('credit-notes.show', $l->id) }}">{{ $l->cn_no ?: 'CN' }}</a> · {{ $d($l->cn_date) }} · RM {{ $money($l->cn_amount) }}</div></div>
            @else
              <div class="ro-one span-2"><span class="lbl">Credit note</span><div class="ro-val muted">No credit note on this invoice.</div></div>
            @endif
            <div><a class="btn ghost small" href="{{ route('credit-notes.edit', $l->id) }}">{{ $l->cn_issued ? 'Edit credit note' : 'Issue CN' }}</a></div>
          </div>
        </section>
      @endif
      <div class="form-actions plain doc-actions">
        <button class="btn danger" type="submit" form="delete-invoice" style="margin-right:auto">Delete invoice</button>
        <a class="btn ghost" href="{{ $view }}">Cancel</a>
        <button class="btn" type="submit">Save invoice</button>
      </div>
    </form>
  </div>
@endsection
