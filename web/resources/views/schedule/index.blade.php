@extends('layouts.app', ['title' => 'Schedule'])
@php
  use Carbon\CarbonImmutable;
  $days = $from->diffInDays($to) + 1;
  $today = CarbonImmutable::today();
  $nav = fn (array $extra) => route('schedule', array_filter(['from' => $from->toDateString(), 'weeks' => $weeks, 'model' => $model, 'type' => $type, 'q' => $q, 'free' => $free ? 1 : null] + $extra, fn ($v) => $v !== null && $v !== ''));
  $col = fn ($d) => $from->diffInDays(CarbonImmutable::parse($d)->startOfDay(), false);
  $canBook = Gate::allows('module', ['rental', 'edit']);
  // Month bands for the header.
  $months = [];
  for ($d = $from; $d->lte($to); $d = $d->addDay()) {
      $key = $d->format('M Y');
      $months[$key] = ($months[$key] ?? 0) + 1;
  }
@endphp

@section('content')
  <x-page-header title="Schedule" :sub="$from->format('j M').' – '.$to->format('j M Y').' · '.$rows->count().' machines'" />
  <div class="section lift">
    <form method="get" action="{{ route('schedule') }}" class="panel g-tools">
      <div class="g-nav">
        <a class="btn ghost small" href="{{ $nav(['from' => $from->subWeeks($weeks > 4 ? 4 : 2)->toDateString()]) }}" aria-label="Earlier">‹ Earlier</a>
        <a class="btn ghost small" href="{{ $nav(['from' => null]) }}">Today</a>
        <a class="btn ghost small" href="{{ $nav(['from' => $from->addWeeks($weeks > 4 ? 4 : 2)->toDateString()]) }}" aria-label="Later">Later ›</a>
      </div>
      <input type="hidden" name="from" value="{{ $from->toDateString() }}">
      <label class="field">Model
        <input name="model" list="models" value="{{ $model }}" autocomplete="off" placeholder="All models">
        <datalist id="models">@foreach ($models as $mo)<option value="{{ $mo }}">@endforeach</datalist>
      </label>
      <label class="field">Type
        <select name="type"><option value="">All types</option>@foreach (\App\Http\Controllers\ScheduleController::TYPES as $k => $l)<option value="{{ $k }}" @selected($type === $k)>{{ $l }}</option>@endforeach</select>
      </label>
      <label class="field">Unit<input name="q" value="{{ $q }}" placeholder="e.g. EB48" autocomplete="off"></label>
      <label class="field">Show
        <select name="weeks">@foreach (\App\Http\Controllers\ScheduleController::WEEKS as $w)<option value="{{ $w }}" @selected($weeks === $w)>{{ $w }} weeks</option>@endforeach</select>
      </label>
      <label class="check"><input type="checkbox" name="free" value="1" @checked($free)> Only machines with free days</label>
      <button class="btn small" type="submit">Apply</button>
    </form>

    <div class="g-legend">
      <span><i class="g-key confirmed"></i>Confirmed rental</span>
      <span><i class="g-key tentative"></i>Tentative</span>
      <span><i class="g-key pm"></i>PM due / overdue (can't book)</span>
      <span><i class="g-key svc"></i>Open workshop task</span>
      <span><span class="pma-flag near">⚠</span> PMA near expiry</span>
      <span><span class="pma-flag expired">✕</span> PMA expired</span>
      @if ($canBook)<span class="muted">Tap a free day to book that machine.</span>@endif
    </div>

    <div class="panel g-wrap">
      <div class="gantt" style="--days: {{ $days }}">
        <div class="g-head">
          <div class="g-unit g-corner">Machine</div>
          <div class="g-cal">
            <div class="g-months">@foreach ($months as $label => $n)<span style="width: calc(var(--w) * {{ $n }})">{{ $label }}</span>@endforeach</div>
            <div class="g-days">
              @for ($i = 0; $i < $days; $i++)
                @php $d = $from->addDays($i); @endphp
                <span @class(['we' => $d->isWeekend(), 'today' => $d->equalTo($today)])><small>{{ substr($d->format('D'), 0, 1) }}</small>{{ $d->day }}</span>
              @endfor
            </div>
          </div>
        </div>
        @forelse ($rows as $r)
          @php
            $m = $r->machine;
            $busy = $r->jobs->where('status', 'confirmed')->map(fn ($j) => [$j->start_date->toDateString(), $j->end_date->toDateString()])->values();
            $pmFrom = $r->pmDue && $r->pmDue->lte($to) ? max(0, $col($r->pmDue)) : null;
          @endphp
          <div class="g-row">
            <div class="g-unit">
              <div class="g-name"><strong>{{ $m->unit_id }}</strong><x-pma :machine="$m" />@if ($r->service)<i class="g-dot" title="Open workshop task"></i>@endif</div>
              <small>{{ $m->model ?? '–' }}</small>
            </div>
            <div class="g-track" @if ($canBook) data-machine="{{ $m->id }}" data-busy='@json($busy)' data-pm="{{ $r->pmDue?->toDateString() }}" @endif>
              @if ($pmFrom !== null)
                <span class="g-pm" style="left: calc(var(--w) * {{ $pmFrom }}); width: calc(var(--w) * {{ $days - $pmFrom }})" title="PM due {{ $r->pmDue->format('j M Y') }}: can't be booked until serviced">{{ $r->pmDue->lt($from) ? 'PM overdue' : 'PM due' }}</span>
              @endif
              @foreach ($r->jobs as $j)
                @php
                  $s = max(0, $col($j->start_date));
                  $e = min($days - 1, $col($j->end_date));
                @endphp
                <a class="g-bar {{ $j->status }} @if ($col($j->start_date) < 0) cut-l @endif @if ($col($j->end_date) > $days - 1) cut-r @endif"
                   style="left: calc(var(--w) * {{ $s }}); width: calc(var(--w) * {{ $e - $s + 1 }})"
                   href="{{ route('rental.show', $j) }}"
                   title="{{ $j->number() }} · {{ $j->client->name ?? '–' }} · {{ $j->start_date->format('j M') }} – {{ $j->end_date->format('j M Y') }}{{ $j->status === 'tentative' ? ' (tentative)' : '' }}">{{ $j->client->name ?? $j->number() }}</a>
              @endforeach
            </div>
          </div>
        @empty
          <p class="muted" style="padding:16px">No machines match.</p>
        @endforelse
        @php $t = $col($today); @endphp
        @if ($t >= 0 && $t < $days)<span class="g-now" style="left: calc(var(--unit) + var(--w) * {{ $t }} + var(--w) / 2)"></span>@endif
      </div>
    </div>
  </div>

  <script>
    // Start the chart scrolled so today is near the left edge.
    (() => { const now = document.querySelector('.g-now'), wrap = document.querySelector('.g-wrap'); if (now && wrap) { const unit = parseFloat(getComputedStyle(document.querySelector('.gantt')).getPropertyValue('--unit')) || 150; wrap.scrollLeft = Math.max(0, now.offsetLeft - unit - 3 * 26); } })();
  </script>
  @if ($canBook)
    <script>
      (() => {
        const from = new Date('{{ $from->toDateString() }}T00:00:00');
        const W = () => parseFloat(getComputedStyle(document.querySelector('.gantt')).getPropertyValue('--w')) || 26;
        const iso = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        const base = @json(route('rental.create'));
        document.querySelectorAll('.g-track[data-machine]').forEach((track) => {
          track.addEventListener('click', (e) => {
            if (e.target.closest('a, .g-pm')) return;
            const day = new Date(from); day.setDate(day.getDate() + Math.floor((e.clientX - track.getBoundingClientRect().left) / W()));
            const d = iso(day);
            const busy = JSON.parse(track.dataset.busy || '[]');
            if (busy.some(([s, en]) => d >= s && d <= en)) return;
            if (track.dataset.pm && d >= track.dataset.pm) return;
            // Up to a month, ending the day before the next booking or PM due.
            const end = new Date(day); end.setDate(end.getDate() + 29);
            const limits = busy.map(([s]) => s).filter((s) => s > d);
            if (track.dataset.pm) limits.push(track.dataset.pm);
            limits.sort();
            if (limits.length) { const stop = new Date(limits[0] + 'T00:00:00'); stop.setDate(stop.getDate() - 1); if (stop < end) end.setTime(stop.getTime()); }
            window.location = base + '?' + new URLSearchParams({ machine: track.dataset.machine, start: d, end: iso(end) });
          });
        });
      })();
    </script>
  @endif
@endsection
