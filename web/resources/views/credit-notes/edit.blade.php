@extends('layouts.app', ['title' => 'Issue credit note'])
@php
  $isLine = (bool) $l->credit_for_id;
  $issued = $isLine ? (bool) $l->cn_no : (bool) $l->cn_issued;
  $invAmount = $invoice ? (float) ($invoice->invoiced_amount ?? $invoice->amount_to_invoice) : 0;
  $default = $l->cn_amount ?? ($isLine ? abs((float) $l->amount_to_invoice) : null);
  $back = $issued || $isLine ? route('credit-notes.show', $l->id) : route('accounts.edit', $l->id);
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head :title="$issued ? 'Edit Credit Note' : 'Issue Credit Note'" :back="$back" :trail="[['Credit Notes', route('credit-notes')]]" />
    <x-flash />
    <form method="post" action="{{ route('accounts.cn', $l->id) }}" class="acc-card doc" novalidate>
      @csrf
      <section class="doc-sec">
        <div><h2>Invoice</h2><p>The invoice this credit note is against.</p></div>
        <dl class="ro-grid">
          <div><dt>Invoice no.</dt><dd>@if ($invoice)<a href="{{ route('accounts.show', $invoice->id) }}">{{ $invoice->invoice_no ?: '#'.$invoice->id }}</a>@else – @endif</dd></div>
          <div><dt>Client</dt><dd>{{ $l->client_name ?: '–' }}</dd></div>
          <div><dt>Invoice amount (RM)</dt><dd>{{ number_format($invAmount, 2) }}</dd></div>
          <div><dt>Machine</dt><dd>{{ $l->machine_unit_id ?: '–' }}</dd></div>
          @if ($isLine)<div class="span-2"><dt>Days not used</dt><dd>{{ $l->period_start?->format('d/m/Y') }} – {{ $l->period_end?->format('d/m/Y') }} · worked out by the app: RM {{ number_format(abs((float) $l->amount_to_invoice), 2) }}</dd></div>@endif
        </dl>
      </section>
      <section class="doc-sec">
        <div><h2>Credit Note</h2><p>Number, date and amount as on the credit note sent to the client.</p></div>
        <div class="ro-grid form-grid">
          <label class="field"><span><i class="req">*</i> CN no.</span><input name="cn_no" value="{{ old('cn_no', $l->cn_no) }}" required autocomplete="off" placeholder="e.g. CN1226/002">@error('cn_no')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field"><span><i class="req">*</i> CN date</span><input type="date" name="cn_date" value="{{ old('cn_date', ($l->cn_date ?? today())->format('Y-m-d')) }}" required>@error('cn_date')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field"><span><i class="req">*</i> Amount (RM)</span><input type="number" step="0.01" min="0.01" name="cn_amount" value="{{ old('cn_amount', $default) }}" required>@error('cn_amount')<small class="err">{{ $message }}</small>@enderror</label>
          <div></div>
          <label class="field span-2">Reason<textarea name="cn_remarks" rows="2" maxlength="2000" placeholder="e.g. Machine breakdown 3 days">{{ old('cn_remarks', $l->cn_remarks) }}</textarea></label>
        </div>
        @if ($isLine)<p class="muted" style="grid-column:2;margin:0">The CN is also written on invoice {{ $invoice?->invoice_no }}, so its balance drops by the credit.</p>@endif
      </section>
      <div class="form-actions plain doc-actions">
        <a class="btn ghost" href="{{ $back }}">Cancel</a>
        <button class="btn" type="submit">{{ $issued ? 'Save credit note' : 'Issue credit note' }}</button>
      </div>
    </form>
  </div>
@endsection
