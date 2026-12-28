@extends('layouts.app', ['title' => $machine->unit_id])
@php
  use App\Http\Controllers\FleetController;
  use App\Support\Availability;
  use App\Models\RentalJob;
  $due = $machine->serviceDue;
  $state = $status?->state;
  $hours = $reading->hours ?? $machine->current_hourmeter;
  $pma = $machine->pmaState();
  $site = \App\Support\Depots::site($status);
  $depot = \App\Support\Depots::names()->get($machine->depot_id);
  $kinds = ['pm' => 'PM', 'pdi' => 'PDI', 'receiving' => 'Receiving', 'others' => 'Others'];
@endphp

@section('content')
  <x-page-header :title="$machine->unit_id" :sub="trim(($machine->model ?? '').' · '.(FleetController::TYPES[$machine->machine_type] ?? ''), ' ·')" :back="route('fleet')">
   @if ($machine->trashed())
    @can('module', ['master', 'edit'])<form method="post" action="{{ route('fleet.restore', $machine) }}">@csrf<button class="btn white" type="submit">Restore</button></form>@endcan
   @else
    @can('module', ['rental', 'edit'])@if ($state === 'ready')<a href="{{ route('rental.create', ['unit' => $machine->unit_id]) }}" class="btn white ghostish">Book</a>@endif @endcan
    @can('module', ['service', 'edit'])<a href="{{ route('service.calls.create', ['machine' => $machine->id]) }}" class="btn white ghostish">+ Service call</a>@endcan
    @can('module', ['master', 'edit'])<a href="{{ route('fleet.edit', $machine) }}" class="btn white">Edit</a>@endcan
   @endif
  </x-page-header>

  <div class="section lift">
    <x-flash />
    @if ($machine->trashed())<p class="notice warn">Deleted from the fleet on {{ $machine->deleted_at->format('j M Y') }}@if ($machine->deleted_by) by {{ $machine->deleted_by }}@endif. Its past jobs and service reports are kept.</p>@endif
    @if ($machine->trashed()) @elseif ($pma === 'expired')<p class="notice error">PMA expired on {{ $machine->pma_expiry->format('j M Y') }}.</p>
    @elseif ($pma === 'near')<p class="notice error">PMA expires on {{ $machine->pma_expiry->format('j M Y') }} ({{ today()->diffInDays($machine->pma_expiry) }} days).</p>@endif
    @if ($due?->overdue && ! $machine->trashed())<p class="notice warn">PM overdue: the last quarterly PM was {{ $due->last_pm_date?->format('j M Y') ?? 'not recorded' }}, due {{ $due->next_pm_due->format('j M Y') }}. It can still be booked; plan the PM at site.</p>@endif

    <div class="grid-2">
      <div class="panel">
        <div class="row" style="border-top:0;padding:0">
          <h2>Status</h2>
          @if ($state)<span class="chip {{ ['ready' => 'green', 'rented' => 'orange', 'service' => 'red'][$state] }}">{{ Availability::STATES[$state] }}</span>
          @else<span class="chip grey">{{ $machine->trashed() ? 'Deleted' : 'Inactive' }}</span>@endif
        </div>
        <dl class="facts">
          @if ($status && $status->jobs->first())
            @php $now = $status->jobs->first(); @endphp
            <dt>On rental</dt><dd><a class="link-inline" @href('rental.show', $now)>{{ $now->number() }}</a> · {{ $now->client->name ?? '–' }}<br><span class="muted">{{ $now->start_date->format('j M Y') }} – {{ $now->end_date->format('j M Y') }}</span></dd>
          @endif
          @if ($status?->note)<dt>Note</dt><dd>{{ $status->note }}</dd>@endif
          <dt>Next booking</dt><dd>@if ($next)<a class="link-inline" @href('rental.show', $next)>{{ $next->number() }}</a> · {{ $next->client->name ?? '–' }} · {{ $next->start_date->format('j M Y') }}@else – @endif</dd>
          <dt>Hourmeter</dt><dd>{{ $hours !== null ? number_format($hours, 1).' hrs' : '–' }}</dd>
          @if (! $machine->trashed()) @opens('schedule')<dt>Schedule</dt><dd><a class="link-inline" href="{{ route('schedule', ['q' => $machine->unit_id]) }}">See on the schedule ›</a></dd>@endopens @endif

        </dl>
      </div>
      <div class="panel">
        <h2>Service</h2>
        <dl class="facts">
          <dt>Last PM</dt><dd>@if ($due?->last_pm_date){{ $due->last_pm_date->format('j M Y') }}@if ($lastPm?->pmType()) · <strong>{{ $lastPm->pmType() }}</strong>@endif @if ($lastPm?->hourmeter) · {{ number_format($lastPm->hourmeter, 1) }} hrs @endif @if ($due->last_pm_report)<span class="muted">({{ $due->last_pm_report }})</span>@endif @else – @endif</dd>
          <dt>Next PM due</dt><dd>@if ($due?->next_pm_due)<span @class(['due-text' => $due->overdue])>{{ $due->next_pm_due->format('j M Y') }}</span>@if ($lastPm?->nextPmType()) · <strong>{{ $lastPm->nextPmType() }}</strong>@endif @else – @endif</dd>
          <dt>Latest hourmeter</dt><dd>@if ($hours !== null){{ number_format($hours, 1) }} hrs @if ($reading?->at)<span class="muted">(last recorded on {{ $reading->at->format('j M Y') }})</span>@endif @else – @endif</dd>
          <dt>Open tasks</dt><dd>{{ $tasks->where('done', false)->count() ?: 'None' }}</dd>
        </dl>
      </div>
    </div>

    <div class="grid-2">
      <div class="panel">
        <h2>Machine</h2>
        <dl class="facts">
          <dt>Unit</dt><dd>{{ $machine->unit_id }}</dd>
          <dt>Model</dt><dd>{{ $machine->model ?? '–' }}</dd>
          <dt>Serial no.</dt><dd>{{ $machine->serial_no ?? '–' }}</dd>
          <dt>Type</dt><dd>{{ FleetController::TYPES[$machine->machine_type] ?? '–' }}@if ($machine->boom_type) · {{ $machine->boom_type }}@endif</dd>
          <dt>Category</dt><dd>{{ $machine->category ?? '–' }}</dd>
          <dt>Engine</dt><dd>{{ $machine->engine_model ?? '–' }}</dd>
          <dt>Year made</dt><dd>{{ $machine->manufacture_year ?? '–' }}</dd>
          <dt>Ownership</dt><dd>{{ FleetController::OWNERSHIP[$machine->ownership] ?? '–' }}@if ($machine->own_date) · since {{ $machine->own_date->format('M Y') }}@endif</dd>
          @if ($machine->ownership === 'own_fleet')<dt>Depot</dt><dd>{{ $site !== null ? $site.' (rental site)' : ($depot ?? '–') }}</dd>@endif
          <dt>Status</dt><dd>{{ $machine->trashed() ? 'Deleted' : ($machine->hidden ? 'Inactive (left out of availability checks)' : 'Active') }}</dd>
          <dt>Fleet totals</dt><dd>{{ $machine->in_fleet && ! $machine->trashed() ? 'Counted' : 'Not counted' }}</dd>
        </dl>
      </div>
      <div class="panel">
        <h2>PMA and documents</h2>
        <dl class="facts">
          <dt>PMA no.</dt><dd>{{ $machine->pma_no ?? '–' }}</dd>
          <dt>PMA expiry</dt><dd>@if ($machine->pma_expiry)<span @class(['pma-past' => $machine->monitored() && $machine->pma_expiry->lt(today())])>{{ $machine->pma_expiry->format('j M Y') }}</span>@else – @endif<x-pma :machine="$machine" /></dd>
          @if ($machine->pma_renewal_status || $machine->pma_renewal_submitted)
            <dt>Renewal</dt><dd>{{ $machine->pma_renewal_status ?? '–' }}@if ($machine->pma_renewal_submitted) · submitted {{ $machine->pma_renewal_submitted->format('j M Y') }}@endif</dd>
          @endif
          @if ($machine->epassDays() !== null)<dt>MMHE e-Pass</dt><dd>{{ $machine->mmhe_epass_expiry->format('j M Y') }} <span @class(['due-text' => $machine->epassDays() < 0, 'muted' => $machine->epassDays() >= 0])>({{ lcfirst($machine->epassText()) }})</span></dd>@endif
        </dl>
        @php $docs = collect(\App\Http\Controllers\FleetController::DOCS)->filter(fn ($l, $f) => filled($machine->{$f}))->mapWithKeys(fn ($l, $f) => [$l => $machine->docUrl($f)])->all(); @endphp
        @if ($docs)
          <div class="links-list">@foreach ($docs as $label => $url)<a class="btn ghost small" href="{{ $url }}" target="_blank" rel="noopener">{{ $label }} ›</a>@endforeach</div>
        @else<p class="muted" style="margin:0">No documents linked.</p>@endif
      </div>
    </div>

    <div class="panel">
      <div class="row" style="border-top:0;padding:0"><h2>Rental history</h2><small class="muted">Latest 10</small></div>
      @forelse ($jobs as $j)
        <a class="row" @href('rental.show', $j)>
          <div><strong>{{ $j->client->name ?? '–' }}</strong><small>{{ $j->number() }} · {{ $j->site_name ?? '–' }}</small></div>
          <div class="right"><small>{{ $j->start_date->format('j M Y') }} – {{ $j->end_date->format('j M Y') }}</small>
            @php $ph = ($status->late ?? null)?->is($j) ? 'late' : $j->phase(); @endphp
            <small><span class="chip {{ ['late' => 'red', 'on_rent' => 'orange', 'upcoming' => '', 'ended' => 'grey', 'tentative' => 'grey', 'cancelled' => 'grey'][$ph] ?? 'grey' }}">{{ ['late' => 'DEMOB not done', 'on_rent' => 'On rent', 'upcoming' => 'Upcoming', 'ended' => 'Ended', 'tentative' => 'Tentative', 'cancelled' => 'Cancelled'][$ph] ?? $ph }}</span></small></div>
        </a>
      @empty
        <p class="muted">No rental jobs yet.</p>
      @endforelse
    </div>

    <div class="grid-2">
      <div class="panel">
        <div class="row" style="border-top:0;padding:0"><h2>Workshop tasks</h2><small class="muted">Open first, latest 8 @if (! $machine->trashed()) @can('module', ['service', 'edit'])· <a class="link" href="{{ route('service.tasks.create', ['machine' => $machine->id]) }}">+ Task</a>@endcan @endif</small></div>
        @forelse ($tasks as $t)
          <div class="row column">
            <div>@can('module', 'service')<a class="link" href="{{ route('service.tasks.show', $t->id) }}"><strong>{{ $t->item }}</strong></a>@else<strong>{{ $t->item }}</strong>@endcan @if ($t->done)<span class="chip green">Done</span>@else<span class="chip red">Open</span>@endif</div>
            @if ($t->description)<small>{{ $t->description }}</small>@endif
            <small>{{ $t->added_by ?? '–' }}@if ($t->added_at) · {{ \Carbon\Carbon::parse($t->added_at)->format('j M Y') }}@endif @if ($t->done && $t->done_at) · done {{ \Carbon\Carbon::parse($t->done_at)->format('j M Y') }}@endif</small>
          </div>
        @empty
          <p class="muted">No workshop tasks.</p>
        @endforelse
      </div>
      <div class="panel">
        <div class="row" style="border-top:0;padding:0"><h2>Service reports <small class="muted" style="font-weight:400">Latest 10</small></h2>
          <div class="view-toggle" style="margin:0" role="group" aria-label="Service reports shown" id="report-kind">
            <button type="button" data-kind="pm" aria-pressed="false">PM</button>
            <button type="button" data-kind="all" aria-pressed="true" class="on">All</button>
          </div>
        </div>
        @foreach ($reports as $list => $rows)
        <div data-reports="{{ $list }}" @if ($list !== 'all') hidden @endif>
        @forelse ($rows as $r)
          <div class="row">
            <div>@can('module', ['service'])<a class="link" href="{{ route('service.reports.show', $r->id) }}"><strong>{{ $r->report_no }}</strong></a>{!! ($r->status ?? null) === 'draft' ? ' <span class="chip orange">Draft</span>' : '' !!}@else<strong>{{ $r->report_no }}</strong>@endcan<small>{{ $kinds[$r->kind] ?? $r->kind }}{{ $r->inspection_type ? ' · '.$r->inspection_type : '' }}{{ $r->hourmeter !== null ? ' · '.number_format($r->hourmeter, 1).' h' : '' }}</small></div>
            <div class="right"><small>{{ \Carbon\Carbon::parse($r->report_date)->format('j M Y') }}</small>@if ($r->status !== 'draft' && $r->pdfLink())<small><a class="link-inline" href="{{ $r->pdfLink() }}" target="_blank" rel="noopener">PDF ›</a></small>@endif</div>
          </div>
        @empty
          <p class="muted">{{ $list === 'pm' ? 'No PM reports.' : 'No service reports.' }}</p>
        @endforelse
        </div>
        @endforeach
        <script>
          document.getElementById('report-kind').addEventListener('click', function (e) {
            var b = e.target.closest('button');
            if (!b) return;
            this.querySelectorAll('button').forEach(function (x) { x.classList.toggle('on', x === b); x.setAttribute('aria-pressed', x === b); });
            document.querySelectorAll('[data-reports]').forEach(function (d) { d.hidden = d.dataset.reports !== b.dataset.kind; });
          });
        </script>
      </div>
    </div>
  </div>
@endsection
