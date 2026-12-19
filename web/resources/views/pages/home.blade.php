@extends('layouts.app')
@php
  $pct = fn ($n, $total) => $total ? round($n / $total * 100).'%' : '';
  $favourites = [
    ['Rental', 'rental', route('rental')], ['MOB', 'mob', route('mob')], ['DEMOB', 'demob', route('demob')],
    ['Service Call', 'call', route('service.calls')], ['Invoice', 'invoice', route('accounts')], ['Schedule', 'cal', route('schedule')],
    ['Service', 'service', route('service')], ['More', 'more', route('services')],
  ];
@endphp

@section('content')
  <x-header />
  <section class="stats" aria-label="Fleet">
    <a class="card stat" href="{{ route('fleet', ['owner' => 'own_fleet']) }}"><span>Own fleet</span><strong>{{ $fleet->own_fleet }} units</strong><em>All depots</em></a>
    <a class="card stat" href="{{ route('fleet', ['tab' => 'ready', 'owner' => 'own_fleet']) }}"><span>Rental ready</span><strong>{{ $fleet->rental_ready }} units</strong><em>{{ $pct($fleet->rental_ready, $fleet->own_fleet) }}</em></a>
    <a class="card stat" href="{{ route('fleet', ['tab' => 'rented', 'owner' => 'own_fleet']) }}"><span>On rental</span><strong>{{ $fleet->on_rent }} units</strong><em>{{ $pct($fleet->on_rent, $fleet->own_fleet) }}</em></a>
    <a class="card stat" href="{{ route('fleet', ['tab' => 'service', 'owner' => 'own_fleet']) }}"><span>In service</span><strong>{{ $fleet->in_service }} units</strong><em>{{ $pct($fleet->in_service, $fleet->own_fleet) }}</em></a>
  </section>
  @if (session('status'))<div class="section"><p class="notice" style="margin:0">{{ session('status') }}</p></div>@endif
  <div class="section"><x-install-card :dismissable="true" /></div>

  <section class="section">
    <h2>Today for you</h2>
    <div class="today">
      @can('module', ['accounts'])
        <a href="{{ route('accounts') }}" class="warn"><strong>{{ $today->invoices_due }}</strong><span>Invoices due today</span></a>
      @endcan
      <a href="{{ route('mob') }}"><strong>{{ $today->mobs_today }}</strong><span>Mobs today</span></a>
      <a href="{{ route('demob') }}"><strong>{{ $today->demobs_today }}</strong><span>Demobs today</span></a>
    </div>
  </section>

  <section class="section">
    <h2>My favourites</h2>
    <div class="tiles">
      @foreach ($favourites as [$label, $icon, $href])
        <a href="{{ $href }}" class="tile"><i><x-icon :name="$icon" /></i>{{ $label }}</a>
      @endforeach
    </div>
  </section>
@endsection
