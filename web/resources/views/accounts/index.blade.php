@extends('layouts.app', ['title' => 'Invoices'])
@php use App\Models\InvoiceLine; @endphp

@section('content')
  @php
    $due = $counts['to_be_invoiced'] ?? null;
    $over = $counts['payment_overdue'] ?? null;
  @endphp
  <x-page-header title="Invoices" :sub="($due->n ?? 0).' to invoice · '.($over->n ?? 0).' payment overdue'" />
  <div class="section lift">
    <form class="search card-search" action="{{ route('accounts') }}" role="search">
      <input type="hidden" name="tab" value="{{ $tab }}">
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" value="{{ $q }}" aria-label="Search invoices" placeholder="Unit, client, invoice or CN no.">
    </form>
    <nav class="seg-tabs" aria-label="Invoice lists">
      @foreach (InvoiceLine::STAGES as $key => $label)
        <a href="{{ route('accounts', ['tab' => $key, 'q' => $q ?: null]) }}" @class(['on' => $tab === $key])>{{ $label }}@isset($counts[$key]) <b>{{ $counts[$key]->n }}</b>@endisset</a>
      @endforeach
    </nav>
    <x-flash />
    @isset($counts[$tab])
      <p class="muted" style="margin:0">Total RM {{ number_format((float) $counts[$tab]->total, 2) }}</p>
    @endisset
    <div class="job-list">
      @forelse ($lines as $l)
        @php
          $late = $tab === 'to_be_invoiced' && $l->due_date->lt(today());
          $when = match ($tab) {
            'to_be_invoiced' => $l->due_date->isToday() ? 'Due today' : 'Due '.\App\Models\RentalJob::day($l->due_date),
            'payment_received' => 'Paid '.($l->payment_date ? \App\Models\RentalJob::day($l->payment_date) : ''),
            default => $l->payment_due_date ? 'Pay by '.\App\Models\RentalJob::day($l->payment_due_date) : 'No payment term',
          };
        @endphp
        <a href="{{ route('accounts.show', $l->id) }}" @class(['job-card', 'card', 'due' => $late || $tab === 'payment_overdue'])>
          <div class="job-top">
            <strong>{{ $l->machine_unit_id ?: '–' }}</strong>
            <span class="muted">{{ $l->invoice_no ?: ($l->job ? $l->job->number() : '') }}</span>
          </div>
          <div class="job-client">{{ $l->client_name ?: '–' }}</div>
          <div class="job-meta">
            <span>{{ $l->period_start?->format('j M') }}@if ($l->period_end) – {{ $l->period_end->format('j M Y') }}@endif</span>
            <strong>RM {{ number_format($l->amount(), 2) }}</strong>
          </div>
          <div class="chips">
            <span @class(['chip', 'orange' => $late || $tab === 'payment_overdue', 'green' => $tab === 'payment_received'])>{{ $when }}</span>
            @if ($l->cn_issued)<span class="chip grey">CN RM {{ number_format((float) $l->cn_amount, 2) }}</span>@endif
          </div>
        </a>
      @empty
        <p class="muted empty">Nothing here{{ $q ? ' for "'.$q.'"' : '' }}.</p>
      @endforelse
    </div>
    @if ($lines->hasPages())
      <nav class="pager">
        @if ($lines->previousPageUrl())<a class="btn ghost" href="{{ $lines->previousPageUrl() }}">‹ Previous</a>@endif
        <span class="muted">Page {{ $lines->currentPage() }} of {{ $lines->lastPage() }}</span>
        @if ($lines->nextPageUrl())<a class="btn ghost" href="{{ $lines->nextPageUrl() }}">Next ›</a>@endif
      </nav>
    @endif
  </div>
@endsection
