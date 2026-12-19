@extends('layouts.app', ['title' => 'New '.\App\Models\InspectionReport::KINDS[$report->kind].' report'])
@php
  use App\Http\Controllers\ServiceController;
  use App\Models\InspectionReport;
  $names = ['pm' => 'Preventive maintenance (PM)', 'pdi' => 'Pre-delivery inspection (PDI)', 'receiving' => 'Receiving inspection (RI)', 'others' => 'Other inspection'];
  $v = fn ($f, $d = null) => old($f, $report->{$f} instanceof \DateTimeInterface ? $report->{$f}->format('Y-m-d\TH:i') : ($report->{$f} ?? $d));
@endphp

@section('content')
  <x-page-header :title="'New '.$names[$report->kind]" sub="The report no. (PM-B- / PM-S-) is given when you save" :back="route('service.new')" />
  <div class="section lift">
    <form method="post" action="{{ route('service.reports.store') }}" class="panel form" novalidate>
      @csrf
      <input type="hidden" name="kind" value="{{ $report->kind }}">
      <x-flash />
      <h2>Machine</h2>
      <div class="field-grid">
        <label class="field">Machine
          <select name="machine_id" required id="rep-machine">
            <option value="">Choose a machine</option>
            @foreach ($machines as $m)
              <option value="{{ $m->id }}" data-hours="{{ $m->current_hourmeter }}" @selected((int) $v('machine_id') === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}{{ $m->hidden ? ' (inactive)' : '' }}</option>
            @endforeach
          </select>
        </label>
        <label class="field">Date and time<input type="datetime-local" name="report_date" value="{{ $v('report_date') }}" required></label>
        <label class="field">Hourmeter<input type="number" name="hourmeter" step="0.1" min="0" inputmode="decimal" value="{{ $v('hourmeter') }}" id="rep-hours"><small class="hint" id="rep-hours-hint"></small></label>
        @if ($report->kind === 'pm')
          <label class="field">PM interval
            <select name="inspection_type" required><option value="">Choose</option>
              @foreach (ServiceController::PM_TYPES as $t)<option @selected($v('inspection_type') === $t)>{{ $t }}</option>@endforeach
            </select>
          </label>
        @else
          <label class="field">Inspection type<input name="inspection_type" value="{{ $v('inspection_type') }}" placeholder="Optional"></label>
        @endif
        <label class="field">Client<input name="customer" value="{{ $v('customer') }}" id="rep-customer"></label>
        <label class="field">Site / location<input name="site_location" value="{{ $v('site_location') }}" id="rep-site"></label>
        <label class="field">MOB / DEMOB
          <select name="mob_demob"><option value="">–</option>@foreach (['Mob', 'Demob', 'Other'] as $o)<option @selected($v('mob_demob') === $o)>{{ $o }}</option>@endforeach</select>
        </label>
        <label class="field">Category
          <select name="category"><option value="">–</option>@foreach (['Claimable', 'Non-Claimable'] as $o)<option @selected($v('category') === $o)>{{ $o }}</option>@endforeach</select>
        </label>
      </div>

      <h2>General checks</h2>
      <div class="check-list">
        @foreach (ServiceController::GENERAL_CHECKS as $i => $c)
          <div class="check-row"><span>{{ $c }}</span>
            <div class="owner-toggle small">
              @foreach (['Yes', 'No', 'N/A'] as $a)<label><input type="radio" name="checks[{{ $i }}]" value="{{ $a }}" @checked(old("checks.$i") === $a)><span>{{ $a }}</span></label>@endforeach
            </div>
          </div>
        @endforeach
      </div>
      <p class="muted" style="margin:0;font-size:13px">The full checklist, photos, signatures and the PDF are being added next.</p>

      <h2>Findings</h2>
      <label class="field">Remarks<textarea name="remarks" rows="3">{{ $v('remarks') }}</textarea></label>
      <label class="field">Parts replaced<textarea name="parts" rows="3" placeholder="One part per line">{{ old('parts') }}</textarea></label>
      <div class="field-grid">
        <label class="field">Inspected by<input name="inspected_by_name" list="staff" value="{{ $v('inspected_by_name') }}" required></label>
        <label class="field">Checked by<input name="checked_by_name" list="staff" value="{{ $v('checked_by_name') }}"></label>
      </div>
      <datalist id="staff">@foreach ($staff as $s)<option value="{{ $s }}">@endforeach</datalist>
      <div class="form-actions">
        <a class="btn ghost" href="{{ route('service.new') }}">Cancel</a>
        <button class="btn" type="submit">Save report</button>
      </div>
    </form>
  </div>
  <script>
    (() => {
      const jobs = @json($jobs), sel = document.getElementById('rep-machine');
      const fill = () => {
        const j = jobs[sel.value], opt = sel.selectedOptions[0];
        const c = document.getElementById('rep-customer'), s = document.getElementById('rep-site');
        if (j) { if (!c.value) c.value = j.customer; if (!s.value) s.value = j.site; }
        document.getElementById('rep-hours-hint').textContent = opt && opt.dataset.hours ? 'Last recorded: ' + opt.dataset.hours + ' h' : '';
      };
      sel.addEventListener('change', fill); fill();
    })();
  </script>
@endsection
