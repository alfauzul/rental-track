@extends('layouts.base')

@section('body')
  @yield('content')
  <nav class="tabs" aria-label="Main">
    @foreach ([['rental', 'Rental', 'rental'], ['mob', 'MOB', 'mob'], ['demob', 'DEMOB', 'demob'], ['service', 'Service', 'service']] as [$route, $label, $icon])
      <a href="{{ route($route) }}" @class(['on' => request()->routeIs($route)])><x-icon :name="$icon" :size="24" />{{ $label }}</a>
    @endforeach
  </nav>
@endsection
