@extends('layouts.app', ['title' => $job->number()])
@php
  use App\Models\RentalJob;
  $due = $job->machine?->serviceDue;
  $phase = $job->phase();
  $phaseLabel = ['on_rent' => 'On rent', 'upcoming' => 'Upcoming', 'ended' => 'Ended', 'tentative' => 'Tentative', 'cancelled' => 'Cancelled'][$phase];
  $stage = ['to_be_invoiced' => 'To invoice', 'pending_payment' => 'Awaiting payment', 'payment_overdue' => 'Payment overdue', 'payment_received' => 'Paid'];
@endphp

@section('content')
  <x-page-header :title="($job->machine->unit_id ?? 'Rental job')" :sub="$job->number().' · '.$phaseLabel" :back="route('rental')">
    @can('module', ['rental', 'edit'])<a href="{{ route('rental.edit', $job) }}" class="btn white">Edit</a>@endcan
  </x-page-header>

  <div class="section lift">
    <x-flash />
    @if ($due?->overdue && in_array($phase, ['on_rent', 'upcoming'], true))
      <p class="notice warn">Service overdue: the last quarterly PM was {{ $due->last_pm_date?->format('j M Y') ?? 'not recorded' }}, due {{ $due->next_pm_due->format('j M Y') }}.@if ($due->hours_since_pm !== null) {{ number_format($due->hours_since_pm, 0) }} hours since.@endif</p>
    @endif

    <div class="grid-2">
      <div class="panel">
        <h2>Job</h2>
        <dl class="facts">
          <dt>Client</dt><dd>{{ $job->client->name ?? '–' }}</dd>
          <dt>Machine</dt><dd>{{ $job->machine?->label() ?? '–' }}</dd>
          <dt>Rental period</dt><dd>{{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }} <span class="muted">({{ $job->start_date->diffInDays($job->end_date) + 1 }} days)</span></dd>
          <dt>Rate</dt><dd>{{ $job->rateText() }}</dd>
          <dt>Transport</dt><dd>{{ RentalJob::TRANSPORT[$job->transport] ?? '–' }}@if ((float) $job->transport_charge > 0) · RM {{ number_format((float) $job->transport_charge, 2) }}@endif</dd>
          <dt>Sales PIC</dt><dd>{{ $job->sales_pic ?? '–' }}</dd>
          <dt>Status</dt><dd>{{ RentalJob::STATUSES[$job->status] }}</dd>
        </dl>
      </div>
      <div class="panel">
        <h2>Site</h2>
        <dl class="facts">
          <dt>Site</dt><dd>{{ $job->site_name ?? '–' }}</dd>
          @if ($job->site_address)<dt>Address</dt><dd class="pre">{{ $job->site_address }}</dd>@endif
          <dt>Site PIC</dt><dd>{{ $job->site_pic_name ?? '–' }}@if ($job->site_pic_phone) · <a class="link-inline" href="tel:{{ preg_replace('/[^\d+]/', '', $job->site_pic_phone) }}">{{ $job->site_pic_phone }}</a>@endif</dd>
          @if ($job->remarks)<dt>Notes</dt><dd class="pre">{{ $job->remarks }}</dd>@endif
        </dl>
      </div>
    </div>

    <div class="panel">
      <h2>MOB and DEMOB</h2>
      @forelse ($job->movements as $m)
        <div class="row">
          <div>
            <strong>{{ \App\Models\Movement::KINDS[$m->kind] }}</strong>
            <small>
              @if ($m->status === 'done')Done {{ ($m->done_at ?? $m->planned_date)?->format('j M Y') }}@if ($m->hourmeter !== null) · {{ number_format($m->hourmeter, 1) }} h @endif @if ($m->driver) · {{ $m->driver->name }}@endif
              @elseif ($m->status === 'cancelled')Cancelled
              @else Planned {{ $m->planned_date?->format('j M Y') ?? '–' }}@if ($m->isLate()) <span class="chip orange">Late</span>@endif
              @endif
            </small>
          </div>
          @if ($m->status === 'planned')
            @can('module', ['move', 'edit'])<a class="btn ghost small" href="{{ route('moves.edit', $m) }}">Mark done</a>@endcan
          @elseif ($m->canUndo())
            @can('module', ['move', 'edit'])<form method="post" action="{{ route('moves.undo', $m) }}" class="inline" onsubmit="return confirm('Undo this {{ \App\Models\Movement::KINDS[$m->kind] }}? It goes back to planned.')">@csrf<button class="btn ghost small" type="submit">Undo</button></form>@endcan
          @endif
        </div>
      @empty
        <p class="muted">No MOB or DEMOB recorded.</p>
      @endforelse
    </div>

    @if ($lines !== null)
      <div class="panel">
        <h2>Billing</h2>
        @forelse ($lines as $l)
          <div class="row">
            <div>
              <strong>{{ $l->due_date->format('j M Y') }}</strong>
              <small>{{ $l->period_start?->format('j M') }}@if ($l->period_end) – {{ $l->period_end->format('j M') }}@endif @if ($l->invoice_no) · {{ $l->invoice_no }}@endif</small>
            </div>
            <div class="right">
              <strong>RM {{ number_format((float) ($l->invoiced_amount ?? $l->amount_to_invoice), 2) }}</strong>
              <small><span @class(['chip', 'orange' => in_array($l->stage, ['to_be_invoiced', 'payment_overdue'], true), 'green' => $l->stage === 'payment_received'])>{{ $stage[$l->stage] ?? $l->stage }}</span></small>
            </div>
          </div>
        @empty
          <p class="muted">No billing lines yet.</p>
        @endforelse
      </div>
    @endif

    <div class="panel">
      <h2>Remarks</h2>
      <form method="post" action="{{ route('rental.remark', $job) }}" class="remark-form">
        @csrf
        <textarea name="body" rows="2" required maxlength="2000" placeholder="Add a remark for the team"></textarea>
        <button class="btn" type="submit">Add</button>
      </form>
      @forelse ($job->remarksLog as $r)
        <div class="row column">
          <small>{{ $r->author ?? 'Someone' }} · {{ $r->created_at?->format('j M Y, g:i a') }}</small>
          <div class="pre">{{ $r->body }}</div>
        </div>
      @empty
        <p class="muted">No remarks yet.</p>
      @endforelse
    </div>
  </div>
@endsection
