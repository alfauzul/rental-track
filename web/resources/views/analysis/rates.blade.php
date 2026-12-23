@extends('layouts.app', ['title' => 'Rental Rate'])
@php
  use App\Http\Controllers\FleetController;
  use App\Support\Analysis;
  $rm = fn ($v) => $v === null ? '–' : number_format((float) $v, 0);
  $canEdit = Gate::allows('module', ['reports', 'edit']);
  $byType = collect($models)->sortBy(fn ($r) => [array_search($r['machine_type'] ?? 'other', array_keys(FleetController::TYPES)), $r['model']]);
  $known = collect($models)->map(fn ($r) => Analysis::modelKey($r['model']))->flip();
  $missing = collect($units)->reject(fn ($n, $k) => $known->has($k));
@endphp

@section('content')
  <x-page-header title="Rental Rate" sub="Monthly, weekly and daily rates per model (RM). End User rates set the potential income on Analysis." :back="route('services')">
    @if ($canEdit)<a href="{{ route('rates.edit') }}" class="btn white">+ Add model</a>@endif
  </x-page-header>
  <div class="section lift">
    <x-flash />
    @if ($missing->isNotEmpty())
      <p class="notice">{{ $missing->sum() }} own fleet {{ Str::plural('machine', $missing->sum()) }} {{ $missing->sum() === 1 ? 'has a model' : 'have models' }} with no rate here, so {{ $missing->sum() === 1 ? 'it adds' : 'they add' }} nothing to potential income. See the list on Analysis.</p>
    @endif
    {{-- Phone: one group at a time so all three rates fit; wide screens show both groups (zul 23 Dec). --}}
    <div class="owner-toggle rate-toggle" role="radiogroup" aria-label="Rates shown">
      <label><input type="radio" name="rate-group" value="eu" checked autocomplete="off"><span>End User</span></label>
      <label><input type="radio" name="rate-group" value="cr" autocomplete="off"><span>Cross Rental Partners</span></label>
    </div>
    <div class="table-wrap">
      <table class="jobs rate-table">
        <thead>
          <tr><th rowspan="2">Model</th><th rowspan="2" class="wide">Type</th><th rowspan="2" class="num wide">Own fleet units</th><th colspan="3" class="grp eu">End User</th><th colspan="3" class="grp cr">Cross Rental Partners</th>@if ($canEdit)<th rowspan="2"></th>@endif</tr>
          <tr><th class="num eu">Monthly</th><th class="num eu">Weekly</th><th class="num eu">Daily</th><th class="num cr">Monthly</th><th class="num cr">Weekly</th><th class="num cr">Daily</th></tr>
        </thead>
        <tbody>
          @forelse ($byType as $r)
            <tr @if ($canEdit) data-href="{{ route('rates.edit', ['model' => $r['model']]) }}" @endif>
              <td class="nowrap"><strong>{{ $r['model'] }}</strong></td>
              <td class="wide">{{ FleetController::TYPES[$r['machine_type'] ?? 'other'] ?? '–' }}</td>
              <td class="num wide">{{ $units[Analysis::modelKey($r['model'])] ?? '–' }}</td>
              <td class="num eu"><strong>{{ $rm($r['eu']?->monthly_rate) }}</strong></td><td class="num eu">{{ $rm($r['eu']?->weekly_rate) }}</td><td class="num eu">{{ $rm($r['eu']?->daily_rate) }}</td>
              <td class="num cr"><strong>{{ $rm($r['cr']?->monthly_rate) }}</strong></td><td class="num cr">{{ $rm($r['cr']?->weekly_rate) }}</td><td class="num cr">{{ $rm($r['cr']?->daily_rate) }}</td>
              @if ($canEdit)<td class="right"><a class="small-link" href="{{ route('rates.edit', ['model' => $r['model']]) }}">Edit</a></td>@endif
            </tr>
          @empty
            <tr><td colspan="10" class="muted empty">No rates yet.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @include('accounts._row-click')
  </div>
@endsection
