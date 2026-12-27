@extends('layouts.app', ['title' => 'Notifications'])

@section('content')
  <x-page-header title="Notifications" :back="route('home')">
    <a href="{{ route('notifications.settings') }}" class="btn white">Settings</a>
  </x-page-header>
  <div class="section lift">
    <x-flash />
    @if (! auth()->user()->notify_enabled)
      <p class="notice warn">Your notifications are off. <a href="{{ route('notifications.settings') }}">Turn them on</a></p>
    @endif
    <div class="panel list notif-list" style="padding:4px 16px">
      @forelse ($items as $n)
        <a href="{{ route('notifications.open', $n->id) }}" @class(['notif', 'unread' => ! $n->read_at])>
          <span class="who">
            <strong>{{ \App\Support\Money::text($n->title) }}</strong>
            @if ($n->body)<small class="muted">{{ \App\Support\Money::text($n->body) }}</small>@endif
            <small class="muted">{{ \Illuminate\Support\Carbon::parse($n->created_at)->diffForHumans() }}</small>
          </span>
          @if (! $n->read_at)<span class="dot" aria-label="Unread"></span>@endif
        </a>
      @empty
        <p class="muted" style="padding:16px 0;margin:0">No notifications yet. Choose what you want to hear about in <a href="{{ route('notifications.settings') }}">Settings</a>.</p>
      @endforelse
    </div>
    @if ($items->isNotEmpty())
      <div class="notif-actions">
        @if ($items->whereNull('read_at')->isNotEmpty())
          <form method="post" action="{{ route('notifications.read-all') }}">@csrf<button class="btn ghost small" type="submit">Mark all as read</button></form>
        @endif
        <form method="post" action="{{ route('notifications.clear-all') }}" onsubmit="return confirm('Clear all your notifications? They will be removed from this list.')">@csrf<button class="btn danger small" type="submit">Clear all</button></form>
      </div>
    @endif
  </div>
@endsection
