@extends('layouts.base')

@php
  $side = [
    ['home', 'Home', 'home'], ['rental', 'Rental', 'rental'], ['schedule', 'Schedule', 'cal'], ['fleet', 'Fleet', 'fleet'], ['mob', 'MOB', 'mob'], ['demob', 'DEMOB', 'demob'],
    ['services', 'All services', 'more'],
  ];
@endphp

@section('frame')
  <div class="app">
    {{-- Desktop: side menu --}}
    <aside class="side" aria-label="Menu">
      <x-brand :href="route('home')" />
      <nav class="side-nav">
        @foreach ($side as [$route, $label, $icon])
          <a href="{{ route($route) }}" @class(['on' => request()->routeIs($route, $route.'.*')])><x-icon :name="$icon" :size="20" color="currentColor" />{{ $label }}</a>
        @endforeach
        @can('module', ['service'])
          @php $svcOpen = request()->routeIs('service', 'service.*'); @endphp
          <details class="side-group" @if ($svcOpen) open @endif>
            <summary @class(['on' => $svcOpen])><x-icon name="service" :size="20" color="currentColor" />Service<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach ([['service', 'Overview', ['service']], ['service.calls', 'Service Call', ['service.calls*']], ['service.pma', 'PMA', ['service.pma']], ['service.new', '+PM (new job)', ['service.new', 'service.reports.create']], ['service.reports', 'PM reports', ['service.reports', 'service.reports.show']], ['service.due', 'Service Due', ['service.due']], ['service.tasks', 'Workshop tasks', ['service.tasks*']]] as [$r, $l, $on])
                <a href="{{ route($r) }}" @class(['on' => request()->routeIs(...$on)])>{{ $l }}</a>
              @endforeach
            </div>
          </details>
        @endcan
        @php
          $accLinks = array_filter([
            Gate::allows('module', ['accounts']) ? ['accounts', 'Invoices', 'invoice', ['accounts', 'accounts.*']] : null,
            Gate::allows('module', ['accounts']) ? ['credit-notes', 'Credit Notes', 'cn', ['credit-notes']] : null,
            Gate::allows('module', ['accounts']) ? ['payments', 'Payments', 'pay', ['payments']] : null,
            Gate::allows('module', ['back_charge']) ? ['back-charges', 'Backcharge', 'back', ['back-charges']] : null,
          ]);
          $accOpen = request()->routeIs('accounts', 'accounts.*', 'credit-notes', 'payments', 'back-charges');
        @endphp
        @if ($accLinks)
          <details class="side-group" @if ($accOpen) open @endif>
            <summary @class(['on' => $accOpen])><x-icon name="invoice" :size="20" color="currentColor" />Accounts<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach ($accLinks as [$route, $label, $icon, $match])
                <a href="{{ route($route) }}" @class(['on' => request()->routeIs(...$match)])>{{ $label }}</a>
              @endforeach
            </div>
          </details>
        @endif
        @php
          $masterLinks = array_filter([
            Gate::allows('module', ['master|rental']) ? ['clients', 'Clients', ['clients', 'clients.*']] : null,
            Gate::allows('module', ['master|move']) ? ['drivers', 'Drivers', ['drivers', 'drivers.*']] : null,
            Gate::allows('module', ['master|move']) ? ['vehicles', 'Vehicles', ['vehicles', 'vehicles.*']] : null,
          ]);
          $masterOpen = request()->routeIs('clients', 'clients.*', 'drivers', 'drivers.*', 'vehicles', 'vehicles.*');
        @endphp
        @if ($masterLinks)
          <details class="side-group" @if ($masterOpen) open @endif>
            <summary @class(['on' => $masterOpen])><x-icon name="client" :size="20" color="currentColor" />Clients &amp; transport<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach ($masterLinks as [$route, $label, $match])
                <a href="{{ route($route) }}" @class(['on' => request()->routeIs(...$match)])>{{ $label }}</a>
              @endforeach
            </div>
          </details>
        @endif
        @can('module', ['reports'])
          <a href="{{ route('analysis') }}" @class(['on' => request()->routeIs('analysis', 'rates*')])><x-icon name="chart" :size="20" color="currentColor" />Analysis</a>
        @endcan
        @can('admin')
          <a href="{{ route('team') }}" @class(['on' => request()->routeIs('team*')])><x-icon name="team" :size="20" color="currentColor" />Team access</a>
          <a href="{{ route('settings.accounts') }}" @class(['on' => request()->routeIs('settings.accounts*')])><x-icon name="settings" :size="20" color="currentColor" />Account settings</a>
          <a href="{{ route('settings.drive') }}" @class(['on' => request()->routeIs('settings.drive*')])><x-icon name="settings" :size="20" color="currentColor" />Google Drive</a>
        @endcan
        @php $unread = \App\Support\Notify::unread(auth()->user()); @endphp
        <a href="{{ route('notifications') }}" @class(['on' => request()->routeIs('notifications*')])><x-icon name="bell" :size="20" color="currentColor" />Notifications @if ($unread)<span class="side-count">{{ $unread > 99 ? '99+' : $unread }}</span>@endif</a>
        <a href="{{ route('profile') }}" @class(['on' => request()->routeIs('profile', 'password.*')])><x-icon name="user" :size="20" color="currentColor" />Profile</a>
      </nav>
      <div class="side-foot">
        <x-theme-toggle :label="true" class="side-link" />
        <form method="post" action="{{ route('logout') }}">
          @csrf
          <button type="submit" class="side-link"><x-icon name="logout" :size="20" color="currentColor" />Sign out</button>
        </form>
        <div class="side-user">
          <span class="avatar small">{{ auth()->user()->initials() }}</span>
          <span>{{ auth()->user()->name }}<small>{{ \App\Support\Access::ROLES[auth()->user()->role] ?? '' }}</small></span>
        </div>
      </div>
    </aside>

    <main class="shell">
      @yield('content')
    </main>

    {{-- Phone: bottom bar with Home raised in the middle. Inside Service it switches to the service bar (zul 19 Dec). --}}
    @if (request()->routeIs('service', 'service.*'))
      @php $kind = request('kind'); @endphp
      <nav class="tabs" aria-label="Service">
        <a href="{{ route('service.calls') }}" @class(['on' => request()->routeIs('service.calls*')])><x-icon name="call" :size="24" color="currentColor" />Service Call</a>
        <a href="{{ route('service.pma') }}" @class(['on' => request()->routeIs('service.pma')])><x-icon name="pma" :size="24" color="currentColor" />PMA</a>
        <a href="{{ route('service.new') }}" @class(['home-btn', 'bare', 'on' => request()->routeIs('service.new', 'service.reports.create')]) aria-label="New service job"><span><x-icon name="add" :size="28" color="#fff" /></span></a>
        <a href="{{ route('service.reports') }}" @class(['on' => request()->routeIs('service.reports', 'service.reports.show')])><x-icon name="pm" :size="24" color="currentColor" />PM</a>
        <a href="{{ route('service.due') }}" @class(['on' => request()->routeIs('service.due')])><x-icon name="cal" :size="24" color="currentColor" />Service Due</a>
      </nav>
    @else
    <nav class="tabs" aria-label="Main">
      <a href="{{ route('rental') }}" @class(['on' => request()->routeIs('rental')])><x-icon name="rental" :size="24" color="currentColor" />Rental</a>
      <a href="{{ route('mob') }}" @class(['on' => request()->routeIs('mob')])><x-icon name="mob" :size="24" color="currentColor" />MOB</a>
      <a href="{{ route('home') }}" @class(['home-btn', 'on' => request()->routeIs('home')]) aria-label="Home"><span><x-icon name="home" :size="28" color="#fff" /></span>Home</a>
      <a href="{{ route('demob') }}" @class(['on' => request()->routeIs('demob')])><x-icon name="demob" :size="24" color="currentColor" />DEMOB</a>
      <a href="{{ route('service') }}" @class(['on' => request()->routeIs('service', 'service.*')])><x-icon name="service" :size="24" color="currentColor" />Service</a>
    </nav>
    @endif
  </div>
@endsection
