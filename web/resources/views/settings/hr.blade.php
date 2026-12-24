{{-- Work time and Activity types (update-82): public/js/hr.js fills #hr-main from /hr/api, as on the HR pages. --}}
@extends('layouts.app', ['title' => 'Settings'])

@push('head')
  <link rel="stylesheet" href="{{ asset('css/hr.css') }}?v=82">
@endpush

@section('content')
  <x-settings-head />
  <div class="hr" id="hr-main" tabindex="-1" data-page="{{ $page }}" data-api="{{ url('hr/api') }}" data-urls="{}"><p class="empty">Loading…</p></div>
  <div class="hr hr-toast" id="toast" role="status" aria-live="polite"></div>
  <script src="{{ asset('js/hr.js') }}?v=82" defer></script>
@endsection
