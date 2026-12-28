@extends('layouts.app', ['title' => 'New workshop task'])

@section('content')
  <x-page-header title="New workshop task" :sub="\App\Support\ReadyRules::on('task') ? 'An open task shows the machine as In service' : 'Repairs and other work on machines'" :back="route('service.tasks')" />
  <div class="section lift">
    <form method="post" action="{{ route('service.tasks.store') }}" class="panel form" novalidate>
      @csrf
      <x-flash />
      <label class="field">Machine
        <select name="machine_id" required><option value="">Choose a machine</option>
          @foreach ($machines as $m)<option value="{{ $m->id }}" @selected((int) old('machine_id', request('machine')) === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}</option>@endforeach
        </select>
      </label>
      <label class="field">Task<input name="item" value="{{ old('item') }}" required placeholder="e.g. Replace hydraulic hose"></label>
      <label class="field">Target date<input type="date" name="target_date" value="{{ old('target_date') }}"></label>
      <label class="field">Details<textarea name="description" rows="4" placeholder="What needs doing, what was found">{{ old('description') }}</textarea></label>
      <div class="form-actions">
        <a class="btn ghost" href="{{ route('service.tasks') }}">Cancel</a>
        <button class="btn" type="submit">Add task</button>
      </div>
    </form>
  </div>
@endsection
