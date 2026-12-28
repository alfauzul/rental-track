@extends('layouts.app', ['title' => 'Settings'])

@section('content')
  <x-settings-head />
  <div class="section">
    <div class="panel form">
      <x-flash />
      <div>
        <h2 style="margin:0">Depots</h2>
        <p class="muted" style="margin:4px 0 0">The places our own machines go back to. Cross rent machines have no depot. Marking a DEMOB done asks for one of these, and Fleet can be filtered by them.</p>
      </div>
      <div>
        @foreach ($depots as $id => $name)
          @php $n = $counts->get($id, 0); @endphp
          <div class="depot-row">
            <div><strong>{{ $name }}</strong>
              <small>@if ($n)<a class="link-inline" href="{{ route('fleet.depots', ['depot' => $id]) }}">{{ $n }} {{ Str::plural('machine', $n) }} here now</a>@else No machines here now @endif</small></div>
            <form method="post" action="{{ route('settings.depots.destroy', $id) }}" onsubmit="return confirm(@js('Remove '.$name.' from the list?'))">
              @csrf @method('DELETE')
              <button class="btn danger small" type="submit" aria-label="Remove {{ $name }}">Remove</button>
            </form>
          </div>
        @endforeach
      </div>
      <form method="post" action="{{ route('settings.depots.store') }}" class="depot-add" novalidate>
        @csrf
        <label class="field">New depot<input name="name" value="{{ old('name') }}" maxlength="80" autocomplete="off" required></label>
        <button class="btn" type="submit">Add</button>
      </form>
      <p class="muted" style="margin:0;font-size:13px">A depot can be removed once no machines are there. Past DEMOB records keep its name.</p>
    </div>
  </div>
@endsection
