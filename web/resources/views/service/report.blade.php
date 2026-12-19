@extends('layouts.app', ['title' => $report->report_no ?? 'Report'])
@php use App\Models\InspectionReport; use App\Support\Checklists; @endphp

@section('content')
  <x-page-header :title="($report->report_no ?? 'Report').' · '.$report->unitLabel()" :sub="(InspectionReport::KINDS[$report->kind] ?? $report->kind).($report->inspection_type ? ' · '.$report->inspection_type : '')" :back="route('service.reports', ['kind' => $report->kind])">
    @if ($report->isDraft())
      @can('module', ['service', 'edit'])<a href="{{ route('service.reports.edit', $report) }}" class="btn white">Resume draft</a>@endcan
    @elseif ($report->pdf_url)<a href="{{ $report->pdf_url }}" class="btn white" target="_blank" rel="noopener">Open PDF</a>@endif
    @if (! $report->isDraft() && auth()->user()->isAdmin() && Checklists::supports($report->machine_type))
      <form method="post" action="{{ route('service.reports.reopen', $report) }}" class="inline" onsubmit="return confirm('Reopen {{ $report->report_no }} as a draft? The PDF is made again when it is completed.')">@csrf<button class="btn white ghostish" type="submit">Reopen</button></form>
    @endif
  </x-page-header>
  <div class="section lift">
    <x-flash />
    @if ($report->isDraft())<p class="notice warn">Draft: not completed yet{{ $report->updated_at ? ' (last saved '.$report->updated_at->format('j M, g:i A').')' : '' }}.</p>@endif
    <div class="grid-2">
      <div class="panel">
        <h2>Report</h2>
        <dl class="facts">
          <dt>Date</dt><dd>{{ $report->report_date?->format('j M Y, g:i A') ?? '–' }}</dd>
          <dt>Machine</dt><dd>@if ($report->client_machine)Client's machine · {{ $report->client_model }}<small class="muted"> · S/N {{ $report->client_serial_no ?: '–' }}</small>@elseif ($report->machine)<a class="link" href="{{ route('fleet.show', $report->machine) }}">{{ $report->machine->label() }}</a>@else – @endif</dd>
          <dt>Hourmeter</dt><dd>{{ $report->hourmeter !== null ? number_format($report->hourmeter, 1).' h' : '–' }}</dd>
          <dt>Client</dt><dd>{{ $report->customer ?: '–' }}</dd>
          <dt>Site</dt><dd>{{ $report->site_location ?: '–' }}</dd>
          @if ($report->job)<dt>Rental job</dt><dd><a class="link" href="{{ route('rental.show', $report->job) }}">{{ $report->job->number() }}</a></dd>@endif
          @if ($report->mob_demob)<dt>MOB / DEMOB</dt><dd>{{ $report->mob_demob }}</dd>@endif
          @if ($report->category)<dt>Category</dt><dd>{{ $report->category }}</dd>@endif
          @if ($report->power())<dt>Power</dt><dd>{{ Checklists::POWER_LABELS[$report->power()] ?? $report->power() }}</dd>@elseif ($report->boom_type)<dt>Boom type</dt><dd>{{ $report->boom_type }}</dd>@endif
          @if ($report->completed_at && $report->status === 'completed')<dt>Completed</dt><dd>{{ $report->completed_at->format('j M Y, g:i A') }}</dd>@endif
          <dt>Inspected by</dt><dd>{{ $report->inspected_by_name ?: '–' }}</dd>
          @if ($report->checked_by_name)<dt>Checked by</dt><dd>{{ $report->checked_by_name }}</dd>@endif
        </dl>
        @if ($report->remarks)<h2 style="margin-top:12px">Remarks</h2><p class="pre">{{ $report->remarks }}</p>@endif
        @if ($report->damage_notes)<h2 style="margin-top:12px">Scratch / dents / damage</h2><p class="pre">{{ $report->damage_notes }}</p>@endif
      </div>
      <div class="panel">
        <h2>General checks</h2>
        @if ($report->general_checks)
          <dl class="facts">@foreach ($report->general_checks as $item => $ans)<dt>{{ $item }}</dt><dd><span @class(['chip', 'green' => $ans === 'Yes', 'red' => $ans === 'No'])>{{ is_scalar($ans) ? $ans : json_encode($ans) }}</span></dd>@endforeach</dl>
        @else<p class="muted" style="margin:0">None recorded.</p>@endif
        <h2 style="margin-top:12px">Parts replaced</h2>
        @if ($parts->isNotEmpty())<ul class="plain-list">@foreach ($parts as $p)<li>{{ $p }}</li>@endforeach</ul>@else<p class="muted" style="margin:0">None.</p>@endif
        @if ($report->inspected_signature_url || $report->checked_signature_url)
          <h2 style="margin-top:12px">Signatures</h2>
          <div class="sigs">
            @if ($report->inspected_signature_url)<figure><img src="{{ $report->inspected_signature_url }}" alt="Inspected by signature" loading="lazy"><figcaption>Inspected by</figcaption></figure>@endif
            @if ($report->checked_signature_url)<figure><img src="{{ $report->checked_signature_url }}" alt="Checked by signature" loading="lazy"><figcaption>Checked by</figcaption></figure>@endif
          </div>
        @endif
      </div>
    </div>
    @if ($sections)
      <div class="panel" style="margin-top:14px">
        <h2>Checklist</h2>
        @php
          $level = Checklists::level($report->kind, $report->inspection_type, $report->machine_type);
          $mark = ['pass' => ['✓', 'green'], 'fail' => ['✕', 'red'], 'na' => ['NA', 'grey']];
        @endphp
        <div class="cl-view">
          @foreach ($sections as $section => $items)
            <h3 class="cl-group">{{ Checklists::SECTIONS[$section] }}</h3>
            @php $group = null; @endphp
            @foreach ($items as $it)
              @php $a = $answers[$section][$it['key']] ?? ($it['legacy'] ? ($answers[$section][$it['legacy']] ?? null) : null); @endphp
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
          @endforeach
        </div>
      </div>
    @endif
    @if ($report->photos->isNotEmpty())
      <div class="panel" style="margin-top:14px">
        <h2>Photos <small class="muted">{{ $report->photos->count() }}</small></h2>
        <div class="photo-grid">
          @foreach ($report->photos as $ph)
            <a href="{{ $ph->url() }}" target="_blank" rel="noopener"><img src="{{ $ph->url() }}" alt="{{ $ph->title ?? 'Photo '.$ph->slot }}" loading="lazy"><span>{{ $ph->title ?? (Checklists::PHOTOS[$report->machine_type][$ph->slot][1] ?? $ph->slot) }}</span></a>
          @endforeach
        </div>
      </div>
    @endif
  </div>
@endsection
