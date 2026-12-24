{{-- "Who helped" (update-77): tick the people who worked on it too. :team = Staff::serviceTeam(), :picked = staff ids.
     Only Service staff are listed (zul 24 Dec), plus anyone already ticked. --}}
@props(['team', 'picked' => [], 'label' => 'Who helped (optional)'])
@php
  $on = array_map('intval', (array) $picked);
  $list = $team->filter(fn ($p) => in_array((int) $p->id, $on, true) || ($p->role === 'service' && $p->active));
@endphp
<details class="field helpers" @if ($on) open @endif>
  <summary><span>{{ $label }}</span><b data-helpers-picked data-none="Nobody">{{ $list->whereIn('id', $on)->pluck('name')->join(', ') ?: 'Nobody' }}</b></summary>
  <div class="helpers-list" role="group" aria-label="{{ $label }}">
    @foreach ($list as $p)<label class="tick"><input type="checkbox" name="helpers[]" value="{{ $p->id }}" data-name="{{ $p->name }}" @checked(in_array((int) $p->id, $on, true))> {{ $p->name }}</label>@endforeach
    @if ($list->isEmpty())<small class="muted">No active staff with the Service role.</small>@endif
  </div>
  <small class="hint">{{ $slot->isEmpty() ? 'Each person who submits timesheets gets a 1-hour activity, to review.' : $slot }}</small>
</details>
@once
  <script>
    document.addEventListener('change', (e) => {
      const box = e.target.closest('.helpers');
      if (!box || e.target.name !== 'helpers[]') return;
      const out = box.querySelector('[data-helpers-picked]');
      out.textContent = [...box.querySelectorAll('input:checked')].map((i) => i.dataset.name).join(', ') || out.dataset.none;
    });
  </script>
@endonce
