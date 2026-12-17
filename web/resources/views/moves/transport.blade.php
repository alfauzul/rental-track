@extends('layouts.app', ['title' => \App\Models\Movement::KINDS[$m->kind].' transporter'])
@php use App\Models\RentalJob; $kindLabel = \App\Models\Movement::KINDS[$m->kind]; $back = $m->job ? route('rental.show', $m->job) : route($m->kind); @endphp

@section('content')
  <x-page-header :title="$kindLabel.' transporter'" :sub="($m->machine->unit_id ?? '').' · '.($m->job->client->name ?? '')" :back="$back" />
  <div class="section lift">
    <form method="post" action="{{ route('moves.transport.update', $m) }}" class="panel form" novalidate>
      @csrf @method('PUT')
      <x-flash />
      <p class="muted" style="margin:0">{{ $kindLabel }} {{ $m->status === 'done' ? 'done '.($m->done_at ?? $m->planned_date)?->format('j M Y') : 'planned '.($m->planned_date?->format('j M Y') ?? '–') }}@if ($m->job) · {{ $m->job->site_name }}@endif</p>
      <div class="field-grid">
        <label class="field">Transport
          <select name="transport" id="transport" required>@foreach (RentalJob::TRANSPORT as $k => $l)<option value="{{ $k }}" @selected(old('transport', $m->transport ?? $m->job?->transport ?? 'delivery') === $k)>{{ $l }}</option>@endforeach</select>
          @error('transport')<small class="err">{{ $message }}</small>@enderror
        </label>
      </div>
      <div class="field-grid" id="who">
        <label class="field">Driver
          <input name="driver" list="driver-list" autocomplete="off" value="{{ old('driver', $m->driverName()) }}" placeholder="Pick or type a name">
          <small class="muted">Not in the list? Type the name.</small>
          @error('driver')<small class="err">{{ $message }}</small>@enderror
        </label>
        <label class="field">Vehicle number
          <input name="vehicle" list="vehicle-list" autocomplete="off" value="{{ old('vehicle', $m->vehicleNo()) }}" placeholder="Pick or type a plate">
          <small class="muted">Not in the list? Type the plate number.</small>
          @error('vehicle')<small class="err">{{ $message }}</small>@enderror
        </label>
      </div>
      <p class="muted" id="self-note" style="margin:0" hidden>Client self-collect: driver and vehicle can stay empty.</p>
      <datalist id="driver-list">@foreach ($drivers as $d)<option value="{{ $d->name }}">{{ trim(($d->company ?? '').($d->phone ? ' · '.$d->phone : ''), ' ·') }}</option>@endforeach</datalist>
      <datalist id="vehicle-list">@foreach ($vehicles as $v)<option value="{{ $v->plate_no }}">{{ trim(($v->vehicle_type ?? '').($v->tonne ? ' · '.rtrim(rtrim(number_format($v->tonne, 1), '0'), '.').' t' : ''), ' ·') }}</option>@endforeach</datalist>
      <div class="form-actions">
        <a class="btn ghost" href="{{ $back }}">Cancel</a>
        <button class="btn" type="submit">Save transporter</button>
      </div>
    </form>
  </div>
  <script>
    (() => {
      const sel = document.getElementById('transport'), note = document.getElementById('self-note');
      const sync = () => { note.hidden = sel.value !== 'self_collect'; };
      sel.addEventListener('change', sync); sync();
    })();
  </script>
@endsection
