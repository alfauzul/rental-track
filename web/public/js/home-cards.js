'use strict';
/* Announcement cards (update-97): dots and full-size view on Home, and making pictures smaller before upload in Settings. */
(() => {
  const box = document.querySelector('[data-flash]');
  if (box) {
    const track = box.querySelector('[data-flash-track]'), dots = box.querySelector('[data-flash-dots]'), view = box.querySelector('[data-flash-view]');
    const cards = [...track.children];
    let stops = [];

    const paint = () => {
      let at = 0;
      stops.forEach((x, i) => { if (Math.abs(x - track.scrollLeft) < Math.abs(stops[at] - track.scrollLeft)) at = i; });
      [...dots.children].forEach((d, i) => { d.classList.toggle('on', i === at); d.toggleAttribute('aria-current', i === at); });
    };
    // One dot per place the row can stop at: on a wide screen several cards show at once, so there are fewer.
    const measure = () => {
      const end = track.scrollWidth - track.clientWidth;
      stops = [...new Set(cards.map((c) => Math.round(Math.min(c.offsetLeft - cards[0].offsetLeft, end))))].filter((x, i, a) => !i || x - a[i - 1] > 8);
      dots.replaceChildren(...stops.map((x, i) => {
        const b = document.createElement('button');
        b.type = 'button'; b.setAttribute('aria-label', `Card ${i + 1} of ${stops.length}`);
        b.addEventListener('click', () => track.scrollTo({ left: x, behavior: 'smooth' }));
        return b;
      }));
      dots.hidden = stops.length < 2;
      paint();
    };
    track.addEventListener('scroll', () => requestAnimationFrame(paint), { passive: true });
    new ResizeObserver(measure).observe(track);

    // Pictures open over the page: the installed app has no back button to return from a picture.
    track.addEventListener('click', (e) => {
      const a = e.target.closest('[data-flash-open]');
      if (!a || e.ctrlKey || e.metaKey || !view.showModal) return;
      e.preventDefault();
      view.querySelector('h2').textContent = a.dataset.flashOpen;
      Object.assign(view.querySelector(':scope > img'), { src: a.href, alt: a.dataset.flashOpen });
      view.showModal();
    });
    view.addEventListener('click', (e) => { if (e.target === view || e.target.closest('[data-flash-close]')) view.close(); });
  }

  const form = document.querySelector('[data-card-form]');
  if (form) {
    const file = form.querySelector('[type=file]'), msg = form.querySelector('[data-card-msg]'), send = form.querySelector('[type=submit]');
    const max = +form.dataset.maxMb, hint = msg.textContent;

    // At most 1800 px as JPEG; the file as it is when the browser cannot read it (the server then says what is wrong).
    const shrink = (f) => new Promise((done) => {
      const img = new Image(), url = URL.createObjectURL(f);
      img.onerror = () => { URL.revokeObjectURL(url); done(f); };
      img.onload = () => {
        const k = Math.min(1, 1800 / Math.max(img.naturalWidth, img.naturalHeight)), c = document.createElement('canvas');
        c.width = Math.round(img.naturalWidth * k); c.height = Math.round(img.naturalHeight * k);
        const g = c.getContext('2d');
        g.fillStyle = '#fff'; g.fillRect(0, 0, c.width, c.height); g.drawImage(img, 0, 0, c.width, c.height);
        URL.revokeObjectURL(url);
        c.toBlob((b) => done(b && b.size < f.size ? new File([b], 'card.jpg', { type: 'image/jpeg' }) : f), 'image/jpeg', 0.85);
      };
      img.src = url;
    });

    file.addEventListener('change', async () => {
      let f = file.files[0];
      msg.classList.remove('bad'); msg.textContent = hint;
      if (!f) return;
      if (f.type.startsWith('image/')) {
        send.disabled = true;
        const small = await shrink(f);
        if (small !== f) { const d = new DataTransfer(); d.items.add(small); file.files = d.files; f = small; }
        send.disabled = false;
      }
      if (f.size > max * 1048576) {
        file.value = '';
        msg.classList.add('bad'); msg.textContent = `That file is too big (${max} MB at most).`;
      }
    });
    form.addEventListener('submit', () => { send.disabled = true; send.textContent = 'Uploading…'; });
    window.addEventListener('pageshow', () => { send.disabled = false; send.textContent = 'Add card'; });
  }
})();
