{{-- Announcement cards on Home (update-97), swiped sideways when there is more than one. Managed in Settings > Home cards. --}}
@php $cards = \App\Support\HomeCards::showing(); @endphp
@if ($cards)
  <section class="section flash" aria-label="Announcements" data-flash>
    <div @class(['flash-track', 'one' => count($cards) === 1]) data-flash-track>
      @foreach ($cards as $card)
        <a class="flash-card" href="{{ route('cards.show', $card['id']) }}" target="_blank" rel="noopener"
          @unless (\App\Support\HomeCards::isPdf($card)) data-flash-open="{{ $card['title'] }}" @endunless><x-home-card :card="$card" /></a>
      @endforeach
    </div>
    <div class="flash-dots" data-flash-dots hidden></div>
    <dialog class="sheet flash-view" data-flash-view aria-labelledby="flash-title">
      <div class="flash-head"><h2 id="flash-title"></h2><button type="button" class="btn ghost small" data-flash-close>Close</button></div>
      <img alt="">
    </dialog>
  </section>
  <script src="{{ asset('js/home-cards.js') }}?v=97" defer></script>
@endif
