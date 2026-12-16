{{-- Equip-Inc logo on a white chip (readable on the blue header and in night mode) with the app name. --}}
@props(['href' => null])
@php $tag = $href ? 'a' : 'div'; @endphp
<{{ $tag }} @if ($href) href="{{ $href }}" @endif class="brand">
  <span class="logo-chip"><img src="{{ asset('img/equipinc.png') }}" alt="Equip-Inc" width="90" height="28"></span>
  <strong>Rental Track</strong>
</{{ $tag }}>
