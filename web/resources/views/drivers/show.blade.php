@extends('layouts.app', ['title' => $driver->name])

@section('content')
  <x-page-header :title="$driver->name" :sub="trim(($driver->company ? $driver->company.' · ' : '').$total.' '.($total === 1 ? 'trip' : 'trips'))" :back="route('drivers')">
    @can('module', ['master|move', 'edit'])<a href="{{ route('drivers.edit', $driver) }}" class="btn white">Edit</a>@endcan
  </x-page-header>
  <div class="section lift">
    <x-flash />
    <div class="grid-2">
      <div class="panel">
        <h2>Driver</h2>
        <dl class="facts">
          <dt>Phone</dt><dd>@if ($driver->phone)<a class="link-inline" href="tel:{{ preg_replace('/[^0-9+]/', '', $driver->phone) }}">{{ $driver->phone }}</a>@else – @endif</dd>
          <dt>IC no.</dt><dd>{{ $driver->ic_number ?? '–' }}</dd>
          <dt>Company</dt><dd>@if ($driver->company)<a class="link-inline" href="{{ route('drivers', ['company' => $driver->company]) }}">{{ $driver->company }}</a>@else – @endif</dd>
          <dt>Notes</dt><dd style="white-space:pre-line">{{ $driver->notes ?: '–' }}</dd>
        </dl>
        <x-contact-links :phone="$driver->phone" />
      </div>
      <div class="panel">
        <h2>Lorry</h2>
        @if ($vehicle)
          <a href="{{ route('vehicles.show', $vehicle) }}" class="vehicle-card">
            @if ($p = $vehicle->photos()[0] ?? null)<img src="{{ $p }}" alt="{{ $vehicle->plate_no }}" loading="lazy">@else<span class="vehicle-ph"><x-icon name="vehicle" :size="28" color="currentColor" /></span>@endif
            <span><strong>{{ $vehicle->plate_no }}</strong><small>{{ collect([$vehicle->vehicle_type, $vehicle->tonne ? rtrim(rtrim(number_format($vehicle->tonne, 1), '0'), '.').' tonne' : null])->filter()->implode(' · ') ?: 'Details not filled in' }}</small></span>
          </a>
        @elseif ($driver->plate_no)
          <p class="muted" style="margin:0">{{ $driver->plate_no }} is not in the vehicle list.@can('module', ['master|move', 'edit']) <a class="link-inline" href="{{ route('vehicles.create', ['plate' => $driver->plate_no]) }}">Add it ›</a>@endcan</p>
        @else
          <p class="muted" style="margin:0">No usual lorry set.</p>
        @endif
      </div>
    </div>

    <h2 class="list-title">Trips</h2>
    <x-trips-table :trips="$trips" show="vehicle" />
  </div>
@endsection
