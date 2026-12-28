@extends('layouts.app', ['title' => 'Service'])

@section('content')
  <x-page-header title="Service" sub="Service calls, workshop tasks, PM due and reports" :back="route('home')">
    @can('module', ['service', 'edit'])<a href="{{ route('service.new') }}" class="btn white">+PM</a>@endcan
  </x-page-header>
  <section class="stats svc-stats" aria-label="Service">
    <a class="card stat" href="{{ route('service.calls') }}"><span>Open service calls</span><strong>{{ $openCalls }}</strong><em>{{ $newCalls }} not attended yet</em></a>
    <a class="card stat" href="{{ route('service.tasks') }}"><span>Workshop tasks</span><strong>{{ $openTasks }}</strong><em>Open</em></a>
    <a class="card stat" href="{{ route('service.due') }}"><span>PM overdue</span><strong>{{ $overdue }}</strong><em>Own fleet</em></a>
    <a class="card stat" href="{{ route('service.due', ['tab' => 'soon']) }}"><span>PM due in 30 days</span><strong>{{ $soon }}</strong><em>Own fleet</em></a>
  </section>
  @if ($waiting['receiving']->isNotEmpty() || $waiting['pdi']->isNotEmpty())
    <div class="section">
      <div class="panel wait-panel">
        <h2>Waiting for inspection</h2>
        <p class="muted" style="margin:0">After DEMOB a machine is In service until its {{ implode(' and ', array_keys(array_filter(['receiving inspection' => \App\Support\ReadyRules::on('ri'), 'pre-delivery inspection' => \App\Support\ReadyRules::on('pdi')]))) }} {{ \App\Support\ReadyRules::on('ri') && \App\Support\ReadyRules::on('pdi') ? 'are' : 'is' }} completed.</p>
        <div class="wait-links">
          <a class="btn ghost" href="{{ route('service.reports', ['kind' => 'receiving']) }}">Receiving inspection <b>{{ $waiting['receiving']->count() }}</b></a>
          <a class="btn ghost" href="{{ route('service.reports', ['kind' => 'pdi']) }}">Pre-delivery inspection <b>{{ $waiting['pdi']->count() }}</b></a>
        </div>
      </div>
    </div>
  @endif
  <div class="section">
    <div class="panel">
      <div class="tiles">
        <a href="{{ route('service.calls') }}" class="tile tint"><i><x-icon name="call" /></i>Service calls</a>
        <a href="{{ route('service.tasks') }}" class="tile tint"><i><x-icon name="service" /></i>Workshop tasks</a>
        <a href="{{ route('service.due') }}" class="tile tint"><i><x-icon name="cal" /></i>Service Due</a>
        <a href="{{ route('service.reports', ['kind' => 'all']) }}" class="tile tint"><i><x-icon name="invoice" /></i>Reports</a>
        <a href="{{ route('service.reports', ['kind' => 'pm']) }}" class="tile tint"><i><x-icon name="pm" /></i>PM reports</a>
        <a href="{{ route('service.reports', ['kind' => 'pdi']) }}" class="tile tint"><i><x-icon name="pdi" /></i>PDI</a>
        <a href="{{ route('service.reports', ['kind' => 'receiving']) }}" class="tile tint"><i><x-icon name="ri" /></i>Receiving</a>
        <a href="{{ route('service.pma') }}" class="tile tint"><i><x-icon name="pma" /></i>PMA</a>
      </div>
    </div>
  </div>
  <div class="section">
    <div class="row" style="border-top:0;padding:0 4px"><h2>Latest open calls</h2><a class="link" href="{{ route('service.calls') }}">See all ›</a></div>
    @include('service._calls-table', ['calls' => $latestCalls, 'sortable' => false])
  </div>
@endsection
