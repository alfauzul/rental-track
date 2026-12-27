@php use App\Models\ServiceCall; @endphp
<div class="table-wrap">
  <table class="jobs">
    <thead><tr>
      @if ($sortable ?? false)
        <x-sort-th key="no" label="No." /><x-sort-th key="reported" label="Reported" /><x-sort-th key="unit" label="Machine" />
        <th class="wide">Client</th><th>Issue</th><x-sort-th key="category" label="Category" class="wide" /><x-sort-th key="status" label="Status" />
      @else
        <th>No.</th><th>Reported</th><th>Machine</th><th class="wide">Client</th><th>Issue</th><th class="wide">Category</th><th>Status</th>
      @endif
    </tr></thead>
    <tbody>
      @forelse ($calls as $c)
        @php [$label, $color] = ServiceCall::STATES[$c->state()]; @endphp
        <tr data-href="{{ route('service.calls.show', $c) }}">
          <td class="nowrap"><a href="{{ route('service.calls.show', $c) }}"><strong>{{ $c->number() }}</strong></a></td>
          <td class="nowrap">{{ $c->reported_at?->format('j M Y') ?? '–' }}<small>{{ $c->reported_at?->format('g:i A') }}</small></td>
          <td class="nowrap"><strong>{{ $c->machine->unit_id ?? '–' }}</strong><small>{{ $c->machine->model ?? '' }}</small></td>
          <td class="wide clip-cell">{{ $c->in_house ? 'In-house' : ($c->job?->client?->name ?? '–') }}</td>
          <td class="clip-cell issue-cell">{{ \Illuminate\Support\Str::limit(\App\Support\Money::text($c->issue) ?? '–', 90) }}</td>
          <td class="wide">{{ $c->category ?? '–' }}</td>
          <td class="nowrap"><span class="chip {{ $color }}">{{ $label }}</span>@if (($c->visits_count ?? 0) > 1)<small>{{ $c->visits_count }} visits</small>@endif @if ($c->chargeable)<small>Chargeable</small>@endif</td>
        </tr>
      @empty
        <tr><td colspan="7" class="muted empty">{{ $empty ?? 'No service calls here.' }}</td></tr>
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
