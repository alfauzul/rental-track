@extends('layouts.app', ['title' => 'Settings'])
@php
  use App\Support\HomeCards;
  $types = '.'.implode(',.', array_keys(HomeCards::FILE_TYPES));
  $day = fn (string $d) => \Illuminate\Support\Carbon::parse($d)->format('j M Y');
  $when = fn (array $c) => match (HomeCards::state($c)) {
      'later' => 'Shows from '.$day($c['from']).($c['until'] ? ' to '.$day($c['until']) : ''),
      'ended' => 'Ended '.$day($c['until']),
      default => 'On Home now'.($c['until'] ? ', until '.$day($c['until']) : ''),
  };
@endphp

@section('content')
  <x-settings-head />
  <div class="section">
    <form method="post" action="{{ route('settings.cards.store') }}" enctype="multipart/form-data" class="panel form" novalidate data-card-form data-max-mb="{{ $maxMb }}" data-max-post-mb="{{ $maxPostMb }}">
      @csrf
      <x-flash />
      <div>
        <h2 style="margin:0">Home cards</h2>
        <p class="muted" style="margin:4px 0 0">Greetings, safety sharing and memos, shown to everyone on Home below the fleet figures. A new card goes first; change the order with the arrows below.</p>
      </div>
      <label class="field">Card (picture or PDF)
        <input type="file" name="file" accept="image/jpeg,image/png,image/webp,application/pdf" required class="card-file">
        <small class="hint" data-card-msg role="status">Best size for a picture: 1600 x 640 (wide). Other shapes also work. PDF up to {{ $maxMb }} MB.</small>
      </label>
      <label class="field">Title<input type="text" name="title" value="{{ old('title') }}" maxlength="80" required placeholder="e.g. Merry Christmas"></label>
      <label class="field">File to open (optional)
        <input type="file" name="attach" accept="{{ $types }}" class="card-file">
        <small class="hint" data-attach-msg role="status">For a memo or notice. It opens when someone taps the card, with a Download button. PDF, picture, Word, Excel or PowerPoint, up to {{ $maxMb }} MB. Without a file, tapping shows the card itself.</small>
      </label>
      <div class="field-grid">
        <label class="field">First day (optional)<input type="date" name="from" value="{{ old('from') }}"></label>
        <label class="field">Last day (optional)<input type="date" name="until" value="{{ old('until') }}" min="{{ now()->toDateString() }}"></label>
      </div>
      <p class="muted" style="margin:0;font-size:13px">Without dates, the card shows straight away and stays until you remove it.</p>
      <div class="form-actions plain"><button class="btn" type="submit">Add card</button></div>
    </form>

    <div class="panel form" id="cards">
      <h2 style="margin:0">Cards ({{ count($cards) }})</h2>
      @forelse ($cards as $card)
        <div class="card-row">
          <a href="{{ route('cards.show', $card['id']) }}" target="_blank" rel="noopener" class="flash-card" aria-label="Open {{ $card['title'] }}"><x-home-card :card="$card" /></a>
          <div class="card-info"><strong>{{ $card['title'] }}</strong><small @class(['muted', 'off' => HomeCards::state($card) !== 'showing'])>{{ $when($card) }}</small>
            <small class="muted">Added by {{ $card['by'] }}, {{ $day($card['at']) }}</small>
            <div class="card-attach">
              @if (! empty($card['file']))
                <a class="link-inline" href="{{ HomeCards::opens($card)['url'] }}" target="_blank" rel="noopener"><x-icon name="clip" :size="15" color="currentColor" />{{ $card['file']['name'] }}</a>
              @endif
              <form method="post" action="{{ route('settings.cards.attach', $card['id']) }}" enctype="multipart/form-data" data-attach-form data-max-mb="{{ $maxMb }}">
                @csrf
                <label class="btn ghost small">{{ empty($card['file']) ? 'Attach file' : 'Replace' }}<input type="file" name="attach" accept="{{ $types }}" class="sr-file" aria-label="{{ empty($card['file']) ? 'Attach a file to' : 'Replace the file of' }} {{ $card['title'] }}"></label>
              </form>
              @if (! empty($card['file']))
                <form method="post" action="{{ route('settings.cards.detach', $card['id']) }}" onsubmit="return confirm('Remove the file from this card? The card stays.')">
                  @csrf @method('DELETE')
                  <button class="btn ghost small" type="submit" aria-label="Remove the file of {{ $card['title'] }}">Remove file</button>
                </form>
              @endif
            </div></div>
          @if (count($cards) > 1)
            <form method="post" action="{{ route('settings.cards.move', $card['id']) }}" class="card-move">
              @csrf
              <button class="me-btn" name="to" value="earlier" aria-label="Move {{ $card['title'] }} up" @disabled($loop->first)>↑</button>
              <button class="me-btn" name="to" value="later" aria-label="Move {{ $card['title'] }} down" @disabled($loop->last)>↓</button>
            </form>
          @endif
          <form method="post" action="{{ route('settings.cards.destroy', $card['id']) }}" onsubmit="return confirm('Remove this card? Its files are deleted too.')">
            @csrf @method('DELETE')
            <button class="btn danger small" type="submit" aria-label="Remove {{ $card['title'] }}">Remove</button>
          </form>
        </div>
      @empty
        <p class="muted" style="margin:0">No cards yet. Home shows nothing here until you add one.</p>
      @endforelse
    </div>
  </div>
  <script src="{{ asset('js/home-cards.js') }}?v=123" defer></script>
@endsection
