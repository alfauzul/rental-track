@extends('layouts.base', ['title' => 'Change password'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="header-row" style="justify-content:flex-start">
      @unless ($forced)
        <a href="{{ route('profile') }}" aria-label="Back" class="icon-btn"><x-icon name="back_arrow" :size="22" color="#fff" /></a>
      @endunless
      <strong style="font-size:20px">{{ $forced ? 'Choose your password' : 'Change password' }}</strong>
    </div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('password.update') }}" class="panel">
      @csrf
      @if ($forced)<p class="notice">You signed in with a temporary password. Choose your own to continue.</p>@endif
      @if ($errors->any())<p class="notice error">{{ $errors->first() }}</p>@endif
      <label class="field">{{ $forced ? 'Temporary password' : 'Current password' }}
        <input type="password" name="current_password" autocomplete="current-password" required>
      </label>
      <label class="field">New password
        <input type="password" name="password" autocomplete="new-password" required minlength="8">
      </label>
      <label class="field">New password again
        <input type="password" name="password_confirmation" autocomplete="new-password" required minlength="8">
      </label>
      <p class="muted" style="margin:0">At least 8 characters, with letters and numbers.</p>
      <button class="btn" type="submit">Save password</button>
    </form>
    @if ($forced)
      <form method="post" action="{{ route('logout') }}" style="text-align:center">@csrf<button type="submit" class="link-danger">Sign out</button></form>
    @endif
  </div>
@endsection
