@props(['phone' => null, 'email' => null, 'address' => null])
@php
  // Malaysian numbers: 012-345 6789 -> 60123456789 for WhatsApp.
  $digits = preg_replace('/\D/', '', (string) $phone);
  $wa = $digits === '' ? null : (str_starts_with($digits, '60') ? $digits : (str_starts_with($digits, '0') ? '6'.$digits : $digits));
@endphp
@if ($phone || $email || $address)
  <div class="contact-links">
    @if ($phone)
      <a class="btn ghost small" href="tel:{{ preg_replace('/[^0-9+]/', '', $phone) }}"><x-icon name="call" :size="16" color="currentColor" />Call</a>
      <a class="btn ghost small" href="https://wa.me/{{ $wa }}" target="_blank" rel="noopener"><x-icon name="chat" :size="16" color="currentColor" />WhatsApp</a>
    @endif
    @if ($email)<a class="btn ghost small" href="mailto:{{ $email }}"><x-icon name="mail" :size="16" color="currentColor" />Email</a>@endif
    @if ($address)<a class="btn ghost small" href="https://www.google.com/maps/search/?api=1&query={{ urlencode($address) }}" target="_blank" rel="noopener"><x-icon name="pin" :size="16" color="currentColor" />Map</a>@endif
  </div>
@endif
