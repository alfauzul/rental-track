@extends('layouts.app', ['title' => 'Add payment'])
@php
  $view = route('accounts.show', $l->id);
  $balance = $l->balance();
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="New Payment" :back="$view" :trail="[['Invoices', route('accounts')], [$l->invoice_no ?: '#'.$l->id, $view]]" />
    <x-flash />
    <form method="post" action="{{ route('accounts.payment.store', $l->id) }}" class="acc-card doc" novalidate>
      @csrf
      <section class="doc-sec">
        <div><h2>Invoice</h2><p>The invoice this payment is for.</p></div>
        <dl class="ro-grid">
          <div><dt>Invoice no.</dt><dd>{{ $l->invoice_no }}</dd></div>
          <div><dt>Client</dt><dd>{{ $l->client_name ?: '–' }}</dd></div>
          <div><dt>Total (RM)</dt><dd>{{ number_format((float) $l->net_amount, 2) }}</dd></div>
          <div><dt>Balance (RM)</dt><dd><strong>{{ number_format($balance, 2) }}</strong></dd></div>
        </dl>
      </section>
      <section class="doc-sec">
        <div><h2>Payment</h2><p>Date the money came in, how much, and the bank or cheque reference.</p></div>
        <div class="ro-grid form-grid">
          <label class="field"><span><i class="req">*</i> Payment date</span><input type="date" name="payment_date" value="{{ old('payment_date', today()->format('Y-m-d')) }}" required>@error('payment_date')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field"><span><i class="req">*</i> Amount (RM)</span><input type="number" step="0.01" min="0.01" max="{{ $balance }}" name="amount" value="{{ old('amount', number_format($balance, 2, '.', '')) }}" required>@error('amount')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field">Reference no.<input name="reference" value="{{ old('reference') }}" maxlength="255" autocomplete="off" placeholder="e.g. bank transfer or cheque no.">@error('reference')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field">Remarks<input name="remarks" value="{{ old('remarks') }}" maxlength="2000" autocomplete="off" placeholder="Optional"></label>
        </div>
      </section>
      <div class="form-actions plain doc-actions">
        <a class="btn ghost" href="{{ $view }}">Cancel</a>
        <button class="btn" type="submit">Save payment</button>
      </div>
    </form>
  </div>
@endsection
