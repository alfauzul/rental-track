@props(['percent', 'size' => 56, 'waiting' => false])
{{-- Progress ring; the circle's length is set to 100 so the dash is the percentage.
     At 100% it is green, or orange while the invoice is still to issue ($waiting) (zul 23 Dec, update-75). --}}
<svg class="ring" width="{{ $size }}" height="{{ $size }}" viewBox="0 0 40 40" role="img" aria-label="{{ $percent }}% done{{ $percent >= 100 && $waiting ? ', invoice to issue' : '' }}">
  <circle class="ring-back" cx="20" cy="20" r="17" />
  @if ($percent > 0)<circle @class(['ring-fill', 'full' => $percent >= 100 && ! $waiting, 'waiting' => $percent >= 100 && $waiting]) cx="20" cy="20" r="17" pathLength="100" stroke-dasharray="{{ $percent >= 100 ? 'none' : $percent.' 100' }}" transform="rotate(-90 20 20)" />@endif
  <text x="20" y="20" text-anchor="middle" dominant-baseline="central">{{ $percent }}%</text>
</svg>
