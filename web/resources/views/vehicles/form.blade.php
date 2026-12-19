@extends('layouts.app', ['title' => $v->exists ? 'Edit '.$v->plate_no : 'Add vehicle'])
@php
  use App\Http\Controllers\VehicleController;
  $val = fn ($f) => old($f, $v->{$f});
  $err = fn ($f) => $errors->first($f);
  $drive = \App\Support\GoogleDrive::connected();
  $have = array_values(array_filter($v->image_urls ?? []));
@endphp

@section('content')
  <x-page-header :title="$v->exists ? 'Edit vehicle' : 'Add vehicle'" :sub="$v->exists ? $v->plate_no : null" :back="$v->exists ? route('vehicles.show', $v) : route('vehicles')" />
  <div class="section lift">
    <form method="post" action="{{ $v->exists ? route('vehicles.update', $v) : route('vehicles.store') }}" class="panel form" enctype="multipart/form-data" novalidate>
      @csrf @if ($v->exists) @method('PUT') @endif
      <x-flash />
      <div class="field-grid">
        <label class="field">Plate no.<input name="plate_no" value="{{ $val('plate_no') }}" required autocomplete="off" placeholder="e.g. BNM 8619" style="text-transform:uppercase">@if ($err('plate_no'))<small class="err">{{ $err('plate_no') }}</small>@endif</label>
        <label class="field">Type<input name="vehicle_type" list="vtypes" value="{{ $val('vehicle_type') }}" autocomplete="off" placeholder="e.g. Self Loader"><datalist id="vtypes">@foreach ($types as $t)<option value="{{ $t }}">@endforeach</datalist></label>
        <label class="field">Tonne<input type="number" name="tonne" value="{{ $val('tonne') }}" step="0.1" min="0" inputmode="decimal" placeholder="e.g. 10">@if ($err('tonne'))<small class="err">{{ $err('tonne') }}</small>@endif</label>
        <label class="field">Deck size<input name="dimension" value="{{ $val('dimension') }}" autocomplete="off" placeholder="e.g. 24 ft x 8 ft"></label>
      </div>

      <h2>Photos</h2>
      @if ($have)
        <div class="photo-pick">
          @foreach ($v->photos() as $i => $src)
            <label class="photo-keep"><img src="{{ $src }}" alt="Photo {{ $i + 1 }}" loading="lazy"><span><input type="checkbox" name="remove_photos[]" value="{{ $have[$i] }}"> Remove</span></label>
          @endforeach
        </div>
      @endif
      @if ($drive)
        @if (count($have) < VehicleController::MAX_PHOTOS)
          <label class="btn ghost small file-btn"><input type="file" name="photos[]" accept="image/*" multiple onchange="this.closest('form').querySelector('.file-name').textContent = this.files.length ? this.files.length + ' photo(s) picked' : ''"><span>{{ $have ? 'Add more photos' : 'Add photos' }}</span></label>
          <small class="file-name muted"></small>
          <p class="muted" style="margin:0">Up to {{ VehicleController::MAX_PHOTOS }} photos, saved in Google Drive under Rental Track / Vehicles.</p>
        @else
          <p class="muted" style="margin:0">{{ VehicleController::MAX_PHOTOS }} photos is the most. Tick one to remove before adding another.</p>
        @endif
      @else
        <p class="notice warn" style="margin:0">Photo uploads need Google Drive. @can('admin')Connect it under <a class="link" href="{{ route('settings.drive') }}">Settings › Google Drive</a>.@else Ask an admin to connect it.@endcan</p>
      @endif
      @if ($err('photos') || $err('photos.0'))<small class="err">{{ $err('photos') ?: $err('photos.0') }}</small>@endif

      <div class="form-actions">
        <a class="btn ghost" href="{{ $v->exists ? route('vehicles.show', $v) : route('vehicles') }}">Cancel</a>
        <button class="btn" type="submit">{{ $v->exists ? 'Save changes' : 'Add vehicle' }}</button>
      </div>
    </form>
    @if ($v->exists)
      <form method="post" action="{{ route('vehicles.destroy', $v) }}" class="panel danger-zone" onsubmit="return confirm('Remove {{ addslashes($v->plate_no) }} from the vehicle list?')">
        @csrf @method('DELETE')
        <div><strong>Remove vehicle</strong><p class="muted" style="margin:2px 0 0">Past trips keep the plate no.; it is no longer offered on MOB/DEMOB.</p></div>
        <button class="btn danger small" type="submit"><x-icon name="trash" :size="16" color="currentColor" />Remove</button>
      </form>
    @endif
  </div>
@endsection
