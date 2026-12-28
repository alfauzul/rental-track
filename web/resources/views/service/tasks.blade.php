@extends('layouts.app', ['title' => 'Workshop tasks'])
@php use App\Http\Controllers\ServiceController; @endphp

@section('content')
  <style>
    table.jobs td.task-cell { white-space: normal; min-width: 170px; max-width: 460px; }
    table.jobs td.task-cell small, table.jobs td .last-update { display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    table.jobs td .last-update { color: var(--muted); font-size: 12px; margin-top: 2px; }
    /* Machine label, type box, dropdown, then the match note. */
    .panel.task-tools { display: grid; grid-template-columns: 1fr; column-gap: 10px; row-gap: 6px; align-items: center; font-size: 14px; font-weight: 600; }
    .task-tools .field { display: contents; }
    .task-tools .lbl { grid-row: 1; grid-column: 1 / -1; }
    .task-tools .select-search { grid-row: 2; grid-column: 1 / -1; }
    .task-tools select { grid-row: 3; grid-column: 1; }
    .task-tools .select-search-note { grid-row: 4; grid-column: 1 / -1; }
    #task-results.loading { opacity: .55; transition: opacity .15s; }
  </style>
  <x-page-header title="Workshop tasks" :sub="\App\Support\ReadyRules::on('task') ? 'An open task shows the machine as In service' : 'Repairs and other work on machines'" :back="route('home')">
    @can('module', ['service', 'edit'])<a href="{{ route('service.tasks.create', array_filter(['machine' => $machine])) }}" class="btn white">+ Add task</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('service.tasks') }}" class="panel task-tools" id="task-filter">
      <input type="hidden" name="tab" value="{{ $tab === 'open' ? '' : $tab }}">
      @if (request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
      @if ($q)<input type="hidden" name="q" value="{{ $q }}">@endif
      <label class="field"><span class="lbl">Machine</span>
        <select name="machine" data-search="Type machine ID or model to search">
          <option value="">All machines</option>
          @foreach ($machines as $m)<option value="{{ $m->id }}" @selected($machine === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}</option>@endforeach
        </select>
      </label>
      <noscript><button class="btn small" type="submit">Show</button></noscript>
    </form>
    <x-flash />

    <div id="task-results">
      @php $keep = array_filter(['q' => $q ?: null, 'machine' => $machine]); @endphp
      <nav class="seg-tabs" style="margin-top:14px">
        @foreach (ServiceController::TASK_TABS as $key => $label)
          <a href="{{ route('service.tasks', $keep + array_filter(['tab' => $key === 'open' ? null : $key])) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
        @endforeach
      </nav>
      <div class="table-wrap">
        <table class="jobs">
          <thead><tr>
            <x-sort-th key="unit" label="Machine" />
            <x-sort-th key="task" label="Task" />
            <x-sort-th key="job" label="Rental job" class="wide" />
            <x-sort-th key="added" label="Added" />
            <x-sort-th key="target" :label="$tab === 'done' ? 'Done' : 'Target'" />
            <th></th>
          </tr></thead>
          <tbody>
            @forelse ($tasks as $t)
              <tr data-href="{{ route('service.tasks.show', $t) }}">
                <td class="nowrap">@if ($t->machine)<strong>{{ $t->machine->unit_id }}</strong><small>{{ $t->machine->model }}</small>@else – @endif</td>
                <td class="task-cell"><a href="{{ route('service.tasks.show', $t) }}"><strong>{{ $t->item }}</strong></a>@if ($t->description && $t->description !== $t->item)<small>{{ $t->description }}</small>@endif
                  @if ($t->visits_count)<span class="last-update">{{ $t->visits_count }} {{ Str::plural('attendance', $t->visits_count) }} · latest {{ \Carbon\Carbon::parse($t->visits_max_visited_at)->format('j M') }}</span>@endif
                  @if ($t->latestUpdate)<span class="last-update">{{ $t->updates_count }} {{ Str::plural('update', $t->updates_count) }} · latest {{ $t->latestUpdate->added_at?->format('j M') }}: {{ $t->latestUpdate->note ?: 'photos' }}</span>@endif</td>
                <td class="wide nowrap">@if ($t->job)<a class="link" href="{{ route('rental.show', $t->job) }}">{{ $t->job->number() }}</a><small>{{ $t->job->client->name ?? '' }}</small>@else – @endif</td>
                <td class="nowrap">{{ $t->added_at?->format('j M Y') ?? '–' }}<small>{{ $t->added_by }}</small></td>
                <td class="nowrap">@if ($tab === 'done'){{ $t->done_at?->format('j M Y') ?? '–' }}<small>{{ $t->done_by }}</small>@else<span @class(['due-text' => $t->target_date && $t->target_date->lt(today())])>{{ $t->target_date?->format('j M Y') ?? '–' }}</span>@endif</td>
                <td class="nowrap"><a class="btn ghost small" href="{{ route('service.tasks.show', $t) }}">Open ›</a></td>
              </tr>
            @empty
              <tr><td colspan="6" class="muted empty">No tasks here{{ $q ? ' for "'.$q.'"' : '' }}.</td></tr>
            @endforelse
          </tbody>
        </table>
      </div>
      <x-pager :p="$tasks" />
    </div>
  </div>
  <script>
    (() => {
      document.addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-href]');
        if (row && !e.target.closest('a, button, form')) window.location = row.dataset.href;
      });
      // Picking a machine (the box above the dropdown narrows the list as you type) refreshes the list without reloading the page.
      const form = document.getElementById('task-filter');
      const box = document.getElementById('task-results');
      let timer, ctrl;
      const refresh = async () => {
        const params = new URLSearchParams(new FormData(form));
        [...params.keys()].forEach((k) => { if (!params.get(k)) params.delete(k); });
        const url = form.action + (params.toString() ? '?' + params : '');
        ctrl?.abort(); ctrl = new AbortController();
        box.classList.add('loading');
        try {
          const res = await fetch(url, { signal: ctrl.signal, headers: { Accept: 'text/html' } });
          const doc = new DOMParser().parseFromString(await res.text(), 'text/html');
          const next = doc.getElementById('task-results');
          if (next) { box.innerHTML = next.innerHTML; history.replaceState(null, '', url); }
        } catch (err) { if (err.name !== 'AbortError') form.submit(); }
        box.classList.remove('loading');
      };
      // The machine box can pick a machine itself (one match), so check after every change or keystroke.
      let last = form.machine.value;
      const apply = () => { if (form.machine.value !== last) { last = form.machine.value; refresh(); } };
      form.machine.addEventListener('change', apply);
      form.addEventListener('input', () => setTimeout(apply, 0));
      form.addEventListener('submit', (e) => { e.preventDefault(); last = form.machine.value; refresh(); });
    })();
  </script>
@endsection
