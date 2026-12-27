{{-- The search bar of Home and the Search page (update-106). --}}
@props(['value' => '', 'autofocus' => false])
<form {{ $attributes->class('search') }} action="{{ route('search') }}" role="search">
  <button type="submit" aria-label="Search"><x-icon name="search" :size="18" color="var(--muted)" /></button>
  <input type="search" name="q" value="{{ $value }}" maxlength="100" autocomplete="off" enterkeyhint="search" aria-label="Search" placeholder="{{ \App\Http\Controllers\SearchController::placeholder(auth()->user()) }}" @if ($autofocus) autofocus @endif>
</form>
