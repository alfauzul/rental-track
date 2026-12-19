@props(['name', 'value' => null, 'label' => 'Signature'])
{{-- Draw with finger / mouse. Hidden input: '' = keep the saved one, 'clear' = remove, data:image/png = new. --}}
<div class="sig-pad" data-sig>
  <span class="sig-label">{{ $label }}</span>
  <div class="sig-box">
    @if ($value)<img src="{{ $value }}" alt="{{ $label }}" class="sig-saved">@endif
    <canvas width="600" height="200" @if ($value) hidden @endif aria-label="{{ $label }} area"></canvas>
  </div>
  <input type="hidden" name="{{ $name }}" value="">
  <div class="sig-actions">
    @if ($value)<button type="button" class="btn ghost small sig-redo">Sign again</button>@endif
    <button type="button" class="btn ghost small sig-clear" @if ($value) hidden @endif>Clear</button>
  </div>
</div>
@once
  <script>
    document.addEventListener('DOMContentLoaded', () => document.querySelectorAll('[data-sig]').forEach((pad) => {
      const cv = pad.querySelector('canvas'), ctx = cv.getContext('2d'), input = pad.querySelector('input');
      const saved = pad.querySelector('.sig-saved'), redo = pad.querySelector('.sig-redo'), clear = pad.querySelector('.sig-clear');
      ctx.lineWidth = 3; ctx.lineCap = 'round'; ctx.lineJoin = 'round'; ctx.strokeStyle = '#111';
      let drawing = false, drawn = false;
      const at = (e) => { const r = cv.getBoundingClientRect(); return [(e.clientX - r.left) * cv.width / r.width, (e.clientY - r.top) * cv.height / r.height]; };
      cv.addEventListener('pointerdown', (e) => { drawing = true; cv.setPointerCapture(e.pointerId); const [x, y] = at(e); ctx.beginPath(); ctx.moveTo(x, y); e.preventDefault(); });
      cv.addEventListener('pointermove', (e) => { if (!drawing) return; const [x, y] = at(e); ctx.lineTo(x, y); ctx.stroke(); drawn = true; });
      const end = () => { if (!drawing) return; drawing = false; if (drawn) { input.value = cv.toDataURL('image/png'); input.dispatchEvent(new Event('input', { bubbles: true })); } };
      cv.addEventListener('pointerup', end); cv.addEventListener('pointercancel', end);
      clear.addEventListener('click', () => { ctx.clearRect(0, 0, cv.width, cv.height); drawn = false; input.value = saved ? 'clear' : ''; });
      redo?.addEventListener('click', () => { saved.hidden = true; cv.hidden = false; redo.hidden = true; clear.hidden = false; input.value = 'clear'; });
    }));
  </script>
@endonce
