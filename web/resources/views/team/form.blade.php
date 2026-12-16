@extends('layouts.app', ['title' => $person->exists ? 'Edit person' : 'Add person'])
@php use App\Support\Access; @endphp

@section('content')
  <x-page-header :title="$person->exists ? 'Edit '.$person->name : 'Add person'" :back="$person->exists ? route('team.show', $person) : route('team')" />
  <div class="section lift">
    <form method="post" action="{{ $person->exists ? route('team.update', $person) : route('team.store') }}" class="panel form" novalidate>
      @csrf
      @if ($person->exists) @method('PUT') @endif
      <x-flash />
      <label class="field">Name<input name="name" value="{{ old('name', $person->name) }}" required autocomplete="off"></label>
      <div class="field-grid">
        <label class="field">Email<input type="email" name="email" value="{{ old('email', $person->email) }}" required autocomplete="off">
          <small class="hint">They sign in with this email.</small></label>
        <label class="field">Phone<input name="phone" value="{{ old('phone', $person->phone) }}" autocomplete="off"></label>
        <label class="field">Supervisor
          <select name="supervisor">
            <option value="">None</option>
            @foreach ($supervisors as $name)<option value="{{ $name }}" @selected(old('supervisor', $person->supervisor) === $name)>{{ $name }}</option>@endforeach
          </select>
        </label>
        @unless ($person->exists)
          <label class="field">Role
            <select name="role">@foreach (Access::ROLES as $key => $label)<option value="{{ $key }}" @selected(old('role', $person->role) === $key)>{{ $label }}</option>@endforeach</select>
            <small class="hint">You can fine-tune access after saving.</small>
          </label>
        @endunless
      </div>
      <label class="check"><input type="checkbox" name="active" value="1" @checked(old('active', $person->exists ? $person->active : true))>
        <span><strong>Active</strong><br><small class="muted">Untick to stop them signing in. Their records stay, and you can tick it again any time.</small></span></label>
      <div class="form-actions">
        <a class="btn ghost" href="{{ $person->exists ? route('team.show', $person) : route('team') }}">Cancel</a>
        <button class="btn" type="submit">{{ $person->exists ? 'Save' : 'Add person' }}</button>
      </div>
    </form>
  </div>
@endsection
