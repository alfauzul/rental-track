@extends('layouts.app', ['title' => 'PMA'])
@php
  use App\Http\Controllers\ServiceController;
  use App\Support\Availability;
  $link = fn (array $x) => route('service.pma', array_filter($x + ['tab' => $tab === 'expired' ? null : $tab, 'owner' => $owner === 'own_fleet' ? null : $owner, 'q' => $q ?: null]));
@endphp

@section('content')
  <x-page-header title="PMA" sub="PMA status of every active machine" :back="route('home')" />
  <section class="stats svc-stats" aria-label="PMA summary">
    <a class="card stat" href="{{ $link(['tab' => null]) }}"><span>Expired</span><strong class="due-text">{{ $counts['expired'] }}</strong><em>Renew now</em></a>
    <a class="card stat" href="{{ $link(['tab' => 'near']) }}"><span>Expiring within 90 days</span><strong>{{ $counts['near'] }}</strong><em>Plan renewal</em></a>
    <a class="card stat" href="{{ $link(['tab' => 'valid']) }}"><span>Valid</span><strong>{{ $counts['valid'] }}</strong><em>More than 90 days left</em></a>
    <a class="card stat" href="{{ $link(['tab' => 'none']) }}"><span>No PMA date</span><strong>{{ $counts['none'] }}</strong><em>{{ Availability::OWNERS[$owner] }}</em></a>
  </section>
  <div class="section">
    <form method="get" action="{{ route('service.pma') }}" class="panel g-tools">
      @if ($tab !== 'expired')<input type="hidden" name="tab" value="{{ $tab }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Machine ID, model or PMA no." autocomplete="off"></label>
      <div class="owner-toggle" role="radiogroup" aria-label="Machines">
        @foreach (Availability::OWNERS as $k => $l)
          <label><input type="radio" name="owner" value="{{ $k }}" @checked($owner === $k) onchange="this.form.submit()"><span>{{ $l }}</span></label>
        @endforeach
      </div>
      <button class="btn small" type="submit">Search</button>
    </form>
    <nav class="seg-tabs" style="margin-top:14px">
      @foreach (ServiceController::PMA_TABS as $key => $label)
        <a href="{{ $link(['tab' => $key === 'expired' ? null : $key]) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
      @endforeach
    </nav>
    <div class="table-wrap">
      <table class="jobs">
        <thead><tr><th>Machine</th><th>PMA no.</th><th>Expiry</th><th>Status</th><th class="wide">Renewal</th><th class="wide">Certificate</th></tr></thead>
        <tbody>
          @forelse ($machines as $m)
            @php $st = $m->pmaState(); $left = $m->pma_expiry ? (int) today()->diffInDays($m->pma_expiry, false) : null; @endphp
            <tr data-href="{{ route('fleet.show', $m) }}">
              <td class="nowrap"><a href="{{ route('fleet.show', $m) }}"><strong>{{ $m->unit_id }}</strong></a><small>{{ $m->model }}</small></td>
              <td class="nowrap">{{ $m->pma_no ?: '–' }}</td>
              <td class="nowrap">@if ($m->pma_expiry)<span @class(['pma-past' => $st === 'expired'])>{{ $m->pma_expiry->format('j M Y') }}</span>@else – @endif</td>
              <td class="nowrap">
                @if ($st === 'expired')<span class="chip red">Expired</span><small>{{ abs($left) }} days ago</small>
                @elseif ($st === 'near')<span class="chip orange">Expiring</span><small>in {{ $left }} days</small>
                @elseif ($m->pma_expiry)<span class="chip green">Valid</span><small>{{ $left }} days left</small>
                @else<span class="chip grey">No date</span>@endif
              </td>
              <td class="wide">{{ $m->pma_renewal_status ?: '–' }}@if ($m->pma_renewal_submitted)<small>submitted {{ $m->pma_renewal_submitted->format('j M Y') }}</small>@endif</td>
              <td class="wide nowrap">@if ($m->pma_certificate_url)<a class="link" href="{{ $m->docUrl('pma_certificate_url') }}" target="_blank" rel="noopener">Open ›</a>@else – @endif</td>
            </tr>
          @empty
            <tr><td colspan="6" class="muted empty">No machines here.</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
  </div>
  <script>
    document.addEventListener('click', (e) => { const row = e.target.closest('tr[data-href]'); if (row && !e.target.closest('a, button')) window.location = row.dataset.href; });
  </script>
@endsection
