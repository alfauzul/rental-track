@extends('layouts.app', ['title' => 'Drivers'])
@php use App\Models\Vehicle; @endphp

@section('content')
  <x-page-header title="Drivers" :sub="$drivers->count().' drivers'.($companies->count() ? ' from '.$companies->count().' transport companies' : '')">
    <a href="{{ route('vehicles') }}" class="btn white ghostish">Vehicles</a>
    @can('module', ['master|move', 'edit'])<a href="{{ route('drivers.create') }}" class="btn white">+ Add driver</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('drivers') }}" class="panel g-tools">
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Name, phone, plate or IC" autocomplete="off"></label>
      <label class="field">Company
        <select name="company" onchange="this.form.submit()"><option value="">All companies</option>@foreach ($companies as $co)<option value="{{ $co }}" @selected($company === $co)>{{ $co }}</option>@endforeach</select>
      </label>
      <button class="btn small" type="submit">Search</button>
      @if ($q || $company)<a class="btn ghost small" href="{{ route('drivers') }}">Clear</a>@endif
    </form>
    <x-flash />

    @if ($typed->isNotEmpty())
      @can('module', ['master|move', 'edit'])
        <div class="notice warn">Typed in on MOB/DEMOB but not in this list:
          @foreach ($typed as $t)<a class="link-inline" href="{{ route('drivers.create', ['name' => $t->name]) }}">{{ $t->name }} ({{ $t->n }}) +</a>@if (! $loop->last), @endif @endforeach
        </div>
      @endcan
    @endif

    <div class="table-wrap">
      <table class="jobs">
        <thead><tr>
          <x-sort-th key="name" label="Driver" /><th>Phone</th><x-sort-th key="company" label="Company" class="wide" /><x-sort-th key="plate" label="Lorry" />
          <x-sort-th key="trips" label="Trips" class="wide num" /><x-sort-th key="last" label="Last trip" class="wide" />
        </tr></thead>
        <tbody>
          @forelse ($drivers as $d)
            @php $veh = $d->plate_no ? $plates->get(Vehicle::plateKey($d->plate_no)) : null; @endphp
            <tr data-href="{{ route('drivers.show', $d) }}">
              <td><a href="{{ route('drivers.show', $d) }}"><strong>{{ $d->name }}</strong></a>@if ($d->company)<small class="phone-only">{{ $d->company }}</small>@endif</td>
              <td class="nowrap">@if ($d->phone)<a class="link-inline" href="tel:{{ preg_replace('/[^0-9+]/', '', $d->phone) }}">{{ $d->phone }}</a>@else – @endif</td>
              <td class="wide">{{ $d->company ?? '–' }}</td>
              <td class="nowrap">@if ($veh)<a class="link-inline" href="{{ route('vehicles.show', $veh) }}">{{ $d->plate_no }}</a>@if ($veh->vehicle_type)<small>{{ $veh->vehicle_type }}</small>@endif @else{{ $d->plate_no ?? '–' }}@endif</td>
              <td class="wide num">{{ $d->trips ?: '–' }}</td>
              <td class="wide nowrap">{{ $d->last_trip ? \Carbon\Carbon::parse($d->last_trip)->format('j M Y') : '–' }}</td>
            </tr>
          @empty
            <tr><td colspan="6" class="muted empty">No drivers match.@can('module', ['master|move', 'edit']) <a class="link-inline" href="{{ route('drivers.create', ['name' => $q]) }}">Add {{ $q ?: 'a driver' }} ›</a>@endcan</td></tr>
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
