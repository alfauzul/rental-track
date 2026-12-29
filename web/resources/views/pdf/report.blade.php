@php
  use App\Http\Controllers\ServiceController;
  use App\Support\Checklists;
  $boom = $type === 'boom_lift';
  $title = Checklists::TITLES[$type];
  $scissor = $type === 'scissor_lift';
  $kinds = ['pm' => 'Preventive Maintenance', 'pdi' => 'Pre-Delivery Inspection', 'receiving' => 'Receiving Inspection', 'others' => 'Others'];
  $g = (array) $r->general_checks;
  $yn = fn ($item, $want) => ($g[$item] ?? null) === $want ? '✓' : (($g[$item] ?? null) === 'N/A' && $want === 'No' ? 'NA' : '');
  $box = fn ($on) => '<span class="cb">'.($on ? '✓' : '&nbsp;').'</span>';
  $volts = collect($batteries)->filter(fn ($v, $k) => preg_match('/^Battery \d+$/', $k));
  $secNames = ['pre_operational' => 'PRE-OPERATIONAL (VISUAL)', 'function_test' => 'FUNCTION TEST', 'service_maintenance' => 'SERVICE / MAINTENANCE'];
  $date = fn ($d) => $d ? \Illuminate\Support\Carbon::parse($d)->format('d/m/Y') : '';
  $lastSection = end($sections) ?: [];
  $photoNo = (int) (end($lastSection)['no'] ?? 0); // scissor: photo groups carry on the numbering (33, 34…)
