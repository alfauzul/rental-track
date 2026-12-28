@extends('layouts.app', ['title' => 'Set depots'])
@php use App\Support\Availability; @endphp

@section('content')
  <x-page-header title="Set depots" :sub="$machines->count().' '.Str::plural('machine', $machines->count()).' not on rental'" :back="route('fleet')" />
  <div class="section lift">
    <form method="get" action="{{ route('fleet.depots') }}" class="panel g-tools">
      <label class="field">Depot now
        <select name="depot" onchange="this.form.submit()"><option value="">All depots</option>@foreach ($depots as $id => $name)<option value="{{ $id }}" @selected($depot === (string) $id)>{{ $name }}</option>@endforeach<option value="none" @selected($depot === 'none')>Not set</option></select>
      </label>
      <div class="view-toggle pick-toggle" role="radiogroup" aria-label="Machines">
        @foreach (['' => 'All'] + Availability::OWNERS as $k => $l)
          <label><input type="radio" name="owner" value="{{ $k }}" @checked((string) $owner === $k) onchange="this.form.submit()"><span>{{ $l }}</span></label>
        @endforeach
      </div>
      <noscript><button class="btn small" type="submit">Apply</button></noscript>
    </form>
    <x-flash />
    <form method="post" action="{{ route('fleet.depots.save') }}" class="panel form" id="depot-form">
      @csrf
      @if ($owner)<input type="hidden" name="owner" value="{{ $owner }}">@endif
      <p class="muted" style="margin:0">Machines on rental are left out: they are at the rental site, and their DEMOB asks for the depot.</p>
      @if ($machines->isNotEmpty())
        <label class="field depot-all">Set every machine below to
          <select id="depot-all" autocomplete="off"><option value="keep">–</option>@foreach ($depots as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach<option value="">Not set</option></select>
        </label>
      @endif
      <div>
        @forelse ($machines as $m)
          @php $state = $states->get($m->id); @endphp
          <div class="depot-row">
            <div><strong>{{ $m->unit_id }}</strong>
              <small>{{ $m->model ? $m->model.' · ' : '' }}{{ Availability::STATES[$state] ?? 'Inactive' }}</small></div>
            <input type="hidden" name="was[{{ $m->id }}]" value="{{ $m->depot_id }}">
            <select name="depot[{{ $m->id }}]" aria-label="Depot of {{ $m->unit_id }}" autocomplete="off"><option value="">Not set</option>@foreach ($depots as $id => $name)<option value="{{ $id }}" @selected($m->depot_id === $id)>{{ $name }}</option>@endforeach</select>
          </div>
        @empty
          <p class="muted empty">No machines match.</p>
        @endforelse
      </div>
      @if ($machines->isNotEmpty())
        <div class="form-actions"><a class="btn ghost" href="{{ route('fleet') }}">Cancel</a><button class="btn" type="submit">Save</button></div>
      @endif
    </form>
  </div>
  <script>
    document.getElementById('depot-all')?.addEventListener('change', (e) => {
      if (e.target.value === 'keep') return;
      document.querySelectorAll('#depot-form .depot-row select').forEach((s) => { s.value = e.target.value; });
    });
  </script>
@endsection
