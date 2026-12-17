@extends('layouts.app', ['title' => 'Payments'])
@php
  $day = fn ($d) => $d?->format('d/m/Y') ?? '–';
  $keep = ['q' => $f['q'] ?: null, 'client' => $f['client'] ?: null, 'from' => $f['from'], 'to' => $f['to'], 'per' => $f['per'] !== 30 ? $f['per'] : null];
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="Payments" desc="Payments received from your clients." />
    <x-flash />
    <div class="acc-card">
      <x-acc-tabs route="payments" :tabs="$tabs" :current="$tab" :counts="$counts" :keep="$keep" />
      <x-acc-filters route="payments" :f="$f" :clients="$clients" :keep="['tab' => $tab]" search="Unit, client or invoice no." />
      <x-acc-pager :page="$lines" :total="$counts[$tab]->total" />
      <div class="table-wrap flat">
        <table class="jobs ledger">
          <thead>
            <tr><th>Invoice no.</th><th class="wide">Paid on</th><th>Client</th><th class="wide">Machine</th><th class="num">Amount (RM)</th><th class="wide">CN</th><th class="wide">Status</th><th class="wide act">Action</th></tr>
          </thead>
          <tbody>
            @forelse ($lines as $l)
              <tr data-href="{{ route('accounts.show', $l->id) }}">
                <td class="nowrap"><a href="{{ route('accounts.show', $l->id) }}">{{ $l->invoice_no ?: '—' }}</a></td>
                <td class="wide nowrap">{{ $day($l->payment_date) }}</td>
                <td class="client">
                  @if ($l->job?->client_id)<a href="{{ route('clients.show', $l->job->client_id) }}">{{ $l->client_name ?: '–' }}</a>@else{{ $l->client_name ?: '–' }}@endif
                  <span class="narrow-chips"><span class="chip green only-narrow">Paid {{ $l->payment_date ? \App\Models\RentalJob::day($l->payment_date) : '' }}</span></span>
                </td>
                <td class="wide nowrap">{{ $l->machine_unit_id ?: '–' }}<small>{{ $l->job ? $l->job->number() : '' }}</small></td>
                <td class="num nowrap">{{ number_format((float) $l->net_amount, 2) }}</td>
                <td class="wide nowrap">{{ $l->cn_issued ? ($l->cn_no ?: 'CN').' · RM '.number_format((float) $l->cn_amount, 2) : '–' }}</td>
                <td class="wide nowrap"><span class="st green">Received</span></td>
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
