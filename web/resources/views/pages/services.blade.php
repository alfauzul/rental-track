@extends('layouts.app', ['title' => 'All services'])
@php
  $groups = [
    'Operations' => [['Rental', 'rental', 'rental'], ['Add New Job', 'add', 'rental.create'], ['MOB', 'mob', 'mob'], ['DEMOB', 'demob', 'demob'], ['Schedule', 'cal', 'schedule'], ['Location Transfer', 'transfer', null]],
    'Service' => [['Service', 'service', 'service'], ['Service Call', 'call', 'service.calls'], ['PM due', 'pm', 'service.due'], ['PDI', 'pdi', ['service.reports', ['kind' => 'pdi']]], ['RI', 'ri', ['service.reports', ['kind' => 'receiving']]], ['PMA', 'pma', ['fleet', ['sort' => 'pma']]]],
    'Accounts' => [['Invoice', 'invoice', 'accounts'], ['Credit Note', 'cn', 'credit-notes'], ['Payments', 'pay', 'payments'], ['Back Charge', 'back', 'back-charges'], ['Rental Rate', 'rate', 'rates']],
    'Master data' => [['Fleet', 'fleet', 'fleet'], ['Client', 'client', 'clients'], ['Driver', 'driver', 'drivers'], ['Vehicle', 'vehicle', 'vehicles']],
    'MMHE' => [['MMHE', 'ship', null], ['Machine E-Pass', 'pass', null]],
    'Reports' => [['Analysis', 'chart', 'analysis'], ['Download', 'down', null]],
  ];
@endphp

@section('content')
  <header class="header" style="padding-bottom:24px">
    <div class="header-row">
      <strong style="font-size:22px">All services</strong>
      <a href="{{ route('home') }}" class="avatar" aria-label="Close">✕</a>
    </div>
  </header>
  <div class="section">
    <div class="panel">
      @foreach ($groups as $name => $tiles)
        <div style="display:flex;flex-direction:column;gap:14px">
          <h2 style="margin:0;font-size:17px">{{ $name }}</h2>
          <div class="tiles">
            @foreach ($tiles as [$label, $icon, $route])
              <a href="{{ is_array($route) ? route($route[0], $route[1]) : route($route ?? 'soon') }}" class="tile tint"><i><x-icon :name="$icon" /></i>{{ $label }}</a>
            @endforeach
          </div>
        </div>
      @endforeach
    </div>
  </div>
@endsection
