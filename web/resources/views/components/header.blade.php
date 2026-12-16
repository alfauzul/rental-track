@props(['search' => true])
<header class="header">
  <div class="header-row">
    <a href="{{ route('home') }}" class="brand"><small>EQUIP-INC</small><strong>Rental Track</strong></a>
    <a href="{{ route('profile') }}" class="avatar" aria-label="My profile">{{ auth()->user()->initials() }}</a>
  </div>
  @if ($search)
    <form class="search" action="{{ route('soon') }}" role="search">
      <x-icon name="search" :size="18" color="var(--muted)" />
      <input type="search" name="q" aria-label="Search" placeholder="Search unit, client or invoice no.">
    </form>
  @endif
</header>
