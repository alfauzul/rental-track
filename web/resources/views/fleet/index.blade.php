@extends('layouts.app', ['title' => 'Fleet'])
@php
  use App\Http\Controllers\FleetController;
  use App\Support\Availability;
  use App\Support\Depots;
  $keep = fn (array $extra) => route('fleet', array_filter($extra + ['tab' => $tab === 'all' ? null : $tab, 'type' => $type, 'owner' => $owner === 'own_fleet' ? null : $owner, 'model' => $model, 'category' => $category, 'depot' => $depot, 'q' => $q, 'sort' => request('sort'), 'dir' => request('dir')]));
  // The person's own columns (update-150); cross rent machines have no depot.
  $has = fn (string $c) => in_array($c, $cols, true) && ($c !== 'depot' || $owner === 'own_fleet');
@endphp

@section('content')
  <x-page-header title="Fleet" :sub="$counts['all'].' '.strtolower(Availability::OWNERS[$owner]).' machines · '.($counts['ready'] ?? 0).' rental ready · '.($counts['rented'] ?? 0).' on rental · '.($counts['service'] ?? 0).' in service'">
    @can('module', ['master', 'edit'])@if ($owner === 'own_fleet')<a href="{{ route('fleet.depots') }}" class="btn white ghostish depots-wide">Set depots</a>@endif <a href="{{ route('fleet.create') }}" class="btn white">+ Add machine</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('fleet') }}" class="panel g-tools">
      @if ($tab !== 'all')<input type="hidden" name="tab" value="{{ $tab }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Unit, model, category, serial or PMA no." autocomplete="off"></label>
      <label class="field">Model
        <input name="model" list="models" value="{{ $model }}" autocomplete="off" placeholder="All models">
        <datalist id="models">@foreach ($models as $mo)<option value="{{ $mo }}">@endforeach</datalist>
      </label>
      <label class="field">Category
        <select name="category"><option value="">All categories</option>@foreach ($categories as $c)<option value="{{ $c }}" @selected($category === $c)>{{ $c }}</option>@endforeach<option value="none" @selected($category === 'none')>Not set yet</option></select>
      </label>
      <label class="field">Type
        <select name="type"><option value="">All types</option>@foreach (FleetController::TYPES as $k => $l)<option value="{{ $k }}" @selected($type === $k)>{{ $l }}</option>@endforeach</select>
      </label>
      @if ($owner === 'own_fleet')<label class="field">Depot
        <select name="depot"><option value="">All depots</option>@foreach ($depots as $id => $name)<option value="{{ $id }}" @selected($depot === (string) $id)>{{ $name }}</option>@endforeach<option value="rental" @selected($depot === 'rental')>Rental site</option><option value="none" @selected($depot === 'none')>Not set yet</option></select>
      </label>@endif
      <div class="view-toggle pick-toggle" role="radiogroup" aria-label="Machines">
        @foreach (Availability::OWNERS as $k => $l)
          <label><input type="radio" name="owner" value="{{ $k }}" @checked($owner === $k) onchange="this.form.submit()"><span>{{ $l }}</span></label>
        @endforeach
      </div>
      <button class="btn small" type="submit">Apply</button>
      @if ($q || $model || $category || $type || $depot)<a class="btn ghost small" href="{{ route('fleet', array_filter(['tab' => $tab === 'all' ? null : $tab, 'owner' => $owner === 'own_fleet' ? null : $owner])) }}">Clear</a>@endif
      @if ($owner === 'own_fleet')@can('module', ['master', 'edit'])<a class="btn ghost small depots-narrow" href="{{ route('fleet.depots') }}">Set depots</a>@endcan @endif
    </form>

    <div class="tabs-row">
    <nav class="seg-tabs" aria-label="Fleet lists">
      @foreach ($tabs as $key => $label)
        <a href="{{ $keep(['tab' => $key === 'all' ? null : $key]) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] ?? 0 }}</b></a>
      @endforeach
    </nav>
    <x-column-picker table="fleet" />
    </div>
    <x-flash />

    <div class="table-wrap">
      <table @class(['jobs fleet-list', 'own-cols' => $ownCols])>
        <thead><tr>
          <x-sort-th key="unit" label="Unit" />
          @if ($has('model'))<x-sort-th key="model" label="Model" />@endif
          @if ($has('category'))<x-sort-th key="category" label="Category" class="wide" />@endif
          @if ($has('type'))<x-sort-th key="type" label="Type" class="wide" />@endif
          @if ($has('owner'))<x-sort-th key="owner" label="Ownership" class="wide own-col" />@endif
          @if ($has('status'))<x-sort-th key="status" label="Status" class="st-col" />@endif
          @if ($has('depot'))<x-sort-th key="depot" label="Depot" class="wide" />@endif
          @if ($has('hours'))<x-sort-th key="hours" label="Hourmeter" class="wide num hours-col" />@endif
          @if ($has('pma'))<x-sort-th key="pma" label="PMA expiry" class="wide" />@endif
          @if ($has('pm'))<x-sort-th key="pm" label="Next PM" class="wide" />@endif
        </tr></thead>
        <tbody>
          @forelse ($rows as $r)
            @php $m = $r->machine; $due = $m->serviceDue; $site = Depots::site($r); $place = $site ?? $depots->get($m->depot_id); @endphp
            <tr data-href="{{ route('fleet.show', $m) }}">
              <td class="nowrap"><a href="{{ route('fleet.show', $m) }}"><strong>{{ $m->unit_id }}</strong></a><x-pma :machine="$m" /><small>{{ $m->serial_no }}</small>@if (! $has('model') && $has('category') && $m->category)<small class="narrow-only">{{ $m->category }}</small>@endif @if (! $has('status') && $has('depot') && $place)<small class="narrow-only">{{ $place }}</small>@endif</td>
              @if ($has('model'))<td>{{ $m->model ?? '–' }}@if ($m->category && $has('category'))<small class="narrow-only">{!! preg_replace('/(?=Electric|Diesel)/', '<wbr>', e($m->category)) !!}</small>@endif</td>@endif
              @if ($has('category'))<td class="wide">{{ $m->category ?? '–' }}</td>@endif
              @if ($has('type'))<td class="wide">{{ FleetController::TYPES[$m->machine_type] ?? '–' }}</td>@endif
              @if ($has('owner'))<td class="wide own-col">{{ FleetController::OWNERSHIP[$m->ownership] ?? '–' }}</td>@endif
              @if ($has('status'))<td class="st-col"><span class="chip {{ ['ready' => 'green', 'rented' => 'orange', 'service' => 'red'][$r->state] ?? 'grey' }}">{{ Availability::STATES[$r->state] ?? ucfirst($r->state) }}</span>
                @if ($r->state === 'deleted')<small>{{ $m->deleted_at->format('j M Y') }}@if ($m->deleted_by) by {{ $m->deleted_by }}@endif</small>@endif
                @if ($r->state === 'rented' && ($r->late ?? null) && $r->jobs->first()?->is($r->late))<small class="due-text" title="{{ $r->late->client->name ?? '' }}">ended {{ \App\Models\RentalJob::day($r->late->end_date) }}, DEMOB not done</small>
                @elseif ($r->state === 'rented' && $r->jobs->first())<small title="{{ $r->jobs->first()->client->name ?? '' }}">until {{ \App\Models\RentalJob::day($r->jobs->first()->end_date) }}</small>@endif
                @if ($place && $has('depot'))<small class="narrow-only">{{ $place }}</small>@endif</td>@endif
              @if ($has('depot'))<td class="wide depot-cell">@if ($site){{ $site }}<small>Rental site</small>@else{{ $place ?? '–' }}@endif</td>@endif
              @if ($has('hours'))<td class="wide num nowrap hours-col">{{ $m->current_hourmeter !== null ? number_format($m->current_hourmeter, 1).' h' : '–' }}</td>@endif
              @if ($has('pma'))<td class="wide nowrap">@if ($m->pma_expiry)<span @class(['pma-past' => $m->monitored() && $m->pma_expiry->lt(today())])>{{ $m->pma_expiry->format('j M Y') }}</span>@else – @endif</td>@endif
              @if ($has('pm'))<td class="wide nowrap">@if ($due?->next_pm_due)<span @class(['due-text' => $due->overdue])>{{ $due->next_pm_due->format('j M Y') }}</span>@else – @endif</td>@endif
            </tr>
          @empty
            <tr><td colspan="10" class="muted empty">No machines match.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <script>
      document.addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-href]');
        if (row && !e.target.closest('a, button')) window.location = row.dataset.href;
      });
    </script>
  </div>
@endsection
