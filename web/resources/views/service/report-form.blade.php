@php
  use App\Http\Controllers\ServiceController;
  use App\Models\InspectionReport;
  use App\Support\Checklists;
  $names = ['pm' => 'Preventive maintenance (PM)', 'pdi' => 'Pre-delivery inspection (PDI)', 'receiving' => 'Receiving inspection (RI)', 'others' => 'Other inspection'];
  $v = fn ($f, $d = null) => old($f, $report->{$f} instanceof \DateTimeInterface ? $report->{$f}->format($f === 'checked_by_date' ? 'Y-m-d' : 'Y-m-d\TH:i') : ($report->{$f} ?? $d));
  $editing = $report->exists;
  $title = $editing ? $report->report_no.' · '.($report->client_machine ? "Client's machine" : ($report->machine->unit_id ?? '')) : 'New '.$names[$report->kind];
  $general = (array) $report->general_checks;
  $partsOther = collect($parts)->filter(fn ($p) => str_starts_with($p, 'Others: '))->map(fn ($p) => substr($p, 8))->implode("\n");
  $types = array_keys(Checklists::PREFIX);
  $back = old('kind') !== null; // sent back with an error: show what was typed
  $client = $back ? (bool) old('client_machine') : (bool) $report->client_machine;
  $ownCustomer = $report->client_machine ? InspectionReport::OWN_CUSTOMER : $report->ownCustomer($report->machine);
  // The type and power option the form opens with: they name the one checklist that is shown and ticked.
  $formType = $client ? old('client_type', $report->machine_type) : $machines->firstWhere('id', (int) $v('machine_id'))?->machine_type;
  $typeNames = ['boom_lift' => 'Boom Lift', 'scissor_lift' => 'Scissor Lift', 'awp' => 'AWP'];
  $power = old('power_type', $back && ! $client ? ($guess[(int) old('machine_id')] ?? null) : $power);
  $category = $v('category', $editing ? null : InspectionReport::defaultCategory($client));
  // One checklist per machine type and power option; the one matching the form is shown (the others are disabled).
  // A draft without a power option yet also gets the full list (power '').
  $wraps = [];
  foreach ($types as $t) {
      foreach (array_merge(Checklists::POWER[$t] ?? [], $editing && ! $power && $t === $report->machine_type ? [''] : []) as $p) {
          $wraps[] = [$t, $p];
      }
  }
  $unit = $editing ? ($report->client_machine ? "Client's machine" : ($report->machine->unit_id ?? '')) : '';
@endphp
@extends('layouts.app', ['title' => $title])

