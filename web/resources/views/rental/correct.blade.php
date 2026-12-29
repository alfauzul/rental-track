@extends('layouts.app', ['title' => 'Correct machine'])
@php
  $now = $job->machine->unit_id ?? 'the current machine';
  $n = fn (int $k, string $one) => $k.' '.\Illuminate\Support\Str::plural($one, $k);
  // Only what this person may know about: billing needs Accounts, backcharges their own level, calls need Service.
  $moves = array_filter([
      'MOB and DEMOB'.($counts['done'] ? ', with the dates, hourmeter and depot already recorded' : ''),
      $counts['invoices'] && Gate::allows('module', ['accounts']) ? $n($counts['invoices'], 'invoice').' (number, amount and dates stay the same)' : null,
      $counts['credits'] && Gate::allows('module', ['accounts']) ? $n($counts['credits'], 'credit note') : null,
      $counts['charges'] && Gate::allows('module', ['back_charge']) ? $n($counts['charges'], 'backcharge') : null,
      $counts['calls'] && Gate::allows('module', ['service']) ? $n($counts['calls'], 'service call') : null,
  ]);
@endphp

@section('content')
  <x-page-header title="Correct machine" :sub="$job->number().' · '.$now.' · '.($job->client->name ?? '')" :back="route('rental.show', $job)" />
  <div class="section lift">
    <div class="panel form">
      <x-flash />
      <h2>Which machine was really delivered?</h2>
      <p class="notice warn">Use this only when the wrong machine was picked for this job. If {{ $now }} was delivered and then broke down, use Swap machine instead.</p>
      <dl class="facts">
        <dt>Machine now</dt><dd>{{ $job->machine?->label() ?? '–' }}</dd>
        <dt>Rental period</dt><dd>{{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }}</dd>
      </dl>
      <form method="post" action="{{ route('rental.correct.store', $job) }}" class="form" style="display:grid;gap:16px">
        @csrf
        <label class="field">Right machine
          <select name="machine_id" required>
            <option value="">Choose the machine</option>
            @foreach ($machines as $m)
              @php $other = $booked->get($m->id); @endphp
              <option value="{{ $m->id }}" @selected((int) old('machine_id') === $m->id) @disabled($other)>{{ $m->label() }}{{ $m->ownership === 'cross_rent' ? ' (cross rent)' : '' }}{{ $other ? ' (booked, '.$other->number().')' : '' }}</option>
            @endforeach
          </select>
          <small class="hint">A machine on another confirmed job in this period cannot be chosen. Correct that job first.</small>
        </label>
        <label class="field">Note (optional)
          <input name="reason" value="{{ old('reason') }}" maxlength="500" autocomplete="off">
        </label>
        <div>
          <strong>Moves to the right machine</strong>
          <ul style="margin:6px 0 0;padding-left:20px">
            @foreach ($moves as $m)<li>{{ $m }}</li>@endforeach
          </ul>
        </div>
        <p class="muted" style="margin:0;font-size:13px">The rental dates and rate stay the same. Service reports and workshop tasks stay with the machine they were made for. The change is written in the job's remarks.</p>
        <div class="form-actions plain">
          <a class="btn ghost" href="{{ route('rental.show', $job) }}">Cancel</a>
          <button class="btn" type="submit">Correct machine</button>
        </div>
      </form>
    </div>
  </div>
@endsection
