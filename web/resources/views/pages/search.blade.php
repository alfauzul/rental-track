@extends('layouts.app', ['title' => 'Search'])
@php
  use App\Http\Controllers\FleetController;
  use App\Models\RentalJob;
  use App\Support\Availability;
  $money = \App\Support\Money::can();
  $names = array_map(fn ($k) => strtolower($k[0]), array_values($kinds));
  $list = count($names) > 1 ? implode(', ', array_slice($names, 0, -1)).' and '.end($names) : ($names[0] ?? '');
@endphp

@section('content')
  <x-page-header title="Search" :sub="$only ? 'All '.strtolower($kinds[$only][0]).' found' : null" :back="$only ? route('search', ['q' => $q]) : route('home')" />
  <div class="section lift">
    <x-search-box :value="$q" class="card-search" :autofocus="$q === ''" />

    @if ($q === '')
      <p class="muted">{{ $list ? 'Searches '.$list.'.' : 'Your access does not include anything to search.' }}</p>
    @elseif ($short)
      <p class="notice">Type at least 2 letters or numbers.</p>
    @elseif (! $found)
      <div class="panel">
        <strong>Nothing found for "{{ $q }}"</strong>
        <span class="muted">Searched {{ $list ?: 'nothing, as your access does not include any of these lists' }}. Try part of the unit no. or client name.</span>
      </div>
    @endif

    @foreach ($found as $kind => $rows)
      <div class="search-head">
        <h2>{{ $kinds[$kind][0] }} <span class="muted">{{ $rows->total() }}</span></h2>
        @if (! $only && $rows->hasMorePages())<a class="link-inline" href="{{ route('search', ['q' => $q, 'only' => $kind]) }}">See all {{ $rows->total() }} ›</a>@endif
      </div>
      @if ($kind === 'jobs')
        @include('rental._table', ['jobs' => $rows, 'showEnded' => true])
      @else
        <div class="table-wrap">
          <table class="jobs">
            <thead>
              @if ($kind === 'machines')<tr><th>Unit</th><th class="wide">Type</th><th class="wide">Ownership</th><th>Today</th></tr>
              @elseif ($kind === 'clients')<tr><th>Client</th><th>Contact</th><th class="num">Jobs</th></tr>
              @elseif ($kind === 'invoices')<tr><th>Invoice no.</th><th>Client</th><th class="wide">Machine</th><th class="wide">Date</th><th class="num">RM</th><th class="wide">Status</th></tr>
              @else<tr><th>Invoice no.</th><th>Client</th><th class="wide">Machine</th>@if ($money)<th class="num">RM</th>@endif<th>Status</th></tr>
              @endif
            </thead>
            <tbody>
              @foreach ($rows as $r)
                @if ($kind === 'machines')
                  @php $t = $today->get($r->id); $state = $t?->state; $job = $state === 'rented' ? (($t->late ?? null) ?: $t->jobs->first()) : null; @endphp
                  <tr data-href="{{ route('fleet.show', $r) }}">
                    <td><a href="{{ route('fleet.show', $r) }}"><strong>{{ $r->unit_id }}</strong></a><x-pma :machine="$r" /><small>{{ $r->model }}</small></td>
                    <td class="wide">{{ $r->category ?: (FleetController::TYPES[$r->machine_type] ?? '–') }}</td>
                    <td class="wide">{{ FleetController::OWNERSHIP[$r->ownership] ?? '–' }}</td>
                    <td><span class="chip {{ ['ready' => 'green', 'rented' => 'orange', 'service' => 'red'][$state] ?? 'grey' }}">{{ Availability::STATES[$state] ?? 'Inactive' }}</span>
                      @if ($job)<small>{{ $job->client->name ?? '' }}</small>@endif</td>
                  </tr>
                @elseif ($kind === 'clients')
                  <tr data-href="{{ route('clients.show', $r) }}">
                    <td><a href="{{ route('clients.show', $r) }}"><strong>{{ $r->name }}</strong></a></td>
                    <td>{{ $r->pic_name ?? '–' }}@if ($r->phone)<small><a class="link-inline" href="tel:{{ preg_replace('/[^0-9+]/', '', $r->phone) }}">{{ $r->phone }}</a></small>@endif</td>
                    <td class="num">{{ $r->jobs_count ?: '–' }}</td>
                  </tr>
                @elseif ($kind === 'invoices')
                  @php
                    $st = match ($r->stage) {
                      'payment_received' => ['Paid', 'green'], 'payment_overdue' => ['Overdue', 'red'], 'pending_payment' => ['Awaiting payment', 'orange'], default => ['To invoice', 'blue'],
                    };
                  @endphp
                  <tr data-href="{{ route('accounts.show', $r->id) }}">
                    <td class="nowrap"><a href="{{ route('accounts.show', $r->id) }}"><strong>{{ $r->invoice_no ?: '–' }}</strong></a>@if ($r->cn_no)<small class="cn-no">CN {{ Str::limit($r->cn_no, 24) }}</small>@endif</td>
                    <td class="client">{{ $r->client_name ?: '–' }}<small class="narrow-only">{{ $r->machine_unit_id }} · {{ $st[0] }}</small></td>
                    <td class="wide nowrap">{{ $r->machine_unit_id ?: '–' }}</td>
                    <td class="wide nowrap">{{ RentalJob::day($r->invoiced ? ($r->invoice_date ?? $r->due_date) : $r->due_date) }}</td>
                    <td class="num nowrap">{{ number_format($r->amount(), 2) }}</td>
                    <td class="wide nowrap"><span class="st {{ $st[1] }}">{{ $st[0] }}</span></td>
                  </tr>
                @else
                  @php $unit = $r->job?->machine?->unit_id ?? $r->machine_unit_id; @endphp
                  <tr data-href="{{ route('back-charges.show', $r) }}">
                    <td><a href="{{ route('back-charges.show', $r) }}"><strong>{{ $r->invoice_no ? \App\Support\Money::text(Str::limit($r->invoice_no, 24)) : '–' }}</strong></a></td>
                    <td class="client">{{ $r->job?->client?->name ?? $r->client_name ?? '–' }}<small class="narrow-only">{{ $unit }}</small></td>
                    <td class="wide nowrap">{{ $unit ?? '–' }}</td>
                    @if ($money)<td class="num nowrap">{{ $r->amount !== null ? number_format((float) $r->amount, 2) : '–' }}</td>@endif
                    <td class="nowrap"><span class="st {{ $r->issued ? 'green' : 'orange' }}">{{ $r->issued ? 'Issued' : 'To issue' }}</span></td>
                  </tr>
                @endif
              @endforeach
            </tbody>
          </table>
        </div>
      @endif
      @if ($only)<x-pager :p="$rows" />@endif
    @endforeach
    @if ($found && ! isset($found['jobs']))@include('accounts._row-click')@endif
  </div>
@endsection
