@extends('layouts.base', ['title' => 'Confirm your email'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="header-row" style="justify-content:flex-start"><strong style="font-size:20px">Confirm your email</strong></div>
  </header>
  <div class="section">
    <div class="panel">
      <x-flash />
      @if ($staff)
        <p style="margin:0">Hi {{ $staff->name }}, use <strong>{{ $to }}</strong> for Rental Track from now on? You sign in with it, and password links go there.</p>
        <form method="post" action="{{ route('email.confirm.save') }}">
          @csrf
          <input type="hidden" name="t" value="{{ $token }}">
          <button class="btn" type="submit" style="width:100%">Confirm</button>
        </form>
      @else
        <p class="notice warn">This link no longer works. Links can be used once, for 60 minutes. To try again, open Profile and enter your new email.</p>
        <a class="link" href="{{ route('home') }}">Open Rental Track</a>
      @endif
    </div>
  </div>
@endsection
