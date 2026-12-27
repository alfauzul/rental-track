@php
  $due = $job->machine?->serviceDue;
  $phase = $job->phase();
  $serviceDue = $phase === 'on_rent' && $due?->overdue;
@endphp
<a href="{{ route('rental.show', $job) }}" @class(['job-card', 'card', 'due' => $serviceDue])>
  <div class="job-top">
    <strong>{{ $job->machine->unit_id ?? 'No machine' }}</strong>
    <span class="muted">{{ $job->number() }}</span>
  </div>
  <div class="job-client">{{ $job->client->name ?? 'No client' }}</div>
  @if ($job->site_name)<div class="muted clamp">{{ $job->site_name }}</div>@endif
  <div class="job-meta">
    <span>{{ \App\Models\RentalJob::day($job->start_date) }} – {{ $job->end_date->format('j M Y') }}</span>
    @if (\App\Support\Money::can())<span>{{ $job->rateText() }}</span>@endif
  </div>
  <div class="chips">
    @if ($serviceDue)<span class="chip orange">Service due {{ \App\Models\RentalJob::day($due->next_pm_due) }}</span>@endif
    @if ($phase === 'on_rent' && $job->end_date->diffInDays(today(), true) <= 7)@php $left = (int) today()->diffInDays($job->end_date); @endphp<span class="chip">{{ $left === 0 ? 'Ends today' : 'Ends in '.$left.' '.($left === 1 ? 'day' : 'days') }}</span>@endif
    @if ($phase === 'tentative')<span class="chip grey">Tentative</span>@endif
  </div>
</a>
