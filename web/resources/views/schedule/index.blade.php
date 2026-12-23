@extends('layouts.app', ['title' => 'Schedule'])
@php
  use Carbon\CarbonImmutable;
  $days = $from->diffInDays($to) + 1;
  $today = CarbonImmutable::today();
  $nav = fn (array $extra) => route('schedule', array_filter($extra + ['from' => $from->toDateString(), 'weeks' => $weeks, 'model' => $model, 'type' => $type, 'q' => $q, 'free' => $free ? 1 : null, 'ready' => $ready ? 1 : null, 'owner' => $owner === 'own_fleet' ? null : $owner], fn ($v) => $v !== null && $v !== ''));
@endphp

@section('content')
  <x-page-header title="Schedule" :sub="$from->format('j M').' – '.$to->format('j M Y').' · '.$rows->count().' '.strtolower(\App\Support\Availability::OWNERS[$owner]).' machines'.($ready ? ' rental ready today' : '').($free ? ' · '.$fullyBooked.' fully booked hidden' : '')" />
  <div class="section lift">
    <form method="get" action="{{ route('schedule') }}" class="panel g-tools">
      <div class="g-nav">
        <a class="btn ghost small" href="{{ $nav(['from' => $from->subWeeks($weeks > 4 ? 4 : 2)->toDateString()]) }}" aria-label="Earlier">‹ Earlier</a>
        <a class="btn ghost small" href="{{ $nav(['from' => null]) }}">Today</a>
        <a class="btn ghost small" href="{{ $nav(['from' => $from->addWeeks($weeks > 4 ? 4 : 2)->toDateString()]) }}" aria-label="Later">Later ›</a>
      </div>
      <input type="hidden" name="from" value="{{ $from->toDateString() }}">
      <label class="field">Model
        <input name="model" list="models" value="{{ $model }}" autocomplete="off" placeholder="All models">
        <datalist id="models">@foreach ($models as $mo)<option value="{{ $mo }}">@endforeach</datalist>
      </label>
      <label class="field">Type
        <select name="type"><option value="">All types</option>@foreach (\App\Http\Controllers\ScheduleController::TYPES as $k => $l)<option value="{{ $k }}" @selected($type === $k)>{{ $l }}</option>@endforeach</select>
      </label>
      <label class="field">Unit<input name="q" value="{{ $q }}" placeholder="e.g. EB48" autocomplete="off"></label>
      <label class="field">Show
        <select name="weeks">@foreach (\App\Http\Controllers\ScheduleController::WEEKS as $w)<option value="{{ $w }}" @selected($weeks === $w)>{{ $w }} weeks</option>@endforeach</select>
      </label>
      <div class="owner-toggle" role="radiogroup" aria-label="Machines">
          @foreach (\App\Support\Availability::OWNERS as $k => $l)
            <label><input type="radio" name="owner" value="{{ $k }}" @checked($owner === $k) onchange="this.form.submit()"><span>{{ $l }}</span></label>
          @endforeach
        </div>
      <label class="check"><input type="checkbox" name="ready" value="1" @checked($ready) onchange="this.form.submit()"> Rental ready only</label>
      <label class="check" title="Hides machines with no free day from today to the end of the dates shown"><input type="checkbox" name="free" value="1" @checked($free) onchange="this.form.submit()"> Hide fully booked</label>
      <button class="btn small" type="submit">Apply</button>
    </form>

    @include('schedule._gantt')
  </div>

@endsection
