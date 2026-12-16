@extends('layouts.base', ['title' => 'Sign in'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="brand"><small>EQUIP-INC</small><strong>Rental Track</strong></div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('login.send') }}" class="panel">
      @csrf
      <h2 style="margin:0">Sign in</h2>
      <p class="muted" style="margin:0">We email you a sign-in link. No password needed.</p>
      @if ($sent)<p class="notice">Check {{ $sent }} for the sign-in link. It works once, for 15 minutes.</p>@endif
      @if ($error)<p class="notice error">{{ $error }}</p>@endif
      @error('email')<p class="notice error">{{ $message }}</p>@enderror
      <label class="field">Work email
        <input type="email" name="email" value="{{ old('email') }}" autocomplete="email" required placeholder="name@equip-inc.com">
      </label>
      <button class="btn" type="submit">Email me a sign-in link</button>
    </form>
  </div>
@endsection
