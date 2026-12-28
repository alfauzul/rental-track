@extends('layouts.app')
@php
  $pct = fn ($n, $total) => $total ? round($n / $total * 100).'%' : '';
@endphp

@section('content')
  <x-header :flat="! $fleet" />
  {{-- Each number shows only to people who can open the page behind it (update-126). --}}
  @if ($fleet)
  <section class="stats" aria-label="Fleet">
    <a class="card stat" href="{{ route('fleet', ['owner' => 'own_fleet']) }}"><span>Own fleet</span><strong>{{ $fleet->own_fleet }} units</strong><em>All depots</em></a>
    <a class="card stat" href="{{ route('fleet', ['tab' => 'ready', 'owner' => 'own_fleet']) }}"><span>Rental ready</span><strong>{{ $fleet->rental_ready }} units</strong><em>{{ $pct($fleet->rental_ready, $fleet->own_fleet) }}</em></a>
    <a class="card stat" href="{{ route('fleet', ['tab' => 'rented', 'owner' => 'own_fleet']) }}"><span>On rental</span><strong>{{ $fleet->on_rent }} units</strong><em>{{ $pct($fleet->on_rent, $fleet->own_fleet) }}</em></a>
    <a class="card stat" href="{{ route('fleet', ['tab' => 'service', 'owner' => 'own_fleet']) }}"><span>In service</span><strong>{{ $fleet->in_service }} units</strong><em>{{ $pct($fleet->in_service, $fleet->own_fleet) }}</em></a>
  </section>
  @endif
  @if (session('status'))<div class="section"><p class="notice" style="margin:0">{{ session('status') }}</p></div>@endif
  @if (auth()->user()?->isAdmin() && $warning = \App\Backup\Backup::warning())
    <div class="section"><p class="notice warn" style="margin:0">{{ $warning }} <a class="link-inline" href="{{ route('settings.backup') }}">Open Backup</a></p></div>
  @endif
  <x-home-cards />
  <div class="section"><x-install-card :dismissable="true" /></div>

  @can('module', 'accounts|move|service')
  <section class="section">
    <h2>Today for you</h2>
    <div class="today">
      @can('module', ['accounts'])
        <a href="{{ route('accounts', ['jobs' => 'all']) }}" class="warn"><strong>{{ $today->invoices_due }}</strong><span>Invoices due today</span></a>
      @endcan
      @opens('mob')
      <a href="{{ route('mob') }}"><strong>{{ $today->mobs_today }}</strong><span>Mobs today</span></a>
      <a href="{{ route('demob') }}"><strong>{{ $today->demobs_today }}</strong><span>Demobs today</span></a>
      @endopens
    </div>
    @if ($overdue)
      <div class="today">
        <a href="{{ route('service.due', ['tab' => 'overdue']) }}" @class(['warn' => $overdue['pm']])><strong>{{ $overdue['pm'] }}</strong><span>PM Overdue</span></a>
        <a href="{{ route('service.reports', ['kind' => 'receiving']) }}" @class(['warn' => $overdue['ri']])><strong>{{ $overdue['ri'] }}</strong><span>RI Overdue</span></a>
        <a href="{{ route('service.reports', ['kind' => 'pdi']) }}" @class(['warn' => $overdue['pdi']])><strong>{{ $overdue['pdi'] }}</strong><span>PDI Overdue</span></a>
      </div>
    @endif
  </section>
  @endcan

  <section class="section">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:8px">
      <h2>My favourites</h2>
      <a href="{{ route('favourites') }}" class="btn ghost small" aria-label="Edit my favourites"><x-icon name="pencil" :size="16" color="var(--brand-ink)" />&nbsp;Edit</a>
    </div>
    <div class="tiles">
      @foreach ($favourites as $t)
        <a href="{{ $t['href'] }}" class="tile"><i><x-icon :name="$t['icon']" /></i>{{ $t['label'] }}</a>
      @endforeach
      <a href="{{ route('services') }}" class="tile"><i><x-icon name="more" /></i>More</a>
    </div>
  </section>
@endsection
