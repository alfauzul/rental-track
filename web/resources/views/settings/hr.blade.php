{{-- Work time, Activity types (update-82) and Staff (update-85): public/js/hr.js fills #hr-main from /hr/api, as on the HR pages. --}}
@extends('layouts.app', ['title' => 'Settings'])

@push('head')
  <link rel="stylesheet" href="{{ asset('css/hr.css') }}?v=124">
@endpush

@section('content')
  <x-settings-head />
  <div class="hr" id="hr-main" tabindex="-1" data-page="{{ $page }}" data-api="{{ url('hr/api') }}" data-urls="{}"
    @isset($access) data-access="{{ json_encode($access) }}" data-me="{{ json_encode($me) }}" @endisset><p class="empty">Loading…</p></div>
  <div class="hr hr-toast" id="toast" role="status" aria-live="polite"></div>
  <script src="{{ asset('js/hr.js') }}?v=124" defer></script>
@endsection
