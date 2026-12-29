@props(['table'])
{{-- "Columns" button above a table: each person ticks what they want to see (update-150, see App\Support\TableColumns). --}}
@php
  use App\Support\TableColumns;
  $me = auth()->user();
  $def = TableColumns::TABLES[$table];
  $shown = TableColumns::shown($me, $table);
  $dlg = 'dlg-cols-'.$table;
@endphp
<button type="button" class="btn ghost small cols-btn" aria-haspopup="dialog" onclick="document.getElementById('{{ $dlg }}').showModal()">Columns</button>
<dialog id="{{ $dlg }}" class="sheet cols-sheet" onclose="this.querySelector('form').reset()" aria-labelledby="{{ $dlg }}-title">
  <form method="post" action="{{ route('columns.save', $table) }}">
    @csrf
    <h2 id="{{ $dlg }}-title">Columns to show</h2>
    <p class="muted">Only your own view changes. It is remembered for next time.</p>
    <div class="cols-list">
      @foreach ($def['columns'] as $key => $name)
        @php $locked = in_array($key, $def['locked'], true); @endphp
        <label><input type="checkbox" name="show[]" value="{{ $key }}" @checked(in_array($key, $shown, true)) @disabled($locked)> {{ $name }}@if ($locked) <small>always shown</small>@endif</label>
      @endforeach
    </div>
    <div class="cols-actions">
      @if (TableColumns::isOwn($me, $table))<button class="btn ghost small" type="submit" name="standard" value="1">Reset to standard</button>@endif
      <button class="btn ghost small" type="button" onclick="this.closest('dialog').close()">Cancel</button>
      <button class="btn small" type="submit">Save</button>
    </div>
  </form>
</dialog>
