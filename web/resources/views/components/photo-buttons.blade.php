{{-- Two ways to add a photo: take one now, or pick from the phone / computer. Computers show only the second (see .photo-btns). --}}
@props(['multiple' => false, 'replace' => false])
<div class="photo-btns">
  <label class="btn ghost small file-btn cam-btn">
    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 8h3l2-3h6l2 3h3a1 1 0 0 1 1 1v10a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V9a1 1 0 0 1 1-1z"/><circle cx="12" cy="13.5" r="3.5"/></svg>
    <span data-replace="Retake">{{ $replace ? 'Retake' : 'Camera' }}</span><input type="file" accept="image/*" capture="environment">
  </label>
  <label class="btn ghost small file-btn">
    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 16V4m0 0L7 9m5-5 5 5M4 16v3a1 1 0 0 0 1 1h14a1 1 0 0 0 1-1v-3"/></svg>
    <span data-replace="Replace">{{ $replace ? 'Replace' : 'Upload' }}</span><input type="file" accept="image/*" @if ($multiple) multiple @endif>
  </label>
</div>
