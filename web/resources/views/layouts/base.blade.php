<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
  <meta name="theme-color" content="#1f5bc8">
  <title>{{ isset($title) ? $title.' · ' : '' }}Rental Track</title>
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v=1">
</head>
<body>
  <main class="shell">
    @yield('body')
  </main>
</body>
</html>
