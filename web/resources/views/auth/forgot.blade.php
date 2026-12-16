@extends('layouts.base', ['title' => 'Forgot your password?'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="header-row" style="justify-content:flex-start">
      <a href="{{ route('login') }}" aria-label="Back" class="icon-btn"><x-icon name="back_arrow" :size="22" color="#fff" /></a>
      <strong style="font-size:20px">Forgot your password?</strong>
    </div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('password.email') }}" class="panel">
      @csrf
      <p class="muted" style="margin:0">Also for your first sign-in. Enter your work email and we will email you a link to set your password.</p>
      @if (session('status'))<p class="notice">{{ session('status') }}</p>@endif
      @if (session('error'))<p class="notice error">{{ session('error') }}</p>@endif
      @if ($errors->any())<p class="notice error">{{ $errors->first() }}</p>@endif
      <label class="field">Work email
        <input type="email" name="email" value="{{ old('email') }}" autocomplete="username" required placeholder="name@equip-inc.com">
      </label>
      <button class="btn" type="submit">Email me a link</button>
    </form>
  </div>
@endsection
