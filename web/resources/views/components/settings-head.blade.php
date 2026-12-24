{{-- Top of every Settings section (update-82): the title and one tab per section this person may open. --}}
@php $pages = \App\Support\Settings::pages(auth()->user()); @endphp
<x-page-header title="Settings" :back="route('profile')" />
<div class="section lift">
  <nav class="seg-tabs settings-tabs" aria-label="Settings sections">
    @foreach ($pages as $name => $label)
      <a href="{{ route($name) }}" @class(['on' => request()->routeIs($name)]) @if (request()->routeIs($name)) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
  </nav>
  <script>
    // On phones the tabs scroll sideways: bring the open one into view.
    (function (nav) { var on = nav.querySelector('.on'); if (on) nav.scrollLeft = on.offsetLeft - nav.offsetLeft - (nav.clientWidth - on.offsetWidth) / 2; })(document.querySelector('.settings-tabs'));
  </script>
</div>
