@props(['p'])
@if ($p->hasPages())
  <nav class="pager">
    @if ($p->previousPageUrl())<a class="btn ghost" href="{{ $p->previousPageUrl() }}">‹ Previous</a>@endif
    <span class="muted">Page {{ $p->currentPage() }} of {{ $p->lastPage() }}</span>
    @if ($p->nextPageUrl())<a class="btn ghost" href="{{ $p->nextPageUrl() }}">Next ›</a>@endif
  </nav>
@endif
