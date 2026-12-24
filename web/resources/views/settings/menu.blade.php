@extends('layouts.app', ['title' => 'Settings'])

@section('content')
  <x-settings-head />
  <div class="section">
    <x-menu-editor :items="$items" :action="route('settings.menu.update')" reset="Reset to original" reset-ask="Put the default menu back to the original order, with every item shown?">
      <x-flash />
      <div>
        <h2 style="margin:0">Default side menu</h2>
        <p class="muted" style="margin:4px 0 0">The menu everyone gets on the computer. Untick an item to hide it. Drag it, or use the arrows, to change the order. Each person still sees only the pages their access level allows.</p>
      </div>
      <p class="muted" style="margin:0">{{ $custom === 0 ? 'Nobody has made their own menu, so everyone follows this one.' : ($custom === 1 ? '1 person has their own menu and keeps it' : $custom.' people have their own menu and keep it').' until they reset to default.' }}</p>
    </x-menu-editor>
    <div class="panel list" style="padding:4px 16px">
      <a href="{{ route('menu') }}">Customize only my own menu <span class="muted">›</span></a>
    </div>
  </div>
@endsection
