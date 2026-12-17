@extends('layouts.app', ['title' => 'Edit invoice'])
@php
  use App\Models\InvoiceLine;
  $job = $l->job;
  $canEdit = Gate::allows('module', ['accounts', 'edit']);
  $d = fn ($v) => $v?->format('j M Y') ?? '–';
  $rm = fn ($v) => $v === null ? '–' : 'RM '.number_format((float) $v, 2);
@endphp

@section('content')
  @php $view = route('accounts.show', $l->id); @endphp
  <div class="acc-page">
    <x-acc-head :title="$l->credit_for_id ? 'Edit Credit Note' : 'Edit Invoice'" :back="$view" :trail="[[$l->credit_for_id ? 'Credit Notes' : 'Invoices', $l->credit_for_id ? route('credit-notes') : route('accounts')], [$l->invoice_no ?: ($l->cn_no ?: $l->machine_unit_id), $view]]" />
    <x-flash />
    <div class="grid-2">
      <div class="panel">
        <h2>Billing</h2>
        <dl class="facts">
          <dt>Period</dt><dd>{{ $d($l->period_start) }} – {{ $d($l->period_end) }}</dd>
          <dt>Due to invoice</dt><dd>{{ $d($l->due_date) }}</dd>
          <dt>Rate</dt><dd>{{ $rm($l->rate) }} / {{ \App\Models\RentalJob::PER[$l->rental_type] ?? '–' }}</dd>
          <dt>To invoice</dt><dd><strong>{{ $rm($l->amount_to_invoice) }}</strong></dd>
          <dt>Stage</dt><dd><span class="chip {{ $l->stageClass() }}">{{ InvoiceLine::STAGES[$l->stage] ?? $l->stage }}</span></dd>
          @if ($l->cn_issued)<dt>Net</dt><dd>{{ $rm($l->net_amount) }}</dd>@endif
          @if ($l->remarks)<dt>Remarks</dt><dd>{{ $l->remarks }}</dd>@endif
          @if ($job)<dt>Job</dt><dd><a href="{{ route('rental.show', $job) }}" class="link">{{ $job->number() }}</a> · {{ \App\Models\RentalJob::day($job->start_date) }} – {{ $d($job->end_date) }}</dd>@endif
        </dl>
        @if (! $l->invoiced && $canEdit)
          <form method="post" action="{{ route('accounts.destroy', $l->id) }}" onsubmit="return confirm('Delete this invoice? It will not be made again.')">
            @csrf @method('DELETE')
            <button class="btn danger small" type="submit">Delete invoice</button>
          </form>
        @endif
        @unless ($l->glide_row_id)<p class="muted" style="margin:0;font-size:13px">Made by the app's billing rules. Until it is invoiced it follows changes to the job.</p>@endunless
      </div>

      <div class="panel">
        <h2>Invoice</h2>
        @if ($l->invoiced || $l->invoice_no)
          @unless ($l->invoiced)<p class="notice warn">Invoice made but not issued to the customer yet.</p>@endunless
          <dl class="facts">
            <dt>Invoice no.</dt><dd><strong>{{ $l->invoice_no ?: '–' }}</strong></dd>
            <dt>Date</dt><dd>{{ $d($l->invoice_date) }}</dd>
            <dt>Amount</dt><dd>{{ $rm($l->invoiced_amount) }}</dd>
            <dt>Payment term</dt><dd>{{ $l->payment_term_days !== null ? $l->payment_term_days.' days' : '–' }}</dd>
            @if ($l->invoiced)<dt>Pay by</dt><dd>{{ $d($l->payment_due_date) }}</dd>@endif
            <dt>By</dt><dd>{{ $l->invoiced_by ?: '–' }}</dd>
          </dl>
        @endif
        @if ($canEdit)
          @php $issued = old('invoiced', $l->invoiced ? '1' : ($l->invoice_no ? '0' : '1')); @endphp
          <form method="post" action="{{ route('accounts.invoice', $l->id) }}" class="form" novalidate>
            @csrf
            <div class="field">Invoiced?
              <div class="seg yes-no" role="radiogroup" aria-label="Invoiced?">
                <label><input type="radio" name="invoiced" value="1" @checked($issued === '1')><span>Yes, issued</span></label>
                <label><input type="radio" name="invoiced" value="0" @checked($issued === '0')><span>No, not yet</span></label>
              </div>
              <small class="hint">Choose No if the invoice is made but not yet sent to the customer. It stays in To invoice.</small>
            </div>
            <div class="field-grid">
              <label class="field">Invoice no.<input name="invoice_no" value="{{ old('invoice_no', $l->invoice_no) }}" autocomplete="off" placeholder="e.g. TIV1226/001"></label>
              <label class="field">Invoice date<input type="date" name="invoice_date" value="{{ old('invoice_date', ($l->invoice_date ?? today())->format('Y-m-d')) }}"></label>
              <label class="field">Amount (RM)<input type="number" step="0.01" min="0" name="invoiced_amount" value="{{ old('invoiced_amount', $l->invoiced_amount ?? $l->amount_to_invoice) }}"></label>
              <label class="field">Payment term (days)<input type="number" min="0" max="365" name="payment_term_days" value="{{ old('payment_term_days', $l->payment_term_days ?? $job?->client?->payment_term_days ?? 30) }}"></label>
            </div>
            <label class="field">Remarks<textarea name="remarks" rows="2" maxlength="2000" placeholder="e.g. RENTAL PERIOD: 16/12/2026 TO 15/01/2027 (1 MONTH)">{{ old('remarks', $l->remarks) }}</textarea></label>
            <div class="form-actions plain">
              <button class="btn" type="submit">Save invoice</button>
            </div>
          </form>
        @elseif (! $l->invoiced)
          <p class="muted">Not invoiced yet.</p>
        @endif
      </div>

      @if ($l->invoiced)
        <div class="panel">
          <h2>Credit note</h2>
          @if ($l->cn_issued)
            <dl class="facts">
              <dt>CN no.</dt><dd><a class="link" href="{{ route('credit-notes.show', $l->id) }}"><strong>{{ $l->cn_no ?: 'CN' }}</strong></a></dd>
              <dt>Date</dt><dd>{{ $d($l->cn_date) }}</dd>
              <dt>Amount</dt><dd>{{ $rm($l->cn_amount) }}</dd>
            </dl>
          @else
            <p class="muted" style="margin:0">No credit note on this invoice.</p>
          @endif
          @if ($canEdit)
            <div class="form-actions plain">
              <a class="btn {{ $l->cn_issued ? 'ghost' : '' }}" href="{{ route('credit-notes.edit', $l->id) }}">{{ $l->cn_issued ? 'Edit credit note' : 'Issue CN' }}</a>
            </div>
          @endif
        </div>
      @endif
    </div>
  </div>
@endsection
