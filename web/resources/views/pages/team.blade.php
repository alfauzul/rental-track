@extends('layouts.app', ['title' => 'My Team'])

@section('content')
  <x-page-header title="My Team" :back="route('profile')">
    <x-slot:sub>{{ $people->count() }} {{ Str::plural('member', $people->count()) }}, <span data-online-count>{{ $people->where('online', true)->count() }}</span> online</x-slot:sub>
  </x-page-header>
  <div class="section lift">
    <ul class="panel team">
      @foreach ($people as $p)
        <li data-member="{{ $p->id }}" @class(['is-online' => $p->online])>
          <span class="team-photo"><span class="avatar tint">@if ($p->photo)<img src="{{ $p->photo }}" alt="" loading="lazy">@else{{ $p->initials }}@endif</span><i class="on-dot"></i></span>
          <span class="team-who">
            <strong>{{ $p->name }}{{ $p->me ? ' (you)' : '' }}</strong> <em class="on-label">Online</em>
            <span class="muted">{{ $p->phone ?: 'No phone number' }}</span>
          </span>
          @if ($p->tel && ! $p->me)<a class="btn small call" href="tel:{{ $p->tel }}" aria-label="Call {{ $p->name }}"><x-icon name="call" :size="16" color="currentColor" />Call</a>@endif
        </li>
      @endforeach
    </ul>
  </div>
@endsection
