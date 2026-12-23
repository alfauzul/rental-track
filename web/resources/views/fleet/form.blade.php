@extends('layouts.app', ['title' => $m->exists ? 'Edit '.$m->unit_id : 'Add machine'])
@php
  use App\Http\Controllers\FleetController;
  use App\Models\Machine;
  $v = fn ($f) => old($f, $m->{$f} instanceof \DateTimeInterface ? $m->{$f}->format('Y-m-d') : $m->{$f});
  $err = fn ($f) => $errors->first($f);
@endphp

@section('content')
  <x-page-header :title="$m->exists ? 'Edit '.$m->unit_id : 'Add machine'" :back="$m->exists ? route('fleet.show', $m) : route('fleet')" />
  <div class="section lift">
    <form method="post" action="{{ $m->exists ? route('fleet.update', $m) : route('fleet.store') }}" class="panel form" enctype="multipart/form-data" novalidate>
      @csrf @if ($m->exists) @method('PUT') @endif
      <x-flash />

      <h2>Machine</h2>
      <div class="field-grid">
        <label class="field">Unit ID<input name="unit_id" value="{{ $v('unit_id') }}" required autocomplete="off" placeholder="e.g. EB48-45E">@if ($err('unit_id'))<small class="err">{{ $err('unit_id') }}</small>@endif</label>
        <label class="field">Model<input name="model" list="models" value="{{ $v('model') }}" autocomplete="off"><datalist id="models">@foreach ($models as $mo)<option value="{{ $mo }}">@endforeach</datalist></label>
        <label class="field">Serial no.<input name="serial_no" value="{{ $v('serial_no') }}" autocomplete="off"></label>
        <label class="field">Type<select name="machine_type">@foreach (FleetController::TYPES as $k => $l)<option value="{{ $k }}" @selected($v('machine_type') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="field">Boom type<input name="boom_type" value="{{ $v('boom_type') }}" placeholder="IC / DC"></label>
        <label class="field">Engine model<input name="engine_model" value="{{ $v('engine_model') }}"></label>
        <label class="field">Year made<input type="number" name="manufacture_year" value="{{ $v('manufacture_year') }}" min="1980" max="{{ date('Y') + 1 }}">@if ($err('manufacture_year'))<small class="err">{{ $err('manufacture_year') }}</small>@endif</label>
        <label class="field">Ownership<select name="ownership">@foreach (FleetController::OWNERSHIP as $k => $l)<option value="{{ $k }}" @selected($v('ownership') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="field">Owned since<input type="date" name="own_date" value="{{ $v('own_date') }}"></label>
        <label class="field">Depot<select name="depot_id"><option value="">–</option>@foreach ($depots as $d)<option value="{{ $d->id }}" @selected((int) $v('depot_id') === $d->id)>{{ $d->name }}</option>@endforeach</select></label>
      </div>

      <h2>Machine category</h2>
      <div class="field-grid" id="category-fields">
        <label class="field" data-for="boom_lift">Telescopic or articulating<select name="boom_style"><option value="">–</option>@foreach (Machine::BOOM_STYLES as $k => $l)<option value="{{ $k }}" @selected($v('boom_style') === $k)>{{ $l }}</option>@endforeach</select>@if ($err('boom_style'))<small class="err">{{ $err('boom_style') }}</small>@endif</label>
        <label class="field">Prime mover<select name="power"><option value="">–</option>@foreach (Machine::POWERS as $k => $l)<option value="{{ $k }}" @selected($v('power') === $k)>{{ $l }}</option>@endforeach</select>@if ($err('power'))<small class="err">{{ $err('power') }}</small>@endif</label>
        <div class="field"><label for="platform_height">Nominal platform height (ft)</label><select name="platform_height" id="platform_height"><option value="">–</option>@foreach ($heights->push((int) $v('platform_height'))->filter()->unique()->sort() as $h)<option value="{{ $h }}" @selected((int) $v('platform_height') === $h)>{{ $h }}</option>@endforeach<option value="other">Other height…</option></select>
          <input type="number" name="platform_height_other" min="10" max="250" inputmode="numeric" placeholder="Height in feet" aria-label="Other height in feet" hidden>@if ($err('platform_height'))<small class="err">{{ $err('platform_height') }}</small>@endif</div>
      </div>
      <p class="muted" style="margin:0" id="category-preview" aria-live="polite"></p>
      <script>
        (() => {
          const box = document.getElementById('category-fields'), form = box.closest('form'), out = document.getElementById('category-preview');
          const f = (n) => form.elements[n];
          const show = () => {
            const type = f('machine_type').value, boom = type === 'boom_lift', other = f('platform_height').value === 'other';
            box.hidden = type === 'other';
            box.querySelector('[data-for=boom_lift]').hidden = !boom;
            f('platform_height_other').hidden = !other;
            const text = (s) => s.value ? s.selectedOptions[0].text : '';
            const kind = boom ? text(f('boom_style')) : { scissor_lift: 'Scissor', awp: 'AWP' }[type];
            const height = other ? f('platform_height_other').value : f('platform_height').value;
            const name = kind && f('power').value && height ? kind + text(f('power')) + height : '';
            out.textContent = type === 'other' ? 'Categories are for scissor lifts, boom lifts and AWP. Change the type above to set one.'
              : name ? 'Category: ' + name : 'Category: not set. It is made from the type above and these fields.';
          };
          form.addEventListener('input', show); form.addEventListener('change', show); show();
        })();
      </script>

      <div class="field-grid">
        <label class="field">Status
          @php $active = (string) old('active', $m->exists && $m->hidden ? '0' : '1'); @endphp
          <select name="active">
            <option value="1" @selected($active === '1')>Active</option>
            <option value="0" @selected($active === '0')>Inactive (left out of availability checks)</option>
          </select>
        </label>
      </div>
      <label class="check"><input type="hidden" name="in_fleet" value="0"><input type="checkbox" name="in_fleet" value="1" @checked((bool) $v('in_fleet'))> Count in own fleet totals on Home</label>

      <h2>PMA</h2>
      <div class="field-grid">
        <label class="field">PMA no.<input name="pma_no" value="{{ $v('pma_no') }}"></label>
        <label class="field">PMA expiry<input type="date" name="pma_expiry" value="{{ $v('pma_expiry') }}"></label>
        <label class="field">MMHE e-pass<input name="mmhe_epass" value="{{ $v('mmhe_epass') }}"></label>
        <label class="field">Renewal status<input name="pma_renewal_status" value="{{ $v('pma_renewal_status') }}"></label>
        <label class="field">Renewal submitted<input type="date" name="pma_renewal_submitted" value="{{ $v('pma_renewal_submitted') }}"></label>
      </div>

      <h2>Documents</h2>
      @php $drive = \App\Support\GoogleDrive::connected(); @endphp
      @if ($drive)
        <p class="muted" style="margin:0">Upload a file to save it in Google Drive under Rental Track / Machines / {{ $m->unit_id ?: 'this machine ID' }}. The link updates when you save.</p>
      @else
        <p class="notice warn" style="margin:0">Uploads need Google Drive. @can('admin')Connect it under <a class="link" href="{{ route('settings.drive') }}">Settings › Google Drive</a>.@else Ask an admin to connect it.@endcan You can still paste a link.</p>
      @endif
      @foreach (FleetController::DOCS as $f => $label)
        <div class="field doc-field">{{ $label }}
          @if ($m->{$f})
            <div class="doc-current"><a class="link" href="{{ $m->docUrl($f) }}" target="_blank" rel="noopener">Open current file ›</a>
              <small class="muted">{{ \App\Support\GoogleDrive::idFrom($m->{$f}) ? 'In Google Drive' : 'Old link (Glide or other)' }}</small></div>
          @endif
          @if ($drive)
            <label class="btn ghost small file-btn"><input type="file" name="{{ $f }}_file" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.xls,.xlsx" onchange="this.closest('.doc-field').querySelector('.file-name').textContent = this.files[0] ? this.files[0].name : ''"><span>{{ $m->{$f} ? 'Upload new file' : 'Upload file' }}</span></label>
            <small class="file-name muted"></small>
          @endif
          <details @if (! $drive || $err($f)) open @endif class="doc-link"><summary class="muted">{{ $drive ? 'Or paste a link' : 'Link' }}</summary>
            <input type="url" name="{{ $f }}" value="{{ $v($f) }}" placeholder="https://..." inputmode="url" autocomplete="off">
          </details>
          @if ($err($f))<small class="err">{{ $err($f) }}</small>@endif
          @if ($err($f.'_file'))<small class="err">{{ $err($f.'_file') }}</small>@endif
        </div>
      @endforeach

      <div class="form-actions">
        <a class="btn ghost" href="{{ $m->exists ? route('fleet.show', $m) : route('fleet') }}">Cancel</a>
        <button class="btn" type="submit">{{ $m->exists ? 'Save changes' : 'Add machine' }}</button>
      </div>
    </form>
  </div>
@endsection
