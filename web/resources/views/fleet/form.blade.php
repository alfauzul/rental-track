@extends('layouts.app', ['title' => $m->exists ? 'Edit '.$m->unit_id : 'Add machine'])
@php
  use App\Http\Controllers\FleetController;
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
        <div class="field"><label for="category">Category</label>
          <select name="category" id="category"><option value="">Not set</option>@foreach ($categories as $c)<option value="{{ $c }}" @selected($v('category') === $c)>{{ $c }}</option>@endforeach<option value="{{ FleetController::NEW_CATEGORY }}" @selected($v('category') === FleetController::NEW_CATEGORY)>+ Create new category</option></select>
          <input name="category_new" value="{{ old('category_new') }}" maxlength="60" autocomplete="off" placeholder="e.g. ScissorElectric19" aria-label="New category name" @if ($v('category') !== FleetController::NEW_CATEGORY) hidden @endif>
          @if ($err('category_new') ?: $err('category'))<small class="err">{{ $err('category_new') ?: $err('category') }}</small>@endif
          <script>
            document.getElementById('category').addEventListener('change', (e) => {
              const box = e.target.form.elements.category_new;
              box.hidden = e.target.value !== @json(FleetController::NEW_CATEGORY);
              if (!box.hidden) box.focus();
            });
          </script>
        </div>
        {{-- DC / RT, or DC / AC for an AWP, as on the service reports (zul 29 Dec). Kept in machines.boom_type. --}}
        @php $powers = FleetController::powers($v('machine_type')); @endphp
        <div class="field">Power option
          <style>#power { align-self: flex-start; } #power label { height: 44px; } #power label[hidden] { display: none; }</style>
          <div class="owner-toggle" id="power" role="radiogroup" aria-label="Power option">
            @foreach (['DC', 'RT', 'AC'] as $p)<label data-power="{{ $p }}" @if (! in_array($p, $powers, true)) hidden @endif><input type="radio" name="boom_type" value="{{ $p }}" @checked($v('boom_type') === $p)><span title="{{ \App\Support\Checklists::POWER_LABELS[$p] }}">{{ $p }}</span></label>@endforeach
          </div>
          @if ($err('boom_type'))<small class="err">{{ $err('boom_type') }}</small>@endif
          <script>
            document.querySelector('select[name="machine_type"]').addEventListener('change', (e) => {
              const allowed = @json(collect(FleetController::TYPES)->map(fn ($l, $t) => FleetController::powers($t)))[e.target.value];
              document.querySelectorAll('#power label').forEach((l) => {
                l.hidden = !allowed.includes(l.dataset.power);
                if (l.hidden) l.querySelector('input').checked = false;
              });
            });
          </script>
        </div>
        <label class="field">Engine model<input name="engine_model" value="{{ $v('engine_model') }}"></label>
        <label class="field">Year made<input type="number" name="manufacture_year" value="{{ $v('manufacture_year') }}" min="1980" max="{{ date('Y') + 1 }}">@if ($err('manufacture_year'))<small class="err">{{ $err('manufacture_year') }}</small>@endif</label>
        <label class="field">Ownership<select name="ownership" id="ownership">@foreach (FleetController::OWNERSHIP as $k => $l)<option value="{{ $k }}" @selected($v('ownership') === $k)>{{ $l }}</option>@endforeach</select></label>
        <label class="field">Owned since<input type="date" name="own_date" value="{{ $v('own_date') }}"></label>
        <label class="field" id="depot-field" @if ($v('ownership') === 'cross_rent') hidden @endif>Depot<select name="depot_id"><option value="">–</option>@foreach ($depots as $d)<option value="{{ $d->id }}" @selected((int) $v('depot_id') === $d->id)>{{ $d->name }}</option>@endforeach</select></label>
      </div>

      <script>
        // Depots are for our own machines only.
        document.getElementById('ownership').addEventListener('change', (e) => { document.getElementById('depot-field').hidden = e.target.value !== 'own_fleet'; });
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
        <label class="field">Renewal status<input name="pma_renewal_status" value="{{ $v('pma_renewal_status') }}"></label>
        <label class="field">Renewal submitted<input type="date" name="pma_renewal_submitted" value="{{ $v('pma_renewal_submitted') }}"></label>
      </div>

      <h2>MMHE e-Pass</h2>
      @php $epass = (bool) $v('mmhe_epass_tracked'); @endphp
      <label class="check"><input type="hidden" name="mmhe_epass_tracked" value="0"><input type="checkbox" name="mmhe_epass_tracked" id="epass-on" value="1" @checked($epass)> Track MMHE e-Pass</label>
      <div class="field-grid" id="epass-date" @if (! $epass) hidden @endif>
        <label class="field">MMHE e-Pass expiry<input type="date" name="mmhe_epass_expiry" value="{{ $v('mmhe_epass_expiry') }}">@if ($err('mmhe_epass_expiry'))<small class="err">{{ $err('mmhe_epass_expiry') }}</small>@endif</label>
      </div>
      <script>
        document.getElementById('epass-on').addEventListener('change', (e) => { document.getElementById('epass-date').hidden = !e.target.checked; });
      </script>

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
    @if ($m->exists)
      @if ($blockers)
        <div class="panel danger-zone"><div><strong>Delete machine</strong><p class="muted" style="margin:2px 0 0">Not possible yet: {{ implode(', ', $blockers) }}. Finish or remove these first, or set Status to Inactive above.</p></div></div>
      @else
        <form method="post" action="{{ route('fleet.destroy', $m) }}" class="panel danger-zone" onsubmit="return confirm({{ Js::from('Delete '.$m->unit_id.' from the fleet?') }})">
          @csrf @method('DELETE')
          <div><strong>Delete machine</strong><p class="muted" style="margin:2px 0 0">It leaves Fleet and every machine list. Past jobs, invoices and service reports keep it, and it can be restored from Fleet › Deleted.</p></div>
          <button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Delete</button>
        </form>
      @endif
    @endif
  </div>
@endsection
