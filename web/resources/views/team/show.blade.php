@extends('layouts.app', ['title' => 'Team access'])

@section('content')
  <x-person-header :person="$person" :back="route('team')" title="Team access" />
  <div class="section" style="margin-top:-40px">
    <div class="panel">
      <div class="row" style="border-top:0;padding-top:0">
        <h2>Details</h2>
        <a class="btn ghost small" href="{{ route('team.edit', $person) }}">Edit</a>
      </div>
      @if (session('status'))<p class="notice">{{ session('status') }}</p>@endif
      @unless ($person->active)<p class="notice warn">Inactive. {{ $person->name }} cannot sign in.</p>@endunless
      <dl class="facts">
        <dt>Phone</dt><dd>{{ $person->phone ?: '–' }}</dd>
        <dt>Supervisor</dt><dd>{{ $person->supervisor ?: '–' }}</dd>
        <dt>Status</dt><dd>{{ $person->active ? 'Active' : 'Inactive' }}</dd>
        <dt>Last sign-in</dt><dd>{{ $person->last_login_at?->format('j M Y, g:i a') ?? 'Never' }}</dd>
      </dl>
    </div>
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
      <form method="post" action="{{ route('team.destroy', $person) }}" class="panel"
        onsubmit="return confirm('Remove {{ $person->name }} from the team? This cannot be undone. Setting them inactive is usually better.')">
        @csrf @method('DELETE')
        <div>
          <h2 style="margin:0">Remove</h2>
          <p class="muted" style="margin:4px 0 0">Deletes this person from the team list for good. Jobs and reports they recorded keep their name. To stop someone signing in but keep them on the list, use Edit and untick Active instead.</p>
        </div>
        <button class="btn danger" type="submit">Remove {{ $person->name }}</button>
      </form>
    @endunless
  </div>
@endsection
