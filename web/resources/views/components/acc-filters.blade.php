@props(['route', 'f', 'clients' => [], 'keep' => [], 'search' => 'Unit, client, invoice or CN no.'])
@php $more = $f['from'] || $f['to'] || $f['client'] !== ''; @endphp
<form @class(['filters', 'open' => $more]) method="get" action="{{ route($route) }}" role="search">
  @foreach ($keep as $k => $v)@if ($v !== null)<input type="hidden" name="{{ $k }}" value="{{ $v }}">@endif @endforeach
  <input type="hidden" name="per" value="{{ $f['per'] }}">
  @if (in_array(request('dir'), ['asc', 'desc'], true) && is_string(request('sort')))<input type="hidden" name="sort" value="{{ request('sort') }}"><input type="hidden" name="dir" value="{{ request('dir') }}">@endif
  <label class="f-range f-more">Date range
    <span class="range">
      <input type="date" name="from" value="{{ $f['from'] }}" aria-label="Start date">
      <span aria-hidden="true">→</span>
      <input type="date" name="to" value="{{ $f['to'] }}" aria-label="End date">
    </span>
  </label>
  <label>Search<input type="search" name="q" value="{{ $f['q'] }}" placeholder="{{ $search }}"></label>
  <label class="f-more">Client
    <input name="client" value="{{ $f['client'] }}" list="client-list" placeholder="All" autocomplete="off">
    <datalist id="client-list">@foreach ($clients as $c)<option value="{{ $c }}">@endforeach</datalist>
  </label>
  <div class="f-buttons">
    <button class="round f-toggle" type="button" aria-label="More filters" title="More filters" onclick="this.form.classList.toggle('open')"><x-icon name="filter" :size="16" color="currentColor" /></button>
    <button class="round" type="submit" aria-label="Search"><x-icon name="search" :size="16" color="currentColor" /></button>
    <a class="round" href="{{ route($route, array_filter($keep)) }}" aria-label="Clear filters" title="Clear filters"><x-icon name="reset" :size="16" color="currentColor" /></a>
  </div>
</form>
