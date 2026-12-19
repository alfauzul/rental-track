@extends('layouts.app', ['title' => 'Workshop tasks'])
@php use App\Http\Controllers\ServiceController; @endphp

@section('content')
  <style>table.jobs td .last-update { display: block; color: var(--muted); font-size: 12px; max-width: 360px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }</style>
  <x-page-header title="Workshop tasks" sub="An open task shows the machine as In service" :back="route('home')" />
  <div class="section lift">
    @can('module', ['service', 'edit'])
      <form method="post" action="{{ route('service.tasks.store') }}" class="panel form" novalidate>
        @csrf
        <h2>Add a task</h2>
        <div class="field-grid">
          <label class="field">Machine
            <select name="machine_id" required><option value="">Choose a machine</option>
              @foreach ($machines as $m)<option value="{{ $m->id }}" @selected((int) old('machine_id', request('machine')) === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}</option>@endforeach
            </select>
          </label>
          <label class="field">Task<input name="item" value="{{ old('item') }}" required placeholder="e.g. Replace hydraulic hose"></label>
          <label class="field">Target date<input type="date" name="target_date" value="{{ old('target_date') }}"></label>
        </div>
        <label class="field">Details<textarea name="description" rows="2">{{ old('description') }}</textarea></label>
        <div class="form-actions plain"><button class="btn" type="submit">Add task</button></div>
      </form>
    @endcan
    <form method="get" action="{{ route('service.tasks') }}" class="panel g-tools" style="margin-top:14px">
      @if ($tab !== 'open')<input type="hidden" name="tab" value="{{ $tab }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Machine or task" autocomplete="off"></label>
      <button class="btn small" type="submit">Search</button>
    </form>
    <nav class="seg-tabs" style="margin-top:14px">
      @foreach (ServiceController::TASK_TABS as $key => $label)
        <a href="{{ route('service.tasks', array_filter(['tab' => $key === 'open' ? null : $key, 'q' => $q ?: null])) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
      @endforeach
    </nav>
    <x-flash />
    <div class="table-wrap">
      <table class="jobs">
        <thead><tr><th>Machine</th><th>Task</th><th class="wide">Rental job</th><th>Added</th><th>{{ $tab === 'done' ? 'Done' : 'Target' }}</th><th></th></tr></thead>
        <tbody>
          @forelse ($tasks as $t)
            <tr data-href="{{ route('service.tasks.show', $t) }}">
              <td class="nowrap">@if ($t->machine)<a href="{{ route('fleet.show', $t->machine) }}"><strong>{{ $t->machine->unit_id }}</strong></a><small>{{ $t->machine->model }}</small>@else – @endif</td>
              <td><a href="{{ route('service.tasks.show', $t) }}"><strong>{{ $t->item }}</strong></a>@if ($t->description)<small>{{ $t->description }}</small>@endif
                @if ($t->latestUpdate)<span class="last-update">{{ $t->updates_count }} {{ Str::plural('update', $t->updates_count) }} · latest {{ $t->latestUpdate->added_at?->format('j M') }}: {{ $t->latestUpdate->note ?: 'photos' }}</span>@endif</td>
              <td class="wide nowrap">@if ($t->job)<a class="link" href="{{ route('rental.show', $t->job) }}">{{ $t->job->number() }}</a><small>{{ $t->job->client->name ?? '' }}</small>@else – @endif</td>
              <td class="nowrap">{{ $t->added_at?->format('j M Y') ?? '–' }}<small>{{ $t->added_by }}</small></td>
              <td class="nowrap">@if ($tab === 'done'){{ $t->done_at?->format('j M Y') ?? '–' }}<small>{{ $t->done_by }}</small>@else<span @class(['due-text' => $t->target_date && $t->target_date->lt(today())])>{{ $t->target_date?->format('j M Y') ?? '–' }}</span>@endif</td>
              <td class="nowrap">
                <a class="btn ghost small" href="{{ route('service.tasks.show', $t) }}">Open</a>
                @can('module', ['service', 'edit'])
                  <form method="post" action="{{ route('service.tasks.done', $t) }}" class="inline">@csrf<button class="btn ghost small" type="submit">{{ $t->done ? 'Reopen' : 'Mark done' }}</button></form>
                @endcan
              </td>
            </tr>
          @empty
            <tr><td colspan="6" class="muted empty">No tasks here.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <x-pager :p="$tasks" />
    <script>
      document.addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-href]');
        if (row && !e.target.closest('a, button, form')) window.location = row.dataset.href;
      });
    </script>
  </div>
@endsection
