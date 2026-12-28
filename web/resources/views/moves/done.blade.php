@extends('layouts.app', ['title' => 'Mark '.\App\Models\Movement::KINDS[$m->kind].' done'])

@section('content')
  <x-page-header :title="'Mark '.\App\Models\Movement::KINDS[$m->kind].' done'" :sub="($m->machine->unit_id ?? '').' · '.($m->job->client->name ?? '')" :back="route($m->kind)" />
  <div class="section lift">
    <form method="post" action="{{ route('moves.update', $m) }}" class="panel form" novalidate>
      @csrf @method('PUT')
      <x-flash />
      @if ($m->transporterText())<p class="muted" style="margin:0">Transporter: {{ $m->transporterText() }}</p>@endif
      @if ($m->machine?->current_hourmeter)<p class="muted" style="margin:0">Last hourmeter on record: {{ number_format($m->machine->current_hourmeter, 1) }} h</p>@endif
      <div class="field-grid">
        <label class="field">Date and time<input type="datetime-local" name="done_at" value="{{ old('done_at', now()->format('Y-m-d\TH:i')) }}" required></label>
        <label class="field">Hourmeter (h)<input type="number" name="hourmeter" step="0.1" min="0" inputmode="decimal" value="{{ old('hourmeter') }}" required></label>
        @if ($depots)
          <label class="field">Machine goes to
            <select name="depot" required><option value="">Choose the depot</option>@foreach ($depots as $id => $name)<option value="{{ $id }}" @selected(old('depot') === (string) $id)>{{ $name }}</option>@endforeach
              @if ($m->machine?->ownership === 'cross_rent')<option value="owner" @selected(old('depot') === 'owner')>Back to its owner</option>@endif</select>
          </label>
        @endif
      </div>
      <div class="form-actions">
        <a class="btn ghost" href="{{ route($m->kind) }}">Cancel</a>
        <button class="btn" type="submit">Mark done</button>
      </div>
    </form>
  </div>
@endsection