@endphp
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>{{ $r->report_no }}</title>
<style>
  @page { margin: 22mm 10mm 14mm 10mm; }
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 7.4pt; color: #111; }
  .hdr { position: fixed; top: -18mm; left: 0; right: 0; height: 16mm; }
  .hdr img { height: 12mm; }
  .hdr .t { position: absolute; right: 0; bottom: 2mm; font-size: 10pt; font-weight: bold; text-decoration: underline; }
  table { border-collapse: collapse; width: 100%; }
  td, th { vertical-align: top; }
  .grid td, .grid th { border: 0.6pt solid #333; padding: 2pt 3pt; }
  .grid th { background: #dfe7f1; font-weight: bold; text-align: center; }
  .sec td { background: #e8e8e8; font-weight: bold; font-size: 8pt; }
  .c { text-align: center; } .r { text-align: right; }
  .muted { color: #666; }
  .info td { padding: 2.2pt 2pt; border-bottom: 0.6pt solid #888; }
  .info td.k { width: 36%; border-bottom: none; white-space: nowrap; }
  .info td.colon { width: 3%; border-bottom: none; }
  .cb { display: inline-block; width: 9pt; height: 9pt; border: 0.8pt solid #333; text-align: center; line-height: 9pt; font-size: 8pt; margin-right: 3pt; }
  .res { width: 18%; text-align: center; font-size: 8.5pt; }
  .no { width: 5%; text-align: center; }
  .box { border: 0.8pt solid #333; }
  .lbl { font-weight: bold; font-style: italic; }
  .sig img { max-height: 16mm; max-width: 52mm; }
  .ph img { max-width: 100%; max-height: 52mm; }
  .ph4 img { max-height: 36mm; }
  .ph td { text-align: center; }
  .page { page-break-before: always; }
  .keep { page-break-inside: avoid; }
  tr { page-break-inside: avoid; }
  .grid .plain td { border: none; padding: 0; }
</style></head>
<body>
<div class="hdr"><img src="{{ $logo }}" alt="Equip-Inc"><span class="t">{{ $title }}</span></div>

{{-- ---------------------------------------------------------------- Page 1 --}}
<table style="margin-bottom:6pt"><tr>
  <td style="width:50%">
    @if ($boom && ! $r->power_type)
      <table class="box" style="width:85%"><tr><td style="padding:3pt 6pt">BOOM TYPE &nbsp;:&nbsp; {!! $box($r->power() === 'DC') !!} DC &nbsp;&nbsp;&nbsp;&nbsp; {!! $box($r->power() === 'RT') !!} RT</td></tr></table>
    @elseif (isset(Checklists::POWER[$type]) && ! ($glide && ! $power))
      {{-- update-46: power option for every type (boom / scissor: DC or RT, AWP: AC or DC). --}}
      <table class="box" style="width:85%"><tr><td style="padding:3pt 6pt">{{ $boom ? 'BOOM TYPE' : 'POWER' }} &nbsp;:&nbsp; @foreach (Checklists::POWER[$type] as $p){!! $box($power === $p) !!} {{ $p }} &nbsp;&nbsp;&nbsp;&nbsp; @endforeach</td></tr></table>
    @endif
  </td>
  <td class="r" style="font-size:8.5pt"><i>REPORT NO.:</i> <b>{{ $r->report_no }}</b>@if ($r->isDraft()) <span class="muted">(DRAFT)</span>@endif</td>
</tr></table>

<table><tr>
  <td style="width:49%">
    <table class="info">
      @if ($r->client_machine)
        <tr><td class="k">MODEL</td><td class="colon">:</td><td>{{ $r->client_model }}  ( CLIENT'S MACHINE )</td></tr>
        <tr><td class="k">SERIAL NO.</td><td class="colon">:</td><td>{{ $r->client_serial_no }}</td></tr>
      @else
        <tr><td class="k">MODEL</td><td class="colon">:</td><td>{{ $m->unit_id ?? '' }}{{ $m?->model ? '  ( '.$m->model.' )' : '' }}</td></tr>
        <tr><td class="k">SERIAL NO.</td><td class="colon">:</td><td>{{ $m->serial_no ?? '' }}</td></tr>
      @endif
      <tr><td class="k">PMA NO. (ON EQUIPMENT)</td><td class="colon">:</td><td>{{ $m->pma_no ?? '' }}</td></tr>
      <tr><td class="k">PMA CERT. NO.</td><td class="colon">:</td><td></td></tr>
      <tr><td class="k">PMA CERT. EXPIRY DATE</td><td class="colon">:</td><td>{{ $date($pmaExpiry) }}</td></tr>
    </table>
  </td>
  <td style="width:2%"></td>
  <td>
    <table class="info">
      <tr><td class="k">DATE</td><td class="colon">:</td><td>{{ $r->report_date?->format('j M Y') }}</td></tr>
      <tr><td class="k">HOUR METER</td><td class="colon">:</td><td>{{ $r->hourmeter !== null ? number_format($r->hourmeter, 2) : ($r->hasHourmeter() ? '' : 'N/A') }}</td></tr>
      <tr><td class="k">CUSTOMER</td><td class="colon">:</td><td>{{ $r->customer }}</td></tr>
      <tr><td class="k">SITE LOCATION</td><td class="colon">:</td><td>{{ $r->site_location }}</td></tr>
      <tr><td class="k">INSPECTION TYPE</td><td class="colon">:</td><td>{{ $r->inspection_type }}</td></tr>
      <tr><td class="k"></td><td class="colon">:</td><td>{{ $kinds[$r->kind] ?? $r->kind }}</td></tr>
    </table>
  </td>
</tr></table>

<table style="margin-top:8pt"><tr>
  <td style="width:49%">
    <div style="margin-bottom:3pt"><span class="lbl">PRE-DELIVERY CHECKLIST:</span>@if ($r->hasMoveField()) &nbsp;&nbsp; {!! $box(strtolower((string) $r->mob_demob) === 'mob') !!} MOB &nbsp;&nbsp;&nbsp; {!! $box(strtolower((string) $r->mob_demob) === 'demob') !!} DEMOB @endif</div>
    <table class="grid">
      <tr><th style="text-align:center">DESCRIPTION</th><th style="width:9%">YES</th><th style="width:9%">NO</th><th style="width:28%">INSPECTION DATE</th></tr>
      @foreach (array_slice(ServiceController::GENERAL_CHECKS, 0, 2) as $item)
        <tr><td>{{ $item === 'General Items Available' ? 'General items Available' : $item }}</td><td class="c">{{ $yn($item, 'Yes') }}</td><td class="c">{{ $yn($item, 'No') }}</td><td class="c">{{ isset($g[$item]) ? $r->report_date?->format('d/m/Y') : '' }}</td></tr>
      @endforeach
    </table>
    @unless ($nothing)<div class="lbl" style="margin-top:3pt;font-size:6.8pt">**See Page 2 &amp; 3 for inspection checklist.</div>@endunless
  </td>
  <td style="width:2%"></td>
  <td>
    <div style="margin-bottom:3pt">&nbsp;</div>
    <table class="grid">
      <tr><th style="text-align:left">GENERAL</th><th style="width:9%">YES</th><th style="width:9%">NO</th><th style="width:30%">REMARKS</th></tr>
      @foreach (array_slice(ServiceController::GENERAL_CHECKS, 2) as $item)
        <tr><td>{{ $item }}</td><td class="c">{{ $yn($item, 'Yes') }}</td><td class="c">{{ $yn($item, 'No') }}</td><td>{{ ($g[$item] ?? null) === 'N/A' ? 'N/A' : '' }}</td></tr>
      @endforeach
    </table>
  </td>
</tr></table>

<table class="grid keep" style="margin-top:10pt">
  <tr><th>SCRATCH / DENTS / DAMAGE</th></tr>
  <tr><td style="height:58mm">
    <table class="plain"><tr>
      <td style="text-align:center;padding-top:2mm"><img src="{{ $drawing }}" style="height:{{ $boom ? 54 : 50 }}mm" alt=""></td>
      @if ($drawing2)<td style="width:35%;text-align:center;vertical-align:middle"><img src="{{ $drawing2 }}" style="height:22mm" alt=""></td>@endif
    </tr></table>
    @if ($r->damage_notes)<div style="text-align:left;margin-top:4pt"><b>Notes:</b> {!! nl2br(e($r->damage_notes)) !!}</div>@endif
  </td></tr>
</table>

<table class="grid keep" style="margin-top:-0.6pt">
  <tr>
    <td style="width:72%;height:44mm">
      <div class="lbl">REMARKS:</div>
      <div style="min-height:16mm;margin:3pt 0 8pt">{!! nl2br(e($r->remarks)) !!}</div>
      <div>Parts Replaced :</div>
      <div style="margin-top:3pt">{{ collect($parts)->implode(', ') }}</div>
    </td>
    <td class="sig">
      <div>Inspected By;</div>
      <div style="height:17mm;text-align:center">@if ($sigInspected)<img src="{{ $sigInspected }}" alt="">@endif</div>
      <div style="border-top:0.6pt dotted #333;padding-top:2pt">Name: &nbsp; {{ $r->inspected_by_name }}</div>
      <div>Date: &nbsp;&nbsp; {{ ($r->completed_at ?? $r->report_date)?->format('d/m/Y') }}</div>
    </td>
  </tr>
  <tr>
    <td>
      <div class="lbl">CATEGORY:</div>
      <div style="margin-top:3pt">&nbsp;&nbsp;&nbsp; {!! $box($r->category === 'Claimable') !!} Claimable <span style="padding-left:70pt">{!! $box($r->category === 'Non-Claimable') !!} Non-Claimable</span></div>
    </td>
    <td class="sig">
      <div>Checked by (Customer);</div>
      <div style="height:17mm;text-align:center">@if ($sigChecked)<img src="{{ $sigChecked }}" alt="">@endif</div>
      <div style="border-top:0.6pt dotted #333;padding-top:2pt">Name: &nbsp; {{ $r->checked_by_name }}</div>
      <div>Date: &nbsp;&nbsp; {{ $date($r->checked_by_date) }}</div>
    </td>
  </tr>
</table>

@if ($nothing)
<div style="margin-top:8pt">The checklist answers and photos of this report were not in the records taken over from the previous system.</div>
@else
{{-- ---------------------------------------------------------------- Checklist --}}
<div class="page"></div>
<div style="font-weight:bold;font-size:6.8pt;margin-bottom:3pt">INSTRUCTION : MARK ( / ) FOR GOOD/SATISFACTORY CONDITION, ( X ) FOR POOR CONDITION THAT NEEDS REPAIR, (NA) FOR NOT APPLICABLE.@if ($glide) ( - ) NOT PART OF THIS INSPECTION OR NO RESULT RECORDED.@endif</div>
<table class="grid">
  <thead><tr><th colspan="3" style="text-align:left">TYPE OF INSPECTION</th><th class="res">RESULTS</th></tr></thead>
  @foreach ($sections as $section => $items)
    @php $sn = array_search($section, array_keys($sections), true) + 1; @endphp
    <tr class="sec"><td class="no">{{ $scissor ? '' : $sn }}</td><td colspan="3">{{ $secNames[$section] }}@if ($section === 'service_maintenance' && $r->kind === 'receiving' && $type !== 'awp') <span class="muted" style="font-weight:normal">(not part of a receiving inspection)</span>@endif</td></tr>
    @if ($section === 'function_test')
      @php $groups = collect($items)->groupBy('group'); $gi = 0; @endphp
      @foreach ($groups as $group => $gItems)
        @php $gi++; @endphp
        @foreach ($gItems as $k => $it)
          <tr>
            @php $last = $k === $gItems->count() - 1; $edge = ($k ? 'border-top:none;' : '').($last ? '' : 'border-bottom:none;'); @endphp
            <td class="no" style="{{ $edge }}">{{ $k === 0 ? ($scissor ? $it['no'] : $sn.'.'.$gi) : '' }}</td><td style="width:22%;{{ $edge }}">{{ $k === 0 ? $group : '' }}</td>
            <td>{{ $it['label'] }}</td><td class="res">{{ $results[$section][$it['key']] ?? '' }}</td>
          </tr>
        @endforeach
      @endforeach
    @elseif ($section === 'pre_operational')
      @foreach ($items as $it)
        <tr>
          <td class="no">{{ $it['no'] }}</td><td style="width:22%">{{ $it['label'] }}</td>
          <td>{{ $it['type'] === 'tire' ? 'Foam/Air/Solid' : $it['detail'] }}
            @if ($it['type'] === 'battery' && ($batteries->isNotEmpty() || $cca))
              <div class="muted" style="margin-top:2pt">
                @if (isset($batteries['Battery Total Voltage'])){{ $type === 'awp' ? 'Voltage' : 'Total voltage' }}: {{ rtrim(rtrim(number_format($batteries['Battery Total Voltage'], 2), '0'), '.') }} V. @endif
                @if ($cca)CCA: {{ $cca }}. @endif
                @if ($volts->isNotEmpty()){{ $volts->map(fn ($v, $k) => 'B'.substr($k, 8).' '.rtrim(rtrim(number_format($v, 2), '0'), '.').' V')->implode(', ') }}@endif
              </div>
            @endif
          </td>
          <td class="res">{{ $results[$section][$it['key']] ?? '' }}</td>
        </tr>
      @endforeach
    @else
      @foreach ($items as $it)
        @continue($type === 'awp' && ($results[$section][$it['key']] ?? '') === '-')
        <tr><td class="no">{{ $it['no'] }}</td><td colspan="2">{{ $it['label'] }}</td><td class="res">{{ $results[$section][$it['key']] ?? '' }}</td></tr>
      @endforeach
    @endif
  @endforeach
</table>

{{-- ---------------------------------------------------------------- Photos --}}
<div style="height:10pt"></div>
@foreach ($slots as $group => $codes)
  @php
    $codes = array_filter($codes, fn ($l, $c) => ! in_array($c, Checklists::OPTIONAL_PHOTOS[$type] ?? [], true) || ! empty($photos[$c]), ARRAY_FILTER_USE_BOTH);
    $photoNo++;
    $cols = count($codes) === 4 ? 4 : 2;
    $chunks = array_chunk($codes, $cols, true);
  @endphp
  <table class="grid ph {{ $cols === 4 ? 'ph4' : '' }} keep" style="margin-top:-0.6pt">
    @if ($loop->first)<tr><td colspan="{{ $cols + 1 }}" style="text-align:left;font-weight:bold;border:none;padding:0 0 3pt">PHOTOS</td></tr>@endif
    <tr><td class="no" rowspan="{{ count($chunks) * 2 + 1 }}">{{ $scissor ? $photoNo : '' }}</td><td colspan="{{ $cols }}" style="text-align:left;background:#f2f2f2">{{ $group === 'Machine overall view' ? 'Machine Overal View' : $group }}</td></tr>
    @foreach ($chunks as $chunk)
      <tr>@foreach ($chunk as $code => $label)<td style="width:{{ 100 / $cols }}%">{{ $label }}</td>@endforeach @for ($i = count($chunk); $i < $cols; $i++)<td></td>@endfor</tr>
      <tr>@foreach ($chunk as $code => $label)<td style="height:{{ $cols === 4 ? 38 : 54 }}mm;vertical-align:middle">@if (($ph = $photos[$code][0] ?? null) && $ph['src'])<img src="{{ $ph['src'] }}" alt="">@elseif ($ph)<span class="muted">photo could not be loaded</span>@else<span class="muted">blank</span>@endif</td>@endforeach @for ($i = count($chunk); $i < $cols; $i++)<td></td>@endfor</tr>
    @endforeach
  </table>
@endforeach

@if (! empty($photos['additional']))
  <div style="height:10pt"></div>
  @foreach (array_chunk($photos['additional'], 2) as $pair)
    <table class="grid ph keep" style="margin-top:-0.6pt">
      @if ($loop->first)<tr><td colspan="2" style="text-align:left;font-weight:bold;border:none;padding:0 0 3pt">ADDITIONAL PHOTOS</td></tr>@endif
      <tr>@foreach ($pair as $p)<td style="width:50%;text-align:left">{{ $p['title'] ?: 'Photo' }}@if ($p['description'])<span class="muted"> – {{ $p['description'] }}</span>@endif</td>@endforeach @if (count($pair) === 1)<td></td>@endif</tr>
      <tr>@foreach ($pair as $p)<td style="height:54mm;vertical-align:middle">@if ($p['src'])<img src="{{ $p['src'] }}" alt="">@else<span class="muted">photo could not be loaded</span>@endif</td>@endforeach @if (count($pair) === 1)<td></td>@endif</tr>
    </table>
  @endforeach
@endif
@endif
</body></html>
