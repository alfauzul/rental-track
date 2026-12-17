@props(['page', 'total' => null])
@php
  $cur = $page->currentPage(); $last = $page->lastPage();
  $nums = collect([1, $cur - 1, $cur, $cur + 1, $last])->filter(fn ($n) => $n >= 1 && $n <= $last)->unique()->sort()->values();
@endphp
<div class="list-bar">
  <span class="muted">@if ($total !== null)Total RM {{ number_format((float) $total, 2) }}@endif</span>
  <div class="pager-n">
    <span class="muted">{{ $page->total() ? $page->firstItem().'–'.$page->lastItem() : 0 }} of {{ number_format($page->total()) }} items</span>
    @if ($last > 1)
      <a href="{{ $page->previousPageUrl() ?? '#' }}" @class(['off' => $cur === 1]) aria-label="Previous page">‹</a>
      @foreach ($nums as $i => $n)
        @if ($i > 0 && $n - $nums[$i - 1] > 1)<span class="muted">…</span>@endif
        <a href="{{ $page->url($n) }}" @class(['on' => $n === $cur])>{{ $n }}</a>
      @endforeach
      <a href="{{ $page->nextPageUrl() ?? '#' }}" @class(['off' => $cur === $last]) aria-label="Next page">›</a>
    @endif
    <select aria-label="Rows per page" onchange="const u = new URL(location.href); u.searchParams.set('per', this.value); u.searchParams.delete('page'); location.href = u;">
      @foreach (\App\Http\Controllers\AccountsController::PER_PAGE as $n)<option value="{{ $n }}" @selected(request('per', 30) == $n)>{{ $n }} / page</option>@endforeach
    </select>
  </div>
</div>
