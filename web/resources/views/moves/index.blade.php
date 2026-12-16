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
    <div class="job-list">
      @forelse ($items as $m)
        <div @class(['job-card', 'card', 'due' => $m->isLate()])>
          <a href="{{ $m->job ? route('rental.show', $m->job) : '#' }}" class="job-top">
            <strong>{{ $m->machine->unit_id ?? '–' }}</strong>
            <span class="muted">{{ $m->status === 'done' ? 'Done '.($m->done_at ?? $m->planned_date)?->format('j M Y') : ($m->planned_date?->isToday() ? 'Today' : $m->planned_date?->format('D').', '.\App\Models\RentalJob::day($m->planned_date)) }}</span>
          </a>
          <div class="job-client">{{ $m->job->client->name ?? '–' }}</div>
          @php $place = $kind === 'mob' ? ($m->to_location ?? $m->job?->site_name) : ($m->from_location ?? $m->job?->site_name); @endphp
          @if ($place)<div class="muted clamp">{{ $kind === 'mob' ? 'To' : 'From' }}: {{ $place }}</div>@endif
          <div class="job-meta">
            <span>{{ \App\Models\RentalJob::TRANSPORT[$m->transport] ?? 'Transport not set' }}</span>
            @if ($m->status === 'done')<span>{{ $m->hourmeter !== null ? number_format($m->hourmeter, 1).' h' : 'No hourmeter' }}{{ $m->driver ? ' · '.$m->driver->name : '' }}</span>@endif
          </div>
          <div class="chips">
            @if ($m->isLate())<span class="chip orange">Late, planned {{ \App\Models\RentalJob::day($m->planned_date) }}</span>@endif
            @if ($m->status === 'planned')
              @can('module', ['move', 'edit'])<a class="btn small" href="{{ route('moves.edit', $m) }}">Mark done</a>@endcan
            @elseif ($m->canUndo())
              @can('module', ['move', 'edit'])<form method="post" action="{{ route('moves.undo', $m) }}" class="inline" onsubmit="return confirm('Undo this {{ \App\Models\Movement::KINDS[$m->kind] }}? It goes back to planned.')">@csrf<button class="btn ghost small" type="submit">Undo</button></form>@endcan
            @endif
          </div>
        </div>
      @empty
        <p class="muted empty">Nothing here.</p>
      @endforelse
    </div>
  </div>
@endsection
