@props(['person'])
@php $photo = $person->photoUrl(); @endphp
<span {{ $attributes->class('avatar') }}>@if ($photo)<img src="{{ $photo }}" alt="">@else{{ $person->initials() }}@endif</span>
