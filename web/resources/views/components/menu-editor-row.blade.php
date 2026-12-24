@props(['item'])
@php $locked = in_array($item['key'], \App\Support\SideMenu::LOCKED, true); @endphp
<div class="me-row">
  <span class="me-grip" aria-hidden="true">⠿</span>
  <label>
    <input type="checkbox" @checked($item['shown']) @disabled($locked)>
    @if ($item['icon'])<x-icon :name="$item['icon']" :size="20" color="currentColor" />@endif
    <b>{{ $item['label'] }}</b>@if ($locked)<small class="muted">always shown</small>@endif
  </label>
  @if ($item['children'])<button type="button" class="me-more" aria-expanded="false" data-me="open">{{ count($item['children']) }} {{ count($item['children']) === 1 ? 'page' : 'pages' }}<x-icon name="chev" :size="16" color="currentColor" /></button>@endif
  <button type="button" class="me-btn" data-me="up" aria-label="Move {{ $item['label'] }} up">↑</button>
  <button type="button" class="me-btn" data-me="down" aria-label="Move {{ $item['label'] }} down">↓</button>
</div>
