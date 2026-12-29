@extends('layouts.app', ['title' => 'Service reports'])
@php
  use App\Models\InspectionReport;
  use App\Support\ReadyRules;
  $pdiDays = ReadyRules::pdiDays() ? ReadyRules::count(ReadyRules::pdiDays(), 'day') : null;
@endphp

@section('content')
  @php $tabs = ['all' => 'All', 'pm' => 'Preventive Maintenance', 'receiving' => 'Receiving Inspection', 'pdi' => 'Pre-Delivery Inspection', 'others' => 'Others']; @endphp
  <x-page-header title="PM" :sub="$kind === 'all' ? 'All reports' : $tabs[$kind]" :back="route('home')">
    @can('module', ['service', 'edit'])<a href="{{ $kind === 'all' ? route('service.new') : route('service.reports.create', ['kind' => $kind]) }}" class="btn white">+ New {{ InspectionReport::KINDS[$kind] ?? 'report' }}</a>@endcan
  </x-page-header>
  <div class="section lift">
    <nav class="u-tabs panel-tabs" id="kind-tabs" style="gap:18px" aria-label="Report kinds">
      @foreach ($tabs as $k => $label)
        <a href="{{ route('service.reports', ['kind' => $k]) }}" @class(['on' => $kind === $k])>{{ $label }} <small class="muted">{{ $counts[$k] ?? 0 }}</small>@if (($waiting[$k] ?? collect())->isNotEmpty())<span class="chip red tab-wait">{{ $waiting[$k]->count() }} waiting</span>@endif</a>
      @endforeach
    </nav>
    <script>
      // Phone: the tabs scroll sideways, so bring the open one into view.
      (() => {
        const nav = document.getElementById('kind-tabs'), on = nav.querySelector('.on');
        nav.scrollLeft += on.getBoundingClientRect().left - nav.getBoundingClientRect().left - 16;
      })();
    </script>
    <form method="get" action="{{ route('service.reports') }}" class="panel g-tools" style="margin-top:14px">
      <input type="hidden" name="kind" value="{{ $kind }}">
      <label class="field">Search<input type="search" name="q" value="{{ $f['q'] }}" placeholder="Report no., machine, client, site" autocomplete="off"></label>
      <label class="field">From<input type="date" name="from" value="{{ $f['from'] }}"></label>
      <label class="field">To<input type="date" name="to" value="{{ $f['to'] }}"></label>
      <label class="field">Type
        <select name="type"><option value="">All types</option><option value="awp" @selected(request('type') === 'awp')>AWP</option><option value="boom_lift" @selected(request('type') === 'boom_lift')>Boom lift</option><option value="scissor_lift" @selected(request('type') === 'scissor_lift')>Scissor lift</option></select>
      </label>
      <label class="field">Status
        <select name="status"><option value="">All</option><option value="draft" @selected(request('status') === 'draft')>Draft</option><option value="completed" @selected(request('status') === 'completed')>Completed</option></select>
      </label>
      <button class="btn small" type="submit">Apply</button>
    </form>
    <x-flash />
    @if (($waiting[$kind] ?? collect())->isNotEmpty())
      {{-- DEMOB -> RI -> PDI -> Rental ready (zul 20 Dec): machines In service until these are done. --}}
      <div class="panel wait-panel fold open" id="wait-panel" data-kind="{{ $kind }}">
        <button type="button" class="fold-head" aria-expanded="true" aria-controls="wait-body"><h2>{{ $kind === 'receiving' ? 'Waiting for receiving inspection' : 'Waiting for pre-delivery inspection' }} <small class="muted">{{ $waiting[$kind]->count() }}</small></h2><span class="chev" aria-hidden="true"></span></button>
        <div class="fold-body" id="wait-body">
        <p class="muted" style="margin:0">{{ $kind === 'receiving' ? 'Demobbed machines. '.(ReadyRules::on('pdi') ? 'Once the RI is completed they move to Pre-Delivery Inspection.' : 'They become Rental ready once the RI is completed'.(ReadyRules::on('pm') ? ' (and no PM is overdue)' : '').'.')
          : 'Machines become Rental ready once the PDI is completed'.(ReadyRules::on('pm') ? ' (and no PM is overdue)' : '').'.'.($pdiDays ? ' A PDI older than '.$pdiDays.' has to be done again.' : '') }}</p>
        <ul class="wait-list">
          @foreach ($waiting[$kind] as $w)
            <li>
              <a @href('fleet.show', $w->machine->id)><strong>{{ $w->machine->unit_id }}</strong><small>{{ $w->machine->model }}</small></a>
              <span class="muted wait-why">{{ match ($w->stage) { 'ri' => 'Demobbed '.($w->since?->format('j M Y') ?? ''), 'pdi_old' => 'Last PDI over '.$pdiDays.' old', default => $w->since ? 'Since '.$w->since->format('j M Y') : 'No recent PDI' } }}</span>
              @can('module', ['service', 'edit'])
                @if ($w->draft)<a class="btn ghost small" href="{{ route('service.reports.edit', $w->draft) }}">Resume {{ $w->draft->report_no }}</a>
                @else<a class="btn small" href="{{ route('service.reports.create', ['kind' => $kind, 'machine' => $w->machine->id]) }}">Start {{ $kind === 'receiving' ? 'RI' : 'PDI' }}</a>@endif
              @endcan
            </li>
          @endforeach
        </ul>
        </div>
      </div>
      <script>
        // Open or closed is remembered on this device, separately for RI and PDI.
        (() => {
          const panel = document.getElementById('wait-panel'), head = panel.querySelector('.fold-head'), key = 'rt-wait-' + panel.dataset.kind;
          const show = (open) => { panel.classList.toggle('open', open); head.setAttribute('aria-expanded', open ? 'true' : 'false'); };
          try { if (localStorage.getItem(key) === 'closed') show(false); } catch (e) { /* private mode */ }
          head.addEventListener('click', () => {
            const open = !panel.classList.contains('open');
            show(open);
            try { localStorage.setItem(key, open ? 'open' : 'closed'); } catch (e) { /* private mode */ }
          });
        })();
      </script>
    @endif
    @if ($drafts && request('status') !== 'draft')
      <p class="notice"><strong>{{ $drafts }} draft {{ \Illuminate\Support\Str::plural('report', $drafts) }}</strong> not completed yet. <a class="link" href="{{ route('service.reports', ['kind' => $kind, 'status' => 'draft']) }}">Show drafts</a></p>
    @endif
    <div class="table-wrap">
      <table class="jobs">
        <thead><tr><x-sort-th key="no" label="Report" /><x-sort-th key="date" label="Date" /><x-sort-th key="unit" label="Machine" /><x-sort-th key="kind" label="Kind" />
          <th class="wide">Client / site</th><x-sort-th key="hours" label="Hours" class="wide num" /><th class="wide">Inspected by</th></tr></thead>
        <tbody>
          @forelse ($reports as $r)
            <tr data-href="{{ $r->isDraft() && auth()->user()->can('module', ['service', 'edit']) ? route('service.reports.edit', $r) : route('service.reports.show', $r) }}">
              <td class="nowrap"><a href="{{ route('service.reports.show', $r) }}"><strong>{{ $r->report_no ?? '#'.$r->id }}</strong></a>@if ($r->isDraft())<small><span class="chip orange">Draft</span></small>@endif</td>
              <td class="nowrap">{{ $r->report_date?->format('j M Y') ?? '–' }}</td>
              <td class="nowrap"><strong>{{ $r->unitLabel() }}</strong><small>{{ $r->modelName() ?? '' }}</small></td>
              <td class="nowrap"><span class="chip">{{ InspectionReport::KINDS[$r->kind] ?? $r->kind }}</span><small>{{ $r->combined_pm_id ? 'Combined with PM' : \Illuminate\Support\Str::limit($r->inspection_type, 28) }}</small></td>
              <td class="wide clip-cell">{{ $r->customer ?: '–' }}<small>{{ $r->site_location }}</small></td>
              <td class="wide num nowrap">{{ $r->hourmeter !== null ? number_format($r->hourmeter, 1) : '–' }}</td>
              <td class="wide">{{ $r->inspected_by_name ?: '–' }}</td>
            </tr>
          @empty
            <tr><td colspan="7" class="muted empty">No reports match.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <x-pager :p="$reports" />
  </div>
  <script>
    document.addEventListener('click', (e) => { const row = e.target.closest('tr[data-href]'); if (row && !e.target.closest('a, button')) window.location = row.dataset.href; });
  </script>
@endsection
