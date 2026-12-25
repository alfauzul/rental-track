{{-- The green number on the profile photo: how many people are using the app now (update-103). js/online.js keeps it up to date. --}}
@php $n = \App\Support\Online::count(); @endphp
<span class="bell-count online-count" data-online-count @if (! $n) hidden @endif>{{ $n }}</span>
