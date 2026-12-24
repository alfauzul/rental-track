@extends('layouts.app', ['title' => 'Team access'])
@php use App\Support\Access; @endphp

@section('content')
  <x-page-header title="Team access" :back="route('settings.access')" :sub="$counts['active'].' active · '.$counts['inactive'].' inactive'">
    <a class="btn white small" href="{{ route('team.create') }}">+ Add person</a>
  </x-page-header>
  <div class="section lift">
    <nav class="seg-tabs" aria-label="Team lists">
      <a href="{{ route('team') }}" @class(['on' => $show === 'active'])>Active <b>{{ $counts['active'] }}</b></a>
      <a href="{{ route('team', ['show' => 'inactive']) }}" @class(['on' => $show === 'inactive'])>Inactive <b>{{ $counts['inactive'] }}</b></a>
    </nav>
    <x-flash />
    <div class="panel list" style="padding:4px 16px">
      @forelse ($people as $p)
        <a href="{{ route('team.show', $p) }}">
          <span class="who"><span class="clip">{{ $p->name }}</span><span class="muted clip">{{ $p->email ?: 'No email' }}{{ $p->active && ! $p->password ? ' · no password yet' : '' }}</span></span>
          <span class="muted">{{ Access::ROLES[$p->role] ?? $p->role }} ›</span>
        </a>
      @empty
        <p class="muted empty">Nobody here.</p>
      @endforelse
    </div>
  </div>
@endsection
