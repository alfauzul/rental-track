@props(['people'])
@foreach ($people as $p)<li title="{{ $p->full_name }}"><span class="avatar small">@if ($p->photo)<img src="{{ $p->photo }}" alt="">@else{{ $p->initials }}@endif</span><span class="on-name">{{ $p->me ? 'You' : $p->name }}</span></li>@endforeach
