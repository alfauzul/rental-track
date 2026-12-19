@extends('layouts.app', ['title' => 'Service reports'])
@php use App\Models\InspectionReport; @endphp

@section('content')
  @php $tabs = ['pm' => 'Preventive Maintenance', 'receiving' => 'Receiving Inspection', 'pdi' => 'Pre-Delivery Inspection', 'others' => 'Others']; @endphp
  <x-page-header title="PM" :sub="$tabs[$kind]" :back="route('home')">
    @can('module', ['service', 'edit'])<a href="{{ route('service.reports.create', ['kind' => $kind]) }}" class="btn white">+ New {{ InspectionReport::KINDS[$kind] }}</a>@endcan
  </x-page-header>
  <div class="section lift">
    <nav class="u-tabs panel-tabs" aria-label="Report kinds">
      @foreach ($tabs as $k => $label)
        <a href="{{ route('service.reports', ['kind' => $k]) }}" @class(['on' => $kind === $k])>{{ $label }} <small class="muted">{{ $counts[$k] ?? 0 }}</small></a>
      @endforeach
    </nav>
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
              <td class="nowrap"><strong>{{ $r->machine->unit_id ?? '–' }}</strong><small>{{ $r->machine->model ?? '' }}</small></td>
              <td class="nowrap"><span class="chip">{{ InspectionReport::KINDS[$r->kind] ?? $r->kind }}</span><small>{{ \Illuminate\Support\Str::limit($r->inspection_type, 28) }}</small></td>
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
