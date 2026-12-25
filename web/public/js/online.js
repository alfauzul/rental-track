/* Who is online (update-102). Once a minute, while the page is on screen: tells the server whether the page was used
   since the last time, and refreshes the number online and My Team. A page left open and untouched does not keep anyone online. */
(function () {
  var box = document.querySelector('[data-online-url]');
  if (!box) return;
  var used = false, last = Date.now(), busy = false;
  ['pointerdown', 'pointermove', 'keydown', 'scroll', 'touchstart'].forEach(function (t) {
    document.addEventListener(t, function () { used = true; }, { passive: true, capture: true });
  });
  function check() {
    if (document.hidden || busy || Date.now() - last < 55000) return;
    var active = used;
    last = Date.now(); busy = true; used = false;
    fetch(box.dataset.onlineUrl, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content },
      body: JSON.stringify({ active: active })
    }).then(function (r) { return r.ok ? r.json() : Promise.reject(); }).then(function (d) {
      document.querySelectorAll('[data-online-count]').forEach(function (el) { el.textContent = d.count; el.hidden = !d.count && el.classList.contains('online-count'); });
      document.querySelectorAll('[data-member]').forEach(function (el) { el.classList.toggle('is-online', d.ids.indexOf(+el.dataset.member) !== -1); });
    }).catch(function () { used = used || active; }).finally(function () { busy = false; });
  }
  setInterval(check, 60000);
  document.addEventListener('visibilitychange', check);
})();
