@extends('layouts.app', ['title' => 'Workshop task'])
@php
  $canEdit = Gate::allows('module', ['service', 'edit']);
  $me = auth()->user();
  $late = ! $task->done && $task->target_date && $task->target_date->lt(today());
@endphp

@section('content')
  <style>
    .task-edit summary { list-style: none; cursor: pointer; display: inline-flex; }
    .task-edit summary::-webkit-details-marker { display: none; }
    .task-edit[open] summary { margin-bottom: 8px; }
    .task-update { border-top: 1px solid var(--line); padding: 10px 0; }
    .task-updates { margin-top: 10px; }
    .task-col { display: grid; gap: 14px; align-content: start; min-width: 0; }
    .task-finish { display: grid; gap: 12px; }
    .thumbs { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 6px; margin: 6px 0; }
    .thumbs img { width: 100%; aspect-ratio: 1; object-fit: cover; border-radius: 10px; background: var(--seg); display: block; }
  </style>
  <x-page-header :title="($task->machine->unit_id ?? '–').' · Workshop task'" :sub="$task->done ? 'Done' : (\App\Support\ReadyRules::on('task') ? 'Open · machine shows as In service' : 'Open')" :back="route('service.tasks', $task->done ? ['tab' => 'done'] : [])" />
  <div class="section lift">
    <x-flash />
    <div class="grid-2">
      <div class="task-col">
      <div class="panel">
        <h2>{{ $task->item }}</h2>
        <dl class="facts">
          <dt>Status</dt><dd>@if ($task->done)<span class="chip green">Done</span>@else<span class="chip red">Open</span>@endif</dd>
          <dt>Machine</dt><dd>@if ($task->machine)<a class="link" href="{{ route('fleet.show', $task->machine) }}">{{ $task->machine->label() }}</a><x-pma :machine="$task->machine" />@else – @endif</dd>
          <dt>Rental job</dt><dd>@if ($task->job)<a class="link" href="{{ route('rental.show', $task->job) }}">{{ $task->job->number() }}</a> · {{ $task->job->client->name ?? '–' }}@else – @endif</dd>
          <dt>Added</dt><dd>{{ $task->added_at?->format('j M Y, g:i A') ?? '–' }}@if ($task->added_by) · {{ $task->added_by }}@endif</dd>
          <dt>Target</dt><dd><span @class(['due-text' => $late])>{{ $task->target_date?->format('j M Y') ?? '–' }}</span></dd>
          <dt>Attendances</dt><dd>{{ $task->visits->count() ?: '–' }}</dd>
          @if ($task->done)<dt>Done</dt><dd>{{ $task->done_at?->format('j M Y, g:i A') ?? 'Yes' }}@if ($task->done_by) · {{ $task->done_by }}@endif</dd>@if ($task->visits->isEmpty() && $task->helpers && ($names = $task->helperNames()))<dt>Helped by</dt><dd>{{ $names }}</dd>@endif @endif
        </dl>
        @if ($task->description)<h2 style="margin-top:12px">Details</h2><p class="pre">{{ $task->description }}</p>@endif

        @if ($canEdit)
          <details class="sub-form task-edit" @if ($errors->hasAny(['machine_id', 'item', 'description', 'target_date'])) open @endif>
            <summary class="btn ghost small">Edit task</summary>
            <form method="post" action="{{ route('service.tasks.update', $task) }}" class="form" novalidate>
              @csrf @method('PUT')
              <label class="field">Machine
                <select name="machine_id" required>
                  @foreach ($machines as $m)<option value="{{ $m->id }}" @selected((int) old('machine_id', $task->machine_id) === $m->id)>{{ $m->unit_id }}{{ $m->model ? ' · '.$m->model : '' }}</option>@endforeach
                  @if ($task->machine && ! $machines->contains('id', $task->machine_id))<option value="{{ $task->machine_id }}" selected>{{ $task->machine->unit_id }}</option>@endif
                </select>
              </label>
              <label class="field">Task<input name="item" value="{{ old('item', $task->item) }}" required></label>
              <label class="field">Target date<input type="date" name="target_date" value="{{ old('target_date', $task->target_date?->format('Y-m-d')) }}"></label>
              <label class="field">Details<textarea name="description" rows="3">{{ old('description', $task->description) }}</textarea></label>
              <div class="form-actions plain"><button class="btn" type="submit">Save task</button></div>
            </form>
          </details>
        @endif
      </div>

      <div class="panel">
        <h2>Attendances</h2>
        @forelse ($task->visits as $n => $v)
          @php $back = $errors->any() && old('_visit') === (string) $v->id; @endphp
          <div class="visit">
            <div class="visit-head"><strong>Attendance {{ $n + 1 }}</strong><span>{{ $v->when() }}</span></div>
            <small class="muted">{{ $v->attended_by ?: 'Technician not recorded' }}@if ($v->helpers && ($names = $v->helperNames())) · helped by {{ $names }}@endif</small>
            @if ($v->work_done)<p class="pre">{{ \App\Support\Money::text($v->work_done) }}</p>@endif
            @if ($canEdit && ! $task->done)
              <details class="visit-edit" @if ($back) open @endif>
                <summary><span class="link small-link" style="margin-left:0">Edit</span></summary>
                <form method="post" action="{{ route('service.tasks.visits.update', [$task, $v]) }}" class="form">
                  @csrf @method('PUT')<input type="hidden" name="_visit" value="{{ $v->id }}">
                  @include('service._visit-fields', ['visit' => $v, 'old' => $back])
                  <div class="form-actions plain"><button class="btn small" type="submit">Save attendance</button></div>
                </form>
                <form method="post" action="{{ route('service.tasks.visits.destroy', [$task, $v]) }}" onsubmit="return confirm('Remove attendance {{ $n + 1 }}? Timesheet activities from it that nobody has reviewed are removed too.')">
                  @csrf @method('DELETE')<button class="btn ghost small danger" type="submit">Remove attendance</button>
                </form>
              </details>
            @endif
          </div>
        @empty
          <p class="muted" style="margin:0">No attendances {{ $task->done ? 'recorded' : 'yet. Add one each day someone works on the task, and mark it done when it is finished' }}.</p>
        @endforelse
        @if ($canEdit && ! $task->done)
          @php $back = $errors->any() && old('_visit') === 'new'; @endphp
          <details class="visit-new" @if ($back) open @endif>
            <summary class="btn ghost small">+ Add attendance</summary>
            <form method="post" action="{{ route('service.tasks.visits.store', $task) }}" class="form">
              @csrf<input type="hidden" name="_visit" value="new">
              @include('service._visit-fields', ['visit' => null, 'old' => $back])
              <div class="form-actions plain"><button class="btn" type="submit">Save attendance</button></div>
            </form>
          </details>
          <datalist id="staff">@foreach ($team as $p)<option value="{{ $p->name }}">@endforeach</datalist>
        @endif
      </div>
      </div>

      <div class="panel">
        <h2>Updates</h2>
        @if ($canEdit)
          <form method="post" action="{{ route('service.tasks.updates.store', $task) }}" enctype="multipart/form-data" class="form task-update-form" novalidate>
            @csrf
            <label class="field">Add an update<textarea name="note" rows="3" placeholder="What was found, parts ordered, work done…">{{ old('note') }}</textarea></label>
            <label class="field">Photos (optional, up to 6)
              <input type="file" name="photos[]" accept="image/*" multiple>
              @unless ($drive)<small class="hint">Google Drive is not connected, so photos cannot be saved yet.</small>@endunless
            </label>
            <div class="form-actions plain"><button class="btn" type="submit">Add update</button><small class="muted upload-msg"></small></div>
          </form>
        @endif

        <div class="task-updates">
          @forelse ($task->updates as $u)
            <div class="row column task-update">
              <small class="muted">{{ $u->added_at?->format('j M Y, g:i A') }} · {{ $u->added_by ?? '–' }}@if ($u->edited_at) · edited @endif</small>
              @if ($u->note)<p class="pre" style="margin:4px 0">{{ $u->note }}</p>@endif
              @if ($u->photo_ids)
                <div class="thumbs">@foreach ($u->photoLinks() as $i => $link)<a href="{{ $link }}" target="_blank" rel="noopener"><img src="{{ $link }}" alt="Photo {{ $i + 1 }}" loading="lazy"></a>@endforeach</div>
              @endif
              @if ($canEdit && ($u->added_by === $me->name || $me->isAdmin()))
                <details class="remark-edit">
                  <summary><span class="link small-link" style="margin-left:0">Edit</span></summary>
                  <form method="post" action="{{ route('service.tasks.updates.update', [$task, $u]) }}" class="form">
                    @csrf @method('PUT')
                    <textarea name="note" rows="3">{{ $u->note }}</textarea>
                    <div class="form-actions plain"><button class="btn small" type="submit">Save</button></div>
                  </form>
                  <form method="post" action="{{ route('service.tasks.updates.destroy', [$task, $u]) }}" onsubmit="return confirm('Remove this update{{ $u->photo_ids ? ' and its photos' : '' }}?')">
                    @csrf @method('DELETE')<button class="btn ghost small" type="submit">Remove update</button>
                  </form>
                </details>
              @endif
            </div>
          @empty
            <p class="muted">No updates yet.</p>
          @endforelse
        </div>
      </div>
    </div>
    @if ($canEdit)
      <div class="panel" style="margin-top:14px">
          <form method="post" action="{{ route('service.tasks.done', $task) }}" class="form task-finish">
            @csrf
            @if ($task->done)
              <h3>Reopen</h3>
              <label class="field">Why (optional)<input name="note" placeholder="e.g. Problem came back"></label>
              <div class="form-actions plain"><button class="btn ghost" type="submit">Reopen task</button></div>
            @else
              <h3>Finish</h3>
              <label class="field">What was done (optional)<textarea name="note" rows="2" placeholder="e.g. Hose replaced, tested OK"></textarea></label>
              @if ($task->visits->isEmpty())
                <div class="field">Did someone work on it?
                  <div class="owner-toggle" role="radiogroup">
                    <label><input type="radio" name="visited" value="1" checked onchange="this.closest('form').querySelector('.visited').hidden = false"><span>Yes, record today's attendance</span></label>
                    <label><input type="radio" name="visited" value="0" onchange="this.closest('form').querySelector('.visited').hidden = true"><span>No attendance needed</span></label>
                  </div>
                </div>
                <div class="visited">
                  <label class="field">Attended by<input name="attended_by" list="staff" value="{{ $me->name }}"></label>
                  <x-helpers-pick :team="$team" />
                </div>
              @else
                <p class="muted" style="margin:0">Worked on it today too? Add the attendance above first, so it goes on the timesheet.</p>
              @endif
              <div class="form-actions plain"><button class="btn" type="submit">Mark done</button></div>
            @endif
          </form>
          <form method="post" action="{{ route('service.tasks.destroy', $task) }}" class="sub-form" onsubmit="return confirm('Delete this task and its updates?')">
            @csrf @method('DELETE')
            <button class="btn ghost small danger" type="submit">Delete task</button>
          </form>
      </div>
    @endif
  </div>

  @if ($canEdit)
    <script>
      // Shrink photos on the phone (max 1600 px JPEG) before they are sent, so uploads are quick on mobile data.
      (() => {
        const form = document.querySelector('.task-update-form');
        if (!form || !window.DataTransfer) return;
        const input = form.querySelector('input[type=file]');
        const msg = form.querySelector('.upload-msg');
        const shrink = (file) => new Promise((resolve) => {
          if (!file.type.startsWith('image/') || file.type === 'image/gif') return resolve(file);
          const img = new Image();
          img.onload = () => {
            const k = Math.min(1, 1600 / Math.max(img.width, img.height));
            const c = document.createElement('canvas');
            c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
            c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
            URL.revokeObjectURL(img.src);
            c.toBlob((b) => resolve(b ? new File([b], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file), 'image/jpeg', 0.8);
          };
          img.onerror = () => resolve(file);
          img.src = URL.createObjectURL(file);
        });
        let busy = false;
        form.addEventListener('submit', async (e) => {
          if (busy || !input.files.length) return;
          e.preventDefault(); busy = true;
          form.querySelector('button[type=submit]').disabled = true;
          msg.textContent = 'Preparing photos…';
          const dt = new DataTransfer();
          for (const f of input.files) dt.items.add(await shrink(f));
          input.files = dt.files;
          msg.textContent = 'Uploading…';
          form.submit();
        });
      })();
    </script>
  @endif
@endsection
