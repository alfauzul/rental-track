{{-- Order and show/hide side menu items: a person's own menu, or the default in Settings (update-91). Slot = the texts above the list. --}}
@props(['items', 'action', 'reset', 'resetAsk'])
<form method="post" action="{{ $action }}" class="panel form" data-menu-editor>
  @csrf
  {{ $slot }}
  <ul class="me-list">
    @foreach ($items as $i)
      <li data-key="{{ $i['key'] }}" @class(['off' => ! $i['shown']])>
        <x-menu-editor-row :item="$i" />
        @if ($i['children'])
          <ul class="me-list me-sub" hidden>
            @foreach ($i['children'] as $c)
              <li data-key="{{ $c['key'] }}" @class(['off' => ! $c['shown']])><x-menu-editor-row :item="$c" /></li>
            @endforeach
          </ul>
        @endif
      </li>
    @endforeach
  </ul>
  <div data-me-inputs hidden></div>
  <div class="form-actions">
    <button class="btn" type="submit">Save</button>
    <button class="btn ghost" type="submit" name="reset" value="1" data-ask="{{ $resetAsk }}">{{ $reset }}</button>
  </div>
</form>
<script src="{{ asset('js/menu-editor.js') }}?v=91" defer></script>
