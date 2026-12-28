@props(['title', 'desc' => null, 'crumb' => 'Accounts', 'trail' => [], 'back' => null, 'tag' => null])
<nav class="crumbs" aria-label="Breadcrumb">
  <a href="{{ route('home') }}"><x-icon name="home" :size="14" color="currentColor" />Home</a><span>/</span>
  @if ($crumb !== 'Accounts' || Gate::allows('module', 'accounts'))<span>{{ $crumb }}</span><span>/</span>@endif
  @foreach ($trail as [$label, $url])
    <a href="{{ $url }}">{{ $label }}</a><span>/</span>
  @endforeach
  <strong>{{ $title }}</strong>
</nav>
<div class="acc-title">
  <div>
    @if ($back)<a href="{{ $back }}" class="acc-back" aria-label="Back"><x-icon name="back_arrow" :size="22" color="currentColor" /></a>@endif
    <h1>{{ $title }}</h1>
    @if ($tag)<span class="st {{ $tag[1] }}">{{ $tag[0] }}</span>@endif
    @if ($desc)<p>{{ $desc }}</p>@endif
  </div>
  <div class="acc-actions">{{ $slot }}</div>
</div>
