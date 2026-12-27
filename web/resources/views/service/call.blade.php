@extends('layouts.app', ['title' => $call->number()])
@php
  use App\Models\ServiceCall;
  use App\Support\Money;
  $money = Money::can(); // amounts: Accounts access only (update-105)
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
        <p class="pre">{{ Money::text($call->issue) ?: '–' }}</p>
        @include('service._call-photos', ['slot' => 'before', 'old' => $call->glidePhoto('before')])
      </div>

      <div class="panel">
        <h2>Service</h2>
        <dl class="facts">
          <dt>Visits</dt><dd>{{ $call->visits->count() ?: '–' }}</dd>
          <dt>Closed</dt><dd>{{ $call->closed ? ($call->closed_at?->format('j M Y, g:i A') ?? 'Yes') : '–' }}@if ($call->closed && $call->closed_by) · {{ $call->closed_by }}@endif</dd>
          <dt>Report no.</dt><dd>{{ $call->service_report_no ?: '–' }}</dd>
          <dt>Charge client</dt><dd>@if ($call->chargeable) Yes{{ $money ? ' · RM '.number_format((float) $call->amount_to_charge, 2) : '' }} @elseif ($call->closed) No @else – @endif</dd>
          @if ($money && $call->remarks_to_accounts)<dt>To accounts</dt><dd>{{ $call->remarks_to_accounts }}</dd>@endif
        </dl>
        <h2 style="margin-top:12px">Visits</h2>
        @forelse ($call->visits as $n => $v)
          @php $back = $errors->any() && old('_visit') === (string) $v->id; @endphp
          <div class="visit">
            <div class="visit-head"><strong>Visit {{ $n + 1 }}</strong><span>{{ $v->when() }}</span></div>
            <small class="muted">{{ $v->attended_by ?: 'Technician not recorded' }}@if ($v->helpers && ($names = $v->helperNames())) · helped by {{ $names }}@endif</small>
            @if ($v->work_done)<p class="pre">{{ Money::text($v->work_done) }}</p>@endif
            @if ($canEdit && ! $call->closed)
              <details class="visit-edit" @if ($back) open @endif>
                <summary><span class="link small-link" style="margin-left:0">Edit</span></summary>
                <form method="post" action="{{ route('service.calls.visits.update', [$call, $v]) }}" class="form">
                  @csrf @method('PUT')<input type="hidden" name="_visit" value="{{ $v->id }}">
                  @include('service._visit-fields', ['visit' => $v, 'old' => $back])
                  <div class="form-actions plain"><button class="btn small" type="submit">Save visit</button></div>
                </form>
                <form method="post" action="{{ route('service.calls.visits.destroy', [$call, $v]) }}" onsubmit="return confirm('Remove visit {{ $n + 1 }}? Timesheet activities from it that nobody has reviewed are removed too.')">
                  @csrf @method('DELETE')<button class="btn ghost small danger" type="submit">Remove visit</button>
                </form>
              </details>
            @endif
          </div>
        @empty
          <p class="muted" style="margin:0">No visits yet.</p>
        @endforelse
        @if ($canEdit && ! $call->closed)
          @php $back = $errors->any() && old('_visit') === 'new'; @endphp
          <details class="visit-new" @if ($back || $call->visits->isEmpty()) open @endif>
            <summary class="btn ghost small">+ Add visit</summary>
            <form method="post" action="{{ route('service.calls.visits.store', $call) }}" class="form">
              @csrf<input type="hidden" name="_visit" value="new">
              @include('service._visit-fields', ['visit' => null, 'old' => $back])
              <div class="form-actions plain"><button class="btn" type="submit">Save visit</button></div>
            </form>
          </details>
        @endif
        @if ($call->service_remarks)<h2 style="margin-top:12px">What was done</h2><p class="pre">{{ Money::text($call->service_remarks) }}</p>@endif

        @if ($canEdit && ! $call->closed)
          @include('service._call-photos', ['slot' => 'after', 'old' => $call->glidePhoto('after')])
          <form method="post" action="{{ route('service.calls.close', $call) }}" class="form sub-form">
            @csrf
            <h3>Close call</h3>
            <p class="muted" style="margin:0">Close it once the issue is fixed. If it needs another visit, add the visit above and leave the call open.</p>
            <label class="field">What was done<textarea name="service_remarks" rows="3" required>{{ old('service_remarks', Money::text($call->workText())) }}</textarea></label>
            @if ($call->visits->isEmpty())
              @php $went = old('visited', '1') === '1'; @endphp
              <div class="field">Did someone visit?
                <div class="owner-toggle" role="radiogroup">
                  <label><input type="radio" name="visited" value="1" @checked($went) onchange="this.closest('form').querySelector('.visited').hidden = false"><span>Yes, record the visit</span></label>
                  <label><input type="radio" name="visited" value="0" @checked(! $went) onchange="this.closest('form').querySelector('.visited').hidden = true"><span>No visit needed</span></label>
                </div>
              </div>
              <div class="visited" @if (! $went) hidden @endif>
                <label class="field">Attended by<input name="attended_by" list="staff" value="{{ old('_visit') ? auth()->user()->name : old('attended_by', auth()->user()->name) }}"></label>
                <x-helpers-pick :team="$team" :picked="old('_visit') ? [] : old('helpers', [])" />
              </div>
            @endif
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
              <label class="field">Amount to charge (RM)<input type="number" name="amount_to_charge" step="0.01" min="0" inputmode="decimal" value="{{ old('amount_to_charge') }}">@unless ($money)<small class="hint">Goes to accounts. After closing, only people with Accounts access can see it.</small>@endunless</label>
              <label class="field">Remarks to accounts<input name="remarks_to_accounts" value="{{ old('remarks_to_accounts') }}"></label>
            </div>
            <div class="form-actions plain"><button class="btn" type="submit">Close call</button></div>
          </form>
          <datalist id="staff">@foreach ($team as $p)<option value="{{ $p->name }}">@endforeach</datalist>
        @else
          @include('service._call-photos', ['slot' => 'after', 'old' => $call->glidePhoto('after')])
        @endif
        @if ($canEdit && $call->closed)
          <form method="post" action="{{ route('service.calls.reopen', $call) }}" onsubmit="return confirm('Reopen {{ $call->number() }}?')">
            @csrf<div class="form-actions plain"><button class="btn ghost" type="submit">Reopen</button></div>
          </form>
        @endif
      </div>
    </div>
  </div>
  @if ($canEdit)<script src="{{ asset('js/photo-upload.js') }}?v=65"></script>@endif
@endsection
