@extends('layouts.app', ['title' => \App\Models\Movement::KINDS[$m->kind].' transporter'])
@php use App\Models\RentalJob; $kindLabel = \App\Models\Movement::KINDS[$m->kind]; $back = $m->job ? route('rental.show', $m->job) : route($m->kind);
  $placeLabel = ['mob' => 'Collected from', 'demob' => 'Deliver to'][$m->kind] ?? null; $place = old('place', $place); $link = $m->job?->siteLink(); @endphp

@section('content')
  <x-page-header :title="$kindLabel.' transporter'" :sub="($m->machine->unit_id ?? '').' · '.($m->job->client->name ?? '')" :back="$back" />
  <div class="section lift">
    <form method="post" action="{{ route('moves.transport.update', $m) }}" class="panel form" novalidate>
      @csrf @method('PUT')
      <x-flash />
      <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;min-height:40px">
      <p class="muted" style="margin:0">{{ $kindLabel }} {{ $m->status === 'done' ? 'done '.($m->done_at ?? $m->planned_date)?->format('j M Y') : 'planned '.($m->planned_date?->format('j M Y') ?? '–') }}@if ($m->job) · {{ $m->job->site_name }}@endif</p>
      @if ($placeLabel)
        <div style="display:flex;align-items:center;gap:8px;flex-shrink:0">
          <small class="muted" id="copy-note" role="status"></small>
          <button class="btn ghost small" type="button" id="copy" style="width:40px;height:40px;padding:0;justify-content:center" title="Copy for WhatsApp" aria-label="Copy the details for WhatsApp"><x-icon name="copy" :size="20" color="currentColor" /></button>
        </div>
      @endif
      </div>
      <div class="field-grid">
        <label class="field">Transport
          <select name="transport" id="transport" required>@foreach (RentalJob::TRANSPORT as $k => $l)<option value="{{ $k }}" @selected(old('transport', $m->transport ?? $m->job?->transport ?? 'delivery') === $k)>{{ $l }}</option>@endforeach</select>
          @error('transport')<small class="err">{{ $message }}</small>@enderror
        </label>
        @if ($placeLabel)
          <label class="field">{{ $placeLabel }}
            @if ($depots)
              <select name="place" id="place">
                <option value="">Choose the depot</option>
                @if ($place && ! $depots->contains($place))<option value="{{ $place }}" selected>{{ $place }}</option>@endif
                @foreach ($depots as $name)<option value="{{ $name }}" @selected($place === $name)>{{ $name }}</option>@endforeach
              </select>
            @else
              <input name="place" id="place" value="{{ $place }}" maxlength="255" autocomplete="off" placeholder="Type the place">
              <small class="muted">Cross rent machine: type the owner's place.</small>
            @endif
            @error('place')<small class="err">{{ $message }}</small>@enderror
          </label>
        @endif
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
      @if ($m->job)
        <div style="font-size:14px;overflow-wrap:anywhere">
          <small class="muted" style="display:block">Rental site</small>
          <strong>{{ $m->job->site_name ?: 'Site not entered' }}</strong>
          @if ($m->job->site_address)<div>{{ $m->job->site_address }}</div>@endif
          @if ($link)<a class="link-inline" href="{{ $link }}" target="_blank" rel="noopener">{{ $link }}</a>
          @else<div class="muted">No Google Maps link saved for this site. Add it on the job page, under Site &gt; Update.</div>@endif
        </div>
      @endif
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

      const btn = document.getElementById('copy');
      if (!btn) return;
      const place = document.getElementById('place'), said = document.getElementById('copy-note');
      const machine = @json($m->machine?->model ?: $m->machine?->unit_id ?? ''), site = @json($m->job?->siteText() ?? ''), mob = @json($m->kind === 'mob');
      // Browsers without the clipboard API (or that refuse it) still copy from a selected text box.
      const oldCopy = (text) => {
        const box = document.createElement('textarea');
        box.value = text; box.style.cssText = 'position:fixed;top:0;opacity:0';
        document.body.append(box); box.select();
        const ok = document.execCommand('copy');
        box.remove();
        return ok;
      };
      btn.addEventListener('click', async () => {
        const depot = place.value.trim(); // what is on the page now, saved or not
        const text = ['Machine: ' + machine, 'Collection From: ' + (mob ? depot : site), 'Deliver To: ' + (mob ? site : depot)].join('\n');
        let ok;
        try { await navigator.clipboard.writeText(text); ok = true; } catch { ok = oldCopy(text); }
        said.textContent = !ok ? 'Could not copy' : depot ? 'Copied' : 'Copied, but {{ $placeLabel }} is empty';
      });
    })();
  </script>
@endsection
