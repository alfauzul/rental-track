@extends('layouts.app', ['title' => 'Vehicles'])
@php use App\Models\Vehicle; @endphp

@section('content')
  <x-page-header title="Vehicles" :sub="$vehicles->count().' lorries'">
    <a href="{{ route('drivers') }}" class="btn white ghostish">Drivers</a>
    @can('module', ['master|move', 'edit'])<a href="{{ route('vehicles.create') }}" class="btn white">+ Add vehicle</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('vehicles') }}" class="panel g-tools">
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Plate no. or type" autocomplete="off"></label>
      <label class="field">Type
        <select name="type" onchange="this.form.submit()"><option value="">All types</option>@foreach ($types as $t)<option value="{{ $t }}" @selected($type === $t)>{{ $t }}</option>@endforeach</select>
      </label>
      <button class="btn small" type="submit">Search</button>
      @if ($q || $type)<a class="btn ghost small" href="{{ route('vehicles') }}">Clear</a>@endif
    </form>
    <x-flash />

    @if ($typed->isNotEmpty())
      @can('module', ['master|move', 'edit'])
        <div class="notice warn">Typed in on MOB/DEMOB but not in this list:
          @foreach ($typed as $t)<a class="link-inline" href="{{ route('vehicles.create', ['plate' => $t->plate]) }}">{{ $t->plate }} ({{ $t->n }}) +</a>@if (! $loop->last), @endif @endforeach
        </div>
      @endcan
    @endif

    <div class="vehicle-grid">
      @forelse ($vehicles as $v)
        @php $ds = $drivers->get(Vehicle::plateKey($v->plate_no), collect()); $photo = $v->photos()[0] ?? null; @endphp
        <a href="{{ route('vehicles.show', $v) }}" class="panel vehicle-tile">
          @if ($photo)<img src="{{ $photo }}" alt="{{ $v->plate_no }}" loading="lazy">@else<span class="vehicle-ph"><x-icon name="vehicle" :size="36" color="currentColor" /><small>No photo</small></span>@endif
          <div class="vehicle-body">
            <strong>{{ $v->plate_no }}</strong>
            <small>{{ collect([$v->vehicle_type, $v->tonne ? rtrim(rtrim(number_format($v->tonne, 1), '0'), '.').' t' : null, $v->dimension])->filter()->implode(' · ') ?: 'Type not set' }}</small>
            <small class="muted">{{ $ds->isNotEmpty() ? $ds->pluck('name')->implode(', ') : 'No driver linked' }}</small>
            <small class="muted">{{ $v->trips ? $v->trips.' '.($v->trips == 1 ? 'trip' : 'trips').' · last '.\Carbon\Carbon::parse($v->last_trip)->format('j M Y') : 'No trips yet' }}</small>
          </div>
        </a>
      @empty
        <p class="muted empty">No vehicles match.@can('module', ['master|move', 'edit']) <a class="link-inline" href="{{ route('vehicles.create', ['plate' => $q]) }}">Add {{ $q ?: 'a vehicle' }} ›</a>@endcan</p>
      @endforelse
    </div>
  </div>
@endsection
