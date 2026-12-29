@php
  use Carbon\CarbonImmutable;
  // Shared by Schedule and the new-job availability step. $period: [start, end] being booked, or null.
  $period = $period ?? null;
  $bookParams = $bookParams ?? [];
  $days = $from->diffInDays($to) + 1;
  $today = CarbonImmutable::today();
  $col = fn ($d) => $from->diffInDays(CarbonImmutable::parse($d)->startOfDay(), false);
  $canBook = Gate::allows('module', ['rental', 'edit']);
  $months = [];
  for ($d = $from; $d->lte($to); $d = $d->addDay()) {
      $key = $d->format('M Y');
      $months[$key] = ($months[$key] ?? 0) + 1;
  }
@endphp
    <div class="g-legend">
      <span><i class="g-key confirmed"></i>Confirmed rental</span>
      <span><i class="g-key tentative"></i>Tentative</span>
      <span><i class="g-key late"></i>Ended, DEMOB not done</span>
      <span><i class="g-key pm"></i>PM due / overdue</span>
      <span><i class="g-key svc"></i>Open workshop task</span>
      <span><span class="pma-flag near">⚠</span> PMA near expiry</span>
      <span><span class="pma-flag expired">✕</span> PMA expired</span>
      <span><i class="g-key pma"></i>PMA expiry date</span>
      @if ($period)<span><i class="g-key sel"></i>Your rental period</span>@endif
      @if ($canBook)<span class="muted">{{ $period ? 'Tap a machine inside the blue band to book it for your dates, or any free day to start there.' : 'Tap a free day to book that machine.' }}</span>@endif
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
                <span @class(['we' => $d->isWeekend(), 'today' => $d->equalTo($today), 'sel' => $period && $d->betweenIncluded($period[0], $period[1])])><small>{{ substr($d->format('D'), 0, 1) }}</small>{{ $d->day }}</span>
              @endfor
            </div>
          </div>
        </div>
        @forelse ($rows as $r)
          @php
            $m = $r->machine;
            $busy = $r->jobs->where('status', 'confirmed')->map(fn ($j) => [$j->start_date->toDateString(), ($j->outUntil()->lt($j->end_date) ? $j->outUntil()->subDay() : $j->end_date)->toDateString()])
                ->when($r->late, fn ($c) => $c->push([$r->late->start_date->toDateString(), $today->toDateString()]))->values();
            $pmFrom = $r->pmDue && $r->pmDue->lte($to) ? max(0, $col($r->pmDue)) : null;
          @endphp
          <div class="g-row">
            <div class="g-unit">
              <div class="g-name"><strong>{{ $m->unit_id }}</strong><x-pma :machine="$m" />@if ($r->service)<i class="g-dot" title="Open workshop task"></i>@endif</div>
              <small>{{ $m->model ?? '–' }}</small>
            </div>
            <div class="g-track" @if ($canBook) data-machine="{{ $m->id }}" data-busy='@json($busy)' data-pm="{{ $r->pmDue?->toDateString() }}" @endif>
              @if ($pmFrom !== null)
                <span class="g-pm" style="left: calc(var(--w) * {{ $pmFrom }}); width: calc(var(--w) * {{ $days - $pmFrom }})" title="PM due {{ $r->pmDue->format('j M Y') }}. Can still be booked; PM can be done at site">{{ $r->pmDue->lt($from) ? 'PM overdue' : 'PM due' }}</span>
              @endif
              @php $pma = $m->pma_expiry && $m->monitored() ? $col($m->pma_expiry) : null; @endphp
              @if ($pma !== null && $pma >= 0 && $pma < $days)
                <span class="g-pma" style="left: calc(var(--w) * {{ $pma }}); width: var(--w)" title="PMA expires {{ $m->pma_expiry->format('j M Y') }}"></span>
              @endif
              @foreach ($r->jobs as $j)
                @continue($j->outUntil()->lt($from))
                @php
                  $s = max(0, $col($j->start_date));
                  $out = $j->outUntil(); // the bar stops on the day the DEMOB was done
                  $e = min($days - 1, $col($out));
                @endphp
                <a class="g-bar {{ $j->status }} @if ($col($j->start_date) < 0) cut-l @endif @if ($col($out) > $days - 1) cut-r @endif"
                   style="left: calc(var(--w) * {{ $s }}); width: calc(var(--w) * {{ $e - $s + 1 }})"
                   href="{{ route('rental.show', $j) }}"
                   title="{{ $j->number() }} · {{ $j->client->name ?? '–' }} · {{ $j->start_date->format('j M') }} – {{ $j->end_date->format('j M Y') }}{{ $j->status === 'tentative' ? ' (tentative)' : '' }}{{ $out->lt($j->end_date) ? ', back '.$out->format('j M Y') : '' }}">{{ $j->client->name ?? $j->number() }}</a>
              @endforeach
              @if ($r->late)
                @php $s = max(0, $col($r->late->end_date) + 1); $e = min($days - 1, $col($today)); @endphp
                @if ($e >= $s)
                  <a class="g-bar late" style="left: calc(var(--w) * {{ $s }}); width: calc(var(--w) * {{ $e - $s + 1 }})" href="{{ route('rental.show', $r->late) }}"
                     title="{{ $r->late->number() }} · {{ $r->late->client->name ?? '–' }} · ended {{ $r->late->end_date->format('j M Y') }}, DEMOB not done">!</a>
                @endif
              @endif
            </div>
          </div>
        @empty
          <p class="muted" style="padding:16px">No machines match.</p>
        @endforelse
        @if ($period)
          @php $ps = max(0, $col($period[0])); $pe = min($days - 1, $col($period[1])); @endphp
          @if ($pe >= $ps)<span class="g-period" style="left: calc(var(--unit) + var(--w) * {{ $ps }}); width: calc(var(--w) * {{ $pe - $ps + 1 }})" title="Your rental period"></span>@endif
        @endif
        @php $t = $col($today); @endphp
        @if ($t >= 0 && $t < $days)<span class="g-now" style="left: calc(var(--unit) + var(--w) * {{ $t }} + var(--w) / 2)"></span>@endif
      </div>
    </div>
  <script>
    // Start the chart scrolled so today is near the left edge.
    (() => { const now = document.querySelector('.g-period') || document.querySelector('.g-now'), wrap = document.querySelector('.g-wrap'); if (now && wrap) { const unit = parseFloat(getComputedStyle(document.querySelector('.gantt')).getPropertyValue('--unit')) || 150; wrap.scrollLeft = Math.max(0, now.offsetLeft - unit - 3 * 26); } })();
  </script>
  @if ($canBook)
    <script>
      (() => {
        const from = new Date('{{ $from->toDateString() }}T00:00:00');
        const W = () => parseFloat(getComputedStyle(document.querySelector('.gantt')).getPropertyValue('--w')) || 26;
        const iso = (d) => d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        const base = @json(route('rental.create'));
        const extra = @json((object) $bookParams);
        document.querySelectorAll('.g-track[data-machine]').forEach((track) => {
          track.addEventListener('click', (e) => {
            if (e.target.closest('a')) return;
            const day = new Date(from); day.setDate(day.getDate() + Math.floor((e.clientX - track.getBoundingClientRect().left) / W()));
            const d = iso(day);
            const busy = JSON.parse(track.dataset.busy || '[]');
            // Inside the period being booked and free for all of it: book exactly those dates.
            const ps = @json($period ? $period[0]->toDateString() : null), pe = @json($period ? $period[1]->toDateString() : null);
            if (ps && d >= ps && d <= pe && !busy.some(([s, en]) => s <= pe && en >= ps) ) {
              window.location = base + '?' + new URLSearchParams({ ...extra, machine: track.dataset.machine, start: ps, end: pe });
              return;
            }
            if (busy.some(([s, en]) => d >= s && d <= en)) return;
            // Up to a month, ending the day before the next booking or PM due.
            const end = new Date(day); end.setDate(end.getDate() + 29);
            const limits = busy.map(([s]) => s).filter((s) => s > d);
            limits.sort();
            if (limits.length) { const stop = new Date(limits[0] + 'T00:00:00'); stop.setDate(stop.getDate() - 1); if (stop < end) end.setTime(stop.getTime()); }
            window.location = base + '?' + new URLSearchParams({ ...extra, machine: track.dataset.machine, start: d, end: iso(end) });
          });
        });
      })();
    </script>
  @endif
