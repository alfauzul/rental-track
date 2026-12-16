@extends('layouts.app')

@section('content')
  <x-header :search="false" />
  <div class="section" style="margin-top:-48px">
    <div class="panel">
      <h2 style="margin:0">{{ $title }}</h2>
      <p class="muted" style="margin:0">Coming in a later phase. Keep using Glide for this until then.</p>
    </div>
  </div>
@endsection
