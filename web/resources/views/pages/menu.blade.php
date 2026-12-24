@extends('layouts.app', ['title' => 'Customize menu'])

@section('content')
  <x-page-header title="Customize menu" sub="Your own side menu on the computer" :back="route('home')" />
  <div class="section lift">
    <x-menu-editor :items="$items" :action="route('menu.save')" reset="Reset to default" reset-ask="Go back to the default menu set by Admin? Your own order and hidden items will be lost.">
      <x-flash />
      <p class="muted" style="margin:0">Untick an item to hide it. Drag it, or use the arrows, to change the order. Hidden pages can still be opened from All services or a link.</p>
      <p class="muted" style="margin:0">{{ $own ? 'You are using your own menu. Reset to default to follow the menu set by Admin again.' : 'You are using the default menu set by Admin.' }}</p>
    </x-menu-editor>
  </div>
@endsection
