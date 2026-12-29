@extends('layouts.app', ['title' => $call->exists ? 'Edit '.$call->number() : 'New service call'])
@php
  $v = fn ($f, $d = null) => old($f, $call->{$f} instanceof \DateTimeInterface ? $call->{$f}->format('Y-m-d\TH:i') : ($call->{$f} ?? $d));
  $list = route(\App\Support\Access::opens(auth()->user(), 'service.calls') ? 'service.calls' : 'home');
@endphp

@section('content')
  <x-page-header :title="$call->exists ? 'Edit '.$call->number() : 'New service call'" :back="$call->exists ? route('service.calls.show', $call) : $list" />
  <div class="section lift">
    <form method="post" action="{{ $call->exists ? route('service.calls.update', $call) : route('service.calls.store') }}" class="panel form" novalidate>
      @csrf @if ($call->exists) @method('PUT') @endif
      <x-flash />
      <div class="field-grid">
        <label class="field">Machine
          <select name="machine_id" required>
            <option value="">Choose a machine</option>
            @foreach ($machines as $m)
              <option value="{{ $m->id }}" @selected((int) $v('machine_id') === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}{{ $m->hidden ? ' (inactive)' : '' }}</option>
            @endforeach
          </select>
          <small class="hint">The rental job is found from the machine and date.</small>
        </label>
        <label class="field">Reported on<input type="datetime-local" name="reported_at" value="{{ $v('reported_at') }}" required></label>
        <label class="field">Reported by<input name="reported_by" value="{{ $v('reported_by') }}" placeholder="Client / sales / driver"></label>
        <label class="field">Machine hours<input type="number" name="machine_hours" step="0.1" min="0" inputmode="decimal" value="{{ $v('machine_hours') }}"></label>
        <label class="field">Category
          <input name="category" list="cats" value="{{ $v('category') }}" autocomplete="off" placeholder="e.g. Hydraulic Components">
          <datalist id="cats">@foreach ($categories as $c)<option value="{{ $c }}">@endforeach</datalist>
        </label>
        <label class="field">Assign to
          <input name="assigned_to" list="staff" value="{{ $v('assigned_to') }}" autocomplete="off" placeholder="Technician">
          <datalist id="staff">@foreach ($staff as $s)<option value="{{ $s }}">@endforeach</datalist>
        </label>
      </div>
      <label class="field">Issue<textarea name="issue" rows="4" required placeholder="What is wrong with the machine?">{{ old('issue', \App\Support\Money::text($call->issue)) }}</textarea></label>
      <label class="check"><input type="checkbox" name="in_house" value="1" @checked($v('in_house'))><span>In-house (machine in our workshop, not at a client)</span></label>
      <div class="form-actions">
        <a class="btn ghost" href="{{ $call->exists ? route('service.calls.show', $call) : $list }}">Cancel</a>
        <button class="btn" type="submit">{{ $call->exists ? 'Save changes' : 'Log call' }}</button>
      </div>
    </form>
  </div>
@endsection
