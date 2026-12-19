@php $unread = \App\Support\Notify::unread(auth()->user()); @endphp
<a href="{{ route('notifications') }}" class="theme-toggle round bell" aria-label="Notifications{{ $unread ? ', '.$unread.' unread' : '' }}">
  <x-icon name="bell" :size="20" color="currentColor" />
  @if ($unread)<span class="bell-count">{{ $unread > 99 ? '99+' : $unread }}</span>@endif
</a>
