@extends('layouts.app', ['title' => 'Credit note'])
@php
  use App\Models\RentalJob;
  $job = $l->job;
  $canEdit = Gate::allows('module', ['accounts', 'edit']);
  $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '–';
  $money = fn ($v) => number_format((float) $v, 2);
  $isLine = (bool) $l->credit_for_id;
  $issued = $isLine ? (bool) $l->cn_no : (bool) $l->cn_issued;
  $amount = $l->cn_amount !== null ? (float) $l->cn_amount : abs((float) $l->amount_to_invoice);
  $invAmount = $invoice ? (float) ($invoice->invoiced_amount ?? $invoice->amount_to_invoice) : null;
  $reason = $isLine ? ($l->cn_remarks ?: $l->remarks) : $l->cn_remarks;
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="View Credit Note" :back="route('credit-notes')" :trail="[['Credit Notes', route('credit-notes')]]" :tag="$issued ? ['Issued', 'green'] : ['To issue', 'orange']">
      @if ($canEdit)
        @if ($isLine && ! $issued)
          <form method="post" action="{{ route('accounts.destroy', $l->id) }}" class="inline" onsubmit="return confirm('No credit note needed? This credit note is removed.')">@csrf @method('DELETE')<button class="btn danger small" type="submit">No CN needed</button></form>
        @elseif (! $isLine && $issued)
          <form method="post" action="{{ route('accounts.clear', [$l->id, 'cn']) }}" class="inline" onsubmit="return confirm('Clear this credit note from invoice {{ $l->invoice_no }}?')">@csrf<button class="btn danger small" type="submit">Clear CN</button></form>
        @endif
        <a class="btn {{ $issued ? 'ghost' : '' }} small" href="{{ route('credit-notes.edit', $l->id) }}"><x-icon name="pencil" :size="16" color="currentColor" />{{ $issued ? 'Edit' : 'Issue CN' }}</a>
      @endif
    </x-acc-head>
    <x-flash />
    @if ($l->flag_note && $l->needsAttention())
      <div class="notice flag-banner flag-row">
        <span><strong>Check this credit note.</strong> {{ $l->flag_note }}</span>
        @if ($canEdit)<form method="post" action="{{ route('accounts.ack', $l->id) }}" class="inline">@csrf<button class="btn small" type="submit">Acknowledge</button></form>@endif
      </div>
    @endif

    <div class="acc-card doc">
      <section class="doc-sec">
        <div><h2>Client & Job</h2><p>Who is credited, and for which rental job.</p></div>
        <dl class="ro-grid">
          <div><dt>Client</dt><dd>@if ($job?->client_id)<a href="{{ route('clients.show', $job->client_id) }}">{{ $l->client_name ?: $job->client?->name }}</a>@else{{ $l->client_name ?: '–' }}@endif</dd></div>
          <div><dt>Rental job</dt><dd>@if ($job)<a href="{{ route('rental.show', $job) }}">{{ $job->number() }}</a> · {{ RentalJob::day($job->start_date) }} – {{ $job->end_date ? RentalJob::day($job->end_date) : '–' }}@else – @endif</dd></div>
          <div><dt>Machine</dt><dd>{{ $l->machine_unit_id ?: '–' }}@if ($job?->machine) · {{ $job->machine->model }}@endif</dd></div>
          <div><dt>For invoice</dt><dd>@if ($invoice)<a href="{{ route('accounts.show', $invoice->id) }}">{{ $invoice->invoice_no ?: '#'.$invoice->id }}</a> · {{ $d($invoice->invoice_date) }}@else – @endif</dd></div>
        </dl>
      </section>
      <section class="doc-sec">
        <div><h2>Credit Note Info</h2><p>{{ $isLine ? 'Made by the app when the end date was brought forward.' : 'Credit note issued against the invoice.' }}</p></div>
        <dl class="ro-grid">
          <div><dt>CN no.</dt><dd>{{ $l->cn_no ?: 'Not issued yet' }}</dd></div>
          <div><dt>CN date</dt><dd>{{ $d($l->cn_date) }}</dd></div>
          @if ($isLine)<div><dt>Days not used</dt><dd>{{ $d($l->period_start) }} – {{ $d($l->period_end) }}</dd></div>@endif
          <div><dt>Recorded by</dt><dd>{{ $l->updated_by ?: '–' }}</dd></div>
          <div class="span-2"><dt>Reason</dt><dd>{{ $reason ?: '–' }}</dd></div>
        </dl>
      </section>
      <section class="doc-sec wide-sec">
        <h2>Amounts</h2>
        <table class="totals">
          @if ($invAmount !== null)<tr><th>Invoice {{ $invoice->invoice_no }}</th><td>RM</td><td>{{ $money($invAmount) }}</td></tr>@endif
          <tr class="total"><th>Credit note</th><td>RM</td><td>{{ $money($amount) }}</td></tr>
          @if ($invAmount !== null)<tr><th>Invoice after credit</th><td>RM</td><td>{{ $money($invAmount - ($issued ? $amount : 0)) }}</td></tr>@endif
        </table>
      </section>
    </div>
  </div>
@endsection
