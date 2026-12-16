@extends('layouts.app', ['title' => 'Mark '.\App\Models\Movement::KINDS[$m->kind].' done'])
@php use App\Models\RentalJob; @endphp

@section('content')
  <x-page-header :title="'Mark '.\App\Models\Movement::KINDS[$m->kind].' done'" :sub="($m->machine->unit_id ?? '').' · '.($m->job->client->name ?? '')" :back="route($m->kind)" />
  <div class="section lift">
    <form method="post" action="{{ route('moves.update', $m) }}" class="panel form" novalidate>
      @csrf @method('PUT')
      <x-flash />
      @if ($m->machine?->current_hourmeter)<p class="muted" style="margin:0">Last hourmeter on record: {{ number_format($m->machine->current_hourmeter, 1) }} h</p>@endif
      <div class="field-grid">
        <label class="field">Date and time<input type="datetime-local" name="done_at" value="{{ old('done_at', now()->format('Y-m-d\TH:i')) }}" required></label>
        <label class="field">Hourmeter (h)<input type="number" name="hourmeter" step="0.1" min="0" inputmode="decimal" value="{{ old('hourmeter') }}" required></label>
        <label class="field">Transport
          <select name="transport" required>@foreach (RentalJob::TRANSPORT as $k => $l)<option value="{{ $k }}" @selected(old('transport', $m->transport ?? 'delivery') === $k)>{{ $l }}</option>@endforeach</select>
        </label>
        <label class="field">Driver
          <select name="driver_id"><option value="">–</option>@foreach ($drivers as $d)<option value="{{ $d->id }}" @selected((int) old('driver_id', $m->driver_id) === $d->id)>{{ $d->name }}{{ $d->company ? ' ('.$d->company.')' : '' }}</option>@endforeach</select>
        </label>
        <label class="field">Vehicle
          <select name="vehicle_id"><option value="">–</option>@foreach ($vehicles as $v)<option value="{{ $v->id }}" @selected((int) old('vehicle_id', $m->vehicle_id) === $v->id)>{{ $v->plate_no }}{{ $v->vehicle_type ? ' · '.$v->vehicle_type : '' }}</option>@endforeach</select>
        </label>
      </div>
      <div class="form-actions">
        <a class="btn ghost" href="{{ route($m->kind) }}">Cancel</a>
        <button class="btn" type="submit">Mark done</button>
      </div>
    </form>
  </div>
@endsection
