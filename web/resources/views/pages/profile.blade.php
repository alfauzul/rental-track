@extends('layouts.app', ['title' => 'Profile'])

@section('content')
  <x-person-header :person="$person" :back="route('home')" title="Profile" />
  <div class="section" style="margin-top:-40px">
    <x-access-form :person="$person" :levels="$levels" :defaults="$defaults" :can-edit="$canEdit" />
    <x-install-card />
    <div class="panel list" style="padding:4px 16px">
      <a href="{{ route('notifications.settings') }}">Notifications <span class="muted">{{ $person->notify_enabled ? 'On' : 'Off' }} ›</span></a>
      <a href="{{ route('password.edit') }}">Change password <span class="muted">›</span></a>
      @if ($settings = \App\Support\Settings::pages($person))
        <a href="{{ route('settings') }}">Settings <span class="muted clip">{{ implode(', ', array_slice($settings, 0, 2)) }}{{ count($settings) > 2 ? '…' : '' }} ›</span></a>
      @endif
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="link-danger">Sign out</button>
      </form>
    </div>
  </div>
@endsection
