@extends('layouts.app', ['title' => 'Team access'])

@section('content')
  <x-person-header :person="$person" :back="route('team')" title="Team access" />
  <div class="section" style="margin-top:-40px">
    <x-access-form :person="$person" :levels="$levels" :defaults="$defaults" :can-edit="true" />
    @unless ($person->is(auth()->user()))
      <form method="post" action="{{ route('team.password', $person) }}" class="panel">
        @csrf
        <div>
          <h2 style="margin:0">Password</h2>
          <p class="muted" style="margin:4px 0 0">
            {{ $person->password ? ($person->must_change_password ? 'Has a temporary password, not yet changed.' : 'Has set their own password.') : 'No password yet. They can set one with "Forgot your password?" on the sign-in page.' }}
          </p>
        </div>
        @if (session('temporary_password'))
          <p class="notice">Temporary password: <strong style="font-size:18px;letter-spacing:1px">{{ session('temporary_password') }}</strong><br>
            Give it to {{ $person->name }} in person or by WhatsApp. It is shown only now. They choose their own password when they sign in.</p>
        @endif
        <button class="btn ghost" type="submit">{{ $person->password ? 'Reset to a temporary password' : 'Create temporary password' }}</button>
      </form>
    @endunless
  </div>
@endsection
