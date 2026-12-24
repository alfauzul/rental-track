/* Settings > Google Drive (update-93): keeps asking the server to move the next Glide files while the page is open.
   Three requests run side by side; each moves files for about 20 seconds. */
(function () {
  var box = document.querySelector('[data-glide-move]');
  var btn = box && box.querySelector('[data-start]');
  if (!btn) return;
  var bar = box.querySelector('[data-bar]'), count = box.querySelector('[data-count]'), msg = box.querySelector('[data-msg]');
  var token = document.querySelector('meta[name=csrf-token]').content;
  var running = false, active = 0, lock = null, lastWaiting = null, moved = bar.value;

  function say(text, bad) { msg.hidden = false; msg.textContent = text; msg.classList.toggle('error', !!bad); }
  function show(s) {
    if (s.moved < moved) return; // an answer that was overtaken by a newer one
    moved = s.moved; lastWaiting = s.waiting;
    bar.max = s.total; bar.value = s.moved;
    count.textContent = s.moved.toLocaleString() + ' of ' + s.total.toLocaleString() + ' files moved (' + s.mb.toLocaleString() + ' MB)' + (s.failed ? ', ' + s.failed + ' with a problem' : '');
  }
  function wait(ms) { return new Promise(function (ok) { setTimeout(ok, ms); }); }

  async function worker() {
    var misses = 0;
    active++;
    while (running) {
      var started = Date.now();
      try {
        var res = await fetch(box.dataset.url, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, Accept: 'application/json' } });
        if (res.status === 401 || res.status === 419) { stop('You are signed out. Reload the page, sign in and press Continue.', true); break; }
        var s = await res.json().catch(function () { return {}; });
        if (s.total) show(s);
        if (s.message && res.status === 502 && s.total) { stop(s.message, true); break; }
        if (!res.ok) throw new Error('HTTP ' + res.status);
        misses = 0;
        if (!s.waiting) { running = false; break; }
        if (Date.now() - started < 3000) await wait(5000); // the files left are with another request, or waiting to be tried again
      } catch (e) {
        if (++misses >= 10) { stop('The connection keeps failing. Check the internet and press Continue.', true); break; }
        await wait(3000 * misses);
      }
    }
    active--;
    if (!active) finished();
  }

  function finished() {
    if (lock) { lock.release().catch(function () {}); lock = null; }
    window.onbeforeunload = null;
    if (lastWaiting === 0) { location.href = location.pathname; return; } // shows the end result, and any files with a problem
    btn.disabled = false; btn.textContent = 'Continue';
    if (!msg.classList.contains('error')) say('Stopped. Press Continue to go on.');
  }
  function stop(text, bad) { running = false; btn.disabled = active > 0; if (text) say(text, bad); }

  function start() {
    running = true;
    btn.textContent = 'Stop';
    say('Moving files. Keep this page open; it goes on by itself.');
    window.onbeforeunload = function (e) { e.preventDefault(); };
    // Keeps the screen on where the browser can, so a sleeping computer does not pause the move.
    if (navigator.wakeLock) navigator.wakeLock.request('screen').then(function (l) { lock = l; }, function () {});
    for (var i = 0; i < 3; i++) worker();
  }

  btn.addEventListener('click', function () {
    if (running) stop('Stopping after the current files…'); else start();
  });
  if ('go' in box.dataset) start();
})();
