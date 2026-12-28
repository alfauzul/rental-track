{{-- Announcement cards on Home (update-97), swiped sideways when there is more than one. Managed in Settings > Home cards.
     Tapping one opens the file it carries, to read or download (update-123); a card without a file opens the card itself. --}}
@php $cards = \App\Support\HomeCards::showing(); @endphp
@if ($cards)
  <section class="section flash" aria-label="Announcements" data-flash data-pdfjs="{{ asset('js/pdfjs') }}">
    <div @class(['flash-track', 'one' => count($cards) === 1]) data-flash-track>
      @foreach ($cards as $card)
        @php $file = \App\Support\HomeCards::opens($card); $picture = \App\Support\HomeCards::isPdf($card) ? null : route('cards.show', $card['id']); @endphp
        <a class="flash-card" href="{{ $file['url'] ?? $picture }}" target="_blank" rel="noopener" data-flash-open="{{ $card['title'] }}" data-picture="{{ $picture }}"
          @if ($file) data-url="{{ $file['url'] }}" data-kind="{{ $file['kind'] }}" data-download="{{ $file['download'] }}" data-name="{{ $file['name'] }}" data-size="{{ $file['size'] }}" @endif><x-home-card :card="$card" />
          @if (! empty($card['file']))<span class="flash-has"><x-icon name="clip" :size="14" color="currentColor" />Open file</span>@endif</a>
      @endforeach
    </div>
    <div class="flash-dots" data-flash-dots hidden></div>
    <dialog class="sheet flash-view" data-flash-view aria-labelledby="flash-title">
      <div class="flash-head">
        <div><h2 id="flash-title"></h2><small data-flash-name></small></div>
        <div class="flash-acts"><a class="btn small" data-flash-download download>Download</a><button type="button" class="btn ghost small" data-flash-close>Close</button></div>
      </div>
      <div class="flash-body" data-flash-body tabindex="0" autofocus></div>
    </dialog>
  </section>
  <script src="{{ asset('js/home-cards.js') }}?v=123" defer></script>
@endif
