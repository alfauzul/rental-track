@props(['name', 'size' => 26, 'color' => 'var(--brand)'])
@php
$paths = [
  'rental' => 'M9 3h6v3H9zM7 4.5H5V21h14V4.5h-2M8 11h8M8 15h5',
  'add' => 'M12 5v14M5 12h14',
  'mob' => 'M2 6h12v10H2zM14 9h4l4 4v3h-8M5 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0M15 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0M5 11h6M9 9l2 2-2 2',
  'demob' => 'M2 6h12v10H2zM14 9h4l4 4v3h-8M5 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0M15 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0M11 11H5M7 9l-2 2 2 2',
  'cal' => 'M3 5h18v16H3zM3 10h18M8 3v4M16 3v4',
  'transfer' => 'M4 8h15l-3-3M20 16H5l3 3',
  'service' => 'M14.7 6.3a4 4 0 0 0-5.4 5.4L3 18l3 3 6.3-6.3a4 4 0 0 0 5.4-5.4l-2.6 2.6-2.4-.6-.6-2.4z',
  'call' => 'M4 4h4l2 5-2.5 1.5a11 11 0 0 0 6 6L15 14l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 2 6a2 2 0 0 1 2-2',
  'pm' => 'M12 9a3 3 0 1 0 0 6a3 3 0 1 0 0-6M12 2v3M12 19v3M2 12h3M19 12h3M5 5l2 2M17 17l2 2M5 19l2-2M17 7l2-2',
  'pma' => 'M5 3h14v12H5zM9 7h6M9 11h4M10 15l-1 6 3-2 3 2-1-6',
  'invoice' => 'M6 2h9l4 4v16H6zM14 2v5h5M9 12h7M9 16h7M9 8h3',
  'cn' => 'M3 6h18v12H3zM3 10h18M7 15h4',
  'back' => 'M20 12a8 8 0 1 1-2.3-5.7M20 4v4h-4M12 8v8',
  'rate' => 'M3 3h8l10 10-8 8L3 11zM7.5 7.5h.01',
  'fleet' => 'M4 20h12M6 20v-3h8v3M8 17l8-12M16 5l3 1',
  'client' => 'M12 12a4 4 0 1 0 0-8a4 4 0 1 0 0 8M4 21a8 8 0 0 1 16 0',
  'driver' => 'M12 3a9 9 0 1 0 0 18a9 9 0 1 0 0-18M12 10a2 2 0 1 0 0 4a2 2 0 1 0 0-4M3 12h7M14 12h7M12 14v7',
  'vehicle' => 'M2 6h12v10H2zM14 9h4l4 4v3h-8M5 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0M15 18a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
  'ship' => 'M3 15h18l-2 5H5zM6 15V9h12v6M10 9V5h4v4',
  'pass' => 'M3 5h18v14H3zM7 10a2 2 0 1 0 4 0a2 2 0 1 0-4 0M6 16a3 3 0 0 1 6 0M14 9h4M14 13h4',
  'chart' => 'M4 20V10M10 20V4M16 20v-7M22 20H2',
  'down' => 'M12 3v12M7 10l5 5 5-5M4 21h16',
  'more' => 'M4 4h6v6H4zM14 4h6v6h-6zM4 14h6v6H4zM14 14h6v6h-6z',
  'search' => 'M11 4a7 7 0 1 0 0 14a7 7 0 1 0 0-14M20 20l-4-4',
  'back_arrow' => 'M15 6l-6 6 6 6',
];
@endphp
<svg width="{{ $size }}" height="{{ $size }}" viewBox="0 0 24 24" fill="none" stroke="{{ $color }}" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="{{ $paths[$name] }}"/></svg>
