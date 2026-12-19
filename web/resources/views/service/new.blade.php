@extends('layouts.app', ['title' => 'New service job'])

@section('content')
  <x-page-header title="New service job" sub="Choose the kind of report" :back="route('service')" />
  <div class="section lift">
    <div class="panel">
      <div class="tiles big-tiles">
        <a href="{{ route('service.reports.create', ['kind' => 'pm']) }}" class="tile tint"><i><x-icon name="pm" /></i>Preventive maintenance<small>PM</small></a>
        <a href="{{ route('service.reports.create', ['kind' => 'pdi']) }}" class="tile tint"><i><x-icon name="pdi" /></i>Pre-delivery inspection<small>PDI</small></a>
        <a href="{{ route('service.reports.create', ['kind' => 'receiving']) }}" class="tile tint"><i><x-icon name="ri" /></i>Receiving inspection<small>RI</small></a>
        <a href="{{ route('service.reports.create', ['kind' => 'others']) }}" class="tile tint"><i><x-icon name="more" /></i>Others<small>&nbsp;</small></a>
      </div>
    </div>
  </div>
@endsection
