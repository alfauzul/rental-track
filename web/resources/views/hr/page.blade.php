{{-- Every HR page (update-64): the shell. public/js/hr.js fills #hr-main from /hr/api. --}}
@extends('layouts.app', ['title' => $title])

@push('head')
  <link rel="stylesheet" href="{{ asset('css/hr.css') }}?v=152">
@endpush

@section('content')
  @php
    $hour = now()->hour;
    $hello = ($hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening')).', '.strtok($person['name'], ' ');
  @endphp
  <div class="hr-page">
    <x-page-header :title="$title" :sub="$page === 'today' ? $hello : null" :back="$page === 'today' ? route('home') : ($page === 'ts' && request()->has('d') ? route('hr.timesheet') : route('hr'))">
      <button type="button" class="avatar hr-av" data-act="account" aria-label="My HR profile"></button>
    </x-page-header>
    <div class="hr" id="hr-main" tabindex="-1" data-page="{{ $page }}" data-api="{{ url('hr/api') }}"
      data-urls="{{ json_encode(['today' => route('hr'), 'lv' => route('hr.leave'), 'sch' => route('hr.schedule'), 'to' => route('hr.timeoff'), 'ts' => route('hr.timesheet'), 'att' => route('hr.attendance'),
        'ap' => route('hr.approvals'), 'adm' => route('hr.admin')] + (\App\Support\Access::opens(auth()->user(), 'clock-file') ? ['clk' => route('clock-file')] : [])) }}" @if ($access) data-access="{{ json_encode($access) }}" @endif><p class="empty">Loading…</p></div>
    <div class="hr hr-toast" id="toast" role="status" aria-live="polite"></div>
  </div>
  <script src="{{ asset('js/hr.js') }}?v=152" defer></script>
@endsection
