@extends('layouts.app', ['title' => 'Analysis'])
@php
  $rm = fn ($v) => 'RM '.number_format((float) $v, 0);
  $pct = fn ($v) => $v === null ? '–' : round($v * 100).'%';
  $bar = fn ($v) => $v === null ? 0 : max(0, min(100, round($v * 100, 1)));
  $range = $from->format('j M Y').' – '.$to->format('j M Y');
  $presets = ['this_month' => 'This month', 'last_month' => 'Last month', 'last_3' => 'Last 3 months', '' => 'This year', 'last_12' => 'Last 12 months', 'last_year' => 'Last year'];
  $isDefault = ! request()->hasAny(['from', 'to', 'range']);
  $trend = $a['trend'];
  $maxMoney = max(1, ...array_values(array_map(fn ($t) => max($t['firmed'], $t['invoiced']), $trend)));
  $coverage = $a['firmed_total'] ? $a['invoiced_total'] / $a['firmed_total'] : null;
@endphp

@section('content')
  <x-page-header title="Analysis" sub="Utilization and income · own fleet unless stated" :back="route('services')">
    <a href="{{ route('rates') }}" class="btn white">Rental Rate</a>
  </x-page-header>
  <div class="section lift">
    <div class="stat-row an-cards">
      @foreach ($cards as $label => $v)
        <div class="panel stat"><strong>{{ $pct($v) }}</strong><small>{{ $label === 'Today' ? "Today's utilization" : $label.' average' }}</small></div>
      @endforeach
    </div>

    <form method="get" action="{{ route('analysis') }}" class="panel an-range">
      <div class="an-dates">
        <label class="field">From<input type="date" name="from" value="{{ $from->toDateString() }}" required></label>
        <label class="field">To<input type="date" name="to" value="{{ $to->toDateString() }}" required></label>
        <button class="btn" type="submit">Show</button>
      </div>
      <div class="chips an-presets" aria-label="Quick ranges">
        @foreach ($presets as $k => $l)
          <a href="{{ route('analysis', $k ? ['range' => $k] : []) }}" @class(['pill', 'on' => $preset === $k && ($k !== '' || $isDefault)])>{{ $l }}</a>
        @endforeach
      </div>
    </form>

    <section class="panel an-summary" aria-label="Summary">
      <h2>Analysis for {{ $range }} <small class="muted">({{ $a['days'] }} days)</small></h2>
      <div class="an-kpis">
        <div class="an-kpi">
          <span>Utilization (days)</span>
          <strong>{{ $pct($a['utilization']) }}</strong>
          <small>{{ number_format($a['rented']) }} rented of {{ number_format($a['available']) }} available machine-days · {{ $a['units'] }} machines</small>
        </div>
        <div class="an-kpi">
          <span>Total potential income</span>
          <strong>{{ $rm($a['potential']) }}</strong>
          <small>100% utilization, own fleet at End User rates</small>
        </div>
        <div class="an-kpi">
          <span>Total income: firmed jobs</span>
          <strong>{{ $rm($a['firmed_total']) }}</strong>
          <small>{{ $rm($a['firmed']['own_fleet']) }} own fleet + {{ $rm($a['firmed']['cross_rent']) }} cross rent · includes {{ $rm($a['transport']) }} transport</small>
        </div>
        <div class="an-kpi">
          <span>Total income: invoiced</span>
          <strong>{{ $rm($a['invoiced_total']) }}</strong>
          <small>{{ $rm($a['invoiced']['own_fleet']) }} own fleet + {{ $rm($a['invoiced']['cross_rent']) }} cross rent · invoice date in range, after credit notes</small>
        </div>
      </div>

      <div class="an-meters">
        @foreach ([
          ['Time utilization', 'Days rented ÷ days available', $a['utilization']],
          ['Dollar utilization', 'Firmed income ÷ potential income (counted machines)', $a['dollar']],
          ['Rate achieved', 'Firmed rental ÷ the same jobs at End User rates (daily, weekly or monthly)', $a['realisation']],
          ['Invoiced vs firmed', 'Invoiced income ÷ firmed income', $coverage],
        ] as [$label, $hint, $v])
          <div class="an-meter">
            <div class="an-meter-top"><span><b>{{ $label }}</b><small>{{ $hint }}</small></span><strong>{{ $pct($v) }}</strong></div>
            <div class="an-track" role="meter" aria-label="{{ $label }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ $bar($v) }}"><i style="width:{{ $bar($v) }}%"></i></div>
          </div>
        @endforeach
      </div>
    </section>

    <section class="panel" aria-label="More figures">
      <h2>More for management</h2>
      <div class="stat-row an-more">
        <div class="panel stat flat"><small>Average machines on rent</small><strong>{{ number_format($a['avg_on_rent'], 1) }} <small>of {{ $a['units'] }}</small></strong><small>per day in the range</small></div>
        <div class="panel stat flat"><small>Idle machines</small><strong>{{ $a['idle'] }}</strong><small>not rented at all in the range</small></div>
        <div class="panel stat flat"><small>Income lost to idle days</small><strong>{{ $rm(max(0, $a['potential'] - $a['counted_firmed'])) }}</strong><small>potential − firmed (counted machines)</small></div>
        <div class="panel stat flat"><small>Tentative jobs</small><strong>{{ $rm($a['tentative']) }}</strong><small>not yet firmed, days in range</small></div>
        <div class="panel stat flat"><small>Waiting to be invoiced</small><strong>{{ $rm($a['to_invoice']) }}</strong><small>billing due today or earlier, not invoiced</small></div>
        <div class="panel stat flat"><small>Average monthly rent</small><strong>{{ $rm($a['rented'] ? $a['counted_firmed'] / $a['rented'] * 30 : 0) }}</strong><small>per own fleet machine on hire (30 days)</small></div>
        <div class="panel stat flat"><small>Payments collected</small><strong>{{ $rm($a['collected']) }}</strong><small>payment date in range</small></div>
        <div class="panel stat flat"><small>Credit notes issued</small><strong>{{ $rm($a['credit_notes']) }}</strong><small>CN date in range</small></div>
        <div class="panel stat flat"><small>Owed by clients today</small><strong>{{ $rm($a['receivable']) }}</strong><small>{{ $rm($a['overdue']) }} past the payment term</small></div>
        <div class="panel stat flat"><small>Clients with firmed jobs</small><strong>{{ $a['client_count'] }}</strong><small>in the range</small></div>
      </div>
    </section>

    @if (count($trend) > 1)
      <section class="panel an-trend" aria-label="Month by month">
        <h2>Month by month</h2>
        <div class="an-charts">
          <figure class="an-chart">
            <figcaption>Utilization (days) <span class="an-key">full height = 100%</span></figcaption>
            <div class="an-bars" style="--n:{{ count($trend) }}">
              @foreach ($trend as $mk => $t)
                @php $u = $t['available'] ? $t['rented'] / $t['available'] : null; $label = \Carbon\Carbon::parse($mk.'-01')->format('M y'); @endphp
                <div class="an-col" tabindex="0" data-tip="{{ $label }}: {{ $pct($u) }} ({{ number_format($t['rented']) }} of {{ number_format($t['available']) }} days)">
                  <div class="an-stack"><i class="s1" style="height:{{ $bar($u) }}%"></i></div>
                  <span>{{ \Carbon\Carbon::parse($mk.'-01')->format('M') }}</span>
                </div>
              @endforeach
            </div>
          </figure>
          <figure class="an-chart">
            <figcaption>Income <span class="an-key">top line = {{ $rm($maxMoney) }} ·<i class="s1"></i>Firmed <i class="s2"></i>Invoiced</span></figcaption>
            <div class="an-bars" style="--n:{{ count($trend) }}">
              @foreach ($trend as $mk => $t)
                @php $label = \Carbon\Carbon::parse($mk.'-01')->format('M y'); @endphp
                <div class="an-col" tabindex="0" data-tip="{{ $label }}: firmed {{ $rm($t['firmed']) }}, invoiced {{ $rm($t['invoiced']) }}">
                  <div class="an-stack pair"><i class="s1" style="height:{{ round($t['firmed'] / $maxMoney * 100, 1) }}%"></i><i class="s2" style="height:{{ round($t['invoiced'] / $maxMoney * 100, 1) }}%"></i></div>
                  <span>{{ \Carbon\Carbon::parse($mk.'-01')->format('M') }}</span>
                </div>
              @endforeach
            </div>
          </figure>
        </div>
        <div class="table-wrap flat">
          <table class="jobs">
            <thead><tr><th>Month</th><th class="num">Utilization</th><th class="num wide">Potential</th><th class="num">Firmed</th><th class="num">Invoiced</th><th class="num wide">Dollar util.</th></tr></thead>
            <tbody>
              @foreach ($trend as $mk => $t)
                <tr>
                  <td class="nowrap">{{ \Carbon\Carbon::parse($mk.'-01')->format('M Y') }}</td>
                  <td class="num">{{ $pct($t['available'] ? $t['rented'] / $t['available'] : null) }}</td>
                  <td class="num wide">{{ number_format($t['potential'], 0) }}</td>
                  <td class="num">{{ number_format($t['firmed'], 0) }}</td>
                  <td class="num">{{ number_format($t['invoiced'], 0) }}</td>
                  <td class="num wide">{{ $pct($t['potential'] ? $t['counted'] / $t['potential'] : null) }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </section>
    @endif

    <div class="an-two">
      <section class="panel" aria-label="By model">
        <h2>By model</h2>
        <div class="table-wrap flat">
          <table class="jobs">
            <thead><tr><th>Model</th><th class="num">Units</th><th class="num">Utilization</th><th class="num">Firmed (RM)</th><th class="num wide">Dollar util.</th></tr></thead>
            <tbody>
              @foreach (collect($a['models'])->sortByDesc('firmed') as $m)
                <tr>
                  <td class="nowrap">{{ $m['model'] }}@if (! $m['rate'])<small class="due-text">no End User rate</small>@endif</td>
                  <td class="num">{{ $m['units'] }}</td>
                  <td class="num">{{ $pct($m['available'] ? $m['rented'] / $m['available'] : null) }}</td>
                  <td class="num">{{ number_format($m['firmed'], 0) }}</td>
                  <td class="num wide">{{ $pct($m['potential'] ? $m['firmed'] / $m['potential'] : null) }}</td>
                </tr>
              @endforeach
            </tbody>
          </table>
        </div>
      </section>
      <section class="panel" aria-label="Top clients">
        <h2>Top 10 clients <small class="muted">firmed income, own fleet and cross rent</small></h2>
        <div class="table-wrap flat">
          <table class="jobs">
            <thead><tr><th>Client</th><th class="num">Firmed (RM)</th><th class="num">Share</th></tr></thead>
            <tbody>
              @forelse ($a['clients'] as $name => $v)
                <tr><td>{{ $name }}</td><td class="num">{{ number_format($v, 0) }}</td><td class="num">{{ $pct($a['firmed_total'] ? $v / $a['firmed_total'] : null) }}</td></tr>
              @empty
                <tr><td colspan="3" class="muted empty">No firmed jobs in this range.</td></tr>
              @endforelse
            </tbody>
          </table>
        </div>
      </section>
    </div>

    <section class="panel" aria-label="By machine" id="machines">
      <div class="an-head">
        <h2>By machine</h2>
        <form method="get" action="{{ route('analysis') }}#machines" class="an-search">
          @foreach (['from' => $from->toDateString(), 'to' => $to->toDateString(), 'sort' => request('sort'), 'dir' => request('dir')] as $k => $val)
            @if ($val)<input type="hidden" name="{{ $k }}" value="{{ $val }}">@endif
          @endforeach
          <input type="search" name="q" value="{{ $q }}" placeholder="Search unit or model" aria-label="Search machines" autocomplete="off">
        </form>
      </div>
      <div class="table-wrap flat">
        <table class="jobs">
          <thead><tr>
            <x-sort-th key="unit" label="Equipment ID" /><x-sort-th key="model" label="Model" class="wide" />
            <x-sort-th key="rented" label="Days rented" class="num wide" /><x-sort-th key="util" label="Utilization" class="num" />
            <x-sort-th key="firmed" label="Actual income" class="num" /><x-sort-th key="potential" label="Potential" class="num wide" />
            <x-sort-th key="dollar" label="Dollar util." class="num" />
          </tr></thead>
          <tbody>
            @forelse ($rows as $r)
              <tr data-href="{{ route('fleet.show', $r['id']) }}">
                <td class="nowrap"><a href="{{ route('fleet.show', $r['id']) }}"><strong>{{ $r['unit'] }}</strong></a><small class="narrow-only">{{ $r['model'] }}</small></td>
                <td class="wide">{{ $r['model'] ?? '–' }}</td>
                <td class="num wide">{{ $r['rented'] }} / {{ $r['available'] }}</td>
                <td class="num"><span class="an-mini"><i style="width:{{ $bar($r['util']) }}%"></i></span>{{ $pct($r['util']) }}</td>
                <td class="num">{{ number_format($r['firmed'], 0) }}</td>
                <td class="num wide">{{ $r['rate'] ? number_format($r['potential'], 0) : 'no rate' }}</td>
                <td class="num">{{ $pct($r['dollar']) }}</td>
              </tr>
            @empty
              <tr><td colspan="7" class="muted empty">No machines match.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
    </section>

    <section class="panel an-notes" aria-label="How it is worked out">
      <h2>How it is worked out</h2>
      <ul class="plain-list">
        <li><b>Counted machines:</b> own fleet, Active, and ticked "count in own fleet totals" on the machine's Fleet page. A machine that joined during the range counts from its "Owned since" date.</li>
        <li><b>Potential income:</b> each counted machine rented every available day at its model's End User monthly rate on <a href="{{ route('rates') }}">Rental Rate</a> (a full month earns the monthly rate, part of a month pro rata).</li>
        <li><b>Firmed income:</b> confirmed jobs priced by the billing rules (own fleet and cross rent); each billing period is spread over its days and only days inside the range count. A job's transport charge is added when the job starts in the range. Tentative and cancelled jobs are left out.</li>
        <li><b>Invoiced income:</b> issued invoices with an invoice date in the range, less their credit notes.</li>
        <li><b>Dollar utilization</b> and <b>Rate achieved</b> use rental only (no transport) of the counted machines.</li>
        @if ($excluded->isNotEmpty())<li><b>Left out ({{ $excluded->count() }}):</b> {{ $excluded->implode(', ') }}. Cross rent machines are never counted for utilization.</li>@endif
        @if ($a['no_rate'])<li class="due-text"><b>No End User rate ({{ count($a['no_rate']) }}):</b> {{ collect($a['no_rate'])->map(fn ($r) => $r['unit'].' ('.($r['model'] ?: 'no model').')')->implode(', ') }}. Their potential is RM 0 until the model is added on <a href="{{ route('rates') }}">Rental Rate</a>.</li>@endif
      </ul>
    </section>
    @include('accounts._row-click')
  </div>
@endsection
