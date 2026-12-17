@extends('layouts.app', ['title' => 'Service reports'])
@php use App\Models\InspectionReport; @endphp

@section('content')
  <x-page-header title="Service reports" :sub="$kind ? InspectionReport::KINDS[$kind].' reports' : 'PM, PDI, Receiving and other inspections'" :back="route('service')" />
  <div class="section lift">
    <form method="get" action="{{ route('service.reports') }}" class="panel g-tools">
      @if ($kind)<input type="hidden" name="kind" value="{{ $kind }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $f['q'] }}" placeholder="Report no., machine, client, site" autocomplete="off"></label>
      <label class="field">From<input type="date" name="from" value="{{ $f['from'] }}"></label>
      <label class="field">To<input type="date" name="to" value="{{ $f['to'] }}"></label>
      <label class="field">Type
        <select name="type"><option value="">Boom and scissor</option><option value="boom_lift" @selected(request('type') === 'boom_lift')>Boom lift</option><option value="scissor_lift" @selected(request('type') === 'scissor_lift')>Scissor lift</option></select>
      </label>
      <button class="btn small" type="submit">Apply</button>
    </form>
    <nav class="seg-tabs" style="margin-top:14px">
      <a href="{{ route('service.reports') }}" @class(['on' => ! $kind])>All <b>{{ $counts->sum() }}</b></a>
      @foreach (InspectionReport::KINDS as $k => $label)
        <a href="{{ route('service.reports', ['kind' => $k]) }}" @class(['on' => $kind === $k])>{{ $label }} <b>{{ $counts[$k] ?? 0 }}</b></a>
      @endforeach
    </nav>
    <div class="table-wrap">
      <table class="jobs">
        <thead><tr><x-sort-th key="no" label="Report" /><x-sort-th key="date" label="Date" /><x-sort-th key="unit" label="Machine" /><x-sort-th key="kind" label="Kind" />
          <th class="wide">Client / site</th><x-sort-th key="hours" label="Hours" class="wide num" /><th class="wide">Inspected by</th></tr></thead>
        <tbody>
          @forelse ($reports as $r)
            <tr data-href="{{ route('service.reports.show', $r) }}">
              <td class="nowrap"><a href="{{ route('service.reports.show', $r) }}"><strong>{{ $r->report_no ?? '#'.$r->id }}</strong></a></td>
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
