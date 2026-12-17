@extends('layouts.app', ['title' => 'Credit notes'])
@php use App\Models\InvoiceLine; @endphp

@section('content')
  <x-page-header title="Credit notes" :sub="$counts['to_issue']->n.' to issue · '.$counts['issued']->n.' issued'" />
  <div class="section lift">
    <form class="search card-search" action="{{ route('credit-notes') }}" role="search">
      <input type="hidden" name="cn" value="{{ $cn }}">
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" value="{{ $q }}" aria-label="Search credit notes" placeholder="Unit, client, invoice or CN no.">
    </form>
    <nav class="seg-tabs" aria-label="Credit note lists">
      @foreach (InvoiceLine::CN_LISTS as $key => $label)
        <a href="{{ route('credit-notes', ['cn' => $key, 'q' => $q ?: null]) }}" @class(['on' => $cn === $key])>{{ $label }} <b>{{ $counts[$key]->n }}</b></a>
      @endforeach
    </nav>
    <x-flash />
    <p class="muted" style="margin:0">Total RM {{ number_format((float) $counts[$cn]->total, 2) }}</p>
    <div class="table-wrap">
      <table class="jobs">
        <thead>
          <tr><th>Unit</th><th>Client</th><th class="wide">CN no.</th><th class="wide">{{ $cn === 'issued' ? 'CN date' : 'Since' }}</th><th class="wide">For invoice</th><th class="num">CN (RM)</th><th class="wide">Job</th></tr>
        </thead>
        <tbody>
          @forelse ($lines as $l)
            @php
              $since = $l->cn_date ?? $l->due_date;
              $late = $cn === 'to_issue' && $since && $since->lt(today()->subDays(7));
              $invNo = $l->credit_for_id ? ($creditedNos[$l->credit_for_id] ?? null) : $l->invoice_no;
            @endphp
            <tr data-href="{{ route('accounts.show', $l->id) }}" @class(['due' => $late, 'flagged' => $l->needsAttention()])>
              <td class="nowrap"><a href="{{ route('accounts.show', $l->id) }}"><strong>{{ $l->machine_unit_id ?: '–' }}</strong></a></td>
              <td class="client">{{ $l->client_name ?: '–' }}
                <span class="narrow-chips">
                  <span @class(['chip', 'green' => $cn === 'issued', 'orange' => $late])>{{ $l->cn_no ?: 'CN to issue' }}@if ($since) · {{ \App\Models\RentalJob::day($since) }}@endif</span>
                  @if ($invNo)<span class="chip grey">{{ $invNo }}</span>@endif
                  @if ($l->credit_for_id)<span class="chip">Early end</span>@endif
                </span>
              </td>
              <td class="wide nowrap">{{ $l->cn_no ?: 'To issue' }}@if ($l->credit_for_id) <span class="chip">Early end</span>@endif</td>
              <td class="wide nowrap">{{ $since ? \App\Models\RentalJob::day($since) : '–' }}</td>
              <td class="wide nowrap">{{ $invNo ?: '–' }}</td>
              <td class="num nowrap"><strong>{{ number_format($l->cnAmount(), 2) }}</strong></td>
              <td class="wide muted nowrap">{{ $l->job ? $l->job->number() : '–' }}</td>
            </tr>
          @empty
            <tr><td colspan="7" class="muted empty">No credit notes {{ $cn === 'issued' ? 'issued' : 'to issue' }}{{ $q ? ' for "'.$q.'"' : '' }}.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <script>
      document.addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-href]');
        if (row && !e.target.closest('a, button')) window.location = row.dataset.href;
      });
    </script>
    @if ($lines->hasPages())
      <nav class="pager">
        @if ($lines->previousPageUrl())<a class="btn ghost" href="{{ $lines->previousPageUrl() }}">‹ Previous</a>@endif
        <span class="muted">Page {{ $lines->currentPage() }} of {{ $lines->lastPage() }}</span>
        @if ($lines->nextPageUrl())<a class="btn ghost" href="{{ $lines->nextPageUrl() }}">Next ›</a>@endif
      </nav>
    @endif
  </div>
@endsection
