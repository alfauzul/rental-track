@props(['title', 'desc' => null, 'crumb' => 'Accounts'])
<nav class="crumbs" aria-label="Breadcrumb">
  <a href="{{ route('home') }}"><x-icon name="home" :size="14" color="currentColor" />Home</a><span>/</span>
  <span>{{ $crumb }}</span><span>/</span>
  <strong>{{ $title }}</strong>
</nav>
<div class="acc-title">
  <div><h1>{{ $title }}</h1>@if ($desc)<p>{{ $desc }}</p>@endif</div>
  <div class="acc-actions">{{ $slot }}</div>
</div>
