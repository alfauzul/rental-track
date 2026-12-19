@extends('layouts.app', ['title' => $row ? 'Edit '.$row['model'] : 'Add model'])
@php
  $v = fn ($f, $default = null) => old($f, $default);
  $num = fn ($x) => $x === null ? null : rtrim(rtrim(number_format((float) $x, 2, '.', ''), '0'), '.');
  $err = fn ($f) => $errors->first($f);
@endphp

@section('content')
  <x-page-header :title="$row ? 'Edit '.$row['model'] : 'Add model'" sub="Rental Rate" :back="route('rates')" />
  <div class="section lift">
    @if ($row)
      <form id="delete-rate" method="post" action="{{ route('rates.delete') }}" onsubmit="return confirm('Remove the rates for {{ $row['model'] }}?')">@csrf<input type="hidden" name="model" value="{{ $row['model'] }}"></form>
    @endif
    <form method="post" action="{{ route('rates.save') }}" class="panel form" novalidate>
      @csrf
      <x-flash />
      @if ($row)<input type="hidden" name="original" value="{{ $row['model'] }}">@endif
      <div class="field-grid">
        <label class="field">Model<input name="model" value="{{ $v('model', $row['model'] ?? '') }}" required autocomplete="off" placeholder="e.g. GS-3246">
          <small class="muted">Spell it as on the machines in Fleet so they pick up the rate.</small>@if ($err('model'))<small class="err">{{ $err('model') }}</small>@endif</label>
        <label class="field">Type<select name="machine_type">@foreach ($types as $k => $l)<option value="{{ $k }}" @selected($v('machine_type', $row['machine_type'] ?? 'boom_lift') === $k)>{{ $l }}</option>@endforeach</select></label>
      </div>
      @foreach (['eu' => 'End User', 'cr' => 'Cross Rental Partners'] as $p => $label)
        <h2>{{ $label }} (RM)</h2>
        <div class="field-grid three">
          @foreach (['monthly' => 'Monthly', 'weekly' => 'Weekly', 'daily' => 'Daily'] as $k => $l)
            <label class="field">{{ $l }}<input type="number" step="0.01" min="0" inputmode="decimal" name="{{ $p }}_{{ $k }}" value="{{ $v($p.'_'.$k, $num($row[$p]?->{$k.'_rate'} ?? null)) }}">@if ($err($p.'_'.$k))<small class="err">{{ $err($p.'_'.$k) }}</small>@endif</label>
          @endforeach
        </div>
      @endforeach
      <div class="form-actions">
        @if ($row)<button class="btn danger" type="submit" form="delete-rate" style="margin-right:auto">Remove</button>@endif
        <a class="btn ghost" href="{{ route('rates') }}">Cancel</a>
        <button class="btn" type="submit">Save</button>
      </div>
    </form>
  </div>
@endsection
