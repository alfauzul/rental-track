@extends('layouts.base', ['title' => 'Set your password'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="header-row"><x-brand /><x-theme-toggle class="round" /></div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('password.store') }}" class="panel">
      @csrf
      <input type="hidden" name="token" value="{{ $token }}">
      <h2 style="margin:0">Set your password</h2>
      @if (session('error'))<p class="notice error">{{ session('error') }}</p>@endif
      @if ($errors->any())<p class="notice error">{{ $errors->first() }}</p>@endif
      <label class="field">Work email
        <input type="email" name="email" value="{{ old('email', $email) }}" autocomplete="username" required>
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
  </div>
@endsection
