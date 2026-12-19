@extends('layouts.app', ['title' => 'Profile'])

@section('content')
  <x-person-header :person="$person" :back="route('home')" title="Profile" />
  <div class="section" style="margin-top:-40px">
    <x-access-form :person="$person" :levels="$levels" :defaults="$defaults" :can-edit="$canEdit" />
    <x-install-card />
    <div class="panel list" style="padding:4px 16px">
      <a href="{{ route('notifications.settings') }}">Notifications <span class="muted">{{ $person->notify_enabled ? 'On' : 'Off' }} ›</span></a>
      <a href="{{ route('password.edit') }}">Change password <span class="muted">›</span></a>
      @can('admin')
        <a href="{{ route('team') }}">Manage team access <span class="muted">{{ $activeCount }} active ›</span></a>
        <a href="{{ route('settings.accounts') }}">Account settings <span class="muted">Invoice emails ›</span></a>
        <a href="{{ route('settings.drive') }}">Google Drive <span class="muted">{{ \App\Support\GoogleDrive::connected() ? 'Connected' : 'Not connected' }} ›</span></a>
      @endcan
      <form method="post" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="link-danger">Sign out</button>
      </form>
    </div>
  </div>
@endsection
