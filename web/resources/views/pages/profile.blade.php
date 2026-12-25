@extends('layouts.app', ['title' => 'Profile'])

@section('content')
  <x-person-header :person="$person" :back="route('home')" title="Profile" />
  <div class="section" style="margin-top:-40px">
    @php $members = \App\Models\Staff::where('active', true)->count(); @endphp
    <a href="{{ route('team') }}" class="team-btn">
      <span class="avatar"><x-icon name="team" :size="24" color="#fff" /></span>
      <span class="team-who"><strong>My Team</strong><span class="muted">{{ $members }} {{ Str::plural('member', $members) }}, <span data-online-count>{{ \App\Support\Online::count() }}</span> online</span></span>
      <span class="muted">›</span>
    </a>
    <form method="post" action="{{ route('profile.update') }}" class="panel form" novalidate data-profile>
      @csrf
      <h2 style="margin:0">My details</h2>
      <x-flash />
      <div class="photo-edit" data-photo="{{ route('profile.photo.save') }}">
        <x-avatar :person="$person" class="avatar-lg tint" />
        <div>
          <div style="display:flex;gap:8px;flex-wrap:wrap">
            <button type="button" class="btn ghost small" data-photo-pick>{{ $person->photoUrl() ? 'Change photo' : 'Upload photo' }}</button>
            @if ($person->photoUrl())<button type="button" class="btn ghost small" data-photo-remove>Remove photo</button>@endif
          </div>
          <small class="muted" data-photo-msg role="status">Shown in the app and in HR.</small>
          <input type="file" accept="image/*" hidden aria-label="Profile photo">
        </div>
      </div>
      <div class="field-grid" style="grid-template-columns:repeat(auto-fit,minmax(230px,1fr))">
        <label class="field">Phone number<input type="tel" name="phone" value="{{ old('phone', $person->phone) }}" maxlength="50" autocomplete="tel"></label>
        <label class="field">Email<input type="email" name="email" value="{{ old('email', $person->email) }}" data-now="{{ $person->email }}" required maxlength="190" autocomplete="email">
          <small class="hint">You sign in with this email.</small></label>
      </div>
      <label class="field" data-email-check>Current password
        <input type="password" name="current_password" autocomplete="current-password">
        <small class="hint">Needed to change your email. We send a link to the new address, and it changes once you confirm there.</small></label>
      <div class="form-actions plain"><button class="btn" type="submit">Save</button></div>
    </form>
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
  <script src="{{ asset('js/profile.js') }}?v=85" defer></script>
@endsection
