@extends('layouts.app', ['title' => $call->number()])
@php
  use App\Models\ServiceCall;
  [$stateLabel, $stateColor] = ServiceCall::STATES[$call->state()];
  $canEdit = Gate::allows('module', ['service', 'edit']);
@endphp

@section('content')
  <x-page-header :title="$call->number().' · '.($call->machine->unit_id ?? '–')" :sub="$stateLabel" :back="route('service.calls')">
    @if ($canEdit && ! $call->closed)<a href="{{ route('service.calls.edit', $call) }}" class="btn white">Edit</a>@endif
  </x-page-header>
  <div class="section lift">
    <x-flash />
    <div class="grid-2">
      <div class="panel">
        <h2>Call</h2>
        <dl class="facts">
          <dt>Status</dt><dd><span class="chip {{ $stateColor }}">{{ $stateLabel }}</span></dd>
          <dt>Machine</dt><dd>@if ($call->machine)<a class="link" href="{{ route('fleet.show', $call->machine) }}">{{ $call->machine->label() }}</a><x-pma :machine="$call->machine" />@else – @endif</dd>
          <dt>Rental job</dt><dd>@if ($call->job)<a class="link" href="{{ route('rental.show', $call->job) }}">{{ $call->job->number() }}</a> · {{ $call->job->client->name ?? '–' }}@elseif ($call->in_house) In-house (workshop) @else – @endif</dd>
          <dt>Reported</dt><dd>{{ $call->reported_at?->format('j M Y, g:i A') ?? '–' }}@if ($call->reported_by) · {{ $call->reported_by }}@endif</dd>
          <dt>Machine hours</dt><dd>{{ $call->machine_hours !== null ? number_format($call->machine_hours, 1).' h' : '–' }}</dd>
          <dt>Category</dt><dd>{{ $call->category ?? '–' }}@if ($call->engine_category) · {{ $call->engine_category }}@endif</dd>
          <dt>Assigned to</dt><dd>{{ $call->assigned_to ?: '–' }}</dd>
        </dl>
        <h2 style="margin-top:12px">Issue</h2>
        <p class="pre">{{ $call->issue ?: '–' }}</p>
        @if ($call->photo_before_url || $call->photo_after_url)
          <div class="links-list">
            @if ($call->photo_before_url)<a class="btn ghost small" href="{{ $call->photo_before_url }}" target="_blank" rel="noopener">Photo before ›</a>@endif
            @if ($call->photo_after_url)<a class="btn ghost small" href="{{ $call->photo_after_url }}" target="_blank" rel="noopener">Photo after ›</a>@endif
          </div>
        @endif
      </div>

      <div class="panel">
        <h2>Service</h2>
        <dl class="facts">
          <dt>Attended</dt><dd>{{ $call->attended_at?->format('j M Y, g:i A') ?? '–' }}@if ($call->attended_by) · {{ $call->attended_by }}@endif</dd>
          <dt>Closed</dt><dd>{{ $call->closed ? ($call->closed_at?->format('j M Y, g:i A') ?? 'Yes') : '–' }}@if ($call->closed && $call->closed_by) · {{ $call->closed_by }}@endif</dd>
          <dt>Report no.</dt><dd>{{ $call->service_report_no ?: '–' }}</dd>
          <dt>Charge client</dt><dd>@if ($call->chargeable) Yes · RM {{ number_format((float) $call->amount_to_charge, 2) }} @elseif ($call->closed) No @else – @endif</dd>
          @if ($call->remarks_to_accounts)<dt>To accounts</dt><dd>{{ $call->remarks_to_accounts }}</dd>@endif
        </dl>
        @if ($call->service_remarks)<h2 style="margin-top:12px">What was done</h2><p class="pre">{{ $call->service_remarks }}</p>@endif

        @if ($canEdit && ! $call->closed)
          @if (! $call->attended_at)
            <form method="post" action="{{ route('service.calls.attend', $call) }}" class="form sub-form">
              @csrf
              <h3>Attend</h3>
              <div class="field-grid">
                <label class="field">Date and time<input type="datetime-local" name="attended_at" value="{{ old('attended_at', now()->format('Y-m-d\TH:i')) }}" required></label>
                <label class="field">Attended by<input name="attended_by" list="staff" value="{{ old('attended_by', auth()->user()->name) }}" required></label>
              </div>
              <div class="form-actions plain"><button class="btn ghost" type="submit">Mark attended</button></div>
            </form>
          @endif
          <form method="post" action="{{ route('service.calls.close', $call) }}" class="form sub-form">
            @csrf
            <h3>Close call</h3>
            <label class="field">What was done<textarea name="service_remarks" rows="3" required>{{ old('service_remarks', $call->service_remarks) }}</textarea></label>
            <div class="field-grid">
              <label class="field">Closed on<input type="datetime-local" name="closed_at" value="{{ old('closed_at', now()->format('Y-m-d\TH:i')) }}" required></label>
              <label class="field">Service report no.<input name="service_report_no" value="{{ old('service_report_no', $call->service_report_no) }}" placeholder="e.g. PM-B-1722"></label>
            </div>
            <div class="field">Charge the client?
              <div class="owner-toggle" role="radiogroup">
                <label><input type="radio" name="chargeable" value="0" @checked(old('chargeable', '0') === '0') onchange="this.closest('form').querySelector('.charge').hidden = true"><span>No</span></label>
                <label><input type="radio" name="chargeable" value="1" @checked(old('chargeable') === '1') onchange="this.closest('form').querySelector('.charge').hidden = false"><span>Yes, chargeable</span></label>
              </div>
            </div>
            <div class="charge field-grid" @if (old('chargeable') !== '1') hidden @endif>
              <label class="field">Amount to charge (RM)<input type="number" name="amount_to_charge" step="0.01" min="0" inputmode="decimal" value="{{ old('amount_to_charge') }}"></label>
              <label class="field">Remarks to accounts<input name="remarks_to_accounts" value="{{ old('remarks_to_accounts') }}"></label>
            </div>
            <div class="form-actions plain"><button class="btn" type="submit">Close call</button></div>
          </form>
          <datalist id="staff">@foreach ($staff as $s)<option value="{{ $s }}">@endforeach</datalist>
        @elseif ($canEdit && $call->closed)
          <form method="post" action="{{ route('service.calls.reopen', $call) }}" onsubmit="return confirm('Reopen {{ $call->number() }}?')">
            @csrf<div class="form-actions plain"><button class="btn ghost" type="submit">Reopen</button></div>
          </form>
        @endif
      </div>
    </div>
  </div>
@endsection
