@extends('layouts.app', ['title' => 'Backcharge'])
@php
  use App\Models\RentalJob;
  $job = $b->job;
  $money = \App\Support\Money::can(); // amount, and the remarks that list it: Accounts access only (update-105)
  $canEdit = Gate::allows('module', ['back_charge', 'edit']);
  $d = fn ($v) => $v ? \Carbon\Carbon::parse($v)->format('d/m/Y') : '–';
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="View Backcharge" :back="route('back-charges')" :trail="[['Backcharge', route('back-charges')]]" :tag="$b->issued ? ['Invoiced', 'green'] : ['To issue', 'orange']">
      @if ($canEdit)
        @unless ($b->issued)
          <form method="post" action="{{ route('back-charges.destroy', $b) }}" class="inline" onsubmit="return confirm('Delete this backcharge?')">@csrf @method('DELETE')<button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Delete</button></form>
        @endunless
        <a class="btn {{ $b->issued ? 'ghost' : '' }} small" href="{{ route('back-charges.edit', $b) }}"><x-icon name="pencil" :size="16" color="currentColor" />{{ $b->issued ? 'Edit' : 'Edit / record invoice' }}</a>
      @endif
    </x-acc-head>
    <x-flash />
    <div class="acc-card doc">
      <section class="doc-sec">
        <div><h2>Client & Job</h2><p>Who is charged, and for which rental job.</p></div>
        <dl class="ro-grid">
          <div><dt>Client</dt><dd>@if ($job?->client_id)<a href="{{ route('clients.show', $job->client_id) }}">{{ $job->client?->name ?: $b->client_name }}</a>@else{{ $b->client_name ?: '–' }}@endif</dd></div>
          <div><dt>Rental job</dt><dd>@if ($job)<a href="{{ route('rental.show', $job) }}">{{ $job->number() }}</a> · {{ RentalJob::day($job->start_date) }} – {{ $job->end_date ? RentalJob::day($job->end_date) : '–' }}@else – @endif</dd></div>
          <div><dt>Machine</dt><dd>{{ $job?->machine?->unit_id ?: ($b->machine_unit_id ?: '–') }}@if ($job?->machine) · {{ $job->machine->model }}@endif</dd></div>
          <div><dt>Sales PIC</dt><dd>{{ $job?->sales_pic ?: '–' }}</dd></div>
        </dl>
      </section>
      <section class="doc-sec">
        <div><h2>Backcharge Info</h2><p>What is charged, and its invoice.</p></div>
        <dl class="ro-grid">
          @if ($money)<div><dt>Amount (RM)</dt><dd><strong>{{ $b->amount !== null ? number_format((float) $b->amount, 2) : '–' }}</strong></dd></div>@endif
          <div><dt>Status</dt><dd>{{ $b->issued ? 'Invoiced' : 'To issue' }}</dd></div>
          @if ($money)<div class="span-2"><dt>Remarks</dt><dd style="white-space:pre-line">{{ $b->sales_remarks ?: '–' }}</dd></div>@endif
          <div><dt>Invoice no.</dt><dd>{{ $b->invoice_no ?: '–' }}</dd></div>
          <div><dt>Invoice date</dt><dd>{{ $d($b->invoice_date) }}</dd></div>
          <div><dt>Invoiced by</dt><dd>{{ $b->issued_by ?: '–' }}</dd></div>
          <div><dt>Added</dt><dd>{{ $b->glide_row_id ? 'From Glide' : ($b->created_by ?: '–') }} · {{ $d($b->created_at) }}</dd></div>
        </dl>
      </section>
    </div>
  </div>
@endsection
