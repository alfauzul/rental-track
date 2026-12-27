@extends('layouts.app', ['title' => 'Swap machine'])

@section('content')
  <x-page-header title="Swap machine" :sub="$job->number().' · '.($job->machine->unit_id ?? '–').' · '.($job->client->name ?? '')" :back="route('rental.show', $job)" />
  <div class="section lift">
    <div class="panel form">
      <x-flash />
      @unless ($acknowledged)
        <h2>Machine breakdown</h2>
        <p class="notice warn">{{ \App\Http\Controllers\RentalController::SWAP_WARNING }}</p>
        <dl class="facts">
          <dt>Current machine</dt><dd>{{ $job->machine?->label() ?? '–' }}</dd>
          <dt>Rental period</dt><dd>{{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }}</dd>
          @if (\App\Support\Money::can())<dt>Rate</dt><dd>{{ $job->rateText() }}</dd>@endif
        </dl>
        <p class="muted" style="margin:0;font-size:13px">Invoices already issued for this machine from the swap date on are highlighted for accounts to check and amend.</p>
        <div class="form-actions plain">
          <a class="btn ghost" href="{{ route('rental.show', $job) }}">Cancel</a>
          <a class="btn" href="{{ route('rental.swap', [$job, 'ack' => 1]) }}">Acknowledge</a>
        </div>
      @else
        <form method="post" action="{{ route('rental.swap.store', $job) }}" class="form" novalidate>
          @csrf
          <h2>Pick the replacement machine</h2>
          <div class="field-grid">
            <label class="field">Swap date
              <input type="date" name="swap_date" value="{{ old('swap_date', $date->format('Y-m-d')) }}" min="{{ $job->start_date->format('Y-m-d') }}" max="{{ $job->end_date->copy()->subDay()->format('Y-m-d') }}" required>
              <small class="hint">{{ $job->machine->unit_id ?? 'The current machine' }}'s rental ends on this day. The replacement is delivered (MOB) on it and billed from the next day.</small>
            </label>
          </div>
          <label class="field">Replacement machine
            <select name="machine_id" required>
              <option value="">Choose a rental-ready machine</option>
              @foreach ($machines as $m)
                <option value="{{ $m->id }}" @selected((int) old('machine_id') === $m->id)>{{ $m->label() }}{{ $m->ownership === 'cross_rent' ? ' (cross rent)' : '' }}</option>
              @endforeach
            </select>
            <small class="hint">{{ $machines->count() }} machines are free until {{ $job->end_date->format('j M Y') }} and not overdue for service.</small>
          </label>
          <label class="field">What broke down? <span class="hint">(optional)</span>
            <input name="reason" value="{{ old('reason') }}" maxlength="500" autocomplete="off" placeholder="e.g. hydraulic leak">
          </label>
          <div class="form-actions plain">
            <a class="btn ghost" href="{{ route('rental.show', $job) }}">Cancel swap</a>
            <button class="btn" type="submit">Swap machine</button>
          </div>
        </form>
      @endunless
    </div>
  </div>
@endsection
