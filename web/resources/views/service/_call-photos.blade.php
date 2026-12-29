{{-- Before / after repair photos on a service call. $slot = before|after, $old = ServiceCall::glidePhoto(), the single photo or video kept from Glide. --}}
@php
  use App\Models\ServiceCall;
  $label = ServiceCall::PHOTO_SLOTS[$slot];
  $canAdd = in_array($slot, $photoSlots, true); // Service Edit, or the person who just logged the call
  $list = $call->photos->where('slot', $slot);
@endphp
<div class="call-photos" data-photo-box="{{ $slot }}" @if ($canAdd) data-url="{{ route('service.calls.photos.store', $call) }}" data-can-remove="{{ $call->closed ? 0 : 1 }}" @endif>
  <h2>{{ $label }}</h2>
  <div class="slot-grid" data-photos>
    @if ($old)
      <div class="slot">
        @if ($old['video'])<video class="slot-img" src="{{ $old['url'] }}" controls playsinline preload="metadata" style="display:block;width:100%" aria-label="{{ $label }} video"></video>
        @else<a class="slot-img" href="{{ $old['url'] }}" target="_blank" rel="noopener"><img src="{{ $old['url'] }}" alt="{{ $label }} photo" loading="lazy"></a>@endif
      </div>
    @endif
    @foreach ($list as $ph)
      <div class="slot">
        <a class="slot-img" href="{{ $ph->url() }}" target="_blank" rel="noopener"><img src="{{ $ph->url() }}" alt="{{ $label }} photo" loading="lazy"></a>
        @if ($canAdd && ! $call->closed)<button type="button" class="btn ghost small photo-remove" data-url="{{ route('service.calls.photos.destroy', [$call, $ph]) }}">Remove</button>@endif
      </div>
    @endforeach
  </div>
  @if ($canAdd && $drive)
    <x-photo-buttons :multiple="true" />
    <p class="hint" data-photo-msg role="status"></p>
  @elseif ($canAdd)
    <p class="hint">Google Drive is not connected, so photos can't be saved yet. An admin can connect it under Settings &gt; Google Drive.</p>
  @elseif (! $old && $list->isEmpty())
    <p class="muted" style="margin:0">No photos.</p>
  @endif
</div>
