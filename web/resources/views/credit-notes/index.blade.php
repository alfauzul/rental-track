@extends('layouts.app', ['title' => 'Credit notes'])
@php
  use App\Models\InvoiceLine;
  $day = fn ($d) => $d?->format('d/m/Y') ?? '–';
  $keep = ['q' => $f['q'] ?: null, 'client' => $f['client'] ?: null, 'from' => $f['from'], 'to' => $f['to'], 'per' => $f['per'] !== 30 ? $f['per'] : null, 'sort' => request('sort'), 'dir' => request('dir')];
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="Credit Notes" desc="Credit notes to your clients: to issue and issued." />
    <x-flash />
    <div class="acc-card">
      <x-acc-tabs route="credit-notes" param="cn" :tabs="InvoiceLine::CN_LISTS" :current="$cn" :counts="$counts" :keep="$keep" />
      <x-acc-filters route="credit-notes" :f="$f" :clients="$clients" :keep="['cn' => $cn]" />
      <x-acc-pager :page="$lines" :total="$counts[$cn]->total" />
      <div class="table-wrap flat">
        <table class="jobs ledger">
          <thead>
            <tr><x-sort-th key="no" label="No." /><x-sort-th key="date" label="Date" class="wide" /><x-sort-th key="client" label="Client" /><x-sort-th key="invoice" label="For invoice" class="wide" /><x-sort-th key="machine" label="Machine" class="wide" /><x-sort-th key="amount" label="Amount (RM)" class="num" /><x-sort-th key="status" label="Status" class="wide" /><th class="wide act">Action</th></tr>
          </thead>
          <tbody>
            @forelse ($lines as $l)
              @php
                $issued = $l->credit_for_id ? (bool) $l->cn_no : $l->cn_issued;
                $since = $l->cn_date ?? $l->due_date;
                $late = ! $issued && $since && $since->lt(today()->subDays(7));
                $invNo = $l->credit_for_id ? ($creditedNos[$l->credit_for_id] ?? null) : $l->invoice_no;
              @endphp
              <tr data-href="{{ route('credit-notes.show', $l->id) }}" @class(['due' => $late, 'flagged' => $l->needsAttention()])>
                <td class="nowrap"><a href="{{ route('credit-notes.show', $l->id) }}">{{ $l->cn_no ?: '—' }}</a></td>
                <td class="wide nowrap">{{ $day($since) }}</td>
                <td class="client">
                  @if ($l->job?->client_id)<a href="{{ route('clients.show', $l->job->client_id) }}">{{ $l->client_name ?: '–' }}</a>@else{{ $l->client_name ?: '–' }}@endif
                  <span class="narrow-chips">
                    <span @class(['chip', 'only-narrow', 'green' => $issued, 'orange' => ! $issued])>{{ $issued ? 'Issued' : 'To issue' }} · {{ $invNo ?: '–' }}</span>
                    @if ($l->credit_for_id)<span class="chip">Early end</span>@endif
                  </span>
                </td>
                <td class="wide nowrap">@if ($invNo)<a href="{{ route('accounts.show', $l->credit_for_id ?: $l->id) }}">{{ $invNo }}</a>@else – @endif</td>
                <td class="wide nowrap">{{ $l->machine_unit_id ?: '–' }}<small>{{ $l->job ? $l->job->number() : '' }}</small></td>
                <td class="num nowrap">{{ number_format($l->cnAmount(), 2) }}</td>
                <td class="wide nowrap"><span class="st {{ $issued ? 'green' : 'orange' }}">{{ $issued ? 'Issued' : 'To issue' }}</span></td>
                <td class="wide act"><a class="btn-view" href="{{ route('credit-notes.show', $l->id) }}">View</a></td>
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
