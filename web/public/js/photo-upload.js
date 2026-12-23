/* Service photos (update-65): shrinks a picture on the phone (max 1600 px JPEG) and sends it to Drive through the app.
   Used by the PM / RI / PDI report form and the before / after photos on a service call. */
window.RTPhotos = (() => {
  let pending = 0;
  // Leaving the page now would lose the photo being sent.
  window.addEventListener('beforeunload', (e) => { if (pending) { e.preventDefault(); e.returnValue = ''; } });

  const token = () => document.querySelector('meta[name=csrf-token]').content;

  const shrink = (file) => new Promise((resolve) => {
    const img = new Image(), src = URL.createObjectURL(file);
    img.onload = () => {
      const k = Math.min(1, 1600 / Math.max(img.width, img.height));
      const c = document.createElement('canvas');
      c.width = Math.round(img.width * k); c.height = Math.round(img.height * k);
      c.getContext('2d').drawImage(img, 0, 0, c.width, c.height);
      URL.revokeObjectURL(src);
      c.toBlob((b) => resolve(b || file), 'image/jpeg', 0.8);
    };
    img.onerror = () => { URL.revokeObjectURL(src); resolve(file); };
    img.src = src;
  });

  // Sends one photo. Resolves to the saved photo { id, url, delete }, or { error: 'why' }.
  const send = async (url, file, fields = {}) => {
    pending++;
    try {
      const fd = new FormData();
      fd.append('photo', await shrink(file), 'photo.jpg');
      Object.entries(fields).forEach(([k, v]) => fd.append(k, v));
      const res = await fetch(url, { method: 'POST', body: fd, headers: { 'X-CSRF-TOKEN': token(), Accept: 'application/json' } });
      const data = await res.json().catch(() => ({}));
      return res.ok && data.url ? data : { error: data.message || 'The photo did not upload. Try again.' };
    } catch (e) {
      return { error: 'No connection. The photo was not saved, try again.' };
    } finally {
      pending--;
    }
  };

  // Sends several photos one after another, with progress in msg. Resolves to the number that failed.
  const each = async (files, msg, sendOne, onSaved) => {
    let failed = 0, why = '';
    for (const [i, f] of files.entries()) {
      msg.textContent = files.length > 1 ? `Uploading photo ${i + 1} of ${files.length}…` : 'Uploading photo…';
      const data = await sendOne(f);
      if (data.error) { failed++; why = data.error; } else onSaved(data);
    }
    const ok = files.length - failed;
    msg.classList.toggle('bad', failed > 0);
    msg.textContent = failed ? (ok ? `${ok} saved, ${failed} not saved. ` : '') + why : ok > 1 ? ok + ' photos saved.' : 'Photo saved.';
    return failed;
  };

  const remove = async (url) => {
    try {
      return (await fetch(url, { method: 'DELETE', headers: { 'X-CSRF-TOKEN': token(), Accept: 'application/json' } })).ok;
    } catch (e) {
      return false;
    }
  };

  // Before / after boxes on a service call.
  document.querySelectorAll('[data-photo-box][data-url]').forEach((box) => {
    const list = box.querySelector('[data-photos]'), msg = box.querySelector('[data-photo-msg]');
    box.querySelectorAll('input[type=file]').forEach((inp) => inp.addEventListener('change', async () => {
      const files = [...inp.files];
      if (!files.length) return;
      box.classList.add('busy');
      await each(files, msg, (f) => send(box.dataset.url, f, { slot: box.dataset.photoBox }), (data) => {
        const slot = document.createElement('div'); slot.className = 'slot';
        const a = document.createElement('a'); a.className = 'slot-img'; a.href = data.url; a.target = '_blank'; a.rel = 'noopener';
        const im = new Image(); im.src = data.url; im.alt = box.querySelector('h2').textContent + ' photo'; a.append(im); slot.append(a);
        if (box.dataset.canRemove === '1') {
          const b = document.createElement('button'); b.type = 'button'; b.className = 'btn ghost small photo-remove'; b.dataset.url = data.delete; b.textContent = 'Remove';
          slot.append(b);
        }
        list.append(slot);
      });
      box.classList.remove('busy'); inp.value = '';
    }));
    box.addEventListener('click', async (e) => {
      const b = e.target.closest('.photo-remove');
      if (!b || !confirm('Remove this photo?')) return;
      b.disabled = true;
      if (await remove(b.dataset.url)) { b.closest('.slot').remove(); if (msg) msg.textContent = 'Photo removed.'; } else { b.disabled = false; if (msg) msg.textContent = 'Could not remove the photo.'; }
    });
  });

  return { send, each };
})();
