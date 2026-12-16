{{-- Rental jobs as a table. The whole row opens the job; the unit link keeps it working without JavaScript. --}}
<div class="table-wrap">
  <table class="jobs">
    <thead>
      <tr>
        <th>Unit</th><th>Client</th><th class="wide">Site</th><th>Period</th><th class="wide num">Rate</th><th class="wide">Job</th>
      </tr>
    </thead>
    <tbody>
      @forelse ($jobs as $job)
        @php
          $due = $job->machine?->serviceDue;
          $phase = $job->phase();
          $serviceDue = $phase === 'on_rent' && $due?->overdue;
          $left = $phase === 'on_rent' ? (int) today()->diffInDays($job->end_date) : null;
          $chips = array_filter([
              $serviceDue ? ['orange', 'Service due'] : null,
              $left !== null && $left <= 7 ? ['', $left === 0 ? 'Ends today' : 'Ends in '.$left.'d'] : null,
              $phase === 'tentative' ? ['grey', 'Tentative'] : null,
              $phase === 'cancelled' ? ['grey', 'Cancelled'] : null,
              $phase === 'ended' && ($showEnded ?? false) ? ['grey', 'Ended'] : null,
          ]);
        @endphp
        <tr data-href="{{ route('rental.show', $job) }}" @class(['due' => $serviceDue])>
          <td class="nowrap"><a href="{{ route('rental.show', $job) }}"><strong>{{ $job->machine->unit_id ?? '–' }}</strong></a><small>{{ $job->machine->model ?? '' }}</small></td>
          <td class="client">{{ $job->client->name ?? '–' }}
            @if ($chips)<span class="narrow-chips">@foreach ($chips as [$c, $t])<span class="chip {{ $c }}">{{ $t }}</span>@endforeach</span>@endif
          </td>
          <td class="wide clip-cell">{{ $job->site_name ?? '–' }}</td>
          <td class="nowrap">{{ \App\Models\RentalJob::day($job->start_date) }} – {{ \App\Models\RentalJob::day($job->end_date) }}</td>
          <td class="wide num nowrap">{{ $job->rateText() }}</td>
          <td class="wide muted nowrap">{{ $job->number() }}</td>
        </tr>
      @empty
        <tr><td colspan="6" class="muted empty">{{ $empty ?? 'No jobs here.' }}</td></tr>
      @endforelse
    </tbody>
  </table>
</div>
@once
  <script>
    document.addEventListener('click', (e) => {
      const row = e.target.closest('tr[data-href]');
      if (row && !e.target.closest('a, button')) window.location = row.dataset.href;
    });
  </script>
@endonce
