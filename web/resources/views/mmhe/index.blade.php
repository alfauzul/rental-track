@extends('layouts.app', ['title' => 'MMHE'])
@php use App\Models\RentalJob; @endphp

@section('content')
  <x-page-header title="MMHE" sub="Rental jobs that follow the MMHE procedure" :back="route('services')" />
  <div class="section lift">
    <form class="search card-search" action="{{ route('mmhe') }}" role="search">
      <input type="hidden" name="tab" value="{{ $tab }}">
      @if (request('sort'))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" value="{{ $q }}" aria-label="Search MMHE jobs" placeholder="Project, unit, job no. or SO number">
    </form>
    <nav class="seg-tabs" aria-label="MMHE job lists">
      @foreach (\App\Http\Controllers\MmheController::TABS as $key => $label)
        <a href="{{ route('mmhe', array_filter(['tab' => $key, 'q' => $q, 'sort' => request('sort'), 'dir' => request('dir')])) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
      @endforeach
    </nav>
    <x-flash />
    <div class="table-wrap">
      <table class="jobs mmhe-table">
        <thead>
          <tr><x-sort-th key="unit" label="Unit" /><x-sort-th key="client" label="Client" /><x-sort-th key="period" label="Rental period" /><x-sort-th key="steps" label="Current steps" /></tr>
        </thead>
        <tbody>
          @forelse ($jobs as $job)
            <tr data-href="{{ route('mmhe.show', $job) }}">
              <td class="nowrap"><a href="{{ route('mmhe.show', $job) }}"><strong>{{ $job->machine->unit_id ?? '–' }}</strong></a><small>{{ $job->machine->model ?? '' }}</small></td>
              <td class="client">{{ $job->client->name ?? '–' }}<small>{{ $job->mmhe_project ?: 'No project name' }}</small></td>
              <td class="period"><span>{{ RentalJob::day($job->start_date) }} –</span> <span>{{ RentalJob::day($job->end_date) }}</span></td>
              <td><x-step-bar :steps="$job->mmheSteps()" :waiting="$toInvoice->has($job->id)" /></td>
            </tr>
          @empty
            <tr><td colspan="4" class="muted empty">{{ $q ? 'No MMHE jobs here for "'.$q.'".' : 'No MMHE jobs here. Tick "MMHE Procedure" on a rental job to list it.' }}</td></tr>
          @endforelse
        </tbody>
      </table>
    </div>
    @include('accounts._row-click')
  </div>
@endsection
