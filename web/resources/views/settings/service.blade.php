@extends('layouts.app', ['title' => 'Settings'])
@php
  use App\Support\ReadyRules;
  $sent = old('_token') !== null;
  $adjustable = ReadyRules::pmMonthsAdjustable();
@endphp

@section('content')
  <x-settings-head />
  <div class="section">
    <form method="post" action="{{ route('settings.service.update') }}" class="panel form" novalidate>
      @csrf
      <x-flash />
      <div>
        <h2 style="margin:0">What holds a machine back from Rental ready</h2>
        <p class="muted" style="margin:4px 0 0">Untick a condition to stop it from holding machines back. Changes apply straight away on Home, Fleet, the schedule and new jobs.</p>
      </div>
      <div>
        @foreach (ReadyRules::RULES as $rule => [$name, $hint])
          @php $rows = $held->get($rule, collect()); @endphp
          <div class="rule-row">
            <input type="checkbox" id="on-{{ $rule }}" name="on[{{ $rule }}]" value="1" @checked($sent ? old("on.$rule") : ReadyRules::on($rule))>
            <div class="rule-body">
              <label for="on-{{ $rule }}"><strong>{{ $name }}</strong><small>{{ $hint }}</small></label>
              @if ($rule === 'pdi')
                <label class="rule-period">Valid for <input type="number" name="pdi_days" min="1" max="{{ ReadyRules::MAX_PDI_DAYS }}" inputmode="numeric" value="{{ $sent ? old('pdi_days') : ReadyRules::pdiDays() }}" @if ($errors->has('pdi_days')) aria-invalid="true" @endif> days</label>
                <small>After that the machine needs a new PDI. Leave it empty if a PDI does not expire.</small>
              @elseif ($rule === 'pm')
                <label class="rule-period">Due every <input type="number" name="pm_months" min="1" max="{{ ReadyRules::MAX_PM_MONTHS }}" inputmode="numeric" value="{{ $sent && $adjustable ? old('pm_months') : ReadyRules::pmMonths() }}" @disabled(! $adjustable) @if ($errors->has('pm_months')) aria-invalid="true" @endif> months</label>
                <small>@if ($adjustable)Counted from the last quarterly PM. This also moves the dates in Service Due and every "PM overdue" in the app, even when the box is not ticked.@else To change this, first run the SQL file of update-112 in phpMyAdmin.@endif</small>
              @endif
              @if ($rows->isNotEmpty())
                <details class="rule-held">
                  <summary>Holding {{ ReadyRules::count($rows->count(), 'machine') }} now</summary>
                  <p>@foreach ($rows as $r)<a class="link-inline" @href('fleet.show', $r->machine)>{{ $r->machine->unit_id }}</a>@if (! $loop->last), @endif @endforeach</p>
                </details>
              @endif
            </div>
          </div>
        @endforeach
      </div>
      <p class="muted" style="margin:0;font-size:13px">A machine is counted under the first condition that holds it, from top to bottom. RI, PDI and PM apply to own fleet only. Draft reports do not count until they are completed. A machine In service can still be booked with "Book anyway".</p>
      <div>
        <h2 style="margin:0">Copy the RI checklist to a PDI</h2>
        <label class="rule-period" style="margin-top:8px">Allowed for <input type="number" name="ri_copy_days" min="0" max="{{ ReadyRules::MAX_RI_COPY_DAYS }}" inputmode="numeric" value="{{ $sent ? old('ri_copy_days') : ReadyRules::riCopyDays() }}" @if ($errors->has('ri_copy_days')) aria-invalid="true" @endif> days after the RI</label>
        <p class="muted" style="margin:4px 0 0;font-size:13px">Within this time, a new PDI has a button to copy the checklist from the machine's completed RI. 0 = only on the day of the RI. Items that failed on the RI are not copied. It can't be used once the machine has moved again (MOB or DEMOB).</p>
      </div>
      <div class="form-actions"><button class="btn" type="submit">Save</button></div>
    </form>
  </div>
@endsection
