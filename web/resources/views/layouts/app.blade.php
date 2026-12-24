@extends('layouts.base')

@php
  $side = [
    ['home', 'Home', 'home'], ['rental', 'Rental', 'rental'], ['schedule', 'Schedule', 'cal'], ['fleet', 'Fleet', 'fleet'], ['mob', 'MOB', 'mob'], ['demob', 'DEMOB', 'demob'],
    ['services', 'All services', 'more'],
  ];
  // Side menu tooltips (update-90): route or group => what the page is for. Shown by public/js/side-tips.js.
  $tips = [
    'home' => 'Fleet numbers, today\'s work and your favourites.',
    'rental' => 'All rental jobs. Add, edit and follow each job.',
    'schedule' => 'See which machines are booked, and when.',
    'fleet' => 'All machines with their details, status and documents.',
    'mob' => 'Machines to deliver to site.',
    'demob' => 'Machines to collect from site.',
    'services' => 'Every page of the app in one place.',
    'mmhe' => 'MMHE jobs and the steps to finish before invoicing.',
    'group.service' => 'Service calls, PM, inspections and workshop tasks.',
    'service' => 'Service numbers at a glance and the latest open calls.',
    'service.calls' => 'Breakdowns and issues reported by clients.',
    'service.pma' => 'PMA expiry dates and machines to renew.',
    'service.new' => 'Start a new PM, PDI or receiving inspection report.',
    'service.reports' => 'PM, PDI and receiving inspection reports.',
    'service.due' => 'Machines with PM overdue or due soon.',
    'service.tasks' => 'Repair and maintenance work at the workshop.',
    'group.accounts' => 'Invoices, payments, credit notes and backcharges.',
    'accounts' => 'Invoices to issue and invoices already issued.',
    'credit-notes' => 'Credit for days not used after an early end date.',
    'payments' => 'Payments received from clients.',
    'back-charges' => 'Extra charges billed to clients.',
    'group.master' => 'Client, driver and vehicle records.',
    'clients' => 'Client companies and their details.',
    'drivers' => 'Drivers who deliver and collect machines.',
    'vehicles' => 'Lorries and their details.',
    'group.hr' => 'Leave, time off, timesheets and attendance.',
    'hr' => 'Your HR summary for today.',
    'hr.leave' => 'Apply for leave and check your balance.',
    'hr.timeoff' => 'Apply for time off and see your requests.',
    'hr.timesheet' => 'Timesheets by month with their approval status.',
    'hr.attendance' => 'Clock in, clock out and see this month\'s records.',
    'hr.approvals' => 'Requests waiting for your decision.',
    'hr.admin' => 'Staff records, monthly summary and HR reports.',
    'analysis' => 'Machine utilization, rental income and rental rates.',
    'settings' => 'App settings.',
    'notifications' => 'Your alerts, and which ones you want to get.',
    'profile' => 'Your phone, email, photo and password.',
  ];
@endphp

