@extends('layouts.app', ['title' => 'Invoices'])
@php
  use App\Models\InvoiceLine;
  use App\Http\Controllers\AccountsController;
  $day = fn ($d) => $d?->format('d/m/Y') ?? '–';
  $keep = ['q' => $f['q'] ?: null, 'client' => $f['client'] ?: null, 'from' => $f['from'], 'to' => $f['to'], 'per' => $f['per'] !== 30 ? $f['per'] : null, 'sort' => request('sort'), 'dir' => request('dir'),
    'jobs' => $kind, 'job' => $job?->id];
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="Invoices" desc="Rental billing to your clients.">
      {{-- Non-MMHE / MMHE / All (zul 23 and 27 Dec, update-104). Switching keeps the tab and filters, but leaves a single job's view. --}}
      <nav class="view-toggle kind-toggle" aria-label="Jobs shown">
        @foreach (AccountsController::JOB_KINDS as $key => $label)
          <a href="{{ route('accounts', array_filter(['jobs' => $key, 'job' => null, 'tab' => $flagged ? null : $tab, 'flagged' => $flagged ? 1 : null] + $keep, fn ($v) => $v !== null && $v !== '')) }}" @class(['on' => $kind === $key]) @if ($kind === $key) aria-current="true" @endif>{{ $label }}</a>
        @endforeach
      </nav>
      @can('module', ['accounts', 'edit'])<a href="{{ route('accounts.create') }}" class="btn small"><x-icon name="add" :size="16" color="#fff" />New</a>@endcan
      <a href="#report" class="btn ghost small" onclick="document.getElementById('report').showModal(); return false;"><x-icon name="down" :size="16" color="currentColor" />Monthly report</a>
    </x-acc-head>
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
    <x-flash />
    @if ($job)
      <p class="notice flash-row"><span>Showing only the invoices of <a class="link-inline" @href('rental.show', $job)>{{ $job->number() }}</a>: {{ $job->machine->unit_id ?? '–' }}, {{ $job->client->name ?? '–' }}{{ $job->mmhe && $job->mmhe_project ? ' – '.$job->mmhe_project : '' }}.</span>
        <a class="btn ghost small" href="{{ route('accounts', array_filter(['jobs' => $keep['jobs']])) }}">Show all</a></p>
    @endif
    @if ($flagCount && ! $flagged && ! $job)
      <a class="notice flag-banner" href="{{ route('accounts', ['flagged' => 1, 'jobs' => 'all']) }}"><strong>{{ $flagCount }} {{ Str::plural('invoice', $flagCount) }} to check</strong> after a machine swap, an end date change or a deleted rental job. Click to see {{ $flagCount === 1 ? 'it' : 'them' }} ›</a>
    @endif

    <div class="acc-card">
      <x-acc-tabs route="accounts" :tabs="AccountsController::INVOICE_TABS" :current="$flagged ? null : $tab" :counts="$counts" :keep="$keep">
        @if ($flagged)<a href="{{ route('accounts', array_filter(['flagged' => 1, 'jobs' => $keep['jobs']])) }}" class="on flag-tab">To check <b>{{ $flagCount }}</b></a>@endif
      </x-acc-tabs>
      <x-acc-filters route="accounts" :f="$f" :clients="$clients" :keep="['tab' => $tab, 'flagged' => $flagged ? 1 : null, 'jobs' => $keep['jobs'], 'job' => $job?->id]" />
      <x-acc-pager :page="$lines" :total="! $flagged && isset($counts[$tab]) ? $counts[$tab]->total : null" />
      <div class="table-wrap flat">
        <table class="jobs ledger">
          <thead>
            <tr><x-sort-th key="no" label="No." /><x-sort-th key="date" label="Date" class="wide" /><x-sort-th key="client" label="Client" /><x-sort-th key="machine" label="Machine" class="wide" /><x-sort-th key="amount" label="Amount (RM)" class="num" /><x-sort-th key="balance" label="Balance (RM)" class="num wide" /><x-sort-th key="status" label="Status" class="wide" /><th class="wide act">Action</th></tr>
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
                $st = match (true) {
                  $stage === 'payment_received' => ['Paid', 'green'],
                  $stage === 'payment_overdue' => ['Overdue', 'red'],
                  $stage === 'pending_payment' => ['Awaiting payment', 'orange'],
                  $late => ['To invoice', 'orange'],
                  default => ['To invoice', 'blue'],
                };
              @endphp
              <tr data-href="{{ route('accounts.show', $l->id) }}" @class(['due' => $late || $stage === 'payment_overdue', 'flagged' => $l->needsAttention(), 'picked' => $job])>
                <td class="nowrap"><a href="{{ route('accounts.show', $l->id) }}">{{ $l->invoice_no ?: '—' }}</a>@if (! $l->invoiced && $l->invoice_no)<small>not issued</small>@endif</td>
                <td class="wide nowrap">{{ $day($l->invoiced ? ($l->invoice_date ?? $l->due_date) : $l->due_date) }}</td>
                <td class="client">
                  @if ($l->job?->client_id)<a @href('clients.show', $l->job->client_id)>{{ $l->client_name ?: '–' }}</a>@else{{ $l->client_name ?: '–' }}@endif
                  <span class="narrow-chips">
                    <span @class(['chip', 'only-narrow', 'orange' => $late || $stage === 'payment_overdue', 'green' => $stage === 'payment_received'])>{{ $l->machine_unit_id }} · {{ $when }}</span>
                    @if ($l->credit_for_id)<a class="chip" href="{{ route('credit-notes.show', $l->id) }}">Credit note {{ $l->cn_issued ? $l->cn_no : 'to issue' }}</a>@endif
                    @if ($l->needsAttention())<span class="chip red">{{ match (true) { str_contains((string) $l->flag_note, 'swapped') => 'Machine swapped', str_contains((string) $l->flag_note, 'was deleted by') => 'Rental job deleted', default => 'End date changed' } }} · check</span>@endif
                    @if (! $l->invoiced && $l->invoice_no)<span class="chip">Not issued · {{ $l->invoice_no }}</span>@endif
                    @if ($l->cn_issued && ! $l->credit_for_id)<a class="chip grey" href="{{ route('credit-notes.show', $l->id) }}">CN RM {{ number_format((float) $l->cn_amount, 2) }}</a>@endif
                  </span>
                </td>
                <td class="wide nowrap">{{ $l->machine_unit_id ?: '–' }}<small>{{ $l->job ? $l->job->number() : '' }}</small></td>
                <td class="num nowrap">{{ number_format($l->amount(), 2) }}</td>
                <td class="num nowrap wide">{{ number_format($l->balance(), 2) }}</td>
                <td class="wide nowrap"><span class="st {{ $st[1] }}">{{ $st[0] }}</span><small>{{ $when }}</small></td>
                <td class="wide act"><a class="btn-view" href="{{ route('accounts.show', $l->id) }}">View</a></td>
              </tr>
            @empty
              <tr><td colspan="8" class="muted empty">No data{{ $f['q'] ? ' for "'.$f['q'].'"' : '' }}.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      @if ($lines->hasPages())<x-acc-pager :page="$lines" />@endif
    </div>
  </div>
  @include('accounts._row-click')
@endsection
