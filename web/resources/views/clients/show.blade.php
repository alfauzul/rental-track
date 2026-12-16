@extends('layouts.app', ['title' => $client->name])

@section('content')
  <x-page-header :title="$client->name" :sub="($stats->n ?? 0).' rental jobs'.(($stats->first_start ?? null) ? ' since '.\Carbon\Carbon::parse($stats->first_start)->format('M Y') : '')" :back="url()->previous() !== url()->current() ? url()->previous() : route('rental')" />
  <div class="section lift">
    <div class="stat-row">
      <div class="panel stat"><small>On rent now</small><strong>{{ (int) ($stats->on_rent ?? 0) }}</strong></div>
      <div class="panel stat"><small>Jobs in total</small><strong>{{ $stats->n ?? 0 }}</strong></div>
      @if ($billed)
        <div class="panel stat"><small>Invoiced (net)</small><strong>RM {{ number_format((float) $billed->total, 2) }}</strong></div>
        <div class="panel stat"><small>Not paid yet</small><strong>RM {{ number_format((float) $billed->unpaid, 2) }}</strong></div>
      @endif
    </div>
    @if ($client->payment_term_days || $client->sales_pic)
      <p class="muted" style="margin:0">@if ($client->sales_pic)Sales PIC: {{ $client->sales_pic }}@endif @if ($client->payment_term_days) · Payment term {{ $client->payment_term_days }} days @endif</p>
    @endif
    @include('rental._table', ['jobs' => $jobs, 'showEnded' => true, 'empty' => 'No rental jobs with this client yet.'])
    @if ($jobs->hasPages())
      <nav class="pager">
        @if ($jobs->previousPageUrl())<a class="btn ghost" href="{{ $jobs->previousPageUrl() }}">‹ Previous</a>@endif
        <span class="muted">Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span>
        @if ($jobs->nextPageUrl())<a class="btn ghost" href="{{ $jobs->nextPageUrl() }}">Next ›</a>@endif
      </nav>
    @endif
  </div>
@endsection
