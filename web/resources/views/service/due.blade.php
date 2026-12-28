@extends('layouts.app', ['title' => 'PM due'])
@php use App\Http\Controllers\ServiceController; @endphp

@section('content')
  <x-page-header title="Service Due" :sub="'PM overdue or due within 30 days. Own fleet, active machines; next PM = '.\App\Support\ReadyRules::count(\App\Support\ReadyRules::pmMonths(), 'month').' after the last quarterly PM.'" :back="route('home')" />
  <div class="section lift">
    <form method="get" action="{{ route('service.due') }}" class="panel g-tools">
      @if ($tab !== 'due')<input type="hidden" name="tab" value="{{ $tab }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Machine ID or model" autocomplete="off"></label>
      <button class="btn small" type="submit">Search</button>
    </form>
    <nav class="seg-tabs" style="margin-top:14px">
      @foreach (ServiceController::DUE_TABS as $key => $label)
        <a href="{{ route('service.due', array_filter(['tab' => $key === 'due' ? null : $key, 'q' => $q ?: null])) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
      @endforeach
    </nav>
    <div class="table-wrap">
      <table class="jobs">
        <thead><tr><th>Machine</th><th>Last PM</th><th>Next PM due</th><th class="num">Run hours since PM</th><th class="wide">Where</th></tr></thead>
        <tbody>
          @forelse ($rows as $r)
            @php $job = $jobs[$r->machine_id] ?? null; $next = $r->next_pm_due ? \Carbon\Carbon::parse($r->next_pm_due) : null; @endphp
            <tr data-href="{{ route('fleet.show', $r->machine_id) }}" @class(['due' => $job && $r->overdue])>
              <td class="nowrap"><a href="{{ route('fleet.show', $r->machine_id) }}"><strong>{{ $r->unit_id }}</strong></a><small>{{ $r->model }}</small></td>
              <td class="nowrap">{{ $r->last_pm_date ? \Carbon\Carbon::parse($r->last_pm_date)->format('j M Y') : 'Not recorded' }}<small>{{ $r->last_pm_report }}</small></td>
              <td class="nowrap">@if ($next)<span @class(['due-text' => $r->overdue])>{{ $next->format('j M Y') }}</span><small>{{ $r->overdue ? $next->diffInDays(today()).' days overdue' : 'in '.today()->diffInDays($next).' days' }}</small>@else – @endif</td>
              <td class="num nowrap">{{ $r->hours_since_pm !== null && $r->hours_since_pm >= 0 ? number_format($r->hours_since_pm, 0).' h' : '–' }}</td>
              <td class="nowrap wide">@if ($job)<span class="chip orange">On rent</span><small>{{ $job->client->name ?? '' }} · {{ $job->end_date->lt(today()) ? 'ended '.$job->end_date->format('j M').', DEMOB not done' : 'until '.$job->end_date->format('j M') }}</small>@else<span class="muted">Yard</span>@endif</td>
            </tr>
          @empty
            <tr><td colspan="5" class="muted empty">Nothing here.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
  <script>
    document.addEventListener('click', (e) => { const row = e.target.closest('tr[data-href]'); if (row && !e.target.closest('a, button')) window.location = row.dataset.href; });
  </script>
@endsection
