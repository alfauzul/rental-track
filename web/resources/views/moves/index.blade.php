@extends('layouts.app', ['title' => $title])

@section('content')
  <x-page-header :title="$title" :sub="$counts['today'].' due today or late · '.$counts['upcoming'].' upcoming'" />
  <div class="section lift">
    <nav class="seg-tabs" aria-label="{{ $title }} lists">
      @foreach (\App\Http\Controllers\MovementController::TABS as $key => $label)
        <a href="{{ route($kind, ['tab' => $key]) }}" @class(['on' => $tab === $key])>{{ $label }}@isset($counts[$key]) <b>{{ $counts[$key] }}</b>@endisset</a>
      @endforeach
    </nav>
    <x-flash />
    <div class="table-wrap">
      <table class="jobs">
        <thead>
          <tr><th>Unit</th><th>Client</th><th class="wide">{{ $kind === 'mob' ? 'To' : 'From' }}</th><th class="wide">{{ $tab === 'done' ? 'Done' : 'Date' }}</th><th class="wide">{{ $tab === 'done' ? 'Hourmeter / driver' : 'Transport' }}</th><th></th></tr>
        </thead>
        <tbody>
          @forelse ($items as $m)
            @php
              $place = $kind === 'mob' ? ($m->to_location ?? $m->job?->site_name) : ($m->from_location ?? $m->job?->site_name);
              $when = $m->status === 'done' ? \App\Models\RentalJob::day($m->done_at ?? $m->planned_date) : ($m->planned_date?->isToday() ? 'Today' : $m->planned_date?->format('D').', '.\App\Models\RentalJob::day($m->planned_date));
            @endphp
            <tr @if ($m->job) data-href="{{ route('rental.show', $m->job) }}" @endif @class(['due' => $m->isLate()])>
              <td class="nowrap">@if ($m->job)<a href="{{ route('rental.show', $m->job) }}"><strong>{{ $m->machine->unit_id ?? '–' }}</strong></a>@else<strong>{{ $m->machine->unit_id ?? '–' }}</strong>@endif<x-pma :machine="$m->machine" /><small>{{ $m->job?->number() }}</small></td>
              <td class="client">{{ $m->job->client->name ?? '–' }}
                <small class="narrow-only">{{ $when }}{{ $kind === 'demob' && $m->status === 'done' && $m->to_location ? ' · to '.$m->to_location : '' }}</small>
                @if ($m->isLate())<span class="narrow-chips"><span class="chip orange">Late</span></span>@endif
              </td>
              <td class="wide clip-cell">{{ $place ?? '–' }}@if ($kind === 'demob' && $m->status === 'done' && $m->to_location)<small>To {{ $m->to_location }}</small>@endif</td>
              <td class="nowrap wide">{{ $when }}</td>
              <td class="wide">
                @if ($m->status === 'done'){{ $m->hourmeter !== null ? number_format($m->hourmeter, 1).' h' : 'No hourmeter' }}{{ $m->driverName() ? ' · '.$m->driverName() : '' }}
                @else{{ \App\Models\RentalJob::TRANSPORT[$m->transport] ?? 'Not set' }}@if ($m->driverName())<small>{{ $m->driverName() }}{{ $m->vehicleNo() ? ' · '.$m->vehicleNo() : '' }}</small>@endif @endif
              </td>
              <td class="nowrap num">
                @can('mark-moves')
                  @if ($m->status === 'planned')<a class="btn small" href="{{ route('moves.edit', $m) }}"><span class="wide-inline">Mark done</span><span class="narrow-inline">Done</span></a>
                  @elseif ($m->canUndo())<form method="post" action="{{ route('moves.undo', $m) }}" class="inline" onsubmit="return confirm('Undo this {{ \App\Models\Movement::KINDS[$m->kind] }}? It goes back to planned.')">@csrf<button class="btn ghost small" type="submit">Undo</button></form>@endif
                @endcan
              </td>
            </tr>
          @empty
            <tr><td colspan="6" class="muted empty">Nothing here.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <script>
      document.addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-href]');
        if (row && !e.target.closest('a, button, form')) window.location = row.dataset.href;
      });
    </script>
  </div>
@endsection
