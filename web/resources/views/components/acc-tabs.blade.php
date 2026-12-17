@props(['tabs', 'current', 'param' => 'tab', 'counts' => [], 'route', 'keep' => []])
<nav class="u-tabs" aria-label="Lists">
  @foreach ($tabs as $key => $label)
    <a href="{{ route($route, array_filter([$param => $key] + $keep, fn ($v) => $v !== null && $v !== '')) }}" @class(['on' => $current === $key])>{{ $label }}@if (isset($counts[$key]) && $counts[$key]->n !== null) <b>{{ number_format($counts[$key]->n) }}</b>@endif</a>
  @endforeach
  {{ $slot }}
</nav>
