@extends('layouts.app', ['title' => $job->number()])
@php $money = \App\Support\Money::can(); @endphp

{{-- A deleted job (update-149): only to read, and for an admin to restore. Records kept in Accounts and Service link here. --}}
@section('content')
  <x-page-header :title="$job->machine->unit_id ?? 'Rental job'" :sub="$job->number()" :back="route('rental')" />
  <div class="section lift">
    <x-flash />
    <div class="notice error flash-row">
      <span>This job was deleted on {{ $job->deleted_at->format('j M Y, g:i a') }}{{ $job->deleted_by ? ' by '.$job->deleted_by : '' }}.</span>
      @if ($canRestore)<form method="post" action="{{ route('rental.restore', $job) }}" class="inline" onsubmit="return confirm('Restore this job, with the records that were deleted with it?')">@csrf<button class="btn small" type="submit">Restore</button></form>@endif
    </div>
    <div class="panel">
      <h2>Job</h2>
      <dl class="facts">
        <dt>Client</dt><dd>{{ $job->client->name ?? '–' }}</dd>
        <dt>Machine</dt><dd>{{ $job->machine?->label() ?? '–' }}</dd>
        <dt>Rental period</dt><dd>{{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }}</dd>
        @if ($money)<dt>Rate</dt><dd>{{ $job->rateText() }}</dd>@endif
        <dt>Site</dt><dd>{{ $job->site_name ?? '–' }}</dd>
        <dt>Sales PIC</dt><dd>{{ $job->sales_pic ?? '–' }}</dd>
      </dl>
    </div>
    @if ($gone->isNotEmpty())
      <div class="panel">
        <h2>Deleted with it</h2>
        <ul style="margin:8px 0 0;padding-left:20px">@foreach ($gone as $title)<li>{{ $title }}</li>@endforeach</ul>
      </div>
    @endif
    @if ($left->isNotEmpty())
      <div class="panel">
        <h2>Still in the app</h2>
        @foreach ($left as $r)
          <a class="row" href="{{ $r->url }}">
            <div><strong>{{ $r->title }}</strong><small>{{ $r->detail }}</small></div>
            <div class="right">@if ($money && $r->amount !== null)<strong>RM {{ number_format($r->amount, 2) }}</strong>@endif <span class="chip {{ $r->chip[1] }}">{{ $r->chip[0] }}</span></div>
          </a>
        @endforeach
      </div>
    @endif
  </div>
@endsection