@section('frame')
  <div class="app">
    {{-- Desktop: side menu --}}
    <aside class="side" aria-label="Menu">
      <x-brand :href="route('home')" />
      <nav class="side-nav">
        @foreach ($side as [$route, $label, $icon])
          <a href="{{ route($route) }}" data-tip="{{ $tips[$route] }}" @class(['on' => request()->routeIs($route, $route.'.*')])><x-icon :name="$icon" :size="20" color="currentColor" />{{ $label }}</a>
        @endforeach
        @can('module', ['rental|accounts'])
          <a href="{{ route('mmhe') }}" data-tip="{{ $tips['mmhe'] }}" @class(['on' => request()->routeIs('mmhe', 'mmhe.*')])><x-icon name="ship" :size="20" color="currentColor" />MMHE</a>
        @endcan
        @can('module', ['service'])
          @php $svcOpen = request()->routeIs('service', 'service.*'); @endphp
          <details class="side-group" @if ($svcOpen) open @endif>
            <summary data-tip="{{ $tips['group.service'] }}" @class(['on' => $svcOpen])><x-icon name="service" :size="20" color="currentColor" />Service<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach ([['service', 'Overview', ['service']], ['service.calls', 'Service Call', ['service.calls*']], ['service.pma', 'PMA', ['service.pma']], ['service.new', '+PM (new job)', ['service.new', 'service.reports.create']], ['service.reports', 'PM reports', ['service.reports', 'service.reports.show']], ['service.due', 'Service Due', ['service.due']], ['service.tasks', 'Workshop tasks', ['service.tasks*']]] as [$r, $l, $on])
                <a href="{{ route($r) }}" data-tip="{{ $tips[$r] }}" @class(['on' => request()->routeIs(...$on)])>{{ $l }}</a>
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
            <summary data-tip="{{ $tips['group.accounts'] }}" @class(['on' => $accOpen])><x-icon name="invoice" :size="20" color="currentColor" />Accounts<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach ($accLinks as [$route, $label, $icon, $match])
                <a href="{{ route($route) }}" data-tip="{{ $tips[$route] }}" @class(['on' => request()->routeIs(...$match)])>{{ $label }}</a>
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
            <summary data-tip="{{ $tips['group.master'] }}" @class(['on' => $masterOpen])><x-icon name="client" :size="20" color="currentColor" />Clients &amp; transport<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach ($masterLinks as [$route, $label, $match])
                <a href="{{ route($route) }}" data-tip="{{ $tips[$route] }}" @class(['on' => request()->routeIs(...$match)])>{{ $label }}</a>
              @endforeach
            </div>
          </details>
        @endif
        @if (\App\Hr\Hr::isMember(auth()->user()))
          @php
            $hrOpen = request()->routeIs('hr', 'hr.*');
            $hrWaiting = $hrOpen ? \App\Hr\Hr::approvals(\App\Hr\Hr::person(auth()->user())) : 0;
          @endphp
          <details class="side-group" @if ($hrOpen) open @endif>
            <summary data-tip="{{ $tips['group.hr'] }}" @class(['on' => $hrOpen])><x-icon name="hr" :size="20" color="currentColor" />HR<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
            <div class="side-sub">
              @foreach (array_filter([['hr', 'Dashboard'], ['hr.leave', 'Leave'], ['hr.timeoff', 'Time Off'], \App\Hr\Hr::opensTimesheets(auth()->user()) ? ['hr.timesheet', 'Timesheet'] : null, ['hr.attendance', 'Attendance'],
                  \App\Hr\Hr::isBoss(auth()->user()) ? ['hr.approvals', 'Approvals'] : null, \App\Hr\Hr::seesAdmin(auth()->user()) ? ['hr.admin', 'HR Admin'] : null]) as [$r, $l])
                <a href="{{ route($r) }}" data-tip="{{ $tips[$r] }}" @class(['on' => request()->routeIs($r)])>{{ $l }}@if ($r === 'hr.approvals')<span class="side-count" data-hr-waiting @if (! $hrWaiting) hidden @endif>{{ $hrWaiting }}</span>@endif</a>
              @endforeach
            </div>
          </details>
        @endif
        @can('module', ['reports'])
          <a href="{{ route('analysis') }}" data-tip="{{ $tips['analysis'] }}" @class(['on' => request()->routeIs('analysis', 'rates*')])><x-icon name="chart" :size="20" color="currentColor" />Analysis</a>
        @endcan
        @if (\App\Support\Settings::pages(auth()->user()))
          <a href="{{ route('settings') }}" data-tip="{{ $tips['settings'] }}" @class(['on' => request()->routeIs('settings*')])><x-icon name="settings" :size="20" color="currentColor" />Settings</a>
        @endif
        @php $unread = \App\Support\Notify::unread(auth()->user()); @endphp
        <a href="{{ route('notifications') }}" data-tip="{{ $tips['notifications'] }}" @class(['on' => request()->routeIs('notifications*')])><x-icon name="bell" :size="20" color="currentColor" />Notifications @if ($unread)<span class="side-count">{{ $unread > 99 ? '99+' : $unread }}</span>@endif</a>
        <a href="{{ route('profile') }}" data-tip="{{ $tips['profile'] }}" @class(['on' => request()->routeIs('profile', 'password.*')])><x-icon name="user" :size="20" color="currentColor" />Profile</a>
      </nav>
      <div class="side-foot">
        <x-theme-toggle :label="true" class="side-link" data-tip="Switch between day and night colours." />
        <form method="post" action="{{ route('logout') }}">
          @csrf
          <button type="submit" class="side-link" data-tip="Sign out of the app on this device."><x-icon name="logout" :size="20" color="currentColor" />Sign out</button>
        </form>
        <div class="side-user">
          <x-avatar :person="auth()->user()" class="small" />
          <span>{{ auth()->user()->name }}<small>{{ \App\Support\Access::ROLES[auth()->user()->role] ?? '' }}</small></span>
        </div>
      </div>
    </aside>
    <script src="{{ asset('js/side-tips.js') }}?v=90" defer></script>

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
    @elseif (request()->routeIs('hr', 'hr.*'))
      {{-- Inside HR: Leave, Time Off, HR dashboard, Timesheet, Attendance (zul 22 Dec). The back arrow on the dashboard leads to the main Home. --}}
      @php $sheets = \App\Hr\Hr::opensTimesheets(auth()->user()); @endphp
      <nav class="tabs" aria-label="HR">
        <a href="{{ route('hr.leave') }}" @class(['on' => request()->routeIs('hr.leave')])><x-icon name="cal" :size="24" color="currentColor" />Leave</a>
        <a href="{{ route('hr.timeoff') }}" @class(['on' => request()->routeIs('hr.timeoff')])><x-icon name="hourglass" :size="24" color="currentColor" />Time Off</a>
        <a href="{{ route('hr') }}" @class(['home-btn', 'on' => request()->routeIs('hr')]) aria-label="HR dashboard"><span><x-icon name="home" :size="28" color="#fff" /></span>Dashboard</a>
        @if ($sheets)<a href="{{ route('hr.timesheet') }}" @class(['on' => request()->routeIs('hr.timesheet')])><x-icon name="clock" :size="24" color="currentColor" />Timesheet</a>@endif

        <a href="{{ route('hr.attendance') }}" @if (! $sheets) style="grid-column: span 2" @endif @class(['on' => request()->routeIs('hr.attendance')])><x-icon name="pin" :size="24" color="currentColor" />Attendance</a>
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
