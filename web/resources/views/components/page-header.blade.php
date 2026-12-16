@props(['title', 'back' => null, 'sub' => null])
<header class="header page-head">
  <div class="header-row">
    <div class="title-wrap">
      @if ($back)<a href="{{ $back }}" aria-label="Back" class="icon-btn"><x-icon name="back_arrow" :size="22" color="#fff" /></a>@endif
      <div>
        <h1>{{ $title }}</h1>
        @if ($sub)<p>{{ $sub }}</p>@endif
      </div>
    </div>
    <div class="header-actions">{{ $slot }}</div>
  </div>
</header>
