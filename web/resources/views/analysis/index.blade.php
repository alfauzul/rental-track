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
  <x-page-header title="Analysis" sub="Utilization and income · own fleet unless stated" :back="route('services')" />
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
          <small>{{ $rm($a['firmed']['own_fleet']) }} own fleet + {{ $rm($a['firmed']['cross_rent']) }} cross rent · rental only, no transport</small>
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
      {{-- 11 figures, every row full: 6 + 5 on a wide screen, 4 + 4 + 3 on a smaller one, 2 per row on a phone. --}}
      <style>
        .an-more { grid-template-columns: 1fr 1fr; }
        .an-more > :last-child { grid-column: 1 / -1; }
        @media (min-width: 700px) {
          .an-more { grid-template-columns: repeat(12, minmax(0, 1fr)); }
          .an-more > * { grid-column: span 3; }
          .an-more > :nth-child(n+9) { grid-column: span 4; }
        }
        @media (min-width: 1280px) {
          .an-more { grid-template-columns: repeat(30, minmax(0, 1fr)); }
          .an-more > * { grid-column: span 5; }
          .an-more > :nth-child(n+7) { grid-column: span 6; }
        }
      </style>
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
        <div class="panel stat flat"><small>Transport income</small><strong>{{ $rm($a['transport_total']) }}</strong><small>firmed jobs starting in the range</small></div>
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
      <section class="panel" id="util-by" aria-label="Utilization by model or category">
        <div class="an-head">
          <h2>Utilization</h2>
          <div class="view-toggle" role="group" aria-label="Group by">
            <button type="button" class="on" data-by="model" aria-pressed="true">Model</button>
            <button type="button" data-by="category" aria-pressed="false">Category</button>
          </div>
        </div>
        @foreach (['model' => ['Model', $a['models']], 'category' => ['Category', $a['categories']]] as $by => [$label, $groups])
          @php
            $cols = ['name' => $label, 'units' => 'Units', 'util' => 'Utilization', 'firmed' => 'Firmed (RM)', 'dollar' => 'Dollar util.'];
            // Place of each name in the A to Z list (models) or the usual category order.
            $place = collect($groups)->pluck('name')->sortBy(fn ($n) => $by === 'category' ? \App\Models\Machine::categoryOrder($n) : strtolower($n), SORT_REGULAR)->values()->flip();
          @endphp
          <div class="table-wrap flat" data-table="{{ $by }}" @if ($by !== 'model') hidden @endif>
            <table class="jobs">
              <thead><tr>
                @foreach ($cols as $key => $text)
                  <th data-col="{{ $key }}" @class(['num' => $key !== 'name', 'wide' => $key === 'dollar', 'sorted' => $key === 'firmed']) @if ($key === 'firmed') aria-sort="descending" @endif><button type="button" class="sort-h">{{ $text }}<span class="sort-arrows" aria-hidden="true"><i class="up"></i><i @class(['down', 'on' => $key === 'firmed'])></i></span></button></th>
                @endforeach
              </tr></thead>
              <tbody>
                @foreach (collect($groups)->sortByDesc('firmed') as $m)
                  @php $util = $m['available'] ? $m['rented'] / $m['available'] : null; $dollar = $m['potential'] ? $m['rated_firmed'] / $m['potential'] : null; @endphp
                  <tr data-name="{{ $place[$m['name']] }}" data-units="{{ $m['units'] }}" data-util="{{ $util }}" data-firmed="{{ $m['firmed'] }}" data-dollar="{{ $dollar }}">
                    <td @class(['nowrap' => $by === 'model'])>{!! $by === 'model' ? e($m['name']) : preg_replace('/(?=Electric|Diesel)/', '<wbr>', e($m['name'])) !!}@if ($m['no_rate'])<small class="due-text">{{ $m['no_rate'] === $m['units'] ? 'no End User rate' : $m['no_rate'].' of '.$m['units'].' without End User rate' }}</small>@endif</td>
                    <td class="num">{{ $m['units'] }}</td>
                    <td class="num">{{ $pct($util) }}</td>
                    <td class="num">{{ number_format($m['firmed'], 0) }}</td>
                    <td class="num wide">{{ $pct($dollar) }}</td>
                  </tr>
                @endforeach
              </tbody>
            </table>
          </div>
        @endforeach
        <script>
          // Switch at once, and keep the choice when the dates change.
          (() => {
            const box = document.getElementById('util-by'), key = 'rt-analysis-by';
            const show = (by) => {
              box.querySelectorAll('[data-by]').forEach((b) => { b.classList.toggle('on', b.dataset.by === by); b.setAttribute('aria-pressed', b.dataset.by === by); });
              box.querySelectorAll('[data-table]').forEach((t) => { t.hidden = t.dataset.table !== by; });
            };
            // Click a header: low to high, click again: high to low. Both tables follow; rows without a figure stay last.
            const sort = (col, dir) => {
              box.querySelectorAll('th[data-col]').forEach((th) => {
                const on = th.dataset.col === col;
                th.classList.toggle('sorted', on);
                on ? th.setAttribute('aria-sort', dir > 0 ? 'ascending' : 'descending') : th.removeAttribute('aria-sort');
                th.querySelector('.up').classList.toggle('on', on && dir > 0);
                th.querySelector('.down').classList.toggle('on', on && dir < 0);
              });
              box.querySelectorAll('tbody').forEach((body) => {
                const val = (tr) => tr.dataset[col];
                body.append(...[...body.rows].sort((x, y) => (val(x) === '') - (val(y) === '') || dir * (val(x) - val(y)) || x.dataset.name - y.dataset.name));
              });
            };
            box.addEventListener('click', (e) => {
              const th = e.target.closest('.sort-h')?.closest('th');
              if (th) return sort(th.dataset.col, th.getAttribute('aria-sort') === 'ascending' ? -1 : 1);
              const b = e.target.closest('[data-by]');
              if (!b) return;
              show(b.dataset.by);
              try { localStorage.setItem(key, b.dataset.by); } catch (err) { /* private window: not kept */ }
            });
            try { if (localStorage.getItem(key) === 'category') show('category'); } catch (err) { /* not kept */ }
          })();
        </script>
      </section>
      <section class="panel" aria-label="Top clients">
        <h2>Top 10 clients <small class="muted">firmed rental, own fleet and cross rent</small></h2>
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

    <section class="panel an-notes" aria-label="How it is worked out">
      <h2>How it is worked out</h2>
      <ul class="plain-list">
        <li><b>Counted machines:</b> own fleet, Active, and ticked "count in own fleet totals" on the machine's Fleet page. A machine that joined during the range counts from its "Owned since" date.</li>
        <li><b>Potential income:</b> each counted machine rented every available day at its model's End User monthly rate on <a href="{{ route('rates') }}">Rental Rate</a> (a full month earns the monthly rate, part of a month pro rata).</li>
        <li><b>Firmed income:</b> confirmed jobs priced by the billing rules (own fleet and cross rent); each billing period is spread over its days and only days inside the range count. Transport is not included. Tentative and cancelled jobs are left out.</li>
        <li><b>Transport income:</b> the transport charges of confirmed jobs that start in the range (own fleet and cross rent). It is shown on its own and is not part of any other figure here.</li>
        <li><b>Invoiced income:</b> issued invoices with an invoice date in the range, less their credit notes. It can be higher than firmed income (over 100%) when invoices in the range are for rentals before it.</li>
        <li><b>Dollar utilization</b> and <b>Rate achieved</b> use the rental of own fleet machines only.</li>
        @if ($excluded->isNotEmpty())<li><b>Left out ({{ $excluded->count() }}):</b> {{ $excluded->implode(', ') }}. Cross rent machines are never counted for utilization.</li>@endif
        @if ($a['no_rate'])<li class="due-text"><b>No End User rate ({{ count($a['no_rate']) }}):</b> {{ collect($a['no_rate'])->map(fn ($r) => $r['unit'].' ('.($r['model'] ?: 'no model').')')->implode(', ') }}. Their potential is RM 0 until the model is added on <a href="{{ route('rates') }}">Rental Rate</a>.</li>@endif
      </ul>
    </section>
    @include('accounts._row-click')
  </div>
@endsection
