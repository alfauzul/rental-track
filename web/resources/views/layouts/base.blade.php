<!DOCTYPE html>
<html lang="en" data-sw="{{ asset('sw.js') }}" data-scope="{{ rtrim(asset('/'), '/') }}/" @auth data-uid="{{ auth()->id() }}" data-unread="{{ \App\Support\Notify::unread(auth()->user()) }}" @endauth>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#1f5bc8">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="Rental Track">
  <meta name="apple-mobile-web-app-status-bar-style" content="default">
  <title>{{ isset($title) ? $title.' · ' : '' }}Rental Track</title>
  <link rel="icon" href="{{ asset('favicon.ico') }}?v=2" sizes="48x48">
  <link rel="icon" href="{{ asset('img/rt-192.png') }}?v=2" type="image/png" sizes="192x192">
  <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}?v=2">
  <link rel="manifest" href="{{ asset('manifest.webmanifest') }}?v=47">
  <script>
    // Night mode: the person's choice if saved on this device, else the phone or computer setting.
    (function () {
      var t = null;
      try { t = localStorage.getItem('rt-theme'); } catch (e) {}
      if (t !== 'dark' && t !== 'light') t = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
      document.documentElement.dataset.theme = t;
    })();
  </script>
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=150">
  @stack('head')
</head>
<body>
  @hasSection('frame')
    @yield('frame')
  @else
    <main class="shell guest">
      @yield('body')
    </main>
  @endif
  <script>
    // Installable app (update-47): the service worker, and the "Install" buttons ([data-install]).
    (function () {
      var root = document.documentElement, ua = navigator.userAgent;
      var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
      var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
      root.classList.toggle('is-installed', standalone);
      if ('serviceWorker' in navigator) navigator.serviceWorker.register(root.dataset.sw, { scope: root.dataset.scope }).catch(function () {});
      var prompt = null;
      function show() {
        document.querySelectorAll('[data-install-box]').forEach(function (b) {
          var dismissed = b.hasAttribute('data-dismissable') && localStorage.getItem('rt-install-dismissed');
          var mode = standalone ? null : prompt ? 'button' : isIOS ? 'ios' : (b.hasAttribute('data-dismissable') ? null : 'other');
          b.hidden = !mode || !!dismissed;
          b.querySelectorAll('[data-install-mode]').forEach(function (el) { el.hidden = el.dataset.installMode !== mode; });
        });
      }
      window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); prompt = e; show(); });
      window.addEventListener('appinstalled', function () { prompt = null; standalone = true; show(); });
      document.addEventListener('click', function (e) {
        if (e.target.closest('[data-install]') && prompt) {
          prompt.prompt();
          prompt.userChoice.finally(function () { prompt = null; show(); });
        }
        if (e.target.closest('[data-install-dismiss]')) {
          try { localStorage.setItem('rt-install-dismissed', '1'); } catch (err) {}
          show();
        }
      });
      document.addEventListener('DOMContentLoaded', show);
      // A shared phone or computer: its alerts follow whoever is signed in, so nobody sees the alerts of the person before.
      var uid = root.dataset.uid;
      if (uid && 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window && Notification.permission === 'granted' && localStorage.getItem('rt-push-uid') !== uid) {
        navigator.serviceWorker.ready.then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
          if (!sub) return null;
          return fetch(root.dataset.scope + 'notifications/devices', {
            method: 'POST', credentials: 'same-origin', body: JSON.stringify(sub.toJSON()),
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }
          }).then(function (r) { if (r.ok && !r.redirected) localStorage.setItem('rt-push-uid', uid); });
        }).catch(function () {});
      }
      var unread = root.dataset.unread;
      if (unread !== undefined && 'setAppBadge' in navigator) {
        (+unread ? navigator.setAppBadge(+unread) : navigator.clearAppBadge()).catch(function () {});
      }
    })();
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-theme-toggle]');
      if (!b) return;
      var next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
      document.documentElement.dataset.theme = next;
      try { localStorage.setItem('rt-theme', next); } catch (err) {}
    });
  </script>
  @auth<script src="{{ asset('js/back.js') }}?v=125" defer></script>@endauth

  <script src="{{ asset('js/select-search.js') }}?v=49" defer></script>
  <script src="{{ asset('js/name-pick.js') }}?v=59" defer></script>
</body>
</html>
