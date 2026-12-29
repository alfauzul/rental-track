@extends('layouts.app', ['title' => $job->exists ? 'Edit job' : 'New rental job'])
@php
  use App\Models\RentalJob;
  use App\Support\Money;
  // Without Accounts access the rate of an existing job, or of the job being copied, is not shown and stays as it is (update-105).
  $money = Money::can();
  $rateFrom = $money ? null : ($job->exists ? $job : ($copy ?? null));
  $v = fn ($field, $default = null) => old($field, $job->{$field} instanceof \DateTimeInterface ? $job->{$field}->format('Y-m-d') : ($job->{$field} ?? $default));
@endphp

@section('content')
  <x-page-header :title="$job->exists ? 'Edit '.$job->number() : (($copy ?? null) ? 'Duplicate '.$copy->number() : 'New rental job')" :back="$job->exists ? route('rental.show', $job) : route('rental')" />
  <div class="section lift">
    <form method="post" action="{{ $job->exists ? route('rental.update', $job) : route('rental.store') }}" class="panel form" novalidate>
      @csrf
      @if ($job->exists) @method('PUT') @endif
      <x-flash />

      @if ($copy ?? null)
        <input type="hidden" name="duplicate_of" value="{{ $copy->id }}">
        <p class="notice">Duplicate of <a class="link" href="{{ route('rental.show', $copy) }}">{{ $copy->number() }}</a> ({{ $copy->machine->unit_id ?? '–' }}). All details are copied; check the machine and dates, then create the job.</p>
      @endif
      <h2>Client and machine</h2>
      @if ($job->exists)
        {{-- Fixed once the job is made: both drive the billing. A machine changes only by a swap after a breakdown, or a correction when the wrong one was picked. --}}
        <div class="fixed-grid">
          <a class="fixed-card" href="{{ route('clients.show', $job->client_id) }}">
            <small>Client</small><strong>{{ $job->client->name ?? '–' }}</strong><span class="muted">See all jobs with this client ›</span>
          </a>
          <div class="fixed-card">
            <small>Machine</small>
            @if ($job->machine && Gate::allows('module', 'master'))<a class="link-inline" href="{{ route('fleet.show', $job->machine) }}"><strong>{{ $job->machine->label() }}</strong></a>
            @else<strong>{{ $job->machine?->label() ?? '–' }}</strong>@endif
            @if ($canSwap ?? false)<a class="link" href="{{ route('rental.swap', $job) }}">Machine broke down? Swap machine ›</a>
            @elseif (! \App\Http\Controllers\RentalController::canCorrect(auth()->user(), $job))<span class="muted">The machine changes only by a swap after a breakdown.</span>@endif
            @if (\App\Http\Controllers\RentalController::canCorrect(auth()->user(), $job))<a class="link" href="{{ route('rental.correct', $job) }}">Wrong machine picked? Correct it ›</a>@endif
          </div>
        </div>
      @else
        <label class="field">Client
          <input name="client_name" list="clients" value="{{ old('client_name', $clientName ?? null) }}" required autocomplete="off" placeholder="Start typing the client name">
          <small class="hint">Pick from the list. A name that is not on the list is added as a new client.</small>
        </label>
        <datalist id="clients">@foreach ($clients as $c)<option value="{{ $c }}">@endforeach</datalist>

        <label class="field">Machine
          <select name="machine_id" required data-search="Type category, model or machine ID to search">
            <option value="">Choose a machine</option>
            @foreach ($machines as $m)
              @php $over = $m->serviceDue?->overdue; @endphp
              <option value="{{ $m->id }}" @selected((int) $v('machine_id') === $m->id) data-model="{{ $m->model }}" data-key="{{ \App\Support\Analysis::modelKey($m->model) }}">
                {{ $m->label() }}{{ $m->ownership === 'cross_rent' ? ' (cross rent)' : '' }}{{ $m->category ? ' · '.$m->category : '' }}{{ $over ? ' – PM overdue' : '' }}
              </option>
            @endforeach
          </select>
          <small class="hint">Machines with PM overdue can be booked; the job will be flagged.@isset($availabilityBack) <a class="link" href="{{ $availabilityBack }}">Check availability ›</a>@endisset</small>
        </label>
      @endif

      <h2>{{ $rateFrom ? 'Period' : 'Period and rate' }}</h2>
      <div class="field-grid">
        @if ($job->exists)
          @foreach (['start' => 'Start date', 'end' => 'End date'] as $f => $label)
            <div class="field">{{ $label }}
              <div class="date-lock">
                {{ $job->{$f.'_date'}->format('j M Y') }}
                @if ($canDates ?? false)
                  <button type="button" class="pencil" aria-label="Change {{ strtolower($label) }}" onclick="document.getElementById('dlg-{{ $f }}').showModal()"><x-icon name="pencil" :size="18" color="currentColor" /></button>
                @endif
              </div>
              @unless ($canDates ?? false)<small class="hint">Only the sales PIC ({{ $job->sales_pic ?: 'not set' }}) can change this.</small>@endunless
            </div>
          @endforeach
        @else
          <label class="field">Start date<input type="date" name="start_date" value="{{ $v('start_date') }}" required></label>
          <label class="field">End date<input type="date" name="end_date" value="{{ $v('end_date') }}" required></label>
        @endif
        <label class="field">MOB date<input type="date" name="mob_date" value="{{ $v('mob_date') }}"><small class="hint">Blank = start date</small></label>
        <label class="field">DEMOB date<input type="date" name="demob_date" value="{{ $v('demob_date') }}"><small class="hint">Blank = end date</small></label>
        @if ($rateFrom)
          <div class="field">Rental type and rate
            <div class="date-lock">{{ RentalJob::TYPES[$rateFrom->rental_type] ?? $rateFrom->rental_type }}</div>
            <small class="hint">{{ $job->exists ? 'The rate and charges can only be seen and changed with Accounts access.' : 'Same rate and charges as '.$rateFrom->number().'.' }}</small>
          </div>
        @else
        <label class="field">Rental type
          <select name="rental_type" required>@foreach (RentalJob::TYPES as $k => $l)<option value="{{ $k }}" @selected($v('rental_type') === $k)>{{ $l }}</option>@endforeach</select>
        </label>
        <div class="field">
          <label for="rate-input">Rate (RM)</label>
          <div class="rate-row">
            <input id="rate-input" type="number" name="rate" step="0.01" min="0" inputmode="decimal" value="{{ $v('rate') }}" required>
            @if ($money)<button type="button" class="btn ghost small" id="check-rates">Check rates</button>@endif
          </div>
        </div>
        @endif
        <label class="field">Transport
          <select name="transport">@foreach (RentalJob::TRANSPORT as $k => $l)<option value="{{ $k }}" @selected($v('transport') === $k)>{{ $l }}</option>@endforeach</select>
        </label>
        @unless ($rateFrom)<label class="field">Transport charge (RM)<input type="number" name="transport_charge" step="0.01" min="0" inputmode="decimal" value="{{ $v('transport_charge') }}"></label>@endunless
        <label class="field">Status
          <select name="status">@foreach (RentalJob::STATUSES as $k => $l)<option value="{{ $k }}" @selected($v('status') === $k)>{{ $l }}</option>@endforeach</select>
        </label>
        @if (! auth()->user()->isAdmin())
          <div class="field">Sales PIC
            <div class="date-lock">{{ $job->exists ? ($job->sales_pic ?: 'Not set') : auth()->user()->name }}</div>
            <small class="hint">{{ $job->exists ? 'Only an admin can change the sales PIC.' : 'You, as the person creating this job.' }}</small>
          </div>
        @else
          <label class="field">Sales PIC
            <input name="sales_pic" list="sales" value="{{ $v('sales_pic', auth()->user()->name) }}">
            <datalist id="sales">@foreach ($salesPics as $s)<option value="{{ $s }}">@endforeach</datalist>
          </label>
        @endif
      </div>

      <h2>MMHE</h2>
      @php $mmhe = (bool) $v('mmhe'); @endphp
      <label class="check"><input type="hidden" name="mmhe" value="0"><input type="checkbox" name="mmhe" id="mmhe-on" value="1" @checked($mmhe)> MMHE Procedure</label>
      <div id="mmhe-project" @if (! $mmhe) hidden @endif>
        <label class="field">MMHE Project Name
          <input name="mmhe_project" value="{{ $v('mmhe_project') }}" list="mmhe-projects" maxlength="255" autocomplete="off" placeholder="e.g. LNG LAKOJA">
          @error('mmhe_project')<small class="err">{{ $message }}</small>@enderror
          <small class="hint">Use the same name for machines on the same project, so they are easy to find on the MMHE page.</small>
        </label>
        <datalist id="mmhe-projects">@foreach ($mmheProjects as $p)<option value="{{ $p }}">@endforeach</datalist>
      </div>
      <script>
        document.getElementById('mmhe-on').addEventListener('change', (e) => {
          const box = document.getElementById('mmhe-project');
          box.hidden = !e.target.checked;
          if (e.target.checked) box.querySelector('input').focus();
        });
      </script>

      <h2>Site</h2>
      <div class="field-grid">
        <label class="field">Site name<input name="site_name" value="{{ $v('site_name') }}"></label>
        <label class="field">Site PIC<input name="site_pic_name" value="{{ $v('site_pic_name') }}"></label>
        <label class="field">Site PIC phone<input type="tel" name="site_pic_phone" value="{{ $v('site_pic_phone') }}"></label>
      </div>
      <label class="field">Site address<textarea name="site_address" rows="2" id="site_address">{{ $v('site_address') }}</textarea></label>
      <label class="field">Google Maps link
        <input type="url" name="site_map_url" value="{{ $v('site_map_url') }}" placeholder="https://maps.app.goo.gl/..." inputmode="url" autocomplete="off">
        <small class="hint">In Google Maps, drop a pin on the site, tap Share, then Copy link, and paste it here.
          <a href="https://www.google.com/maps" target="_blank" rel="noopener" class="link" onclick="const a=document.getElementById('site_address').value.trim(); if (a) this.href='https://www.google.com/maps/search/?api=1&query='+encodeURIComponent(a);">Open Google Maps ›</a></small>
      </label>
      <label class="field">Notes<textarea name="remarks" rows="2">{{ old('remarks', Money::text($job->remarks)) }}</textarea>@error('remarks')<small class="err">{{ $message }}</small>@enderror</label>

      <div class="form-actions">
        {{-- An admin can delete any job and first sees its records in Accounts and Service (update-149). --}}
        @if ($job->exists && auth()->user()->isAdmin())
          <a class="btn ghost danger" href="{{ route('rental.delete', $job) }}" style="margin-right:auto">Delete job</a>
        @elseif ($job->exists && ! \App\Http\Controllers\RentalController::deleteBlocker($job, auth()->user()))
          <button class="btn ghost danger" type="submit" form="delete-job" style="margin-right:auto">Delete job</button>
        @endif
        <a class="btn ghost" href="{{ $job->exists ? route('rental.show', $job) : route('rental') }}">Cancel</a>
        <button class="btn" type="submit">{{ $job->exists ? 'Save changes' : 'Create job' }}</button>
      </div>
    </form>

    @if ($job->exists && ! auth()->user()->isAdmin() && ! \App\Http\Controllers\RentalController::deleteBlocker($job, auth()->user()))
      <form id="delete-job" method="post" action="{{ route('rental.destroy', $job) }}" onsubmit="return confirm('Delete {{ $job->number() }} ({{ $job->machine->unit_id ?? '' }})? Its planned MOB/DEMOB and billing lines are removed too.')">@csrf @method('DELETE')</form>
    @endif
    @if ($job->exists && ($canDates ?? false))
      @foreach (['start' => 'start date', 'end' => 'end date'] as $f => $label)
        <dialog id="dlg-{{ $f }}" class="sheet">
          <form method="post" action="{{ route('rental.dates', $job) }}" class="form" data-current="{{ $job->{$f.'_date'}->format('Y-m-d') }}">
            @csrf
            <input type="hidden" name="field" value="{{ $f }}">
            <input type="hidden" name="confirm_early" value="0">
            <h2>Change {{ $label }}</h2>
            <p class="muted" style="margin:0">Now {{ $job->{$f.'_date'}->format('j M Y') }}.</p>
            <label class="field">New {{ $label }}<input type="date" name="date" value="{{ $job->{$f.'_date'}->format('Y-m-d') }}" required></label>
            @if ($f === 'end' && ($nx = \App\Models\RentalJob::nextJobsSoon([$job])[$job->id] ?? null))
              <p class="notice error">{{ $nx->number() }} ({{ $nx->client->name ?? '–' }}) starts on this machine {{ $nx->start_date->format('j M Y') }}. Without another machine for that job, the end date can't go past {{ $nx->start_date->copy()->subDay()->format('j M Y') }}.</p>
            @endif
            @if ($f === 'end')
              <p class="notice warn early-warning" hidden>The new end date is earlier than the current end date. For early DEMOB, a CN will be generated.</p>
            @endif
            <div class="form-actions plain">
              <button class="btn ghost" type="button" onclick="this.closest('dialog').close()">Cancel</button>
              <button class="btn" type="submit">Save</button>
            </div>
          </form>
        </dialog>
      @endforeach
      <script>
        document.querySelectorAll('dialog form[data-current]').forEach((f) => {
          const date = f.querySelector('input[name=date]'), warn = f.querySelector('.early-warning'), btn = f.querySelector('button[type=submit]');
          const check = () => {
            const early = !!warn && date.value && date.value < f.dataset.current;
            if (warn) warn.hidden = !early;
            f.querySelector('input[name=confirm_early]').value = early ? '1' : '0';
            btn.textContent = early ? 'Confirm early end' : 'Save';
          };
          date.addEventListener('input', check); check();
        });
      </script>
    @endif

    @if ($money)
    {{-- Check rates (zul 19 Dec, update-51): Rental Rate for the machine's model and the rental type. --}}
    <dialog id="dlg-rates" class="sheet rate-sheet" aria-labelledby="rates-title"
      data-card='@json($rateCard)' data-fixed-key="{{ $job->exists ? \App\Support\Analysis::modelKey($job->machine?->model) : '' }}" data-fixed-model="{{ $job->exists ? $job->machine?->model : '' }}">
      <h2 id="rates-title">Check rates</h2>
      <p class="muted rate-for" style="margin:0"></p>
      <div class="seg yes-no" role="radiogroup" aria-label="Rate for">
        <label><input type="radio" name="rate_for" value="end_user" checked><span>End User</span></label>
        <label><input type="radio" name="rate_for" value="partner"><span>Cross Rental Partners</span></label>
      </div>
      <div class="rate-result"><strong></strong><small class="muted"></small></div>
      <div class="form-actions plain">
        <button type="button" class="btn ghost" data-close>Close</button>
        <button type="button" class="btn" data-use>Use rate</button>
      </div>
    </dialog>
    <script>
      (() => {
        const dlg = document.getElementById('dlg-rates');
        const form = document.querySelector('form.panel.form');
        if (!dlg || !form) return;
        const card = JSON.parse(dlg.dataset.card || '{}');
        const per = { monthly: 'month', weekly: 'week', daily: 'day' };
        const typeName = { monthly: 'Monthly', weekly: 'Weekly', daily: 'Daily' };
        const fmt = (n) => n.toLocaleString('en-MY', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        let rate = null;
        function current() {
          const sel = form.querySelector('select[name=machine_id]');
          const opt = sel && sel.selectedOptions[0];
          return {
            key: opt && opt.value ? opt.dataset.key : dlg.dataset.fixedKey,
            model: opt && opt.value ? opt.dataset.model : dlg.dataset.fixedModel,
            type: (form.querySelector('select[name=rental_type]') || {}).value,
          };
        }
        function show() {
          const c = current();
          const who = dlg.querySelector('input[name=rate_for]:checked').value;
          const out = dlg.querySelector('.rate-result strong');
          const note = dlg.querySelector('.rate-result small');
          const use = dlg.querySelector('[data-use]');
          dlg.querySelector('.rate-for').textContent = (c.model ? 'Model ' + c.model : 'No machine chosen') + ' · ' + (typeName[c.type] || '');
          rate = null;
          if (!c.model) { out.textContent = '–'; note.textContent = 'Choose the machine first.'; }
          else if (!card[c.key] || !card[c.key][who] || card[c.key][who][c.type] == null) {
            out.textContent = '–'; note.textContent = 'No ' + (who === 'partner' ? 'Cross Rental Partners' : 'End User') + ' ' + (typeName[c.type] || '').toLowerCase() + ' rate for ' + c.model + ' on Rental Rate.';
          } else {
            rate = card[c.key][who][c.type];
            out.textContent = 'RM ' + fmt(rate); note.textContent = 'per ' + per[c.type];
          }
          use.disabled = rate === null;
        }
        document.getElementById('check-rates').addEventListener('click', () => {
          show();
          dlg.showModal();
        });
        dlg.querySelectorAll('input[name=rate_for]').forEach((r) => r.addEventListener('change', show));
        dlg.querySelector('[data-close]').addEventListener('click', () => dlg.close());
        dlg.querySelector('[data-use]').addEventListener('click', () => {
          if (rate === null) return;
          const input = document.getElementById('rate-input');
          input.value = rate.toFixed(2);
          input.dispatchEvent(new Event('input', { bubbles: true }));
          dlg.close();
          input.focus();
        });
      })();
    </script>
    @endif
  </div>
@endsection
