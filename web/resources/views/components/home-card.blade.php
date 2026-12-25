@props(['card'])
{{-- The face of one announcement card. The whole picture always shows; a blurred copy fills the sides when it is not 5:2. --}}
@if (\App\Support\HomeCards::isPdf($card))
  <span class="flash-face pdf"><span class="flash-tag"><x-icon name="report" :size="16" color="currentColor" />PDF</span><strong>{{ $card['title'] }}</strong><small>Tap to read</small></span>
@else
  <span class="flash-face"><img class="fill" src="{{ route('cards.show', $card['id']) }}" alt="" aria-hidden="true"><img src="{{ route('cards.show', $card['id']) }}" alt="{{ $card['title'] }}"></span>
@endif
