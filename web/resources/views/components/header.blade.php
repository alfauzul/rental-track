@props(['search' => true, 'flat' => false])
<header class="header" @if ($flat) style="padding-bottom:24px" @endif>
  <div class="header-row">
    <x-brand :href="route('home')" />
    <strong class="desk-title">Hi, {{ strtok(auth()->user()->name, ' ') }}</strong>
    <div class="header-actions">
      <x-bell />
      <x-theme-toggle class="round" />
      <a href="{{ route('profile') }}" aria-label="My profile and team" class="with-count"><x-avatar :person="auth()->user()" /><x-online-count /></a>
    </div>
  </div>
  @if ($search && \App\Http\Controllers\SearchController::kindsFor(auth()->user()))
    <x-search-box />
  @endif
</header>
