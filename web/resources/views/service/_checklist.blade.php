{{-- Checklist of one machine type and power option. $type, $power (null = every item), $off (start disabled), $answers (section => item => [result,value]), $batteries (label => volts). --}}
@php
  use App\Support\Checklists;
  $sections = Checklists::sections($type, $power ?? null);
  $volts = collect($batteries)->filter(fn ($v, $k) => preg_match('/^Battery \d+$/', $k))->map(fn ($v) => (float) $v)->values();
  $total = isset($batteries['Battery Total Voltage']) ? (float) $batteries['Battery Total Voltage'] : null;
  $cca = $answers['pre_operational'][Checklists::CCA_KEY]['value'] ?? null;
  $tire = $answers['pre_operational'][Checklists::TIRE_KEY]['value'] ?? null;
  $maxBatt = Checklists::MAX_BATTERIES[$type];
  // The form holds one copy per machine type and power option, all with the same field names. Only the copy in use may
  // be ticked: the browser keeps one tick per name, so a tick in a hidden copy would clear the visible one.
  // A new report has no copy in use yet, except when it comes back with an error.
  $formType = $client ? old('client_type') : $machines->firstWhere('id', (int) old('machine_id'))?->machine_type;
  $tick = $editing ? ! $off : $type === $formType && $power === old('power_type');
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
              @foreach (Checklists::TIRE_TYPES as $t)<label><input type="radio" name="tire_type" value="{{ $t }}" @checked($tick && old('tire_type', $tire) === $t)><span>{{ $t }}</span></label>@endforeach
            </div>
          @else
            <div class="ans" data-item>
              @foreach (['pass' => '✓', 'fail' => '✕', 'na' => 'NA'] as $k => $l)
                <label class="{{ $k }}"><input type="radio" name="ans[{{ $section }}-{{ $it['idx'] }}]" value="{{ $k }}" @checked($tick && old("ans.$section-{$it['idx']}", $val) === $k)><span>{{ $l }}</span></label>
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
@once
  <script>
    // Another power option of the same machine type: take over the answers for the items both lists have.
    document.addEventListener('change', (e) => {
      if (e.target.name !== 'power_type') return;
      const to = document.querySelector('.cl-wrap:not([hidden])');
      if (!to) return;
      const radios = [...to.querySelectorAll('input[type=radio]')];
      let last = null;
      document.querySelectorAll(`.cl-wrap[hidden][data-type="${to.dataset.type}"] input[type=radio]:checked`).forEach((i) => {
        const same = radios.find((x) => x.name === i.name && x.value === i.value);
        if (same) { same.checked = true; last = same; }
      });
      last?.dispatchEvent(new Event('change', { bubbles: true })); // counts
    });
  </script>
@endonce
