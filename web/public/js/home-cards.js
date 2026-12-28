'use strict';
/* Announcement cards (update-97): dots and the opened card or its file (update-123) on Home, and making pictures smaller before upload in Settings. */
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

    // Cards open over the page: the installed app has no back button to return from a picture or file.
    const body = view.querySelector('[data-flash-body]'), save = view.querySelector('[data-flash-download]'), name = view.querySelector('[data-flash-name]');
    let opened = 0, pdf = null, watch = null;

    const clear = () => {
      opened++;
      watch?.disconnect(); pdf?.destroy();
      watch = pdf = null;
      body.replaceChildren();
    };
    const note = (text) => { const p = document.createElement('p'); p.textContent = text; return p; };
    const picture = (src, alt) => Object.assign(new Image(), { src, alt });

    // Phones do not show a PDF inside a page, so its pages are drawn here with PDF.js; each one when it comes near the screen.
    const showPdf = async (url, turn) => {
      body.replaceChildren(note('Opening the file…'));
      try {
        const lib = await import(`${box.dataset.pdfjs}/pdf.min.js?v=4.10.38`);
        lib.GlobalWorkerOptions.workerSrc = `${box.dataset.pdfjs}/pdf.worker.min.js?v=4.10.38`;
        const doc = await lib.getDocument({ url, disableRange: true, disableStream: true }).promise;
        if (turn !== opened) return doc.destroy();
        pdf = doc;
        const first = (await doc.getPage(1)).getViewport({ scale: 1 });
        if (turn !== opened) return;
        watch = new IntersectionObserver((seen) => seen.forEach(async ({ isIntersecting, target }) => {
          if (!isIntersecting) return;
          watch.unobserve(target);
          try {
            const page = await doc.getPage(+target.dataset.page), base = page.getViewport({ scale: 1 });
            target.style.aspectRatio = `${base.width} / ${base.height}`;
            const wide = Math.min(2000, Math.max(1200, target.clientWidth * (window.devicePixelRatio || 1))); // stays sharp when zoomed in
            const viewport = page.getViewport({ scale: wide / base.width }), c = document.createElement('canvas');
            c.width = Math.round(viewport.width); c.height = Math.round(viewport.height);
            await page.render({ canvasContext: c.getContext('2d'), viewport }).promise;
            target.replaceChildren(c);
          } catch (e) { if (turn === opened) target.replaceChildren(note('This page could not be shown. Download the file to read it.')); }
        }), { root: body, rootMargin: '600px 0px' });
        body.replaceChildren(...Array.from({ length: doc.numPages }, (_, i) => {
          const d = document.createElement('div');
          d.className = 'flash-page'; d.dataset.page = i + 1; d.style.aspectRatio = `${first.width} / ${first.height}`;
          d.setAttribute('role', 'img'); d.setAttribute('aria-label', `Page ${i + 1} of ${doc.numPages}`);
          watch.observe(d);
          return d;
        }));
      } catch (e) {
        if (turn === opened) body.replaceChildren(note('The file cannot be shown here. Press Download to read it.'));
      }
    };

    track.addEventListener('click', (e) => {
      const a = e.target.closest('[data-flash-open]');
      if (!a || e.ctrlKey || e.metaKey || !view.showModal) return;
      e.preventDefault();
      const { flashOpen: title, picture: face, url, kind } = a.dataset;
      view.querySelector('h2').textContent = title;
      name.textContent = url ? [a.dataset.name, a.dataset.size].filter(Boolean).join(' · ') : '';
      save.hidden = !url;
      if (url) { save.href = a.dataset.download; save.download = a.dataset.name; }
      view.classList.toggle('reads', kind === 'pdf');
      clear();
      if (kind === 'pdf') showPdf(url, opened);
      else if (kind === 'image') body.replaceChildren(picture(url, a.dataset.name));
      else body.replaceChildren(...(face ? [picture(face, title)] : []), ...(url ? [note('This type of file cannot be shown here. Press Download to open it.')] : []));
      view.showModal();
      body.scrollTop = 0;
    });
    view.addEventListener('click', (e) => { if (e.target === view || e.target.closest('[data-flash-close]')) view.close(); });
    // The browser reports a close a moment later: by then the next card can be open already, and must stay.
    view.addEventListener('close', () => { if (!view.open) clear(); });
  }

  const form = document.querySelector('[data-card-form]');
  if (form) {
    const file = form.querySelector('[name=file]'), msg = form.querySelector('[data-card-msg]'), send = form.querySelector('[type=submit]');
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
    const attach = form.querySelector('[name=attach]'), about = form.querySelector('[data-attach-msg]'), info = about.textContent, all = +form.dataset.maxPostMb;
    const tooBig = () => {
      const f = attach.files[0], mb = (x) => (x ? x.size / 1048576 : 0);
      const why = mb(f) > max ? `That file is too big (${max} MB at most).`
        : f && mb(f) + mb(file.files[0]) > all ? `The card and this file are too big together (${all} MB at most). Add the card first, then attach the file in the list below.` : '';
      about.classList.toggle('bad', !!why); about.textContent = why || info;
      if (why) attach.value = '';
      return !!why;
    };
    attach.addEventListener('change', tooBig);
    form.addEventListener('submit', (e) => { if (tooBig()) { e.preventDefault(); return; } send.disabled = true; send.textContent = 'Uploading…'; });
    window.addEventListener('pageshow', () => { send.disabled = false; send.textContent = 'Add card'; });
  }

  // "Attach file" and "Replace" on a card in the list: sent as soon as a file is chosen.
  document.querySelectorAll('[data-attach-form]').forEach((f) => {
    const input = f.querySelector('[type=file]'), max = +f.dataset.maxMb;
    input.addEventListener('change', () => {
      if (!input.files[0]) return;
      if (input.files[0].size > max * 1048576) { input.value = ''; alert(`That file is too big (${max} MB at most).`); return; }
      f.querySelector('.btn').firstChild.textContent = 'Uploading…';
      f.submit();
    });
  });
})();
