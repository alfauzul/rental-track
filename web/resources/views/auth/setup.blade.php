@extends('layouts.base', ['title' => 'First admin password'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="brand"><small>EQUIP-INC</small><strong>Rental Track setup</strong></div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('setup.store') }}" class="panel">
      @csrf
      <h2 style="margin:0">Set the first admin password</h2>
      <p class="muted" style="margin:0">This page works only until one admin has a password.</p>
      @if ($errors->any())<p class="notice error">{{ $errors->first() }}</p>@endif
      <label class="field">Setup key (ADMIN_SETUP_KEY in .env)
        <input type="password" name="key" required>
      </label>
      <label class="field">Admin email
        <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required>
      </label>
      <label class="field">Password
        <input type="password" name="password" autocomplete="new-password" required minlength="8">
      </label>
      <label class="field">Password again
        <input type="password" name="password_confirmation" autocomplete="new-password" required minlength="8">
      </label>
      <button class="btn" type="submit">Set password</button>
    </form>
  </div>
@endsection
