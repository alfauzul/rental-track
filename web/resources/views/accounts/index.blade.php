@extends('layouts.app', ['title' => 'Invoices'])
@php use App\Models\InvoiceLine; @endphp

@section('content')
  @php
    $due = $counts['to_be_invoiced'] ?? null;
    $over = $counts['payment_overdue'] ?? null;
  @endphp
  <x-page-header title="Invoices" :sub="($due->n ?? 0).' to invoice · '.($over->n ?? 0).' payment overdue'">
    <a href="#report" class="btn white small" onclick="document.getElementById('report').showModal(); return false;">Monthly report</a>
  </x-page-header>
  <dialog id="report" class="sheet">
    <form method="get" action="{{ route('accounts.report') }}" class="form">
      <h2>Monthly report</h2>
      <p class="muted" style="margin:0">Every billing line due in the month, as an Excel file (same columns as the Glide report).</p>
      <label class="field">Month<input type="month" name="month" value="{{ today()->subMonthNoOverflow()->format('Y-m') }}" max="{{ today()->format('Y-m') }}" required></label>
      <div class="form-actions plain">
        <button class="btn ghost" type="button" onclick="this.closest('dialog').close()">Cancel</button>
        <button class="btn" type="submit" onclick="setTimeout(() => this.closest('dialog').close(), 300)">Download</button>
      </div>
    </form>
  </dialog>
  <div class="section lift">
    <form class="search card-search" action="{{ route('accounts') }}" role="search">
      <input type="hidden" name="tab" value="{{ $tab }}">
      @if ($tab === 'credit_notes')<input type="hidden" name="cn" value="{{ $cn }}">@endif
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" value="{{ $q }}" aria-label="Search invoices" placeholder="Unit, client, invoice or CN no.">
    </form>
    @if ($flagCount && ! $flagged)
      <a class="notice flag-banner" href="{{ route('accounts', ['flagged' => 1]) }}"><strong>{{ $flagCount }} {{ Str::plural('invoice', $flagCount) }} to check</strong> after a machine swap. Tap to see {{ $flagCount === 1 ? 'it' : 'them' }} ›</a>
    @endif
    <nav class="seg-tabs" aria-label="Invoice lists">
      @if ($flagged)<a href="{{ route('accounts', ['flagged' => 1]) }}" class="on flag-tab">To check <b>{{ $flagCount }}</b></a>@endif
      @foreach (InvoiceLine::STAGES as $key => $label)
        <a href="{{ route('accounts', ['tab' => $key, 'q' => $q ?: null]) }}" @class(['on' => ! $flagged && $tab === $key])>{{ $label }}@isset($counts[$key]) <b>{{ $counts[$key]->n }}</b>@endisset</a>
      @endforeach
      <a href="{{ route('accounts', ['tab' => 'credit_notes', 'q' => $q ?: null]) }}" @class(['on' => ! $flagged && $tab === 'credit_notes'])>Credit notes @if ($cnCounts['to_issue']->n)<b>{{ $cnCounts['to_issue']->n }}</b>@endif</a>
    </nav>
    <x-flash />
    @if (! $flagged && isset($counts[$tab]))
      <p class="muted" style="margin:0">Total RM {{ number_format((float) $counts[$tab]->total, 2) }}</p>
    @endif
    @if (! $flagged && $tab === 'credit_notes')
      <nav class="chip-tabs" aria-label="Credit note lists">
        @foreach (InvoiceLine::CN_LISTS as $key => $label)
          <a href="{{ route('accounts', ['tab' => 'credit_notes', 'cn' => $key, 'q' => $q ?: null]) }}" @class(['chip', 'on' => $cn === $key])>{{ $label }} · {{ $cnCounts[$key]->n }}</a>
        @endforeach
      </nav>
      <p class="muted" style="margin:0">Total RM {{ number_format((float) $cnCounts[$cn]->total, 2) }}</p>
    @endif
    <div class="table-wrap">
      <table class="jobs">
        @if (! $flagged && $tab === 'credit_notes')
        <thead>
          <tr><th>Unit</th><th>Client</th><th class="wide">CN no.</th><th class="wide">{{ $cn === 'issued' ? 'CN date' : 'Since' }}</th><th class="wide">For invoice</th><th class="num">CN (RM)</th><th class="wide">Job</th></tr>
        </thead>
        <tbody>
          @forelse ($lines as $l)
            @php
              $since = $l->cn_date ?? $l->due_date;
              $late = $cn === 'to_issue' && $since && $since->lt(today()->subDays(7));
              $invNo = $l->credit_for_id ? \App\Models\InvoiceLine::whereKey($l->credit_for_id)->value('invoice_no') : $l->invoice_no;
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
        @else
        <thead>
          <tr><th>Unit</th><th>Client</th><th class="wide">Period</th><th class="wide">Invoice no.</th><th class="num">Amount (RM)</th><th class="wide">Job</th></tr>
        </thead>
        <tbody>
          @forelse ($lines as $l)
            @php
              $stage = $l->stage;
              $late = $stage === 'to_be_invoiced' && $l->due_date->lt(today());
              $when = match ($stage) {
                'to_be_invoiced' => $l->due_date->isToday() ? 'Due today' : 'Due '.\App\Models\RentalJob::day($l->due_date),
                'payment_received' => 'Paid '.($l->payment_date ? \App\Models\RentalJob::day($l->payment_date) : ''),
                default => $l->payment_due_date ? 'Pay by '.\App\Models\RentalJob::day($l->payment_due_date) : 'No payment term',
              };
            @endphp
            <tr data-href="{{ route('accounts.show', $l->id) }}" @class(['due' => $late || $stage === 'payment_overdue', 'flagged' => $l->needsAttention()])>
              <td class="nowrap"><a href="{{ route('accounts.show', $l->id) }}"><strong>{{ $l->machine_unit_id ?: '–' }}</strong></a></td>
              <td class="client">{{ $l->client_name ?: '–' }}
                <span class="narrow-chips">
                  <span @class(['chip', 'orange' => $late || $stage === 'payment_overdue', 'green' => $stage === 'payment_received'])>{{ $when }}</span>
                  @if ($l->credit_for_id)<span class="chip">Credit note {{ $l->cn_issued ? $l->cn_no : 'to issue' }}</span>@endif
                  @if ($l->needsAttention())<span class="chip red">{{ str_contains((string) $l->flag_note, 'swapped') ? 'Machine swapped' : 'End date changed' }} · check</span>@endif
                  @if (! $l->invoiced && $l->invoice_no)<span class="chip">Not issued · {{ $l->invoice_no }}</span>@endif
                  @if ($l->cn_issued)<span class="chip grey">CN RM {{ number_format((float) $l->cn_amount, 2) }}</span>@endif
                </span>
              </td>
              <td class="wide nowrap">{{ $l->period_start?->format('j M') }}@if ($l->period_end) – {{ \App\Models\RentalJob::day($l->period_end) }}@endif</td>
              <td class="wide nowrap">{{ $l->invoice_no ?: '–' }}</td>
              <td class="num nowrap"><strong>{{ number_format($l->amount(), 2) }}</strong></td>
              <td class="wide muted nowrap">{{ $l->job ? $l->job->number() : '–' }}</td>
            </tr>
          @empty
            <tr><td colspan="6" class="muted empty">Nothing here{{ $q ? ' for "'.$q.'"' : '' }}.</td></tr>
          @endforelse
        </tbody>
        @endif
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
