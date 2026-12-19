@extends('layouts.app', ['title' => 'Clients'])
@php
  use App\Http\Controllers\ClientController;
  $keep = fn (array $extra) => route('clients', array_filter($extra + ['tab' => $tab === 'all' ? null : $tab, 'type' => $type, 'q' => $q, 'sort' => request('sort'), 'dir' => request('dir')]));
@endphp

@section('content')
  <x-page-header title="Clients" :sub="$counts['all'].' clients · '.$counts['on_rent'].' on rent now'">
    @can('module', ['master|rental', 'edit'])<a href="{{ route('clients.create') }}" class="btn white">+ Add client</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('clients') }}" class="panel g-tools">
      @if ($tab !== 'all')<input type="hidden" name="tab" value="{{ $tab }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="Name, PIC, phone, email or city" autocomplete="off"></label>
      <label class="field">Customer type
        <select name="type" onchange="this.form.submit()"><option value="">All types</option>@foreach ($types as $t)<option value="{{ $t }}" @selected($type === $t)>{{ $t }}</option>@endforeach</select>
      </label>
      <button class="btn small" type="submit">Search</button>
      @if ($q || $type)<a class="btn ghost small" href="{{ route('clients', array_filter(['tab' => $tab === 'all' ? null : $tab])) }}">Clear</a>@endif
    </form>

    <nav class="seg-tabs" aria-label="Client lists" style="margin-top:14px">
      @foreach (ClientController::TABS as $key => $label)
        <a href="{{ $keep(['tab' => $key === 'all' ? null : $key, 'page' => null]) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] ?? 0 }}</b></a>
      @endforeach
    </nav>
    <x-flash />

    <div class="table-wrap">
      <table class="jobs">
        <thead><tr>
          <x-sort-th key="name" label="Client" /><th>Contact</th><x-sort-th key="type" label="Type" class="wide" /><th class="wide">Sales PIC</th>
          <x-sort-th key="on_rent" label="On rent" class="num" /><x-sort-th key="jobs" label="Jobs" class="wide num" /><x-sort-th key="last" label="Last job" class="wide" />
        </tr></thead>
        <tbody>
          @forelse ($clients as $c)
            <tr data-href="{{ route('clients.show', $c) }}">
              <td><a href="{{ route('clients.show', $c) }}"><strong>{{ $c->name }}</strong></a>@if ($c->city || $c->state)<small>{{ collect([$c->city, $c->state])->filter()->implode(', ') }}</small>@endif</td>
              <td>{{ $c->pic_name ?? '–' }}@if ($c->phone)<small><a class="link-inline" href="tel:{{ preg_replace('/[^0-9+]/', '', $c->phone) }}">{{ $c->phone }}</a></small>@endif</td>
              <td class="wide">{{ $c->customer_type ?? '–' }}</td>
              <td class="wide">{{ $c->sales_pic ?? '–' }}</td>
              <td class="num">@if ($c->on_rent)<span class="chip orange">{{ $c->on_rent }}</span>@else<span class="muted">–</span>@endif</td>
              <td class="wide num">{{ $c->jobs ?: '–' }}</td>
              <td class="wide nowrap">{{ $c->last_start ? \Carbon\Carbon::parse($c->last_start)->format('j M Y') : '–' }}</td>
            </tr>
          @empty
            <tr><td colspan="7" class="muted empty">No clients match.@can('module', ['master|rental', 'edit']) <a class="link-inline" href="{{ route('clients.create', ['name' => $q]) }}">Add {{ $q ?: 'a client' }} ›</a>@endcan</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    <x-pager :p="$clients" />
    <script>
      document.addEventListener('click', (e) => {
        const row = e.target.closest('tr[data-href]');
        if (row && !e.target.closest('a, button')) window.location = row.dataset.href;
      });
    </script>
  </div>
@endsection
