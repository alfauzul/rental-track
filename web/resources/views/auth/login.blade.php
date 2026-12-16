@extends('layouts.base', ['title' => 'Sign in'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="brand"><small>EQUIP-INC</small><strong>Rental Track</strong></div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('login.attempt') }}" class="panel">
      @csrf
      <h2 style="margin:0">Sign in</h2>
      @if (session('status'))<p class="notice">{{ session('status') }}</p>@endif
      @if (session('error'))<p class="notice error">{{ session('error') }}</p>@endif
      @if ($errors->any())<p class="notice error">{{ $errors->first() }}</p>@endif
      <label class="field">Work email
        <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required placeholder="name@equip-inc.com">
      </label>
      <label class="field">Password
        <input type="password" name="password" autocomplete="current-password" required>
      </label>
      <button class="btn" type="submit">Sign in</button>
      <a href="{{ route('password.request') }}" style="color:var(--brand);font-weight:600;text-align:center;padding:8px">Forgot your password?</a>
      <p class="muted" style="margin:0;text-align:center">First time here? Tap "Forgot your password?" to set one.</p>
    </form>
  </div>
@endsection
