@extends('layouts.app', ['title' => $b->exists ? 'Edit backcharge' : 'New backcharge'])
@php
  $back = $b->exists ? route('back-charges.show', $b) : ($job && Gate::allows('module', 'rental') ? route('rental.show', $job) : route('back-charges'));
  $issued = old('issued', $b->issued ? '1' : '0');
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head :title="$b->exists ? 'Edit Backcharge' : 'New Backcharge'" :back="$back" :trail="[['Backcharge', route('back-charges')]]" desc="A charge to the client on top of the rental, e.g. repairs, fuel or an extra trip." />
    <x-flash />
    <form method="post" action="{{ $b->exists ? route('back-charges.update', $b) : route('back-charges.store') }}" class="acc-card doc" novalidate>
      @csrf
      @if ($b->exists) @method('PUT') @endif
      <section class="doc-sec">
        <div><h2>Client & Job</h2><p>The client and machine come from the rental job.</p></div>
        <div class="ro-grid form-grid"><div class="span-2">
          @if ($b->exists)
            <div class="ro-one"><span class="lbl">Rental job</span><div class="ro-val">@if ($job)<a @href('rental.show', $job)>{{ $job->number() }}</a> · {{ $job->client?->name }} · {{ $job->machine?->unit_id }}@else – @endif</div></div>
          @else
            <x-job-picker :job="$job" :jobs="$jobs" />
          @endif
        </div></div>
      </section>
      <section class="doc-sec">
        <div><h2>Backcharge</h2><p>What is charged and why.</p></div>
        @if ($b->exists && ! \App\Support\Money::can())
          <p class="muted" style="margin:0">The amount and remarks can only be seen and changed with Accounts access.</p>
        @else
        <div class="ro-grid form-grid">
          <label class="field"><span><i class="req">*</i> Amount (RM)</span><input type="number" step="0.01" min="0" name="amount" value="{{ old('amount', $b->amount) }}" required>@error('amount')<small class="err">{{ $message }}</small>@enderror</label>
          <div></div>
          <label class="field span-2"><span><i class="req">*</i> Remarks</span><textarea name="sales_remarks" rows="4" maxlength="4000" required placeholder="e.g. Fuel pump repair RM 2,206; diesel 38 L x RM 2.15">{{ old('sales_remarks', $b->sales_remarks) }}</textarea>@error('sales_remarks')<small class="err">{{ $message }}</small>@enderror</label>
        </div>
        @endif
      </section>
      <section class="doc-sec">
        <div><h2>Invoice</h2><p>Accounts fill this in when the backcharge is invoiced.</p></div>
        <div class="ro-grid form-grid">
          <div class="field span-2">Invoiced?
            <div class="seg yes-no" role="radiogroup" aria-label="Invoiced?">
              <label><input type="radio" name="issued" value="1" @checked($issued === '1')><span>Yes</span></label>
              <label><input type="radio" name="issued" value="0" @checked($issued === '0')><span>No, not yet</span></label>
            </div>
          </div>
          <label class="field">Invoice no.<input name="invoice_no" value="{{ old('invoice_no', $b->invoice_no) }}" autocomplete="off" placeholder="e.g. TIV1226/050">@error('invoice_no')<small class="err">{{ $message }}</small>@enderror</label>
          <label class="field">Invoice date<input type="date" name="invoice_date" value="{{ old('invoice_date', $b->invoice_date?->format('Y-m-d')) }}">@error('invoice_date')<small class="err">{{ $message }}</small>@enderror</label>
        </div>
      </section>
      <div class="form-actions plain doc-actions">
        <a class="btn ghost" href="{{ $back }}">Cancel</a>
        <button class="btn" type="submit">{{ $b->exists ? 'Save backcharge' : 'Add backcharge' }}</button>
      </div>
    </form>
  </div>
@endsection
