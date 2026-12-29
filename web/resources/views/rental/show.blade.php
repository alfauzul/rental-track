@extends('layouts.app', ['title' => $job->number()])
@php
  use App\Models\RentalJob;
  use App\Support\Money;
  $money = Money::can(); // rates and amounts: Accounts access only (update-105)
  $due = $job->machine?->serviceDue;
  $phase = $job->phase();
  $phaseLabel = ['on_rent' => 'On rent', 'upcoming' => 'Upcoming', 'ended' => 'Ended', 'tentative' => 'Tentative', 'cancelled' => 'Cancelled'][$phase];
  if ($late) {
      $phaseLabel = 'On rent, past the end date';
  }
@endphp

@section('content')
  <x-page-header :title="($job->machine->unit_id ?? 'Rental job')" :sub="$job->number().' · '.$phaseLabel" :back="route('rental')">
    @can('module', ['rental', 'edit'])
      {{-- Icon buttons (zul 19 Dec, update-58); the name shows on hover and is read out by screen readers. --}}
      {{-- On desktop the same buttons show their name beside the icon (zul 20 Dec, update-60). --}}
      @if ($canSwap)<a href="{{ route('rental.swap', $job) }}" class="head-icon" title="Swap machine" aria-label="Swap machine"><x-icon name="swap" :size="20" color="currentColor" /><span class="head-icon-label">Swap machine</span></a>@endif
      <a href="{{ route('rental.create', ['copy' => $job->id]) }}" class="head-icon" title="Duplicate job" aria-label="Duplicate job"><x-icon name="copy" :size="20" color="currentColor" /><span class="head-icon-label">Duplicate</span></a>
      <a href="{{ route('rental.edit', $job) }}" class="head-icon solid" title="Edit job" aria-label="Edit job"><x-icon name="pencil" :size="20" color="currentColor" /><span class="head-icon-label">Edit</span></a>
    @endcan
  </x-page-header>

  <div class="section lift">
    <x-flash />
    @if ($job->replacement)
      <p class="notice">Machine swapped on {{ $job->end_date->format('j M Y') }} after a breakdown. The rental continues as
        <a class="link" href="{{ route('rental.show', $job->replacement) }}">{{ $job->replacement->number() }} ({{ $job->replacement->machine->unit_id ?? '–' }})</a>.</p>
    @endif
    @if ($job->replacedJob)
      <p class="notice">Replacement machine. This rental continues <a class="link" href="{{ route('rental.show', $job->replacedJob) }}">{{ $job->replacedJob->number() }} ({{ $job->replacedJob->machine->unit_id ?? '–' }})</a> after a breakdown.</p>
    @endif
    @if ($due?->next_pm_due && $due->next_pm_due->lte($job->end_date) && in_array($phase, ['on_rent', 'upcoming'], true))
      <p class="notice warn">{{ $due->overdue ? 'PM overdue' : 'PM due during this rental' }}: the last quarterly PM was {{ $due->last_pm_date?->format('j M Y') ?? 'not recorded' }}, due {{ $due->next_pm_due->format('j M Y') }}{{ $due->overdue ? ' ('.(int) $due->next_pm_due->diffInDays(today()).' '.\Illuminate\Support\Str::plural('day', (int) $due->next_pm_due->diffInDays(today())).' ago)' : '' }}.@if ($due->hours_since_pm !== null && $due->hours_since_pm >= 0 && $job->machine->current_hourmeter !== null) The machine has run {{ number_format($due->hours_since_pm, 0) }} hours since that PM (hourmeter {{ number_format($job->machine->current_hourmeter - $due->hours_since_pm, 1) }} to {{ number_format($job->machine->current_hourmeter, 1) }}).@endif Plan the PM at site.</p>
    @endif

    @if ($late)
      @php $demob = $job->movements->where('kind', 'demob')->where('status', 'planned')->whereNull('deleted_at')->first(); @endphp
      <p class="notice error">This rental ended on {{ $job->end_date->format('j M Y') }}, but the DEMOB is not done{{ $demob?->planned_date ? ' (planned '.$demob->planned_date->format('j M Y').')' : '' }}. The machine still counts as On rental.
        @if (! $job->replacement)
          If the client extended,
          @if ($canDates && Gate::allows('module', ['rental', 'edit']))
            <a class="link-inline" href="{{ route('rental.edit', $job) }}">update the end date</a>.
          @else
            the sales PIC ({{ $job->sales_pic ?? 'not set' }}) has to update the end date.
          @endif
        @endif
        If the machine is back,
        @if ($demob && Gate::allows('mark-moves'))
          <a class="link-inline" href="{{ route('moves.edit', $demob) }}">mark the DEMOB done</a>.
        @else
          the DEMOB has to be marked done.
        @endif
      </p>
    @endif

    @if ($job->backBeforeEnd())
      <p class="notice warn">The DEMOB was done on {{ $job->backOn()->format('j M Y') }}, before the end date {{ $job->end_date->format('j M Y') }}. The machine is no longer On rental. Invoices still follow the rental period up to the end date.
        If the client stopped early,
        @if ($canDates && Gate::allows('module', ['rental', 'edit']))
          <a class="link-inline" href="{{ route('rental.edit', $job) }}">change the end date</a>.
        @else
          the sales PIC ({{ $job->sales_pic ?? 'not set' }}) has to change the end date.
        @endif
      </p>
    @endif

    @php $next = \App\Models\RentalJob::nextJobsSoon([$job])[$job->id] ?? null; @endphp
    @if ($next)
      @php $nextIn = (int) today()->diffInDays($next->start_date); @endphp
      <p class="notice error">Next rental lined up for this machine: <a class="link" href="{{ route('rental.show', $next) }}">{{ $next->number() }}</a>
        ({{ $next->client->name ?? '–' }}{{ $next->status === 'tentative' ? ', tentative' : '' }}) starts {{ $next->start_date->format('j M Y') }}, {{ $nextIn === 0 ? 'today' : 'in '.$nextIn.' '.\Illuminate\Support\Str::plural('day', $nextIn) }}.
        This rental can't be extended past {{ $next->start_date->copy()->subDay()->format('j M Y') }} with this machine. To extend it, find another machine for {{ $next->number() }}.</p>
    @endif

    <div class="grid-2">
      <div class="panel">
        <h2>Job</h2>
        <dl class="facts">
          <dt>Client</dt><dd>@if ($job->client)<a class="link-inline" href="{{ route('clients.show', $job->client) }}">{{ $job->client->name }}</a>@else – @endif</dd>
          <dt>Machine</dt><dd>@if ($job->machine && Gate::allows('module', 'master'))<a class="link-inline" href="{{ route('fleet.show', $job->machine) }}">{{ $job->machine->label() }}</a>@else{{ $job->machine?->label() ?? '–' }}@endif<x-pma :machine="$job->machine" />@if ($job->machine?->pma_expiry) <span class="muted">(PMA {{ $job->machine->pmaState() === 'expired' ? 'expired' : 'expires' }} {{ $job->machine->pma_expiry->format('j M Y') }})</span>@endif
            @if (Gate::allows('module', ['rental', 'edit']) && \App\Http\Controllers\RentalController::canCorrect(auth()->user(), $job))<br><a class="link small-link" style="margin-left:0" href="{{ route('rental.correct', $job) }}">Wrong machine? Correct it ›</a>@endif</dd>
          <dt>Rental period</dt><dd>{{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }} <span class="muted">({{ $job->start_date->diffInDays($job->end_date) + 1 }} days)</span></dd>
          @if ($money)<dt>Rate</dt><dd>{{ $job->rateText() }}</dd>@endif
          <dt>Transport</dt><dd>{{ RentalJob::TRANSPORT[$job->transport] ?? '–' }}@if ($money && (float) $job->transport_charge > 0) · RM {{ number_format((float) $job->transport_charge, 2) }}@endif</dd>
          <dt>Sales PIC</dt><dd>{{ $job->sales_pic ?? '–' }}</dd>
          <dt>Status</dt><dd>{{ RentalJob::STATUSES[$job->status] }}</dd>
          @if ($job->mmhe)<dt>MMHE</dt><dd>{{ $job->mmhe_project ?: 'No project name' }} · <a class="link-inline" href="{{ route('mmhe.show', $job) }}">{{ $job->mmheSteps()->doneCount() }} of {{ count(\App\Models\MmhePaperwork::STEPS) }} steps done ›</a></dd>@endif
        </dl>
      </div>
      <div class="panel">
        <div class="row" style="border-top:0;padding:0">
          <h2>Site</h2>
          <div class="site-actions">
            @if ($job->mapUrl())<a class="btn ghost small" href="{{ $job->mapUrl() }}" target="_blank" rel="noopener"><x-icon name="pin" :size="16" color="currentColor" />&nbsp;Google Maps</a>@endif
            {{-- Anyone who can open the job can update the site (zul 20 Dec, update-60). --}}
            <button type="button" class="btn ghost small" onclick="document.getElementById('dlg-site').showModal()"><x-icon name="pencil" :size="16" color="currentColor" />&nbsp;Update</button>
          </div>
        </div>
        <dl class="facts">
          <dt>Site</dt><dd>{{ $job->site_name ?? '–' }}</dd>
          @if ($job->site_address)<dt>Address</dt><dd class="pre">{{ $job->site_address }}</dd>@endif
          <dt>Site PIC</dt><dd>{{ $job->site_pic_name ?? '–' }}@if ($job->site_pic_phone) · <a class="link-inline" href="tel:{{ preg_replace('/[^\d+]/', '', $job->site_pic_phone) }}">{{ $job->site_pic_phone }}</a>@endif</dd>
          @if ($job->remarks)<dt>Notes</dt><dd class="pre">{{ Money::text($job->remarks) }}</dd>@endif
        </dl>
        {{-- Shown when someone other than the sales PIC changed the site outside the job's Edit form. --}}
        @if ($job->site_updated_by)
          <p class="site-updated">Site last updated by {{ $job->site_updated_by }}@if ($job->site_updated_at) on {{ $job->site_updated_at->format('j M Y, g:i a') }}@endif</p>
        @endif
      </div>
    </div>

    <div class="panel">
      <h2>MOB and DEMOB</h2>
      @forelse ($job->movements as $m)
        <div class="row">
          <div>
            <strong>{{ \App\Models\Movement::KINDS[$m->kind] }}</strong>
            <small>
              @if ($m->status === 'done')Done {{ ($m->done_at ?? $m->planned_date)?->format('j M Y') }}@if ($m->hourmeter !== null) · {{ number_format($m->hourmeter, 1) }} h @endif @if ($m->kind === 'demob' && $m->to_location) · to {{ $m->to_location }}@endif @if ($m->driver) · {{ $m->driver->name }}@endif
              @elseif ($m->status === 'cancelled')Cancelled
              @else Planned {{ $m->planned_date?->format('j M Y') ?? '–' }}@if ($m->isLate()) <span class="chip orange">Late</span>@endif
              @endif
            </small>
          </div>
          @if ($m->status === 'planned')
            @can('mark-moves')<a class="btn ghost small" href="{{ route('moves.edit', $m) }}">Mark done</a>@endcan
          @elseif ($m->canUndo())
            @can('mark-moves')<form method="post" action="{{ route('moves.undo', $m) }}" class="inline" onsubmit="return confirm('Undo this {{ \App\Models\Movement::KINDS[$m->kind] }}? It goes back to planned.')">@csrf<button class="btn ghost small" type="submit">Undo</button></form>@endcan
          @endif
        </div>
        @if ($m->status !== 'cancelled')
          <div class="transporter">
            <x-icon name="vehicle" :size="18" color="currentColor" />
            <div>
              <small>Transporter</small>
              <span>{{ $m->transporterText() ?? 'Not added yet' }}</span>
              @if ($m->kind === 'mob' && $m->from_location)<span>Collected from {{ $m->from_location }}</span>
              @elseif ($m->kind === 'demob' && $m->status === 'planned' && $m->to_location)<span>Deliver to {{ $m->to_location }}</span>@endif
            </div>
            @can('module', ['move', 'edit'])<a class="btn ghost small" href="{{ route('moves.transport', $m) }}">{{ $m->hasTransporter() ? 'Edit' : '+ Transporter' }}</a>@endcan
          </div>
        @endif
      @empty
        <p class="muted">No MOB or DEMOB recorded.</p>
      @endforelse
    </div>

    @if ($lines !== null || $charges !== null)
      <div class="panel" id="billing">
        <div class="bill-head">
          <h2>Billing</h2>
          <div class="bill-actions">
            @if ($lines !== null)@can('module', ['accounts', 'edit'])<a class="btn ghost small" href="{{ route('accounts.create', ['job' => $job->number()]) }}">+ Invoice</a>@endcan @endif
            @if ($charges !== null)@can('module', ['back_charge', 'edit'])<a class="btn ghost small" href="{{ route('back-charges.create', ['job' => $job->number()]) }}">+ Backcharge</a>@endcan @endif
          </div>
        </div>
        @if ($lines !== null)
          @if ($charges !== null)<h3 class="sub">Invoices</h3>@endif
          @forelse ($lines as $l)
            <a class="row" href="{{ $l->credit_for_id ? route('credit-notes.show', $l->id) : route('accounts.show', $l->id) }}">
              <div>
                <strong>{{ $l->credit_for_id ? 'Credit note' : $l->due_date->format('j M Y') }}</strong>
                <small>{{ $l->period_start?->format('j M') }}@if ($l->period_end) – {{ $l->period_end->format('j M') }}@endif @if ($l->invoice_no) · {{ $l->invoice_no }}@endif @if ($l->manual) · manually added @endif</small>
              </div>
              <div class="right">
                <strong>RM {{ number_format($l->amount(), 2) }}</strong>
                <small>@if ($l->needsAttention())<span class="chip red">Check</span> @endif<span class="chip {{ $l->stageClass() }}">{{ $l->credit_for_id ? ($l->cn_no ? 'CN '.$l->cn_no : 'CN to issue') : (\App\Models\InvoiceLine::STAGES[$l->stage] ?? $l->stage) }}</span></small>
              </div>
            </a>
          @empty
            <p class="muted">No invoices yet.</p>
          @endforelse
        @endif
        @if ($charges !== null)
          <h3 class="sub">Backcharges</h3>
          @forelse ($charges as $c)
            <a class="row" href="{{ route('back-charges.show', $c) }}">
              <div>
                <strong>{{ $money ? (Str::limit((string) $c->sales_remarks, 60) ?: 'Backcharge') : 'Backcharge' }}</strong>
                <small>{{ $c->invoice_date?->format('j M Y') ?? $c->created_at?->format('j M Y') }}@if ($c->invoice_no) · {{ $c->invoice_no }}@endif</small>
              </div>
              <div class="right">
                @if ($money)<strong>RM {{ number_format((float) $c->amount, 2) }}</strong>@endif
                <small><span class="chip {{ $c->issued ? 'green' : 'orange' }}">{{ $c->issued ? 'Invoiced' : 'To issue' }}</span></small>
              </div>
            </a>
          @empty
            <p class="muted">No backcharges.</p>
          @endforelse
        @endif
      </div>
    @endif

    {{-- Anyone can log a call (update-135); the calls themselves need Service access. --}}
      @php $seesCalls = Gate::allows('module', ['service']); $calls = ! $seesCalls ? [] : \App\Models\ServiceCall::live()->where('job_id', $job->id)->latest('reported_at')->get(); @endphp
      <div class="panel">
        <div class="row" style="border-top:0;padding:0"><h2>Service calls</h2>
          <a class="btn ghost small" href="{{ route('service.calls.create', ['job' => $job->id]) }}">+ Service call</a></div>
        @forelse ($calls as $c)
          @php [$sl, $sc] = \App\Models\ServiceCall::STATES[$c->state()]; @endphp
          <a class="row" href="{{ route('service.calls.show', $c) }}">
            <div><strong>{{ $c->number() }}</strong> <span class="chip {{ $sc }}">{{ $sl }}</span><small>{{ \Illuminate\Support\Str::limit(Money::text($c->issue), 120) }}</small></div>
            <div class="right"><small>{{ $c->reported_at?->format('j M Y') }}</small></div>
          </a>
        @empty
          <p class="muted" style="margin:0">{{ $seesCalls ? 'No service calls for this job.' : 'Report a problem with this machine to the service team.' }}</p>
        @endforelse
      </div>

    <div class="panel">
      <h2>Remarks</h2>
      <form method="post" action="{{ route('rental.remark', $job) }}" class="remark-form">
        @csrf
        <textarea name="body" rows="2" required maxlength="2000" placeholder="Add a remark for the team"></textarea>
        <button class="btn" type="submit">Add</button>
      </form>
      @forelse ($job->remarksLog as $r)
        <div class="row column">
          <small>{{ $r->author ?? 'Someone' }} · {{ $r->created_at?->format('j M Y, g:i a') }}@if ($r->edited_at) · edited {{ $r->edited_at->format('j M, g:i a') }}@if ($r->edited_by && $r->edited_by !== $r->author) by {{ $r->edited_by }}@endif @endif</small>
          @if ($r->canEdit(auth()->user()))
            <details class="remark-edit">
              <summary><span class="pre">{{ Money::text($r->body) }}</span> <span class="link small-link">Edit</span></summary>
              <form method="post" action="{{ route('rental.remark.update', [$job, $r]) }}" class="remark-form">
                @csrf @method('PUT')
                <textarea name="body" rows="3" required maxlength="2000">{{ Money::text($r->body) }}</textarea>
                <button class="btn" type="submit">Save</button>
              </form>
            </details>
          @else
            <div class="pre">{{ Money::text($r->body) }}</div>
          @endif
        </div>
      @empty
        <p class="muted">No remarks yet.</p>
      @endforelse
    </div>
  </div>
    <dialog id="dlg-site" class="sheet" aria-labelledby="site-title">
      <form method="post" action="{{ route('rental.site', $job) }}" class="form">
        @csrf @method('PUT')
        <h2 id="site-title">Update site</h2>
        <label class="field">Site<input name="site_name" value="{{ old('site_name', $job->site_name) }}" maxlength="255"></label>
        <label class="field">Address<textarea name="site_address" rows="3" maxlength="2000">{{ old('site_address', $job->site_address) }}</textarea></label>
        <label class="field">Google Maps link<input type="url" name="site_map_url" value="{{ old('site_map_url', $job->site_map_url) }}" placeholder="https://maps.app.goo.gl/..." maxlength="500"></label>
        <div class="field-grid">
          <label class="field">Site PIC<input name="site_pic_name" value="{{ old('site_pic_name', $job->site_pic_name) }}" maxlength="255"></label>
          <label class="field">PIC phone<input type="tel" name="site_pic_phone" value="{{ old('site_pic_phone', $job->site_pic_phone) }}" maxlength="255"></label>
        </div>
        @if ($errors->hasAny(['site_name', 'site_address', 'site_map_url', 'site_pic_name', 'site_pic_phone']))
          <p class="notice error">{{ $errors->first() }}</p>
        @endif
        <div class="form-actions plain">
          <button class="btn ghost" type="button" onclick="this.closest('dialog').close()">Cancel</button>
          <button class="btn" type="submit">Save</button>
        </div>
      </form>
    </dialog>
    @if ($errors->hasAny(['site_name', 'site_address', 'site_map_url', 'site_pic_name', 'site_pic_phone']))
      <script>document.getElementById('dlg-site').showModal();</script>
    @endif
@endsection
