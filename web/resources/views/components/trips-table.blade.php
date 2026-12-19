@props(['trips', 'show' => 'vehicle'])
{{-- MOB/DEMOB trips of one driver or one vehicle (update-59). $show: the other column, 'vehicle' or 'driver'. --}}
@php use App\Models\Movement; @endphp
<div class="table-wrap">
  <table class="jobs">
    <thead><tr><th>Date</th><th>Trip</th><th>Unit</th><th>Client</th><th class="wide">Site</th><th class="wide">{{ $show === 'vehicle' ? 'Lorry' : 'Driver' }}</th></tr></thead>
    <tbody>
      @forelse ($trips as $t)
        @php $date = $t->done_at ?? $t->planned_date; @endphp
        <tr @if ($t->job) data-href="{{ route('rental.show', $t->job) }}" @endif>
          <td class="nowrap">{{ $date?->format('j M Y') ?? '–' }}@if ($t->status !== 'done')<small>{{ $t->status === 'cancelled' ? 'Cancelled' : 'Planned' }}</small>@endif</td>
          <td><span @class(['chip', 'orange' => $t->kind === 'mob', 'green' => $t->kind === 'demob'])>{{ Movement::KINDS[$t->kind] ?? $t->kind }}</span></td>
          <td class="nowrap">@if ($t->machine)<a class="link-inline" href="{{ route('fleet.show', $t->machine) }}">{{ $t->machine->unit_id }}</a>@else – @endif</td>
          <td>@if ($t->job)<a class="link-inline" href="{{ route('rental.show', $t->job) }}">{{ $t->job->client->name ?? $t->job->number() }}</a>@else – @endif</td>
          <td class="wide">{{ ($t->kind === 'demob' ? $t->from_location : $t->to_location) ?: ($t->job->site_name ?? '–') }}</td>
          <td class="wide nowrap">{{ ($show === 'vehicle' ? $t->vehicleNo() : $t->driverName()) ?: '–' }}</td>
        </tr>
      @empty
        <tr><td colspan="6" class="muted empty">No MOB or DEMOB trips yet.</td></tr>
      @endforelse
    </tbody>
  </table>
</div>
<x-pager :p="$trips" />
<script>
  document.addEventListener('click', (e) => {
    const row = e.target.closest('tr[data-href]');
    if (row && !e.target.closest('a, button')) window.location = row.dataset.href;
  });
</script>
