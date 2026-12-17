@props(['key', 'label', 'class' => null])
@php
  $on = request('sort') === $key;
  $dir = $on ? (request('dir') === 'desc' ? 'desc' : 'asc') : null;
  // Click: ascending, then descending, then back to the list's own order.
  $next = match ($dir) { null => ['sort' => $key, 'dir' => 'asc'], 'asc' => ['sort' => $key, 'dir' => 'desc'], default => ['sort' => null, 'dir' => null] };
  $title = match ($dir) { null => 'Sort ascending', 'asc' => 'Sort descending', default => 'Clear sort' };
@endphp
<th @class([$class, 'sorted' => $on]) @if ($on) aria-sort="{{ $dir === 'asc' ? 'ascending' : 'descending' }}" @endif>
  <a class="sort-h" href="{{ request()->fullUrlWithQuery($next + ['page' => null]) }}" title="{{ $title }}">{{ $label }}<span class="sort-arrows" aria-hidden="true"><i @class(['up', 'on' => $dir === 'asc'])></i><i @class(['down', 'on' => $dir === 'desc'])></i></span></a>
</th>
