{{-- The red number on a side menu item: unread notifications, HR requests waiting (counted inside HR only; hr.js updates it). --}}
@props(['item'])
@if ($item === 'notifications')
  @php $unread = \App\Support\Notify::unread(auth()->user()); @endphp
  @if ($unread)<span class="side-count">{{ $unread > 99 ? '99+' : $unread }}</span>@endif
@elseif ($item === 'hr.approvals')
  @php $waiting = request()->routeIs('hr', 'hr.*') ? \App\Hr\Hr::approvals(\App\Hr\Hr::person(auth()->user())) : 0; @endphp
  <span class="side-count" data-hr-waiting @if (! $waiting) hidden @endif>{{ $waiting }}</span>
@endif
