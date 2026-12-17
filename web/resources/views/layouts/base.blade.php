<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#1f5bc8">
  <title>{{ isset($title) ? $title.' · ' : '' }}Rental Track</title>
  <link rel="icon" href="{{ asset('favicon.ico') }}?v=2" sizes="48x48">
  <link rel="icon" href="{{ asset('img/rt-192.png') }}?v=2" type="image/png" sizes="192x192">
  <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}?v=2">
  <link rel="manifest" href="{{ asset('manifest.webmanifest') }}?v=2">
  <script>
    // Night mode: the person's choice if saved on this device, else the phone or computer setting.
    (function () {
      var t = null;
      try { t = localStorage.getItem('rt-theme'); } catch (e) {}
      if (t !== 'dark' && t !== 'light') t = window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
      document.documentElement.dataset.theme = t;
    })();
  </script>
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=16">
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
    document.addEventListener('click', function (e) {
      var b = e.target.closest('[data-theme-toggle]');
      if (!b) return;
      var next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
      document.documentElement.dataset.theme = next;
      try { localStorage.setItem('rt-theme', next); } catch (err) {}
    });
  </script>
</body>
</html>
