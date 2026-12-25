@extends('layouts.app', ['title' => 'Rental'])

@section('content')
  <x-page-header title="Rental jobs" :sub="$counts['on_rent'].' on rent · '.$counts['upcoming'].' upcoming'">
    @can('module', ['rental', 'edit'])<a href="{{ route('rental.create') }}" class="btn white">+ New job</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form class="search card-search" action="{{ route('rental') }}" role="search">
      <input type="hidden" name="tab" value="{{ $tab }}">
      @if (request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" value="{{ $q }}" aria-label="Search rental jobs" placeholder="Unit, client, site or job no.">
    </form>
    <nav class="seg-tabs" aria-label="Rental job lists">
      @foreach (\App\Http\Controllers\RentalController::TABS as $key => $label)
        <a href="{{ route('rental', ['tab' => $key, 'q' => $q ?: null, 'sort' => request('sort'), 'dir' => request('dir')]) }}" @class(['on' => $tab === $key])>{{ $label }}@isset($counts[$key]) <b>{{ $counts[$key] }}</b>@endisset</a>
      @endforeach
    </nav>
    <x-flash />
    @if ($lateCount && $tab === 'on_rent')
      <p class="notice error">{{ $lateCount }} {{ $lateCount === 1 ? 'rental is' : 'rentals are' }} past the end date with the DEMOB not done (highlighted in red). If the client extended, update the end date. If the machine is back, mark the DEMOB done.</p>
    @endif
    @include('rental._table', ['sortable' => true, 'empty' => 'No jobs here'.($q ? ' for "'.$q.'"' : '').'.'])
    @if ($jobs->hasPages())
      <nav class="pager">
        @if ($jobs->previousPageUrl())<a class="btn ghost" href="{{ $jobs->previousPageUrl() }}">‹ Previous</a>@endif
        <span class="muted">Page {{ $jobs->currentPage() }} of {{ $jobs->lastPage() }}</span>
        @if ($jobs->nextPageUrl())<a class="btn ghost" href="{{ $jobs->nextPageUrl() }}">Next ›</a>@endif
      </nav>
    @endif
  </div>
@endsection
