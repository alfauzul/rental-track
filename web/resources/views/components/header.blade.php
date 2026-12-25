@props(['search' => true])
<header class="header">
  <div class="header-row">
    <x-brand :href="route('home')" />
    <strong class="desk-title">Hi, {{ strtok(auth()->user()->name, ' ') }}</strong>
    <div class="header-actions">
      <x-bell />
      <x-theme-toggle class="round" />
      <a href="{{ route('profile') }}" aria-label="My profile and team" class="with-count"><x-avatar :person="auth()->user()" /><x-online-count /></a>
    </div>
  </div>
  @if ($search)
    <form class="search" action="{{ route('soon') }}" role="search">
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" aria-label="Search" placeholder="Search unit, client or invoice no.">
    </form>
  @endif
</header>
