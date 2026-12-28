@extends('layouts.app', ['title' => 'My favourites'])

@section('content')
  <x-page-header title="My favourites" sub="Choose the shortcuts on your Home page" :back="route('home')" />
  <style>
    .fav-list { display: flex; flex-direction: column; }
    .fav-row { display: flex; align-items: center; gap: 12px; padding: 8px 0; border-top: 1px solid var(--line-soft); }
    .fav-row:first-child { border-top: 0; }
    .fav-row i { width: 40px; height: 40px; border-radius: 12px; background: var(--brand-tint); display: flex; align-items: center; justify-content: center; flex: none; }
    .fav-row i svg { width: 22px; height: 22px; }
    .fav-row b { flex: 1; font-weight: 600; font-size: 14px; min-width: 0; }
    .fav-row button { width: 36px; height: 36px; border-radius: 10px; border: 1px solid var(--line); background: var(--card); color: var(--ink); font-size: 16px; cursor: pointer; display: flex; align-items: center; justify-content: center; }
    .fav-row button:disabled { opacity: .3; cursor: default; }
    .fav-row button.rm { color: var(--danger); }
    .fav-fixed { opacity: .6; }
    .fav-pick .tile { position: relative; background: none; border: 0; padding: 0; color: var(--ink); font: inherit; font-size: 12px; cursor: pointer; }
    .fav-pick .tile i { position: relative; }
    .fav-pick .tile[aria-pressed="true"] i { outline: 2px solid var(--brand); outline-offset: 2px; }
    .fav-pick .tile[aria-pressed="true"] i::after { content: '✓'; position: absolute; top: -8px; right: -8px; width: 20px; height: 20px; border-radius: 10px; background: var(--brand); color: #fff; font-size: 12px; font-weight: 700; display: flex; align-items: center; justify-content: center; font-style: normal; }
    .fav-pick .tile:disabled { opacity: .4; cursor: default; }
    .fav-actions { display: flex; gap: 10px; flex-wrap: wrap; }
    .fav-actions .btn { flex: 1; min-width: 140px; white-space: nowrap; }
  </style>

  <form method="POST" action="{{ route('favourites.save') }}" id="fav-form">
    @csrf
    <div class="section lift">
      <div class="panel">
        <div style="display:flex;justify-content:space-between;align-items:baseline;gap:8px">
          <h2 style="margin:0;font-size:17px">On your Home</h2>
          <span class="muted"><span id="fav-count">{{ count($chosen) }}</span> of {{ $max }}</span>
        </div>
        <div class="fav-list" id="fav-list"></div>
        <p class="muted" id="fav-empty" style="margin:0" hidden>No favourites yet. Tap the tiles below to add some.</p>
        <div class="fav-row fav-fixed"><i><x-icon name="more" :size="22" /></i><b>More <small class="muted" style="font-weight:400">· always last, opens All services</small></b></div>
        <div id="fav-inputs"></div>
      </div>
    </div>

    <div class="section">
      <div class="panel fav-pick">
        <p class="muted" style="margin:0">Tap a tile to add it or take it off. Use the arrows above to change the order.</p>
        <p class="notice" id="fav-full" style="margin:0" hidden>That's the most ({{ $max }}). Take one off to add another.</p>
        @foreach (collect($choices)->groupBy('group', true) as $group => $tiles)
          <div style="display:flex;flex-direction:column;gap:14px">
            <h2 style="margin:0;font-size:17px">{{ \App\Support\Shortcuts::heading(auth()->user(), $group) }}</h2>
            <div class="tiles">
              @foreach ($tiles as $key => $t)
                <button type="button" class="tile tint" data-key="{{ $key }}" aria-pressed="false"><i><x-icon :name="$t['icon']" /></i>{{ $t['label'] }}</button>
              @endforeach
            </div>
          </div>
        @endforeach
      </div>
    </div>

    <div class="section">
      <div class="fav-actions">
        <button type="submit" class="btn">Save</button>
        <button type="submit" name="reset" value="1" class="btn ghost" formnovalidate>Reset to standard</button>
      </div>
    </div>
  </form>

  <script>
  (() => {
    const max = {{ $max }};
    let chosen = @json($chosen);
    const tiles = {};
    document.querySelectorAll('.fav-pick .tile').forEach(b => { tiles[b.dataset.key] = b; });
    const list = document.getElementById('fav-list'), inputs = document.getElementById('fav-inputs');

    function render() {
      list.replaceChildren();
      inputs.replaceChildren();
      chosen.forEach((key, i) => {
        const src = tiles[key];
        const row = document.createElement('div');
        row.className = 'fav-row';
        const icon = document.createElement('i');
        icon.innerHTML = src.querySelector('i').innerHTML;
        const name = document.createElement('b');
        name.textContent = src.textContent.trim();
        const btn = (text, label, disabled, fn, cls) => {
          const b = document.createElement('button');
          b.type = 'button'; b.textContent = text; b.disabled = disabled; b.setAttribute('aria-label', label + ' ' + name.textContent);
          if (cls) b.className = cls;
          b.addEventListener('click', fn);
          return b;
        };
        row.append(icon, name,
          btn('↑', 'Move up', i === 0, () => { [chosen[i - 1], chosen[i]] = [chosen[i], chosen[i - 1]]; render(); }),
          btn('↓', 'Move down', i === chosen.length - 1, () => { [chosen[i + 1], chosen[i]] = [chosen[i], chosen[i + 1]]; render(); }),
          btn('✕', 'Remove', false, () => { chosen.splice(i, 1); render(); }, 'rm'));
        list.append(row);
        const input = document.createElement('input');
        input.type = 'hidden'; input.name = 'keys[]'; input.value = key;
        inputs.append(input);
      });
      const full = chosen.length >= max;
      Object.entries(tiles).forEach(([key, b]) => {
        const on = chosen.includes(key);
        b.setAttribute('aria-pressed', on ? 'true' : 'false');
        b.disabled = full && !on;
      });
      document.getElementById('fav-count').textContent = chosen.length;
      document.getElementById('fav-empty').hidden = chosen.length > 0;
      document.getElementById('fav-full').hidden = !full;
    }

    Object.entries(tiles).forEach(([key, b]) => b.addEventListener('click', () => {
      const at = chosen.indexOf(key);
      if (at >= 0) chosen.splice(at, 1); else if (chosen.length < max) chosen.push(key);
      render();
    }));
    render();
  })();
  </script>
@endsection