@section('content')
  <style>#rep-customer[readonly] { background: var(--ground); color: var(--muted); cursor: not-allowed; }
    #report-form .panel.form { max-width: none; } /* as wide as the checklist (zul 29 Dec) */
    #report-form .row-start { grid-column-start: 1; } #report-form .row-all { grid-column-end: -1; } #report-form .field [hidden] { display: none; }
    /* From tablet up: search box level with the first row's boxes, dropdown level with the second row's, tick below (zul 29 Dec). */
    @media (min-width: 421px) {
      #report-form .machine-pick { display: contents; }
      #report-form .machine-pick > .field { grid-area: 1 / 1 / span 2; align-self: start; }
      #report-form .machine-pick > .client-tick { grid-area: 3 / 1; align-self: start; }
      #report-form .select-search + select { margin-top: 23px; }
      #report-form .select-search-note { display: none; }
    }
    #rep-ctype, #rep-power, #rep-category { align-self: flex-start; }
    #rep-power-hint { min-height: 2.5em; line-height: 1.25; } #rep-hours-hint { min-height: 1.25em; line-height: 1.25; } /* so nothing below moves */
    #rep-model:disabled, #rep-serial:disabled, #rep-hours:disabled { opacity: 1; background: var(--ground); color: var(--muted); }
    #rep-ctype label:has(:disabled), #rep-power label:has(:disabled) { cursor: not-allowed; background: var(--ground); color: var(--muted); }</style>
  <x-page-header :title="$title" :sub="$editing ? 'Draft · '.$names[$report->kind].' · saved '.($report->updated_at ?? $report->report_date)?->format('j M, g:i A') : 'The report no. (PM-B- / PM-S- / PM-AWP-) is given when you first save'"
    :back="$editing ? route('service.reports', ['kind' => $report->kind]) : route('service.new')">
    @if ($editing && Checklists::supports($report->machine_type))<a class="btn white" href="{{ route('service.reports.pdf', $report) }}" target="_blank" rel="noopener">Preview PDF</a>@endif
  </x-page-header>
  <div class="section lift">
    <form method="post" action="{{ $editing ? route('service.reports.update', $report) : route('service.reports.store') }}" class="report-form" id="report-form" novalidate>
      @csrf
      @if ($editing) @method('put') @endif
      <input type="hidden" name="kind" value="{{ $report->kind }}" id="rep-kind">
      {{-- Enter in a field saves the draft, not the first button on the page (Upload Photos). --}}
      @if (! $editing)<button type="submit" name="action" value="draft" hidden tabindex="-1" aria-hidden="true"></button>@endif
      <x-flash />

      <div class="panel form">
        <h2>Machine</h2>
        <div class="field-grid">
          {{-- Every field keeps its place (zul 29 Dec). Client's machine ticked: type, model, serial no. and power are typed.
               Not ticked: they show the own machine's details and can't be changed. row-start = first field of its row. --}}
            <div class="field machine-pick">
              <label class="field">Machine
                <select name="machine_id" required id="rep-machine" @disabled($client)>
                  <option value="">Choose a machine</option>
                  @foreach ($machines as $m)
                    <option value="{{ $m->id }}" data-type="{{ $m->machine_type }}" data-hours="{{ $m->current_hourmeter }}" data-power="{{ $guess[$m->id] ?? '' }}" data-set="{{ Checklists::setPower($m->machine_type, $m->boom_type) ? 1 : '' }}" data-model="{{ $m->model }}" data-serial="{{ $m->serial_no }}" @selected((int) $v('machine_id') === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}{{ $m->hidden ? ' (inactive)' : '' }}</option>
                  @endforeach
                </select>
              </label>
              <label class="tick client-tick"><input type="checkbox" name="client_machine" value="1" id="rep-client" @checked($client)> Client's machine</label>
            </div>
          <label class="field">Client<input name="customer" value="{{ $client ? $v('customer') : $ownCustomer }}" id="rep-customer" @readonly(! $client)></label>
          <label class="field">Date and time<input type="datetime-local" name="report_date" value="{{ $v('report_date') }}" required></label>
          <label class="field">Site / location<input name="site_location" value="{{ $v('site_location') }}" id="rep-site"></label>
          @if ($report->hasMoveField())
            <label class="field">MOB / DEMOB
              <select name="mob_demob"><option value="">–</option>@foreach (['Mob', 'Demob', 'Other'] as $o)<option @selected($v('mob_demob') === $o)>{{ $o }}</option>@endforeach</select>
            </label>
          @endif
          <div class="field row-start row-all">Machine type
            <div class="owner-toggle small" id="rep-ctype">@foreach ($typeNames as $k => $l)<label><input type="radio" name="client_type" value="{{ $k }}" @checked($formType === $k) @disabled(! $client)><span>{{ $l }}</span></label>@endforeach</div>
          </div>
          <label class="field row-start">Machine model<input name="client_model" value="{{ $client ? $v('client_model') : $ownMachine?->model }}" id="rep-model" @disabled(! $client) required></label>
          <label class="field">Machine serial no.<input name="client_serial_no" value="{{ $client ? $v('client_serial_no') : $ownMachine?->serial_no }}" id="rep-serial" @disabled(! $client) required></label>
          <div class="field" id="rep-power-field">Power option
            <div class="owner-toggle small" id="rep-power">
              @foreach (['DC', 'RT', 'AC'] as $p)<label data-power="{{ $p }}" @if (! in_array($p, Checklists::POWER[$formType] ?? ['DC', 'RT'], true)) hidden @endif><input type="radio" name="power_type" value="{{ $p }}" @checked($power === $p) @disabled(! $client)><span title="{{ Checklists::POWER_LABELS[$p] }}">{{ $p }}</span></label>@endforeach
            </div>
            <small class="hint" id="rep-power-hint"></small>
          </div>
          <label class="field row-start">Hourmeter<input type="number" name="hourmeter" step="0.1" min="0" inputmode="decimal" value="{{ $v('hourmeter') }}" id="rep-hours"><small class="hint" id="rep-hours-hint"></small></label>
          @if ($report->kind === 'pm')
            <label class="field">PM interval
              <select name="inspection_type" required id="rep-interval"><option value="">Choose</option>
                @foreach (ServiceController::PM_TYPES as $t)<option @selected($v('inspection_type') === $t)>{{ $t }}</option>@endforeach
              </select>
            </label>
          @else
            <label class="field">Inspection type<input name="inspection_type" value="{{ $v('inspection_type', $report->kind === 'others' ? null : 'Daily / Every 8 Hours') }}" id="rep-interval" list="intervals" placeholder="Optional"></label>
            <datalist id="intervals">@foreach (array_merge(['Daily / Every 8 Hours', 'Monthly'], ServiceController::PM_TYPES) as $t)<option value="{{ $t }}">@endforeach</datalist>
          @endif
          <div class="field">Category
            <div class="owner-toggle small" id="rep-category" role="radiogroup" aria-label="Category">@foreach (['Claimable', 'Non-Claimable'] as $o)<label><input type="radio" name="category" value="{{ $o }}" @checked($category === $o)><span>{{ $o }}</span></label>@endforeach</div>
          </div>
        </div>
        @if ($editing)
          <p class="notice warn" id="type-changed" hidden>The machine type is not the saved one ({{ $typeNames[$report->machine_type] ?? 'Other' }}). When you save, the report gets a new number, its checklist starts again, and photos already added move to Additional photos.</p>
        @endif
      </div>

      @if ($report->kind === 'pdi')
        {{-- Fills in the form from the machine's RI (App\Support\RiCopy); shown when there is one that can be copied (zul 29 Dec). --}}
        <div class="panel form" id="ri-copy" hidden>
          <p id="ri-copy-text" role="status" style="margin:0"></p>
          <div id="ri-copy-go"><button type="button" class="btn">Copy RI checklist</button></div>
        </div>
      @endif

      <div class="panel fold" data-fold="general">
        <button type="button" class="fold-head" aria-expanded="false"><h2>General checks</h2><small class="cl-count" id="general-count"></small><span class="chev" aria-hidden="true"></span></button>
        <div class="fold-body check-list">
          @foreach (ServiceController::GENERAL_CHECKS as $i => $c)
            <div class="check-row"><span>{{ $c }}</span>
              <div class="owner-toggle small">
                @foreach (['Yes', 'No', 'N/A'] as $a)<label><input type="radio" name="checks[{{ $i }}]" value="{{ $a }}" @checked(old("checks.$i", $general[$c] ?? null) === $a)><span>{{ $a }}</span></label>@endforeach
              </div>
            </div>
          @endforeach
        </div>
      </div>

      <p class="notice" id="pick-machine" @if ($editing && $power) hidden @endif>{{ 'Choose the machine (or tick Client\'s machine and pick its type), then the power option, to see its checklist.' }}</p>
      @foreach ($wraps as [$t, $p])
        @if (Checklists::supports($t))
          <div class="cl-wrap" data-type="{{ $t }}" data-power="{{ $p }}" @if ($t !== $formType || $p !== (string) $power) hidden @endif>
            @include('service._checklist', ['type' => $t, 'power' => $p ?: null, 'answers' => $answers, 'batteries' => $batteries, 'off' => $t !== $formType || $p !== (string) $power])
          </div>
        @endif
      @endforeach

      @if (! $editing)
        {{-- Photos need a saved report (its number names the Drive folder): this saves the draft and opens Photos (zul 28 Dec). --}}
        <div class="photos-start"><button class="btn" type="submit" name="action" value="photos">Upload Photos</button></div>
      @endif
      <div class="panel fold" data-fold="photos">
        <button type="button" class="fold-head" aria-expanded="false"><h2>Photos</h2><small class="fold-count" id="photo-count">{{ $editing && $photos->flatten()->count() ? $photos->flatten()->count().' added' : '' }}</small><span class="chev" aria-hidden="true"></span></button>
        <div class="fold-body">
        @if (! $editing)
          <p class="muted" style="margin:0">Press Upload Photos above to add the photos (tires, sides, panels, battery, hour meter…).</p>
        @elseif (! $drive)
          <p class="notice warn" style="margin:0">Google Drive is not connected, so photos can't be saved yet. An admin can connect it under Settings &gt; Google Drive.</p>
        @else
          @foreach (Checklists::photoGroups($report->machine_type, $power) as $group => $slots)
            <h3 class="cl-group">{{ $group }}</h3>
            <div class="slot-grid">
              @foreach ($slots as $code => $label)
                @php $ph = ($photos[$code] ?? collect())->first(); @endphp
                <div class="slot" data-slot="{{ $code }}">
                  <div class="slot-img">@if ($ph)<img src="{{ $ph->url() }}" alt="{{ $label }}">@endif</div>
                  <div class="slot-foot"><span>{{ $label }}</span></div>
                  <x-photo-buttons :replace="(bool) $ph" />
                  <small class="slot-err" role="alert"></small>
                </div>
              @endforeach
            </div>
          @endforeach
          <h3 class="cl-group">Additional photos</h3>
          <div class="slot-grid" id="extra-photos">
            @foreach ($photos['additional'] ?? [] as $ph)
              <div class="slot"><div class="slot-img"><img src="{{ $ph->url() }}" alt="{{ $ph->title }}"></div>
                <div class="slot-foot"><span>{{ $ph->title ?: 'Photo' }}@if ($ph->description)<small>{{ $ph->description }}</small>@endif</span>
                  <button type="button" class="btn ghost small photo-del" data-url="{{ route('service.reports.photos.destroy', [$report, $ph]) }}">Remove</button></div></div>
            @endforeach
          </div>
          <div class="field-grid extra-add">
            <label class="field">Title<input id="extra-title" placeholder="e.g. Broken guard rail"></label>
            <label class="field">Description<input id="extra-desc" placeholder="Optional"></label>
          </div>
          <div id="extra-add"><x-photo-buttons :multiple="true" /></div>
          <p class="hint" id="photo-msg" role="status"></p>
        @endif
        </div>
      </div>

      <div class="panel form fold" data-fold="findings">
        <button type="button" class="fold-head" aria-expanded="false"><h2>Findings</h2><small class="fold-count" id="findings-count"></small><span class="chev" aria-hidden="true"></span></button>
        <div class="fold-body">
        <label class="field">Scratch / dents / damage<textarea name="damage_notes" rows="2" placeholder="Where and what, e.g. dent on rear left cover">{{ $v('damage_notes') }}</textarea></label>
        <label class="field">Remarks<textarea name="remarks" rows="3">{{ $v('remarks') }}</textarea></label>
        <div class="field">Parts replaced
          <div class="parts-grid">
            @php $engineParts = array_diff(Checklists::PARTS, Checklists::parts('boom_lift', 'DC')); @endphp
            @foreach (Checklists::PARTS as $p)<label class="tick" @if (in_array($p, $engineParts, true)) data-rt-part @endif @if ($p === 'Battery') data-batt-part @endif><input type="checkbox" name="parts[]" value="{{ $p }}" @checked(in_array($p, old('parts', collect($parts)->all()), true))> {{ $p }}</label>@endforeach
          </div>
        </div>
        <label class="field">Other parts<textarea name="parts_other" rows="2" placeholder="One per line">{{ old('parts_other', $partsOther) }}</textarea></label>
        </div>
      </div>

      <div class="panel form">
        <h2>Sign-off</h2>
        <div class="sign-grid">
          <div>
            <label class="field">Inspected by<input name="inspected_by_name" list="staff" value="{{ $v('inspected_by_name') }}" required></label>
            <x-helpers-pick :team="$team" :picked="old('helpers', $errors->any() ? [] : ($report->helpers ?? []))">When a PM, PDI or RI is completed, each person who submits timesheets gets a 1-hour activity, to review.</x-helpers-pick>
            <x-signature-pad name="inspected_signature" :value="$report->signatureSrc('inspected')" label="Inspector's signature" />
          </div>
          <div>
            <label class="field">Checked by (customer)<input name="checked_by_name" value="{{ $v('checked_by_name') }}"></label>
            <label class="field">Date<input type="date" name="checked_by_date" value="{{ $v('checked_by_date') }}"></label>
            <x-signature-pad name="checked_signature" :value="$report->signatureSrc('checked')" label="Customer's signature" />
          </div>
        </div>
        <datalist id="staff">@foreach ($team as $p)<option value="{{ $p->name }}">@endforeach</datalist>
      </div>

      <div class="report-actions">
        <span class="muted" id="cl-progress"></span>
        <button class="btn ghost" type="submit" name="action" value="draft">Save draft</button>
        <button class="btn" type="submit" name="action" value="complete">Complete</button>
      </div>
    </form>
    @if ($editing)
      <form method="post" action="{{ route('service.reports.destroy', $report) }}" class="inline" style="margin-top:10px" onsubmit="return confirm('Delete draft {{ $report->report_no }}? Its photos go to the Drive bin (kept 30 days).')">
        @csrf @method('delete')<button class="btn ghost small danger" type="submit">Delete draft</button>
      </form>
    @endif
  </div>

  <script src="{{ asset('js/photo-upload.js') }}?v=65"></script>
  <script>
    (() => {
      const form = document.getElementById('report-form');
      const kind = document.getElementById('rep-kind').value;
      const interval = document.getElementById('rep-interval');
      const sel = document.getElementById('rep-machine');
      const jobs = @json($jobs);
      const powers = @json(Checklists::POWER);
      const savedType = @json($editing ? $report->machine_type : null);
      const client = document.getElementById('rep-client');
      const powerBox = document.getElementById('rep-power'), typeBox = document.getElementById('rep-ctype');
      const modelIn = document.getElementById('rep-model'), serialIn = document.getElementById('rep-serial');
      // The own machine chosen; its power '' = not known, the inspector picks it.
      const own = () => (sel.value ? sel.selectedOptions[0].dataset : null);
      const hours = document.getElementById('rep-hours'), hoursHint = document.getElementById('rep-hours-hint');

      // Same rule as App\Support\Checklists::level().
      const level = () => {
        if (kind === 'receiving') return active()?.dataset.type === 'awp' ? 1 : 0;
        const t = (interval?.value || '').toLowerCase();
        if (kind === 'pdi') return 1;
        if (t.includes('1000') || t.startsWith('annually')) return 4;
        if (t.includes('500') || t.includes('semi')) return 3;
        if (t.includes('250') || t.includes('750') || t.includes('quarterly')) return 2;
        return 1;
      };
      const active = () => [...document.querySelectorAll('.cl-wrap')].find((w) => !w.hidden);

      const refresh = () => {
        const lv = level();
        document.querySelectorAll('.cl-section[data-section="service_maintenance"]').forEach((s) => {
          s.hidden = lv === 0;
          s.querySelectorAll('.cl-row').forEach((r) => {
            const on = lv > 0 && +r.dataset.level <= lv;
            r.hidden = !on;
            r.querySelectorAll('input').forEach((i) => { i.disabled = !on; });
          });
        });
        let done = 0, all = 0;
        const wrap = active();
        wrap?.querySelectorAll('.cl-section').forEach((s) => {
          let d = 0, a = 0;
          s.querySelectorAll('.cl-row:not([hidden]) [data-item]').forEach((g) => { a++; if (g.querySelector('input:checked')) d++; });
          s.querySelector('.cl-count').textContent = a ? d + ' / ' + a : '';
          s.classList.toggle('all-done', a > 0 && d === a);
          if (!s.hidden) { done += d; all += a; }
        });
        const gen = document.querySelector('[data-fold="general"]'), gAll = gen.querySelectorAll('.check-row').length,
          gDone = gen.querySelectorAll('.check-row input:checked').length;
        document.getElementById('general-count').textContent = gDone + ' / ' + gAll;
        gen.classList.toggle('all-done', gDone === gAll);
        document.getElementById('cl-progress').textContent = all ? done + ' / ' + all + ' done' : '';
      };

      // Machine type: the client's pick, or the chosen machine's.
      const machineType = () => {
        if (client.checked) return form.querySelector('[name=client_type]:checked')?.value || '';
        return own()?.type || '';
      };
      const powerNow = () => powerBox.querySelector('input:checked')?.value || '';

      // Shows the checklist for the machine type + power option; only that one is sent with the form.
      let typedCustomer = '', typedHours = '';
      const pickType = () => {
        const isClient = client.checked;
        sel.disabled = isClient;
        modelIn.disabled = serialIn.disabled = !isClient;
        typeBox.querySelectorAll('input').forEach((i) => { i.disabled = !isClient; });
        // Client: "Own fleet" and locked on our machines, typed on a client's machine (a typed name comes back if the tick does).
        const cust = document.getElementById('rep-customer');
        if (cust.readOnly === isClient) {
          if (isClient) { cust.value = typedCustomer; } else { typedCustomer = cust.value; cust.value = @json($ownCustomer ?? ''); }
          cust.readOnly = !isClient;
        }
        const type = machineType(), allowed = powers[type] || [];
        // Power option: open on a client's machine, or when an own machine gives none (not set in Fleet, nothing from its model).
        const o = own(), pickable = isClient || (!!o && allowed.length > 0 && !o.power);
        powerBox.querySelectorAll('label').forEach((l) => {
          const i = l.querySelector('input');
          l.hidden = !(allowed.length ? allowed : ['DC', 'RT']).includes(l.dataset.power);
          if (l.hidden) i.checked = false;
          i.disabled = !pickable;
        });
        document.getElementById('rep-power-hint').textContent = isClient ? 'The checklist follows it, e.g. no engine or fuel items on DC.'
          : !o || !allowed.length ? '' : o.set ? 'From the machine\'s details in Fleet.'
          : o.power ? 'From the model. Wrong? Set it on the machine in Fleet.' : 'Not set on the machine in Fleet. Pick it here.';
        allowed.forEach((pw) => powerBox.append(powerBox.querySelector(`label[data-power="${pw}"]`))); // AWP: AC first
        const power = powerNow();
        let shown = false;
        document.querySelectorAll('.cl-wrap').forEach((w) => {
          const on = w.dataset.type === type && w.dataset.power === power;
          w.hidden = !on;
          w.querySelector('fieldset').disabled = !on;
          shown = shown || on;
        });
        document.getElementById('pick-machine').hidden = shown && !!power;
        // Engine parts only on RT machines (and none on AWPs); battery not on AC AWPs.
        document.querySelectorAll('[data-rt-part]').forEach((l) => { l.hidden = type === 'awp' || (power === 'DC' && type !== ''); });
        document.querySelectorAll('[data-batt-part]').forEach((l) => { l.hidden = type === 'awp' && power === 'AC'; });
        if (!isClient) {
          const j = jobs[sel.value], st = document.getElementById('rep-site');
          if (j && !st.value) st.value = j.site;
        }
        // AWPs have no hour meter (zul 29 Dec): off and empty; what was typed comes back with another type.
        const noHours = type === 'awp';
        if (hours.disabled !== noHours) {
          if (noHours) { typedHours = hours.value; hours.value = ''; } else { hours.value = typedHours; }
          hours.disabled = noHours;
        }
        hoursHint.textContent = noHours ? 'Not applicable for AWP.' : !isClient && o?.hours ? 'Last recorded: ' + o.hours + ' h' : '';
        const changed = document.getElementById('type-changed');
        if (changed) changed.hidden = !type || type === savedType;
        refresh();
      };
      const setRadio = (box, v) => box.querySelectorAll('input').forEach((i) => { i.checked = !!v && i.value === v; });
      const fillOwn = (keepPower) => {
        const o = own();
        setRadio(typeBox, o?.type); modelIn.value = o?.model || ''; serialIn.value = o?.serial || '';
        if (o?.power || !keepPower) setRadio(powerBox, o?.power);
      };
      // What was typed for a client's machine comes back if the tick does.
      // On a saved draft the tick starts with the saved type and power option, so its checklist stays.
      let typed = { type: savedType || '', power: savedType ? powerNow() : '', model: '', serial: '' };
      // Category: Non-Claimable, or Claimable on a client's machine (zul 29 Dec). It follows the tick until someone picks another one.
      const catBox = document.getElementById('rep-category'), catDefault = (c) => (c ? 'Claimable' : 'Non-Claimable');
      let picked = false;
      catBox.addEventListener('change', () => { picked = true; });
      sel.addEventListener('change', () => { if (!client.checked) fillOwn(); pickType(); carryAnswers(); refresh(); });
      client.addEventListener('change', () => {
        const cat = catBox.querySelector('input:checked')?.value;
        if (!picked && (!cat || cat === catDefault(!client.checked))) setRadio(catBox, catDefault(client.checked));
        if (client.checked) {
          setRadio(typeBox, typed.type); setRadio(powerBox, typed.power); modelIn.value = typed.model; serialIn.value = typed.serial;
        } else {
          typed = { type: typeBox.querySelector('input:checked')?.value, power: powerNow(), model: modelIn.value, serial: serialIn.value };
          fillOwn();
        }
        pickType();
        carryAnswers();
        refresh();
      });
      form.querySelectorAll('[name=client_type], [name=power_type]').forEach((r) => r.addEventListener('change', pickType));
      interval?.addEventListener('change', refresh);
      interval?.addEventListener('input', refresh);
      form.addEventListener('change', (e) => { if (e.target.matches('[data-item] input, .check-row input')) refresh(); });

      document.querySelectorAll('.cl-all').forEach((b) => b.addEventListener('click', () => {
        b.closest('.cl-section').querySelectorAll('.cl-row:not([hidden]) [data-item]').forEach((g) => {
          const pass = g.querySelector('input[value="pass"]');
          if (pass && !g.querySelector('input:checked')) pass.checked = true;
        });
        refresh();
      }));

      document.querySelectorAll('.batt').forEach((bt) => {
        const count = bt.querySelector('.batt-count');
        if (!count) return;
        count.addEventListener('change', () => bt.querySelectorAll('.batt-cells label').forEach((l, i) => {
          const on = i < +count.value; l.hidden = !on; l.querySelector('input').disabled = !on;
        }));
      });

      // Unsaved changes warning (not when submitting).
      let dirty = false;
      form.addEventListener('input', () => { dirty = true; });
      form.addEventListener('submit', () => { dirty = false; });
      window.addEventListener('beforeunload', (e) => { if (dirty) { e.preventDefault(); e.returnValue = ''; } });

      // Collapsible sections (zul 20 Dec): tap a heading to open or close it. Which ones are open is kept for this
      // report while the browser tab is open, so Save draft comes back to the same place.
      const foldKey = 'rt-fold-' + @json($editing ? (string) $report->id : 'new');
      let openFolds = [];
      try { openFolds = JSON.parse(sessionStorage.getItem(foldKey) || '[]'); } catch (e) { openFolds = []; }
      const setFold = (name, open) => {
        document.querySelectorAll(`.fold[data-fold="${name}"]`).forEach((f) => {
          f.classList.toggle('open', open);
          f.querySelector('.fold-head').setAttribute('aria-expanded', open ? 'true' : 'false');
        });
        openFolds = openFolds.filter((n) => n !== name).concat(open ? [name] : []);
        try { sessionStorage.setItem(foldKey, JSON.stringify(openFolds)); } catch (e) { /* private mode */ }
      };
      document.querySelectorAll('.fold-head').forEach((h) => h.addEventListener('click', () => {
        const f = h.closest('.fold');
        setFold(f.dataset.fold, !f.classList.contains('open'));
      }));
      openFolds.slice().forEach((n) => setFold(n, true));
      const findingsCount = () => {
        const parts = form.querySelectorAll('[name="parts[]"]:checked').length;
        const notes = ['damage_notes', 'remarks', 'parts_other'].filter((n) => form.querySelector(`[name=${n}]`)?.value.trim()).length;
        document.getElementById('findings-count').textContent = [parts ? parts + ' part' + (parts > 1 ? 's' : '') : '', notes ? notes + ' note' + (notes > 1 ? 's' : '') : ''].filter(Boolean).join(' · ');
      };
      form.querySelector('[data-fold="findings"]').addEventListener('input', findingsCount);
      form.querySelector('[data-fold="findings"]').addEventListener('change', findingsCount);
      findingsCount();

      if (!client.checked) fillOwn(true);
      pickType();

      // PDI: copy the checklist of the machine's RI (update-143). Only empty answers are filled, and nothing is saved yet.
      const riBox = document.getElementById('ri-copy');
      if (riBox) {
        const text = document.getElementById('ri-copy-text'), go = document.getElementById('ri-copy-go');
        const date = form.querySelector('[name=report_date]'), remarks = form.querySelector('[name=remarks]');
        let ri = null, copied = null, asked = 0;
        const show = (t, button) => { text.textContent = t; go.hidden = !button; riBox.hidden = !t; };
        const ask = async () => {
          const n = ++asked;
          ri = null;
          show('', false);
          if (client.checked || !sel.value || !date.value) return;
          let d = null;
          try {
            const res = await fetch(@json(route('service.reports.ri')) + '?' + new URLSearchParams({ machine: sel.value, date: date.value }), { headers: { Accept: 'application/json' } });
            if (res.ok) d = await res.json();
          } catch (e) { /* no connection: the checklist can still be filled in by hand */ }
          if (n !== asked || !d) return;
          if (!d.ri || d.ri.type !== machineType()) { show(d.why || '', false); return; }
          ri = d.ri;
          if (remarks.value.includes(ri.remark)) { copied = ri; show('Checklist copied from RI ' + ri.label + '.', false); return; }
          show('This machine has a completed RI: ' + ri.label + '. Copy its checklist, then do the remaining items.', true);
        };
        const cells = (wrap) => [...wrap.querySelectorAll('.batt-cells input')];
        const setCells = (wrap, volts) => {
          const count = wrap.querySelector('.batt-count');
          if (!count) return;
          count.value = volts.length;
          count.dispatchEvent(new Event('change', { bubbles: true }));
          cells(wrap).forEach((i, k) => { i.value = volts[k] ?? ''; });
        };
        go.querySelector('button').addEventListener('click', () => {
          const wrap = active();
          if (!ri) return;
          if (!wrap) { show('Pick the power option first, then copy the checklist of RI ' + ri.label + '.', true); return; }
          let n = 0;
          Object.entries(ri.radios).forEach(([name, value]) => {
            const group = [...(name.startsWith('checks') ? form : wrap).querySelectorAll('input[type=radio]')].filter((i) => i.name === name);
            const pick = group.find((i) => i.value === value);
            if (pick && !group.some((i) => i.checked)) { pick.checked = true; n++; }
          });
          const put = (name, value) => { const i = wrap.querySelector(`[name=${name}]`); if (i && !i.value && value !== null) i.value = value; };
          put('battery_total', ri.total); put('battery_cca', ri.cca);
          if (ri.cells.length && cells(wrap).every((i) => !i.value)) setCells(wrap, ri.cells);
          if (!remarks.value.includes(ri.remark)) remarks.value = (ri.remark + '\n' + remarks.value).trim();
          copied = ri;
          dirty = true;
          refresh();
          findingsCount();
          wrap.querySelectorAll('.cl-section:not([hidden]):not(.all-done)').forEach((s) => setFold(s.dataset.fold, true));
          show(n + ' answers copied from RI ' + ri.label + '. ' + (ri.again.length ? 'Not OK on the RI, so check again: ' + ri.again.join('; ') + '. ' : '') + 'Do the remaining items, then complete the PDI.', false);
        });
        // Another machine: the copied answers belong to the first one, so they go. Runs before the machine change itself.
        form.addEventListener('change', (e) => {
          if (e.target !== sel && e.target !== client) return;
          if (copied) {
            form.querySelectorAll('input[type=radio]:checked').forEach((i) => { if (copied.radios[i.name] === i.value) i.checked = false; });
            document.querySelectorAll('.cl-wrap').forEach((w) => {
              [['battery_total', copied.total], ['battery_cca', copied.cca]].forEach(([name, v]) => {
                const i = w.querySelector(`[name=${name}]`);
                if (i && v !== null && (i.value === String(v) || +i.value === +v)) i.value = '';
              });
              if (copied.cells.length && copied.cells.every((v, k) => +cells(w)[k]?.value === v)) setCells(w, []);
            });
            remarks.value = remarks.value.replace(copied.remark, '').trim();
            copied = null;
            findingsCount();
          }
        }, true);
        [sel, client, date].forEach((i) => i.addEventListener('change', ask));
        ask();
      }

      // Complete was refused: open the sections that still have items to answer.
      @if (session('error'))
        active()?.querySelectorAll('.cl-section:not([hidden]):not(.all-done)').forEach((s) => setFold(s.dataset.fold, true));
        if (!document.querySelector('[data-fold="general"]').classList.contains('all-done')) setFold('general', true);
      @endif

      // Came from "Upload Photos" on a new report: start at the photos, opened.
      @if (session('to_photos'))
        setFold('photos', true);
        document.querySelector('[data-fold="photos"]').scrollIntoView();
      @endif

      // Save draft / Complete: the buttons wait while the report is being saved (Complete also makes the PDF), so it
      // is sent once. They come back if the page is shown again from the browser's history.
      form.addEventListener('submit', (e) => {
        const b = e.submitter;
        if (!b || !b.name) return;
        const keep = document.createElement('input');
        keep.type = 'hidden'; keep.name = b.name; keep.value = b.value;
        form.append(keep);
        form.querySelectorAll('.report-actions button, .photos-start button').forEach((x) => { x.disabled = true; });
        b.textContent = b.value === 'complete' ? 'Completing…' : 'Saving…';
      });
      window.addEventListener('pageshow', () => {
        form.querySelectorAll('.report-actions button, .photos-start button').forEach((x) => { x.disabled = false; });
        form.querySelector('.report-actions [value=draft]').textContent = 'Save draft';
        form.querySelector('.report-actions [value=complete]').textContent = 'Complete';
        const up = form.querySelector('.photos-start button'); if (up) up.textContent = 'Upload Photos';
        form.querySelectorAll(':scope > input[type=hidden][name=action]').forEach((x) => x.remove());
      });

      // ---- Photos: from the camera or the device, sent to Drive through the app (js/photo-upload.js).
      const msg = document.getElementById('photo-msg');
      const upload = (file, slot, extra = {}) => RTPhotos.send(@json($editing ? route('service.reports.photos.store', $report) : ''), file, { slot, ...extra });
      document.querySelectorAll('.slot[data-slot] input[type=file]').forEach((inp) => inp.addEventListener('change', async () => {
        const slot = inp.closest('.slot'), err = slot.querySelector('.slot-err'); if (!inp.files[0]) return;
        slot.classList.add('busy'); err.textContent = '';
        const data = await upload(inp.files[0], slot.dataset.slot);
        slot.classList.remove('busy'); inp.value = '';
        if (data.error) { err.textContent = data.error; return; }
        bumpPhotos(slot.querySelector('img') ? 0 : 1);
        const im = new Image(); im.src = data.url; slot.querySelector('.slot-img').replaceChildren(im);
        slot.querySelectorAll('[data-replace]').forEach((t) => { t.textContent = t.dataset.replace; });
      }));
      const bumpPhotos = (n) => {
        const c = document.getElementById('photo-count'), now = (parseInt(c.textContent, 10) || 0) + n;
        c.textContent = now > 0 ? now + ' added' : '';
      };
      const extraAdd = document.getElementById('extra-add');
      extraAdd?.querySelectorAll('input[type=file]').forEach((inp) => inp.addEventListener('change', async () => {
        const files = [...inp.files]; if (!files.length) return;
        const t = document.getElementById('extra-title'), d = document.getElementById('extra-desc'), title = t.value, description = d.value;
        extraAdd.classList.add('busy');
        const errors = await RTPhotos.each(files, msg, (f) => upload(f, 'additional', { title, description }), (data) => {
          const box = document.createElement('div'); box.className = 'slot';
          const pic = document.createElement('div'); pic.className = 'slot-img'; const im = new Image(); im.src = data.url; pic.append(im);
          const foot = document.createElement('div'); foot.className = 'slot-foot'; const sp = document.createElement('span'); sp.textContent = title || 'Photo';
          const del = document.createElement('button'); del.type = 'button'; del.className = 'btn ghost small photo-del'; del.dataset.url = data.delete; del.textContent = 'Remove';
          foot.append(sp, del); box.append(pic, foot); document.getElementById('extra-photos').append(box);
          bumpPhotos(1);
        });
        extraAdd.classList.remove('busy'); inp.value = '';
        if (!errors) { t.value = ''; d.value = ''; }
      }));
      document.addEventListener('click', async (e) => {
        const b = e.target.closest('.photo-del'); if (!b) return;
        const res = await fetch(b.dataset.url, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': form.querySelector('[name=_token]').value, Accept: 'application/json' } });
        if (res.ok) { b.closest('.slot').remove(); bumpPhotos(-1); } else msg.textContent = 'Could not remove the photo.';
      });
    })();
  </script>
@endsection
