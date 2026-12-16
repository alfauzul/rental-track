@props(['label' => false])
<button type="button" data-theme-toggle {{ $attributes->merge(['class' => 'theme-toggle']) }} aria-label="Switch night mode on or off">
  <span class="when-light"><x-icon name="moon" :size="20" color="currentColor" /></span>
  <span class="when-dark"><x-icon name="sun" :size="20" color="currentColor" /></span>
  @if ($label)<span class="when-light">Night mode</span><span class="when-dark">Day mode</span>@endif
</button>
