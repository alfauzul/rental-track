'use strict';
/* Own profile (update-85): crops and uploads the photo, and asks for the password only when the email changes. */
(() => {
  const form = document.querySelector('[data-profile]'), $ = s => form.querySelector(s);
  const email = $('[name=email]'), check = $('[data-email-check]');
  const paint = () => { check.hidden = email.value.trim().toLowerCase() === email.dataset.now.toLowerCase(); };
  email.addEventListener('input', paint); paint();

  const box = $('[data-photo]'), file = $('input[type=file]'), msg = $('[data-photo-msg]');
  async function save(photo) {
    msg.textContent = 'Saving…';
    try {
      const r = await fetch(box.dataset.photo, { method: 'POST', credentials: 'same-origin', body: JSON.stringify({ photo }),
        headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content } });
      if (r.ok) return location.reload();
      msg.textContent = (await r.json().catch(() => ({}))).error || 'The photo could not be saved. Please try again.';
    } catch { msg.textContent = 'Could not reach the server. Check your connection and try again.'; }
  }
  $('[data-photo-pick]').addEventListener('click', () => { file.value = ''; file.click(); });
  $('[data-photo-remove]')?.addEventListener('click', () => { if (confirm('Remove your photo?')) save(''); });
  file.addEventListener('change', () => {
    const f = file.files[0];
    if (!f) return;
    const img = new Image(), url = URL.createObjectURL(f);
    img.onerror = () => { msg.textContent = 'That image could not be read. Try a JPG or PNG.'; };
    img.onload = () => {
      const s = Math.min(img.naturalWidth, img.naturalHeight), c = document.createElement('canvas');
      c.width = c.height = 320;
      c.getContext('2d').drawImage(img, (img.naturalWidth - s) / 2, (img.naturalHeight - s) / 2, s, s, 0, 0, 320, 320);
      URL.revokeObjectURL(url);
      save(c.toDataURL('image/jpeg', 0.85));
    };
    img.src = url;
  });
})();
