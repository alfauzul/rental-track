@extends('layouts.app', ['title' => 'New invoice'])

@section('content')
  @php $back = $job && Gate::allows('module', 'rental') ? route('rental.show', $job) : route('accounts'); @endphp
  <div class="acc-page">
    <x-acc-head title="New Invoice" :back="$back" :trail="[['Invoices', route('accounts')]]" desc="A manually added invoice, e.g. an extra charge or a period the billing rules do not cover." />
    <x-flash />
    <form method="post" action="{{ route('accounts.store') }}" class="acc-card doc" novalidate>
      @csrf
      <section class="doc-sec">
        <div><h2>Client & Job</h2><p>The client and machine come from the rental job.</p></div>
        <div class="ro-grid form-grid"><div class="span-2"><x-job-picker :job="$job" :jobs="$jobs" /></div></div>
      </section>
      <section class="doc-sec">
        <div><h2>Invoice</h2><p>It goes to To invoice. Record the invoice no. when it is issued.</p></div>
        <div class="ro-grid form-grid">
          <label class="field"><span><i class="req">*</i> Due to invoice</span><input type="date" name="due_date" value="{{ old('due_date', today()->format('Y-m-d')) }}" required>@error('due_date')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field"><span><i class="req">*</i> Amount (RM)</span><input type="number" step="0.01" min="0.01" name="amount" value="{{ old('amount') }}" required>@error('amount')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field">Period from<input type="date" name="period_start" value="{{ old('period_start') }}"></label>
          <label class="field">Period to<input type="date" name="period_end" value="{{ old('period_end') }}">@error('period_end')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field">Payment term (days)<input type="number" min="0" max="365" name="payment_term_days" value="{{ old('payment_term_days', $job?->payment_term_days ?? $job?->client?->payment_term_days ?? 30) }}"></label>
          <div></div>
          <label class="field span-2"><span><i class="req">*</i> Description / remarks</span><textarea name="remarks" rows="2" maxlength="2000" required placeholder="e.g. Transport charge for extra delivery on 20/12/2026">{{ old('remarks') }}</textarea>@error('remarks')<small class="err">{{ $message }}</small>@enderror</label>
        </div>
      </section>
      <div class="form-actions plain doc-actions">
        <a class="btn ghost" href="{{ $back }}">Cancel</a>
        <button class="btn" type="submit">Add invoice</button>
      </div>
    </form>
  </div>
@endsection
