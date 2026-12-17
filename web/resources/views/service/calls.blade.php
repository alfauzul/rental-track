@extends('layouts.app', ['title' => 'Service calls'])
@php use App\Http\Controllers\ServiceController; @endphp

@section('content')
  <x-page-header title="Service calls" :sub="$counts['open'].' open'" :back="route('service')">
    @can('module', ['service', 'edit'])<a href="{{ route('service.calls.create') }}" class="btn white">+ Service call</a>@endcan
  </x-page-header>
  <div class="section lift">
    <form method="get" action="{{ route('service.calls') }}" class="panel g-tools">
      @if ($tab !== 'open')<input type="hidden" name="tab" value="{{ $tab }}">@endif
      <label class="field">Search<input type="search" name="q" value="{{ $q }}" placeholder="No., machine, client, issue" autocomplete="off"></label>
      <button class="btn small" type="submit">Search</button>
      @if ($q)<a class="btn ghost small" href="{{ route('service.calls', array_filter(['tab' => $tab === 'open' ? null : $tab])) }}">Clear</a>@endif
    </form>
    <nav class="seg-tabs" aria-label="Service call lists" style="margin-top:14px">
      @foreach (ServiceController::CALL_TABS as $key => $label)
        <a href="{{ route('service.calls', array_filter(['tab' => $key === 'open' ? null : $key, 'q' => $q ?: null])) }}" @class(['on' => $tab === $key])>{{ $label }} <b>{{ $counts[$key] }}</b></a>
      @endforeach
    </nav>
    <x-flash />
    @if ($tab === 'stale')
      <p class="notice">Calls from Glide that were never attended or closed, and are more than {{ \App\Models\ServiceCall::STALE_DAYS }} days old. They are kept here so Open shows only live calls.</p>
    @endif
    @include('service._calls-table', ['sortable' => true, 'empty' => 'No service calls here'.($q ? ' for "'.$q.'"' : '').'.'])
    <x-pager :p="$calls" />
  </div>
@endsection
