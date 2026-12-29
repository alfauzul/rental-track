@extends('layouts.app', ['title' => 'Delete '.$job->number()])
@php
  $money = \App\Support\Money::can();
  $n = fn (int $k, string $one) => $k.' '.\Illuminate\Support\Str::plural($one, $k);
  $parts = ['accounts' => 'Invoices and credit notes', 'charges' => 'Backcharges', 'service' => 'Service records'];
  $empty = ['accounts' => 'No invoices or credit notes.', 'charges' => 'No backcharges.', 'service' => 'No PM, RI, PDI, service calls or workshop tasks.'];
  $done = $job->movements->where('status', 'done');
  $ticked = (array) old('records', []);
@endphp

@section('content')
  <x-page-header title="Delete rental job" :sub="$job->number().' · '.($job->machine->unit_id ?? '–').' · '.($job->client->name ?? '')" :back="route('rental.edit', $job)" />
  <style>
    .del-row { display: grid; grid-template-columns: 24px minmax(0, 1fr) auto; gap: 10px; align-items: start; padding: 12px 0; border-top: 1px solid var(--line-soft); }
    .del-row.child { margin-left: 34px; }
    .del-row input { width: 20px; height: 20px; margin: 1px 0 0; accent-color: var(--brand); }
    .del-row small { display: block; color: var(--muted); font-size: 12px; overflow-wrap: anywhere; }
    .del-row label { cursor: pointer; min-width: 0; }
    .del-row .right { text-align: right; }
    .del-row.on { background: var(--warn-bg); box-shadow: 0 0 0 6px var(--warn-bg); }
    .del-row.on small { color: var(--warn-ink); }
  </style>
  <div class="section lift">
    <x-flash />
    @if ($out)
      <p class="notice error">{{ $job->machine->unit_id ?? 'The machine' }} counts as On rental for this job now. After deleting, the app no longer shows it at this site.</p>
    @endif
    @if ($job->replacement)
      <p class="notice warn">The rental continues as <a class="link" href="{{ route('rental.show', $job->replacement) }}">{{ $job->replacement->number() }}</a> after a machine swap. That job stays.</p>
    @endif
    <form method="post" action="{{ route('rental.destroy', $job) }}" id="delete-form" style="display:grid;gap:14px">
      @csrf @method('DELETE')
      <div class="panel">
        <h2>Goes with the job</h2>
        <p style="margin:6px 0 0">{{ $job->start_date->format('j M Y') }} – {{ $job->end_date->format('j M Y') }}. Its MOB and DEMOB are deleted{{ $done->isNotEmpty() ? ' (also when already done)' : '' }}, and so is any invoice entry not issued yet.
          The machine's status, hourmeter and depot go back to what its other records say.</p>
      </div>
      <p class="notice warn" style="margin:0">Tick the records to delete together with the job. Records you leave unticked stay in Accounts and Service, and show the job as deleted.</p>
      @foreach ($trail as $part => $rows)
        @if (! isset($closed[$part]) && \App\Support\Access::allows(auth()->user(), \App\Support\JobDeletion::GROUPS[$part], 'edit'))
          <div class="panel" data-part>
            <div class="row" style="border-top:0;padding:0 0 8px">
              <h2>{{ $parts[$part] }}</h2>
              @if ($rows->where('locked', false)->count() > 1)<button type="button" class="btn ghost small" data-all>Tick all</button>@endif
            </div>
            @forelse ($rows as $r)
              <div @class(['del-row', 'child' => $r->parent])>
                <input type="checkbox" id="r-{{ $loop->parent->index }}-{{ $loop->index }}" @if ($r->locked) checked disabled data-locked @else name="records[]" value="{{ $r->key }}" @checked(in_array($r->key, $ticked, true)) @endif @if ($r->parent) data-parent="{{ $r->parent }}" @endif>
                <label for="r-{{ $loop->parent->index }}-{{ $loop->index }}">
                  <strong>{{ $r->title }}</strong> <span class="chip {{ $r->chip[1] }}">{{ $r->chip[0] }}</span>
                  <small>{{ $r->detail }}</small>
                  @if ($r->locked)<small>Always deleted with the job.</small>@endif
                  @if ($r->note)<small>{{ \App\Support\Money::text($r->note) }}</small>@endif
                </label>
                <div class="right">
                  @if ($money && $r->amount !== null)<strong>RM {{ number_format($r->amount, 2) }}</strong><br>@endif
                  <a class="link small-link" href="{{ $r->url }}" target="_blank" rel="noopener">Open</a>
                </div>
              </div>
            @empty
              <p class="muted" style="margin:0">{{ $empty[$part] }}</p>
            @endforelse
          </div>
        @endif
      @endforeach
      @foreach ($closed as $part => $count)
        <p class="notice" style="margin:0">{{ $n($count, 'record') }} in {{ ['accounts' => 'Accounts', 'charges' => 'Back charge', 'service' => 'Service'][$part] }} will stay, because you do not have Edit access there.</p>
      @endforeach
      <p class="muted" style="margin:0;font-size:13px">Hours already on timesheets, and photos and PDFs on Google Drive, are kept. An admin can restore the job, with everything deleted here, from Rental jobs > Deleted.</p>
      <div class="form-actions plain" style="background:none">
        <a class="btn ghost" href="{{ route('rental.edit', $job) }}">Cancel</a>
        <button class="btn danger" type="submit" id="delete-btn">Delete job</button>
      </div>
    </form>
  </div>
  <script>
    (() => {
      const form = document.getElementById('delete-form'), btn = document.getElementById('delete-btn');
      const boxes = [...form.querySelectorAll('.del-row input')], free = boxes.filter((b) => !('locked' in b.dataset));
      const count = () => free.filter((b) => b.checked).length;
      const draw = () => {
        // A credit note goes with its invoice.
        free.filter((b) => b.dataset.parent).forEach((b) => {
          const up = free.find((p) => p.value === b.dataset.parent);
          if (up?.checked && !b.disabled) { b.dataset.was = b.checked ? '1' : ''; b.checked = b.disabled = true; }
          else if (!up?.checked && b.disabled) { b.disabled = false; b.checked = b.dataset.was === '1'; }
        });
        boxes.forEach((b) => b.closest('.del-row').classList.toggle('on', b.checked));
        form.querySelectorAll('[data-all]').forEach((a) => {
          a.textContent = [...a.closest('[data-part]').querySelectorAll('.del-row input:not([data-locked])')].every((b) => b.checked) ? 'Untick all' : 'Tick all';
        });
        const k = count();
        btn.textContent = k ? `Delete job and ${k} ${k === 1 ? 'record' : 'records'}` : 'Delete job only';
      };
      form.addEventListener('change', draw);
      form.addEventListener('click', (e) => {
        const all = e.target.closest('[data-all]');
        if (!all) return;
        const on = all.textContent === 'Tick all';
        all.closest('[data-part]').querySelectorAll('.del-row input:not([data-locked])').forEach((b) => { if (b.dataset.parent) b.dataset.was = ''; if (!b.disabled || !b.dataset.parent) b.checked = on; });
        draw();
      });
      form.addEventListener('submit', (e) => {
        const k = count();
        if (!confirm(`Delete {{ $job->number() }}${k ? ` and ${k} ${k === 1 ? 'record' : 'records'}` : ''}?`)) { e.preventDefault(); return; }
        btn.disabled = true;
      });
      window.addEventListener('pageshow', () => { btn.disabled = false; draw(); });
      draw();
    })();
  </script>
@endsection
