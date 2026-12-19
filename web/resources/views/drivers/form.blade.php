@extends('layouts.app', ['title' => $d->exists ? 'Edit '.$d->name : 'Add driver'])
@php
  $v = fn ($f) => old($f, $d->{$f});
  $err = fn ($f) => $errors->first($f);
@endphp

@section('content')
  <x-page-header :title="$d->exists ? 'Edit driver' : 'Add driver'" :sub="$d->exists ? $d->name : null" :back="$d->exists ? route('drivers.show', $d) : route('drivers')" />
  <div class="section lift">
    <form method="post" action="{{ $d->exists ? route('drivers.update', $d) : route('drivers.store') }}" class="panel form" novalidate>
      @csrf @if ($d->exists) @method('PUT') @endif
      <x-flash />
      <div class="field-grid">
        <label class="field span-2">Full name<input name="name" value="{{ $v('name') }}" required autocomplete="off" placeholder="As on the IC">@if ($err('name'))<small class="err">{{ $err('name') }}</small>@endif</label>
        <label class="field">Phone<input type="tel" name="phone" value="{{ $v('phone') }}" autocomplete="off" placeholder="e.g. 012-345 6789"></label>
        <label class="field">IC no.<input name="ic_number" value="{{ $v('ic_number') }}" autocomplete="off" placeholder="e.g. 830605-07-5893"></label>
        <label class="field">Transport company<input name="company" list="companies" value="{{ $v('company') }}" autocomplete="off"><datalist id="companies">@foreach ($companies as $co)<option value="{{ $co }}">@endforeach</datalist></label>
        <label class="field">Usual lorry (plate no.)<input name="plate_no" list="plates" value="{{ $v('plate_no') }}" autocomplete="off" placeholder="e.g. BNM 8619"><datalist id="plates">@foreach ($plates as $p)<option value="{{ $p }}">@endforeach</datalist></label>
      </div>
      <label class="field">Notes<textarea name="notes" rows="3">{{ $v('notes') }}</textarea></label>
      <div class="form-actions">
        <a class="btn ghost" href="{{ $d->exists ? route('drivers.show', $d) : route('drivers') }}">Cancel</a>
        <button class="btn" type="submit">{{ $d->exists ? 'Save changes' : 'Add driver' }}</button>
      </div>
    </form>
    @if ($d->exists)
      <form method="post" action="{{ route('drivers.destroy', $d) }}" class="panel danger-zone" onsubmit="return confirm('Remove {{ addslashes($d->name) }} from the driver list?')">
        @csrf @method('DELETE')
        <div><strong>Remove driver</strong><p class="muted" style="margin:2px 0 0">Past trips keep the name; the driver is no longer offered on MOB/DEMOB.</p></div>
        <button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Remove</button>
      </form>
    @endif
  </div>
@endsection
