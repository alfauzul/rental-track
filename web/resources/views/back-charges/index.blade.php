@extends('layouts.app', ['title' => 'Backcharge'])
@php
  use App\Models\BackCharge;
  $day = fn ($d) => $d ? \Carbon\Carbon::parse($d)->format('d/m/Y') : '–';
  $keep = ['q' => $f['q'] ?: null, 'client' => $f['client'] ?: null, 'from' => $f['from'], 'to' => $f['to'], 'per' => $f['per'] !== 30 ? $f['per'] : null, 'sort' => request('sort'), 'dir' => request('dir')];
@endphp

@section('content')
  <div class="acc-page">
    <x-acc-head title="Backcharge" desc="Charges to clients on top of the rental: repairs, fuel, extra trips." />
    <x-flash />
    <div class="acc-card">
      <x-acc-tabs route="back-charges" :tabs="BackCharge::LISTS" :current="$tab" :counts="$counts" :keep="$keep" />
      <x-acc-filters route="back-charges" :f="$f" :clients="$clients" :keep="['tab' => $tab]" search="Invoice no., unit, client or remarks" />
      <x-acc-pager :page="$rows" :total="$counts[$tab]->total" />
      <div class="table-wrap flat">
        <table class="jobs ledger">
          <thead>
            <tr><x-sort-th key="no" label="Invoice no." /><x-sort-th key="date" label="Date" class="wide" /><x-sort-th key="client" label="Client" /><x-sort-th key="machine" label="Machine" class="wide" /><x-sort-th key="remarks" label="Remarks" class="wide" /><x-sort-th key="amount" label="Amount (RM)" class="num" /><x-sort-th key="status" label="Status" class="wide" /><th class="wide act">Action</th></tr>
          </thead>
          <tbody>
            @forelse ($rows as $b)
              @php $href = $b->job_id ? route('rental.show', $b->job_id) : null; @endphp
              <tr @if ($href) data-href="{{ $href }}" @endif>
                <td class="nowrap">{{ $b->invoice_no && ! str_starts_with($b->invoice_no, '-') ? $b->invoice_no : '—' }}</td>
                <td class="wide nowrap">{{ $day($b->invoice_date ?? $b->created_at) }}</td>
                <td class="client">{{ $b->job_client ?: $b->client_name ?: '–' }}
                  <span class="narrow-chips"><span @class(['chip', 'only-narrow', 'green' => $b->issued, 'orange' => ! $b->issued])>{{ $b->issued ? 'Issued' : 'To issue' }} · {{ $b->job_unit ?: $b->machine_unit_id }}</span></span>
                </td>
                <td class="wide nowrap">{{ $b->job_unit ?: $b->machine_unit_id ?: '–' }}</td>
                <td class="wide clip-cell" title="{{ $b->sales_remarks }}">{{ Str::limit((string) $b->sales_remarks, 80) }}</td>
                <td class="num nowrap">{{ $b->amount !== null ? number_format((float) $b->amount, 2) : '–' }}</td>
                <td class="wide nowrap"><span class="st {{ $b->issued ? 'green' : 'orange' }}">{{ $b->issued ? 'Issued' : 'To issue' }}</span></td>
                <td class="wide act">@if ($href)<a class="btn-view" href="{{ $href }}">View job</a>@endif</td>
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
