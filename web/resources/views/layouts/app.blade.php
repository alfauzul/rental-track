@extends('layouts.base')

@section('frame')
  <div class="app" data-online-url="{{ route('online') }}">
    {{-- Desktop: side menu --}}
    <aside class="side" aria-label="Menu">
      <x-brand :href="route('home')" />
      <nav class="side-nav">
        {{-- Pages, texts and each person's own order: App\Support\SideMenu (update-91). --}}
        @foreach (\App\Support\SideMenu::for(auth()->user()) as $item)
          @php $on = request()->routeIs(...$item['match']); @endphp
          @if ($item['children'])
            <details class="side-group" @if ($on) open @endif>
              <summary data-tip="{{ $item['tip'] }}" @class(['on' => $on])><x-icon :name="$item['icon']" :size="20" color="currentColor" />{{ $item['label'] }}<span class="chev"><x-icon name="chev" :size="16" color="currentColor" /></span></summary>
              <div class="side-sub">
                @foreach ($item['children'] as $c)
                  <a href="{{ route($c['key']) }}" data-tip="{{ $c['tip'] }}" @class(['on' => request()->routeIs(...$c['match'])])>{{ $c['label'] }}<x-side-count :item="$c['key']" /></a>
                @endforeach
              </div>
            </details>
          @else
            <a href="{{ route($item['key']) }}" data-tip="{{ $item['tip'] }}" @class(['on' => $on])><x-icon :name="$item['icon']" :size="20" color="currentColor" />{{ $item['label'] }}<x-side-count :item="$item['key']" /></a>
          @endif
        @endforeach
      </nav>
      <div class="side-foot">
        <a href="{{ route('menu') }}" class="side-link" data-tip="Choose what this menu shows, and in what order."><x-icon name="sliders" :size="20" color="currentColor" />Customize menu</a>
        <x-theme-toggle :label="true" class="side-link" data-tip="Switch between day and night colours." />
        <form method="post" action="{{ route('logout') }}">
          @csrf
          <button type="submit" class="side-link" data-tip="Sign out of the app on this device."><x-icon name="logout" :size="20" color="currentColor" />Sign out</button>
        </form>
      </div>
      {{-- Always in view, however long the menu is: the photo carries the number of people online (update-103). --}}
      <a href="{{ route('profile') }}" class="side-user" data-tip="Your profile, and My Team: who is online now.">
        <span class="with-count"><x-avatar :person="auth()->user()" class="small" /><x-online-count /></span>
        <span>{{ auth()->user()->name }}<small>{{ \App\Support\Access::ROLES[auth()->user()->role] ?? '' }}</small></span>
      </a>
    </aside>
    <script src="{{ asset('js/side-tips.js') }}?v=90" defer></script>
    <script src="{{ asset('js/online.js') }}?v=103" defer></script>

    <main class="shell">
      @yield('content')
    </main>

    {{-- Phone: bottom bar with Home raised in the middle. Inside Service it switches to the service bar (zul 19 Dec). --}}
    @if (request()->routeIs('service', 'service.*') && \App\Support\Access::opens(auth()->user(), 'service'))
      @php $kind = request('kind'); @endphp
      <nav class="tabs" aria-label="Service" @unless (\App\Support\Access::opens(auth()->user(), 'service.new')) style="grid-template-columns: repeat(4, minmax(0, 1fr))" @endunless>
        <a href="{{ route('service.calls') }}" @class(['on' => request()->routeIs('service.calls*')])><x-icon name="call" :size="24" color="currentColor" />Service Call</a>
        <a href="{{ route('service.pma') }}" @class(['on' => request()->routeIs('service.pma')])><x-icon name="pma" :size="24" color="currentColor" />PMA</a>
        @opens('service.new')<a href="{{ route('service.new') }}" @class(['home-btn', 'bare', 'on' => request()->routeIs('service.new', 'service.reports.create')]) aria-label="New service job"><span><x-icon name="add" :size="28" color="#fff" /></span></a>@endopens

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
    {{-- Only pages this person can open (update-126). Home stays in the middle of whatever is left. --}}
    @php
      $tabs = array_values(array_filter([['rental', 'Rental'], ['mob', 'MOB'], ['demob', 'DEMOB'], ['service', 'Service']], fn ($t) => \App\Support\Access::opens(auth()->user(), $t[0])));
      array_splice($tabs, intdiv(count($tabs) + 1, 2), 0, [['home', 'Home']]);
    @endphp
    <nav class="tabs" aria-label="Main" style="grid-template-columns: repeat({{ count($tabs) }}, minmax(0, 1fr))">
      @foreach ($tabs as [$tab, $label])
        @if ($tab === 'home')
          <a href="{{ route('home') }}" @class(['home-btn', 'on' => request()->routeIs('home')]) aria-label="Home"><span><x-icon name="home" :size="28" color="#fff" /></span>Home</a>
        @else
          <a href="{{ route($tab) }}" @class(['on' => request()->routeIs($tab)])><x-icon :name="$tab" :size="24" color="currentColor" />{{ $label }}</a>
        @endif
      @endforeach
    </nav>
    @endif
  </div>
@endsection
