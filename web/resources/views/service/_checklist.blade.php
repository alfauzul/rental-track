{{-- Checklist of one machine type and power option. $type, $power (null = every item), $off (start disabled), $answers (section => item => [result,value]), $batteries (label => volts). --}}
@php
  use App\Support\Checklists;
  $sections = Checklists::sections($type, $power ?? null);
  $volts = collect($batteries)->filter(fn ($v, $k) => preg_match('/^Battery \d+$/', $k))->map(fn ($v) => (float) $v)->values();
  $total = isset($batteries['Battery Total Voltage']) ? (float) $batteries['Battery Total Voltage'] : null;
  $cca = $answers['pre_operational'][Checklists::CCA_KEY]['value'] ?? null;
  $tire = $answers['pre_operational'][Checklists::TIRE_KEY]['value'] ?? null;
  $maxBatt = Checklists::MAX_BATTERIES[$type];
@endphp
<fieldset class="checklist" data-type="{{ $type }}" @disabled($off ?? false)>
  @foreach ($sections as $section => $items)
    <div class="panel cl-section fold" data-section="{{ $section }}" data-fold="{{ $section }}">
      <div class="cl-head">
        <button type="button" class="fold-head" aria-expanded="false"><h2>{{ Checklists::SECTIONS[$section] }}</h2><small class="cl-count"></small><span class="chev" aria-hidden="true"></span></button>
        <button type="button" class="btn ghost small cl-all">Rest ✓</button>
      </div>
      <div class="fold-body">
      @if ($section === 'service_maintenance')
        <p class="muted cl-note">{{ $type === 'awp' ? 'Items for this inspection: PDI and RI use the daily list; quarterly and annual PMs add their items.' : 'Items for the chosen PM interval. The others print as “-” on the PDF.' }}</p>
      @endif
      @php $group = null; @endphp
      @foreach ($items as $i => $it)
        @if ($it['group'] && $it['group'] !== $group)
          @php $group = $it['group']; @endphp
          <h3 class="cl-group">{{ $group }}</h3>
        @endif
        @php
          $a = $answers[$section][$it['key']] ?? null;
          $val = $a['result'] ?? null;
        @endphp
        <div class="cl-row" @if ($section === 'service_maintenance') data-level="{{ $it['level'] }}" @endif>
          <div class="cl-text"><span class="cl-no">{{ $it['no'] }}</span><span><strong>{{ $it['label'] }}</strong>@if ($it['detail'])<small>{{ $it['detail'] }}</small>@endif</span></div>
          @if ($it['type'] === 'tire')
            <div class="ans tire" data-item>
              @foreach (Checklists::TIRE_TYPES as $t)<label><input type="radio" name="tire_type" value="{{ $t }}" @checked(old('tire_type', $tire) === $t)><span>{{ $t }}</span></label>@endforeach
            </div>
          @else
            <div class="ans" data-item>
              @foreach (['pass' => '✓', 'fail' => '✕', 'na' => 'NA'] as $k => $l)
                <label class="{{ $k }}"><input type="radio" name="ans[{{ $section }}-{{ $it['idx'] }}]" value="{{ $k }}" @checked(old("ans.$section-{$it['idx']}", $val) === $k)><span>{{ $l }}</span></label>
              @endforeach
            </div>
          @endif
          @if ($it['type'] === 'battery')
            <div class="batt">
              <label class="field">{{ $maxBatt ? 'Total voltage (V)' : 'Voltage (V)' }}<input type="number" step="0.01" min="0" inputmode="decimal" name="battery_total" value="{{ old('battery_total', $total) }}"></label>
              @if ($maxBatt)
              <label class="field">CCA<input name="battery_cca" value="{{ old('battery_cca', $cca) }}" inputmode="numeric"></label>
              <label class="field">No. of batteries
                <select class="batt-count">@for ($n = 0; $n <= $maxBatt; $n++)<option value="{{ $n }}" @selected($volts->count() === $n)>{{ $n ?: '–' }}</option>@endfor</select>
              </label>
              @endif
              @if ($maxBatt)
              <div class="batt-cells">
                @for ($n = 0; $n < $maxBatt; $n++)
                  <label class="field" @if ($n >= $volts->count()) hidden @endif>B{{ $n + 1 }} (V)<input type="number" step="0.01" min="0" inputmode="decimal" name="battery[{{ $n }}]" value="{{ old("battery.$n", $volts[$n] ?? null) }}" @disabled($n >= $volts->count())></label>
                @endfor
              </div>
              @endif
            </div>
          @endif
        </div>
      @endforeach
      </div>
    </div>
  @endforeach
</fieldset>
