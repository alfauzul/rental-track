@extends('layouts.app', ['title' => 'Backcharge'])
@php
  use App\Models\BackCharge;
  $money = \App\Support\Money::can(); // amounts, and the remarks that list them: Accounts access only (update-105)
  $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '–';
  $keep = ['q' => $f['q'] ?: null, 'client' => $f['client'] ?: null, 'from' => $f['from'], 'to' => $f['to'], 'per' => $f['per'] !== 30 ? $f['per'] : null, 'sort' => request('sort'), 'dir' => request('dir')];
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="Backcharge" desc="Charges to clients on top of the rental: repairs, fuel, extra trips.">
      @can('module', ['back_charge', 'edit'])<a href="{{ route('back-charges.create') }}" class="btn small"><x-icon name="add" :size="16" color="#fff" />New</a>@endcan
    </x-acc-head>
    <x-flash />
    <div class="acc-card">
      <x-acc-tabs route="back-charges" :tabs="BackCharge::LISTS" :current="$tab" :counts="$counts" :keep="$keep" />
      <x-acc-filters route="back-charges" :f="$f" :clients="$clients" :keep="['tab' => $tab]" :search="$money ? 'Invoice no., unit, client or remarks' : 'Invoice no., unit or client'" />
      <x-acc-pager :page="$rows" :total="$money ? $counts[$tab]->total : null" />
      <div class="table-wrap flat">
        <table class="jobs ledger">
          <thead>
            <tr><x-sort-th key="no" label="Invoice no." /><x-sort-th key="date" label="Date" class="wide" /><x-sort-th key="client" label="Client" /><x-sort-th key="machine" label="Machine" class="wide" />@if ($money)<x-sort-th key="remarks" label="Remarks" class="wide" /><x-sort-th key="amount" label="Amount (RM)" class="num" />@endif<x-sort-th key="status" label="Status" class="wide" /><th class="wide act">Action</th></tr>
          </thead>
          <tbody>
            @forelse ($rows as $b)
              @php $href = route('back-charges.show', $b->id); @endphp
              <tr data-href="{{ $href }}">
                <td class="nowrap"><a href="{{ $href }}">{{ $b->invoice_no && ! str_starts_with($b->invoice_no, '-') ? $b->invoice_no : '—' }}</a></td>
                <td class="wide nowrap">{{ $day($b->invoice_date ?? $b->created_at) }}</td>
                <td class="client">@if ($b->job_client_id)<a href="{{ route('clients.show', $b->job_client_id) }}">{{ $b->job_client ?: $b->client_name ?: '–' }}</a>@else{{ $b->client_name ?: '–' }}@endif
                  <span class="narrow-chips"><span @class(['chip', 'only-narrow', 'green' => $b->issued, 'orange' => ! $b->issued])>{{ $b->issued ? 'Issued' : 'To issue' }} · {{ $b->job_unit ?: $b->machine_unit_id }}</span></span>
                </td>
                <td class="wide nowrap">{{ $b->job_unit ?: $b->machine_unit_id ?: '–' }}</td>
                @if ($money)
                <td class="wide clip-cell" title="{{ $b->sales_remarks }}">{{ Str::limit((string) $b->sales_remarks, 80) }}</td>
                <td class="num nowrap">{{ $b->amount !== null ? number_format((float) $b->amount, 2) : '–' }}</td>
                @endif
                <td class="wide nowrap"><span class="st {{ $b->issued ? 'green' : 'orange' }}">{{ $b->issued ? 'Issued' : 'To issue' }}</span></td>
                <td class="wide act"><a class="btn-view" href="{{ $href }}">View</a></td>
              </tr>
            @empty
              <tr><td colspan="{{ $money ? 8 : 6 }}" class="muted empty">No data{{ $f['q'] ? ' for "'.$f['q'].'"' : '' }}.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      @if ($rows->hasPages())<x-acc-pager :page="$rows" />@endif
    </div>
  </div>
  @include('accounts._row-click')
@endsection
