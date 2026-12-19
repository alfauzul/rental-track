@props(['dismissable' => false])
{{-- Install the app on this phone or computer (update-47). Shown by the script in layouts/base. --}}
<div class="panel install-card" data-install-box @if ($dismissable) data-dismissable @endif hidden>
  <img class="icon-tile" src="{{ asset('img/rt-192.png') }}" alt="">
  <div style="flex:1;min-width:0">
    <strong>Install Rental Track</strong>
    <div data-install-mode="button" hidden>
      <p class="muted">Add the app to your home screen: it opens full screen like any app, and can show alerts.</p>
      <button type="button" class="btn small" data-install>Install</button>
      @if ($dismissable)<button type="button" class="btn ghost small" data-install-dismiss>Not now</button>@endif
    </div>
    <div data-install-mode="ios" hidden>
      <p class="muted">In Safari, tap <strong>Share</strong> <span aria-hidden="true">⬆︎</span>, then <strong>Add to Home Screen</strong>. Open Rental Track from the new icon and sign in once.</p>
      @if ($dismissable)<button type="button" class="btn ghost small" data-install-dismiss>Got it</button>@endif
    </div>
    <div data-install-mode="other" hidden>
      <p class="muted">Open this page in Chrome (Android, Windows) or Safari (iPhone), then use the browser menu: <strong>Install app</strong> or <strong>Add to Home Screen</strong>.</p>
    </div>
  </div>
</div>
