@extends('layouts.app', ['title' => 'Team access'])
@php use App\Support\Access; @endphp

@section('content')
  <header class="header" style="padding-bottom:24px">
    <div class="header-row"><strong style="font-size:20px">Team access</strong><a href="{{ route('profile') }}" class="avatar" aria-label="Back">‹</a></div>
  </header>
  <div class="section">
    <div class="panel list" style="padding:4px 16px">
      @foreach ($people as $p)
        <a href="{{ route('team.show', $p) }}">
          <span>{{ $p->name }}<br><span class="muted">{{ $p->email }}</span></span>
          <span class="muted">{{ $p->active ? Access::ROLES[$p->role] : 'Not active' }}{{ $p->active && ! $p->password ? ' · no password' : '' }} ›</span>
        </a>
      @endforeach
    </div>
  </div>
@endsection
