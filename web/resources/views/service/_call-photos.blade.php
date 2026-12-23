{{-- Before / after repair photos on a service call. $slot = before|after, $old = the single photo link kept from Glide. --}}
@php
  use App\Models\ServiceCall;
  $label = ServiceCall::PHOTO_SLOTS[$slot];
  $list = $call->photos->where('slot', $slot);
@endphp
<div class="call-photos" data-photo-box="{{ $slot }}" @if ($canEdit) data-url="{{ route('service.calls.photos.store', $call) }}" data-can-remove="{{ $call->closed ? 0 : 1 }}" @endif>
  <h2>{{ $label }}</h2>
  <div class="slot-grid" data-photos>
    @if ($old)
      <div class="slot"><a class="slot-img" href="{{ $old }}" target="_blank" rel="noopener"><img src="{{ $old }}" alt="{{ $label }} photo" loading="lazy"></a></div>
    @endif
    @foreach ($list as $ph)
      <div class="slot">
        <a class="slot-img" href="{{ $ph->url() }}" target="_blank" rel="noopener"><img src="{{ $ph->url() }}" alt="{{ $label }} photo" loading="lazy"></a>
        @if ($canEdit && ! $call->closed)<button type="button" class="btn ghost small photo-remove" data-url="{{ route('service.calls.photos.destroy', [$call, $ph]) }}">Remove</button>@endif
      </div>
    @endforeach
  </div>
  @if ($canEdit && $drive)
    <x-photo-buttons :multiple="true" />
    <p class="hint" data-photo-msg role="status"></p>
  @elseif ($canEdit)
    <p class="hint">Google Drive is not connected, so photos can't be saved yet. An admin can connect it under Settings &gt; Google Drive.</p>
  @elseif (! $old && $list->isEmpty())
    <p class="muted" style="margin:0">No photos.</p>
  @endif
</div>
