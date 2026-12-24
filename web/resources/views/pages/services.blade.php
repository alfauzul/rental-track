@extends('layouts.app', ['title' => 'All services'])

@section('content')
  <header class="header" style="padding-bottom:24px">
    <div class="header-row">
      <strong style="font-size:22px">All services</strong>
      <a href="{{ route('home') }}" class="avatar" aria-label="Close">✕</a>
    </div>
  </header>
  <div class="section">
    <div class="panel">
      @foreach (collect(\App\Support\Shortcuts::all())->groupBy('group', true) as $name => $tiles)
        @continue($name === 'HR' && ! \App\Hr\Hr::isMember(auth()->user()))
        @continue($name === 'Settings' && ! \App\Support\Settings::pages(auth()->user()))
        <div style="display:flex;flex-direction:column;gap:14px">
          <h2 style="margin:0;font-size:17px">{{ $name }}</h2>
          <div class="tiles">
            @foreach ($tiles as $t)
              <a href="{{ $t['href'] }}" class="tile tint"><i><x-icon :name="$t['icon']" /></i>{{ $t['label'] }}</a>
            @endforeach
          </div>
        </div>
      @endforeach
    </div>
  </div>
@endsection
