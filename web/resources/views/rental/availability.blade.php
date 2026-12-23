@extends('layouts.app', ['title' => 'New rental job'])
@php
  use App\Support\Availability;
  $q = fn (array $extra) => route('rental.create', array_filter($extra + ['start' => $start->toDateString(), 'end' => $end->toDateString(), 'model' => $model, 'category' => $category, 'unit' => $unit, 'owner' => $owner === 'own_fleet' ? null : $owner, 'ready' => $ready ? 1 : null, 'view' => $view === 'calendar' ? 'calendar' : null, 'copy' => $copy?->id, 'client' => request('client')]));
  $days = $start->diffInDays($end);
@endphp

@section('content')
  <x-page-header :title="$copy ? 'Duplicate '.$copy->number() : 'New rental job'" :sub="$copy ? 'Step 1: pick the machine for the copy' : 'Step 1: check which machines are free'" :back="$copy ? route('rental.show', $copy) : route('rental')">
    @unless ($copy)<a href="{{ route('rental.create', array_filter(['skip' => 1, 'client' => request('client')])) }}" class="btn white ghostish">Skip</a>@endunless
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('rental.create') }}" class="panel avail-form">
      <input type="hidden" name="view" value="{{ $view }}">
      @if (request('client'))<input type="hidden" name="client" value="{{ request('client') }}">@endif
      @if ($copy)
        <input type="hidden" name="copy" value="{{ $copy->id }}">
        <p class="notice" style="margin:0">Duplicating <a class="link" href="{{ route('rental.show', $copy) }}">{{ $copy->number() }}</a> · {{ $copy->client->name ?? '–' }} · {{ $copy->machine->unit_id ?? '–' }}. All job details are copied; pick another machine below.</p>
      @endif
      <div class="field-grid">
        <label class="field">Start date<input type="date" name="start" value="{{ $start->toDateString() }}" required></label>
        <label class="field">End date<input type="date" name="end" value="{{ $end->toDateString() }}" required></label>
      </div>
      <div class="field-grid avail-find">
        <label class="field">Machine category
          <select name="category"><option value="">All categories</option>@foreach ($categories->when($category && ! $categories->contains($category), fn ($c) => $c->push($category)) as $c)<option value="{{ $c }}" @selected($category === $c)>{{ $c }}</option>@endforeach</select>
        </label>
        <label class="field">Model
          <input name="model" list="models" value="{{ $model }}" autocomplete="off" placeholder="All models (type to search)">
          <datalist id="models">@foreach ($models as $mo)<option value="{{ $mo }}">@endforeach</datalist>
        </label>
        <label class="field">Machine ID
          <input name="unit" list="units" value="{{ $unit }}" autocomplete="off" placeholder="Any machine, e.g. EB48">
          <datalist id="units">@foreach ($units as $u)<option value="{{ $u }}">@endforeach</datalist>
        </label>
      </div>
      <div class="owner-toggle" role="radiogroup" aria-label="Machines">
          @foreach (\App\Support\Availability::OWNERS as $k => $l)
            <label><input type="radio" name="owner" value="{{ $k }}" @checked($owner === $k) onchange="this.form.submit()"><span>{{ $l }}</span></label>
          @endforeach
        </div>
      <label class="check avail-ready"><input type="checkbox" name="ready" value="1" @checked($ready) onchange="this.form.submit()"> Rental ready only</label>
      @if ($error)<p class="err" style="margin:0">{{ $error }}</p>@endif
      <div class="form-actions">
        @if ($model || $unit || $category)<a class="btn ghost" href="{{ $q(['model' => null, 'unit' => null, 'category' => null]) }}">Clear</a>@endif
        <button class="btn" type="submit">Check availability</button>
      </div>
    </form>

    <div class="view-toggle-wrap">
      <nav class="view-toggle" aria-label="View">
        <a href="{{ $q(['view' => null]) }}" @class(['on' => $view === 'list'])><x-icon name="rental" :size="16" color="currentColor" />List</a>
        <a href="{{ $q(['view' => 'calendar']) }}" @class(['on' => $view === 'calendar'])><x-icon name="cal" :size="16" color="currentColor" />Calendar</a>
      </nav>
    </div>

    @if ($searched && $view === 'calendar')
      <p class="muted avail-sum">{{ $start->format('j M Y') }} – {{ $end->format('j M Y') }} ({{ $days + 1 }} days){{ $category ? ' · '.$category : '' }}{{ $model ? ' · '.$model : '' }}{{ $unit ? ' · machine '.$unit : '' }}{{ ! $model && ! $unit && ! $category ? ' · all models' : '' }} · {{ $rows->count() }} {{ $ready ? 'rental ready ' : '' }}machines</p>
      @include('schedule._gantt', ['period' => [$start, $end], 'bookParams' => array_filter(['copy' => $copy?->id, 'client' => request('client')])])
    @elseif ($searched)
      <p class="muted avail-sum">{{ $start->format('j M Y') }} – {{ $end->format('j M Y') }} ({{ $days + 1 }} days){{ $category ? ' · '.$category : '' }}{{ $model ? ' · '.$model : '' }}{{ $unit ? ' · machine '.$unit : '' }}{{ ! $model && ! $unit && ! $category ? ' · all models' : '' }}:
        {{ $counts->get('ready', 0) }} rental ready, {{ $counts->get('service', 0) }} in service, {{ $counts->get('rented', 0) }} on rental.{{ $ready ? ' Showing rental ready only.' : '' }}</p>
      <div class="panel avail-list">
        @forelse ($rows as $r)
          @php
            $m = $r->machine;
            $overdue = (bool) $m->serviceDue?->overdue;
            $pick = $r->state !== 'rented' ? $q(['machine' => $m->id]) : null;
            $later = $r->freeFrom ? $q(['machine' => $m->id, 'start' => $r->freeFrom->toDateString(), 'end' => $r->freeFrom->addDays($days)->toDateString()]) : null;
          @endphp
          <div class="avail-row {{ $r->state }}">
            <span class="avail-dot" aria-hidden="true"><x-icon name="fleet" :size="22" color="#fff" /></span>
            <div class="avail-main">
              <small class="avail-state">{{ Availability::STATES[$r->state] }}</small>
              <div><strong>{{ $m->unit_id }}</strong><x-pma :machine="$m" /> <span class="muted">{{ $m->model }}{{ $m->category ? ' · '.$m->category : '' }}{{ $m->ownership === 'cross_rent' ? ' · cross rent' : '' }}</span></div>
              @if ($r->note)<small class="muted">{{ $r->note }}</small>@endif
              @foreach ($r->jobs as $j)
                <small><a class="link-inline" href="{{ route('rental.show', $j) }}">{{ $j->number() }}</a> · {{ $j->client->name ?? '–' }} · {{ $j->start_date->format('j M') }} – {{ $j->end_date->format('j M Y') }}</small>
              @endforeach
              @if ($r->freeFrom)<small class="avail-free">Free from {{ $r->freeFrom->format('j M Y') }}</small>@endif
            </div>
            <div class="avail-act">
              @if ($pick)<a class="btn small" href="{{ $pick }}">{{ $r->state === 'ready' ? 'Book' : 'Book anyway' }}</a>
              @elseif ($later)<a class="btn ghost small" href="{{ $later }}">Book from {{ $r->freeFrom->format('j M') }}</a>
              @endif
            </div>
          </div>
        @empty
          <p class="muted">No {{ $ready ? 'rental ready ' : '' }}machines{{ $category ? ' in '.$category : '' }}{{ $model ? ' of model '.$model : '' }}{{ $unit ? ' with ID '.$unit : '' }}.</p>
        @endforelse
      </div>
    @endif
  </div>
@endsection
