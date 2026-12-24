@extends('layouts.app', ['title' => 'Settings'])
@php use App\Support\Access; @endphp

@section('content')
  <x-settings-head />
  <div class="section">
    <form method="post" action="{{ route('settings.access.update') }}" class="panel form" novalidate>
      @csrf
      <input type="hidden" name="role" value="{{ $role }}">
      <x-flash />
      <div>
        <h2 style="margin:0">Default access level</h2>
        <p class="muted" style="margin:4px 0 0">What each role can see and change. Staff on the default follow it straight away. Staff with custom access keep their own levels.</p>
      </div>
      <nav class="pills" aria-label="Role">
        @foreach (Access::ROLES as $key => $label)
          <a href="{{ route('settings.access', ['role' => $key]) }}" @class(['pill', 'on' => $key === $role]) @if ($key === $role) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
      </nav>
      <p class="muted" style="margin:0">{{ $people }} active {{ $people === 1 ? 'person has' : 'people have' }} the {{ Access::ROLES[$role] }} role{{ $custom ? ', '.$custom.' with custom access' : '' }}.</p>
      <div>
        @foreach (Access::roleModules() as $key => $m)
          <div class="row">
            <div><strong style="font-size:14px">{{ $m['name'] }}</strong><small>{{ $m['hint'] }}</small></div>
            <div class="seg" role="radiogroup" aria-label="{{ $m['name'] }}">
              @foreach (Access::LEVELS as $level => $levelLabel)
                <label><input type="radio" name="m[{{ $key }}]" value="{{ $level }}" @checked(old("m.$key", $levels[$key]) === $level)><span>{{ $levelLabel }}</span></label>
              @endforeach
            </div>
          </div>
        @endforeach
      </div>
      <p class="muted" style="margin:0;font-size:13px">HR Admin is not part of a role, because it opens everyone's leave and medical records. Set it for each person.</p>
      <div class="form-actions"><button class="btn" type="submit">Save {{ Access::ROLES[$role] }} default</button></div>
    </form>
    <div class="panel list" style="padding:4px 16px">
      @if ($hrAdmin)<a href="{{ route('hr.admin') }}">Add staff or set one person's access <span class="muted">HR Admin › Staff ›</span></a>@endif
      <a href="{{ route('team') }}">Team access <span class="muted">{{ $active }} active ›</span></a>
    </div>
  </div>
@endsection
