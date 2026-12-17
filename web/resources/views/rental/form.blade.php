@extends('layouts.app', ['title' => $job->exists ? 'Edit job' : 'New rental job'])
@php
  use App\Models\RentalJob;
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
        {{-- Fixed once the job is made: both drive the billing. A machine changes only by a swap after a breakdown. --}}
        <div class="fixed-grid">
          <a class="fixed-card" href="{{ route('clients.show', $job->client_id) }}">
            <small>Client</small><strong>{{ $job->client->name ?? '–' }}</strong><span class="muted">See all jobs with this client ›</span>
          </a>
          <div class="fixed-card">
            <small>Machine</small><strong>{{ $job->machine?->label() ?? '–' }}</strong>
            @if ($canSwap ?? false)<a class="link" href="{{ route('rental.swap', $job) }}">Machine broke down? Swap machine ›</a>
            @else<span class="muted">The machine changes only by a swap after a breakdown.</span>@endif
          </div>
        </div>
      @else
        <label class="field">Client
          <input name="client_name" list="clients" value="{{ old('client_name', $clientName ?? null) }}" required autocomplete="off" placeholder="Start typing the client name">
          <small class="hint">Pick from the list. A name that is not on the list is added as a new client.</small>
        </label>
        <datalist id="clients">@foreach ($clients as $c)<option value="{{ $c }}">@endforeach</datalist>

        <label class="field">Machine
          <select name="machine_id" required>
            <option value="">Choose a machine</option>
            @foreach ($machines as $m)
              @php $over = $m->serviceDue?->overdue; @endphp
              <option value="{{ $m->id }}" @selected((int) $v('machine_id') === $m->id) >
                {{ $m->label() }}{{ $m->ownership === 'cross_rent' ? ' (cross rent)' : '' }}{{ $over ? ' – PM overdue' : '' }}
              </option>
            @endforeach
          </select>
          <small class="hint">Machines with PM overdue can be booked; the job will be flagged.@isset($availabilityBack) <a class="link" href="{{ $availabilityBack }}">Check availability ›</a>@endisset</small>
        </label>
      @endif

      <h2>Period and rate</h2>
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
        <label class="field">Rental type
          <select name="rental_type" required>@foreach (RentalJob::TYPES as $k => $l)<option value="{{ $k }}" @selected($v('rental_type') === $k)>{{ $l }}</option>@endforeach</select>
        </label>
        <label class="field">Rate (RM)<input type="number" name="rate" step="0.01" min="0" inputmode="decimal" value="{{ $v('rate') }}" required></label>
        <label class="field">Transport
          <select name="transport">@foreach (RentalJob::TRANSPORT as $k => $l)<option value="{{ $k }}" @selected($v('transport') === $k)>{{ $l }}</option>@endforeach</select>
        </label>
        <label class="field">Transport charge (RM)<input type="number" name="transport_charge" step="0.01" min="0" inputmode="decimal" value="{{ $v('transport_charge') }}"></label>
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
      <label class="field">Notes<textarea name="remarks" rows="2">{{ $v('remarks') }}</textarea></label>

      <div class="form-actions">
        @if ($job->exists && ! \App\Http\Controllers\RentalController::deleteBlocker($job, auth()->user()))
          <button class="btn ghost danger" type="submit" form="delete-job" style="margin-right:auto">Delete job</button>
        @endif
        <a class="btn ghost" href="{{ $job->exists ? route('rental.show', $job) : route('rental') }}">Cancel</a>
        <button class="btn" type="submit">{{ $job->exists ? 'Save changes' : 'Create job' }}</button>
      </div>
    </form>

    @if ($job->exists && ! \App\Http\Controllers\RentalController::deleteBlocker($job, auth()->user()))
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
  </div>
@endsection
