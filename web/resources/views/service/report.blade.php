@extends('layouts.app', ['title' => $report->report_no ?? 'Report'])
@php use App\Models\InspectionReport; use App\Support\Checklists; @endphp

@section('content')
  <x-page-header :title="($report->report_no ?? 'Report').' · '.$report->unitLabel()" :sub="(InspectionReport::KINDS[$report->kind] ?? $report->kind).($report->inspection_type ? ' · '.$report->inspection_type : '')" :back="route('service.reports', ['kind' => $report->kind])">
    @if ($report->isDraft())
      @can('module', ['service', 'edit'])<a href="{{ route('service.reports.edit', $report) }}" class="btn white">{{ $report->combinedPm ? 'Resume PM' : 'Resume draft' }}</a>@endcan
    @elseif ($report->pdfLink())<a href="{{ $report->pdfLink() }}" class="btn white" target="_blank" rel="noopener">Open PDF</a>@endif
    @if (! $report->isDraft() && ! $report->combined_pm_id && auth()->user()->can('reopen-reports') && Checklists::supports($report->machine_type))
      <form method="post" action="{{ route('service.reports.reopen', $report) }}" class="inline" onsubmit="return confirm('Reopen {{ $report->report_no }} as a draft? {{ $report->combinedPdi ? 'Its PDI '.$report->combinedPdi->report_no.' does not count until you complete it again. ' : '' }}The PDF is made again when it is completed.')">@csrf<button class="btn white ghostish" type="submit">Reopen</button></form>
    @endif
  </x-page-header>
  <div class="section lift">
    <x-flash />
    @if (session('completed'))
      {{-- Completed: a popup instead of a page message (zul 20 Dec). --}}
      <dialog class="sheet done-pop" id="done-pop" aria-labelledby="done-title">
        <div class="done-tick" aria-hidden="true">✓</div>
        <h2 id="done-title">Report completed</h2>
        <p style="margin:0"><strong>{{ $report->machineName() }}</strong> {{ $report->workName() }} is completed by {{ $report->inspected_by_name ?: auth()->user()->name }}.</p>
        <p class="muted" style="margin:0">{{ $report->report_no }} · the PDF is ready and the team has been notified.</p>
        @if ($p = session('completed_pdi'))<p style="margin:0"><a class="link-inline" href="{{ route('service.reports.show', $p['id']) }}"><strong>PDI {{ $p['report_no'] }}</strong></a> was made from this PM.</p>@endif
        @if (session('completed_note'))<p style="margin:0">{{ session('completed_note') }}</p>@endif
        <div class="done-actions">
          @if ($report->pdf_url)<a href="{{ $report->pdfLink() }}" class="btn ghost" target="_blank" rel="noopener">Open PDF</a>@endif
          <button class="btn" type="button" autofocus onclick="this.closest('dialog').close()">OK</button>
        </div>
      </dialog>
      <script>document.getElementById('done-pop').showModal();</script>
    @endif
    @if ($report->combinedPm)
      <p @class(['notice', 'warn' => $report->isDraft()])>This PDI was combined with PM <a class="link-inline" href="{{ route('service.reports.show', $report->combinedPm) }}"><strong>{{ $report->combinedPm->report_no }}</strong></a>.
        {{ $report->isDraft() ? 'That PM was reopened, so this PDI does not count until the PM is completed again.' : 'To correct it, an admin or Service Supervisor reopens the PM and the PDI follows.' }}</p>
    @elseif ($report->isDraft())<p class="notice warn">Draft: not completed yet{{ $report->updated_at ? ' (last saved '.$report->updated_at->format('j M, g:i A').')' : '' }}.</p>@endif
    <div class="grid-2">
      <div class="panel">
        <h2>Report</h2>
        <dl class="facts">
          <dt>Date</dt><dd>{{ $report->report_date?->format('j M Y, g:i A') ?? '–' }}</dd>
          <dt>Machine</dt><dd>@if ($report->client_machine)Client's machine · {{ $report->client_model }}<small class="muted"> · S/N {{ $report->client_serial_no ?: '–' }}</small>@elseif ($report->machine)<a class="link" @href('fleet.show', $report->machine)>{{ $report->machine->label() }}</a>@else – @endif</dd>
          @if ($report->combinedPdi)<dt>PDI</dt><dd><a class="link" href="{{ route('service.reports.show', $report->combinedPdi) }}">{{ $report->combinedPdi->report_no }}</a><small class="muted"> · combined with this PM</small></dd>@endif
          <dt>Hourmeter</dt><dd>{{ $report->hourmeter !== null ? number_format($report->hourmeter, 1).' h' : ($report->hasHourmeter() ? '–' : 'Not applicable') }}</dd>
          <dt>Client</dt><dd>{{ $report->customer ?: '–' }}</dd>
          <dt>Site</dt><dd>{{ $report->site_location ?: '–' }}</dd>
          @if ($report->job)<dt>Rental job</dt><dd><a class="link" @href('rental.show', $report->job)>{{ $report->job->number() }}</a></dd>@endif
          @if ($report->hasMoveField() && $report->mob_demob)<dt>MOB / DEMOB</dt><dd>{{ $report->mob_demob }}</dd>@endif
          @if ($report->category)<dt>Category</dt><dd>{{ $report->category }}</dd>@endif
          @if ($report->power())<dt>Power</dt><dd>{{ Checklists::POWER_LABELS[$report->power()] ?? $report->power() }}</dd>@elseif ($report->boom_type)<dt>Boom type</dt><dd>{{ $report->boom_type }}</dd>@endif
          @if ($report->completed_at && $report->status === 'completed')<dt>Completed</dt><dd>{{ $report->completed_at->format('j M Y, g:i A') }}</dd>@endif
          <dt>Inspected by</dt><dd>{{ $report->inspected_by_name ?: '–' }}</dd>
          @if ($report->helpers && ($names = $report->helperNames()))<dt>Helped by</dt><dd>{{ $names }}</dd>@endif
          @if ($report->checked_by_name)<dt>Checked by</dt><dd>{{ $report->checked_by_name }}</dd>@endif
        </dl>
      </div>
      <div class="panel fold" data-fold="general">
        @php $gc = (array) $report->general_checks; $gNo = count(array_filter($gc, fn ($a) => $a === 'No')); @endphp
        <button type="button" class="fold-head" aria-expanded="false"><h2>General checks</h2>
          <small>{{ $gc ? count($gc).' answered' : 'None' }}@if ($gNo) · <span class="due-text">{{ $gNo }} No</span>@endif</small><span class="chev" aria-hidden="true"></span></button>
        <div class="fold-body">
        @if ($report->general_checks)
          <dl class="facts">@foreach ($report->general_checks as $item => $ans)<dt>{{ $item }}</dt><dd><span @class(['chip', 'green' => $ans === 'Yes', 'red' => $ans === 'No'])>{{ is_scalar($ans) ? $ans : json_encode($ans) }}</span></dd>@endforeach</dl>
        @else<p class="muted" style="margin:0">None recorded.</p>@endif
        </div>
        @if ($report->inspected_signature_url || $report->checked_signature_url)
          <h2 style="margin-top:12px">Signatures</h2>
          <div class="sigs">
            @if ($report->inspected_signature_url)<figure><img src="{{ $report->signatureSrc('inspected') }}" alt="Inspected by signature" loading="lazy"><figcaption>Inspected by</figcaption></figure>@endif
            @if ($report->checked_signature_url)<figure><img src="{{ $report->signatureSrc('checked') }}" alt="Checked by signature" loading="lazy"><figcaption>Checked by</figcaption></figure>@endif
          </div>
        @endif
      </div>
    </div>
    {{-- Sections open and close with a tap on the heading (zul 20 Dec). --}}
    @php
      $level = Checklists::level($report->kind, $report->inspection_type, $report->machine_type);
      $mark = ['pass' => ['✓', 'green'], 'fail' => ['✕', 'red'], 'na' => ['NA', 'grey']];
    @endphp
    @foreach ($sections as $section => $items)
      @php
        $got = collect($items)->map(fn ($it) => Checklists::answer($answers, $section, $it));
        $fails = $got->filter(fn ($a) => ($a['result'] ?? null) === 'fail')->count();
        $done = $got->filter(fn ($a) => $a && ($a['result'] || $a['value']))->count();
      @endphp
      <div class="panel fold report-fold" data-fold="{{ $section }}">
        <button type="button" class="fold-head" aria-expanded="false"><h2>{{ Checklists::SECTIONS[$section] }}</h2>
          <small>{{ $done }} / {{ count($items) }}@if ($fails) · <span class="due-text">{{ $fails }} ✕</span>@endif</small><span class="chev" aria-hidden="true"></span></button>
        <div class="fold-body cl-view">
          @foreach ($items as $k => $it)
            @php $a = $got[$k]; @endphp
            <div class="cl-line">
              <span class="cl-no">{{ $it['no'] }}</span>
              <span class="cl-label">@if ($it['group'])<small>{{ $it['group'] }}</small>@endif{{ $it['label'] }}
                @if ($it['type'] === 'battery' && $batteries->isNotEmpty())<small>{{ $batteries->map(fn ($v, $k) => $k.': '.$v.' V')->implode(' · ') }}{{ isset($answers['pre_operational'][Checklists::CCA_KEY]) ? ' · CCA '.$answers['pre_operational'][Checklists::CCA_KEY]['value'] : '' }}</small>@endif
              </span>
              @if ($a && $a['result'])<span class="chip {{ $mark[$a['result']][1] }}">{{ $mark[$a['result']][0] }}</span>
              @elseif ($a && $a['value'])<span class="chip">{{ $a['value'] }}</span>
              @else<span class="muted">–</span>@endif
            </div>
          @endforeach
        </div>
      </div>
    @endforeach
    <div class="panel fold report-fold" data-fold="photos">
      <button type="button" class="fold-head" aria-expanded="false"><h2>Photos</h2><small>{{ $report->photos->count() ?: 'None' }}</small><span class="chev" aria-hidden="true"></span></button>
      <div class="fold-body">
        @if ($report->photos->isNotEmpty())
          <div class="photo-grid">
            @foreach ($report->photos as $ph)
              <a href="{{ $ph->url() }}" target="_blank" rel="noopener"><img src="{{ $ph->url() }}" alt="{{ $ph->title ?? 'Photo '.$ph->slot }}" loading="lazy"><span>{{ $ph->title ?? (Checklists::PHOTOS[$report->machine_type][$ph->slot][1] ?? $ph->slot) }}</span></a>
            @endforeach
          </div>
        @else<p class="muted" style="margin:0">No photos.</p>@endif
      </div>
    </div>
    <div class="panel fold report-fold" data-fold="findings">
      @php $findings = array_filter([$parts->isNotEmpty() ? $parts->count().' part'.($parts->count() > 1 ? 's' : '') : null, $report->damage_notes ? 'damage noted' : null, $report->remarks ? 'remarks' : null]); @endphp
      <button type="button" class="fold-head" aria-expanded="false"><h2>Findings</h2><small>{{ $findings ? implode(' · ', $findings) : 'None' }}</small><span class="chev" aria-hidden="true"></span></button>
      <div class="fold-body">
        <div><h3 class="cl-group" style="margin-top:0">Scratch / dents / damage</h3>@if ($report->damage_notes)<p class="pre" style="margin:0">{{ $report->damage_notes }}</p>@else<p class="muted" style="margin:0">None.</p>@endif</div>
        <div><h3 class="cl-group" style="margin-top:0">Remarks</h3>@if ($report->remarks)<p class="pre" style="margin:0">{{ $report->remarks }}</p>@else<p class="muted" style="margin:0">None.</p>@endif</div>
        <div><h3 class="cl-group" style="margin-top:0">Parts replaced</h3>@if ($parts->isNotEmpty())<ul class="plain-list">@foreach ($parts as $p)<li>{{ $p }}</li>@endforeach</ul>@else<p class="muted" style="margin:0">None.</p>@endif</div>
      </div>
    </div>
  </div>
  <script>
    document.querySelectorAll('.fold-head').forEach((h) => h.addEventListener('click', () => {
      const f = h.closest('.fold'), open = !f.classList.contains('open');
      f.classList.toggle('open', open);
      h.setAttribute('aria-expanded', open ? 'true' : 'false');
    }));
  </script>
@endsection
