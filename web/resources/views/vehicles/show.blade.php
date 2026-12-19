@extends('layouts.app', ['title' => $vehicle->plate_no])
@php $photos = $vehicle->photos(); @endphp

@section('content')
  <x-page-header :title="$vehicle->plate_no" :sub="trim(($vehicle->vehicle_type ? $vehicle->vehicle_type.' · ' : '').$total.' '.($total === 1 ? 'trip' : 'trips'))" :back="route('vehicles')">
    @can('module', ['master|move', 'edit'])<a href="{{ route('vehicles.edit', $vehicle) }}" class="btn white">Edit</a>@endcan
  </x-page-header>
  <div class="section lift">
    <x-flash />
    @if ($photos)
      <div class="photo-strip">
        @foreach ($photos as $p)<a href="{{ $p }}" target="_blank" rel="noopener"><img src="{{ $p }}" alt="{{ $vehicle->plate_no }} photo {{ $loop->iteration }}" loading="lazy"></a>@endforeach
      </div>
    @endif
    <div class="grid-2">
      <div class="panel">
        <h2>Vehicle</h2>
        <dl class="facts">
          <dt>Plate no.</dt><dd>{{ $vehicle->plate_no }}</dd>
          <dt>Type</dt><dd>{{ $vehicle->vehicle_type ?? '–' }}</dd>
          <dt>Tonne</dt><dd>{{ $vehicle->tonne ? rtrim(rtrim(number_format($vehicle->tonne, 1), '0'), '.').' tonne' : '–' }}</dd>
          <dt>Dimension</dt><dd>{{ $vehicle->dimension ?? '–' }}</dd>
        </dl>
        @if (! $photos)<p class="muted" style="margin:0">No photos yet.@can('module', ['master|move', 'edit']) <a class="link-inline" href="{{ route('vehicles.edit', $vehicle) }}">Add photos ›</a>@endcan</p>@endif
      </div>
      <div class="panel">
        <h2>Drivers</h2>
        @forelse ($drivers as $d)
          <div class="row" @if ($loop->first) style="border-top:0" @endif>
            <a class="link-inline" href="{{ route('drivers.show', $d) }}"><strong>{{ $d->name }}</strong></a>
            @if ($d->phone)<a class="btn ghost small" href="tel:{{ preg_replace('/[^0-9+]/', '', $d->phone) }}"><x-icon name="call" :size="16" color="currentColor" />{{ $d->phone }}</a>@endif
          </div>
        @empty
          <p class="muted" style="margin:0">No driver has this as their usual lorry. Set it on the driver's page.</p>
        @endforelse
      </div>
    </div>

    <h2 class="list-title">Trips</h2>
    <x-trips-table :trips="$trips" show="driver" />
  </div>
@endsection
