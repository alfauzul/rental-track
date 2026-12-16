@extends('layouts.base', ['title' => 'Sign in'])

@section('body')
  <header class="header" style="padding-bottom:40px">
    <div class="brand"><small>EQUIP-INC</small><strong>Rental Track</strong></div>
  </header>
  <div class="section">
    <form method="post" action="{{ route('login.redeem', $token) }}" class="panel">
      @csrf
      <h2 style="margin:0">Continue to Rental Track</h2>
      <button class="btn" type="submit">Sign in</button>
    </form>
  </div>
@endsection
