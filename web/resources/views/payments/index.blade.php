@extends('layouts.app', ['title' => 'Payments'])
@php
  $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '–';
  $keep = ['q' => $f['q'] ?: null, 'client' => $f['client'] ?: null, 'from' => $f['from'], 'to' => $f['to'], 'per' => $f['per'] !== 30 ? $f['per'] : null, 'sort' => request('sort'), 'dir' => request('dir')];
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="Payments" desc="Payments received from your clients." />
    <x-flash />
    <div class="acc-card">
      <x-acc-tabs route="payments" :tabs="$tabs" :current="$tab" :counts="$counts" :keep="$keep" />
      <x-acc-filters route="payments" :f="$f" :clients="$clients" :keep="['tab' => $tab]" search="Unit, client, invoice or reference no." />
      <x-acc-pager :page="$rows" :total="$counts[$tab]->total" />
      <div class="table-wrap flat">
        <table class="jobs ledger">
          <thead>
            <tr><x-sort-th key="no" label="Invoice no." /><x-sort-th key="date" label="Paid on" class="wide" /><x-sort-th key="client" label="Client" /><x-sort-th key="machine" label="Machine" class="wide" /><x-sort-th key="amount" label="Amount (RM)" class="num" /><x-sort-th key="reference" label="Reference no." class="wide" /><x-sort-th key="by" label="Recorded by" class="wide" /><th class="wide act">Action</th></tr>
          </thead>
          <tbody>
            @forelse ($rows as $p)
              @php $job = $jobs[$p->job_id] ?? null; @endphp
              <tr data-href="{{ route('accounts.show', $p->line_id) }}">
                <td class="nowrap"><a href="{{ route('accounts.show', $p->line_id) }}">{{ $p->invoice_no ?: '—' }}</a></td>
                <td class="wide nowrap">{{ $day($p->payment_date) }}</td>
                <td class="client">
                  @if ($job?->client_id)<a href="{{ route('clients.show', $job->client_id) }}">{{ $p->client_name ?: '–' }}</a>@else{{ $p->client_name ?: '–' }}@endif
                  <span class="narrow-chips"><span class="chip green only-narrow">Paid {{ $p->payment_date ? \App\Models\RentalJob::day($p->payment_date) : '' }}@if ($p->reference) · {{ $p->reference }}@endif</span></span>
                </td>
                <td class="wide nowrap">{{ $p->machine_unit_id ?: '–' }}<small>{{ $job ? $job->number() : '' }}</small></td>
                <td class="num nowrap">{{ number_format((float) $p->amount, 2) }}</td>
                <td class="wide nowrap">{{ $p->reference ?: '–' }}</td>
                <td class="wide nowrap muted">{{ $p->created_by ?: '–' }}</td>
                <td class="wide act"><a class="btn-view" href="{{ route('accounts.show', $p->line_id) }}">View</a></td>
              </tr>
            @empty
              <tr><td colspan="8" class="muted empty">No data{{ $f['q'] ? ' for "'.$f['q'].'"' : '' }}.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      @if ($rows->hasPages())<x-acc-pager :page="$rows" />@endif
    </div>
  </div>
  @include('accounts._row-click')
@endsection
