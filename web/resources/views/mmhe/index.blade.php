@extends('layouts.app', ['title' => 'MMHE'])
@php
  use App\Models\RentalJob;
  $phases = ['on_rent' => ['green', 'On rent'], 'upcoming' => ['', 'Upcoming'], 'ended' => ['grey', 'Ended'], 'tentative' => ['grey', 'Tentative']];
@endphp

@section('content')
  <x-page-header title="MMHE" sub="Rental jobs that follow the MMHE procedure, by project" :back="route('services')" />
  <div class="section lift">
    <form class="search card-search" action="{{ route('mmhe') }}" role="search">
      <input type="hidden" name="tab" value="{{ $tab }}">
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" value="{{ $q }}" aria-label="Search MMHE jobs" placeholder="Project, unit, job no. or SO number">
    </form>
    <nav class="seg-tabs" aria-label="MMHE job lists">
      @foreach (\App\Http\Controllers\MmheController::TABS as $key => $label)
        <a href="{{ route('mmhe', array_filter(['tab' => $key, 'q' => $q])) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
      @endforeach
    </nav>
    <x-flash />
    @forelse ($groups as $project => $jobs)
      <section class="panel mmhe-group" aria-label="{{ $project }}">
        <h2>{{ $project }}</h2>
        @foreach ($jobs as $job)
          @php $steps = $job->mmheSteps(); [$pc, $pl] = $phases[$job->phase()]; @endphp
          <a class="row mmhe-row" href="{{ route('mmhe.show', $job) }}">
            <x-ring :percent="$steps->percent()" :waiting="$toInvoice->has($job->id)" />
            <div class="mmhe-main">
              <strong>{{ $job->machine->unit_id ?? '–' }}</strong> <span class="chip {{ $pc }}">{{ $pl }}</span>
              <small>{{ RentalJob::day($job->start_date) }} – {{ RentalJob::day($job->end_date) }}</small>
              <small>@if (! $steps->complete())Next: {{ $steps->nextStep() }}@elseif ($toInvoice->has($job->id))<span class="chip orange">To issue invoice</span>@else All steps done @endif</small>
            </div>
            <span class="mmhe-go" aria-hidden="true">›</span>
          </a>
        @endforeach
      </section>
    @empty
      <p class="panel muted empty">{{ $q ? 'No MMHE jobs here for "'.$q.'".' : 'No MMHE jobs here. Tick "MMHE Procedure" on a rental job to list it.' }}</p>
    @endforelse
  </div>
@endsection
