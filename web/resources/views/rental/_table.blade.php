{{-- Rental jobs as a table. The whole row opens the job; the unit link keeps it working without JavaScript. --}}
@php $money = \App\Support\Money::can(); @endphp
<div class="table-wrap">
  <table class="jobs">
    <thead>
      <tr>
        @if ($sortable ?? false)
          <x-sort-th key="unit" label="Unit" /><x-sort-th key="client" label="Client" /><x-sort-th key="site" label="Site" class="wide" /><x-sort-th key="period" label="Period" />
          @if ($money)<x-sort-th key="rate" label="Rate" class="wide num" />@endif
          <x-sort-th key="job" label="Job" class="wide" /><x-sort-th key="logged" label="Logged" class="wide" />
        @else
          <th>Unit</th><th>Client</th><th class="wide">Site</th><th>Period</th>@if ($money)<th class="wide num">Rate</th>@endif<th class="wide">Job</th><th class="wide">Logged</th>
        @endif
      </tr>
    </thead>
    <tbody>
      @php
        $nextSoon = \App\Models\RentalJob::nextJobsSoon($jobs);
        $lateIds = \App\Models\RentalJob::awaitingDemobIds()->flip();
      @endphp
      @forelse ($jobs as $job)
        @php
          $next = $nextSoon[$job->id] ?? null;
          $nextIn = $next ? (int) today()->diffInDays($next->start_date) : null;
          $due = $job->machine?->serviceDue;
          $phase = $job->phase();
          // Ended, DEMOB not done: still on rent; the whole row is highlighted for sales (zul 25 Dec).
          $late = $lateIds->has($job->id);
          // PM due before the job ends (on rent or upcoming): highlight it, PM can be done at site.
          $serviceDue = in_array($phase, ['on_rent', 'upcoming'], true) && $due?->next_pm_due && $due->next_pm_due->lte($job->end_date);
          $left = $phase === 'on_rent' ? (int) today()->diffInDays($job->end_date) : null;
          $chips = array_filter([
              $late ? ['red', 'DEMOB not done'] : null,
              $job->mmhe ? ['teal', 'MMHE'] : null,
              $serviceDue ? ['orange', $due->overdue ? 'PM overdue' : 'PM due '.\App\Models\RentalJob::day($due->next_pm_due)] : null,
              $next ? ['red', 'Next job '.($nextIn === 0 ? 'today' : 'in '.$nextIn.'d')] : null,
              $left !== null && $left <= 7 ? ['', $left === 0 ? 'Ends today' : 'Ends in '.$left.'d'] : null,
              $phase === 'tentative' ? ['grey', 'Tentative'] : null,
              $phase === 'cancelled' ? ['grey', 'Cancelled'] : null,
              $job->backBeforeEnd() ? ['orange', 'Back before end date'] : null,
              $phase === 'ended' && ! $late && ($showEnded ?? false) ? ['grey', 'Ended'] : null,
          ]);
          if ($job->deleted_at) { // Rental > Deleted (update-149)
              [$chips, $serviceDue] = [[['grey', str_replace(' ', "\u{A0}", 'Deleted '.\App\Models\RentalJob::day($job->deleted_at))]], false];
          }
        @endphp
        <tr @rowhref('rental.show', $job) @class(['due' => $serviceDue, 'flagged' => $late])>
          <td class="nowrap"><a @href('rental.show', $job)><strong>{{ $job->machine->unit_id ?? '–' }}</strong></a><x-pma :machine="$job->machine" /><small>{{ $job->machine->model ?? '' }}</small></td>
          <td class="client">{{ $job->client->name ?? '–' }}@if ($job->mmhe && $job->mmhe_project) <span class="project">– {{ $job->mmhe_project }}</span>@endif
            @if ($chips)<span class="narrow-chips">@foreach ($chips as [$c, $t])<span class="chip {{ $c }}">{{ $t }}</span>@endforeach</span>@endif
          </td>
          <td class="wide clip-cell">{{ $job->site_name ?? '–' }}</td>
          <td class="nowrap">{{ \App\Models\RentalJob::day($job->start_date) }} – {{ \App\Models\RentalJob::day($job->end_date) }}</td>
          @if ($money)<td class="wide num nowrap">{{ $job->rateText() }}</td>@endif
          <td class="wide muted nowrap">{{ $job->number() }}</td>
          <td class="wide muted nowrap">{{ $job->created_at ? \App\Models\RentalJob::day($job->created_at) : '–' }}</td>
        </tr>
      @empty
        <tr><td colspan="{{ $money ? 7 : 6 }}" class="muted empty">{{ $empty ?? 'No jobs here.' }}</td></tr>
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
