/* Notification settings page: turn phone/computer alerts on or off for this device (update-47). */
(function () {
  var box = document.querySelector('[data-push]');
  var master = document.querySelector('[data-notify-master]');
  var types = document.querySelector('[data-notify-types]');
  if (master && types) master.addEventListener('change', function () { types.classList.toggle('off', !master.checked); });
  if (!box) return;

  var status = box.querySelector('[data-push-status]');
  var btnOn = box.querySelector('[data-push-on]');
  var btnOff = box.querySelector('[data-push-off]');
  var btnTest = box.querySelector('[data-push-test]');
  var iosNote = box.querySelector('[data-push-ios]');
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content;
  var ua = navigator.userAgent;
  var isIOS = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
  var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;

  function say(t) { status.textContent = t; }
  function post(url, body) {
    return fetch(url, {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
      body: JSON.stringify(body || {})
    }).then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { if (!r.ok) throw new Error(j.message || ('Error ' + r.status)); return j; }); });
  }
  function keyBytes(s) {
    var pad = '='.repeat((4 - s.length % 4) % 4);
    var raw = atob((s + pad).replace(/-/g, '+').replace(/_/g, '/'));
    var out = new Uint8Array(raw.length);
    for (var i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i);
    return out;
  }
  function deviceName() {
    var os = /Android/.test(ua) ? 'Android' : isIOS ? (/iPad/.test(ua) ? 'iPad' : 'iPhone') : /Windows/.test(ua) ? 'Windows' : /Mac/.test(ua) ? 'Mac' : /Linux/.test(ua) ? 'Linux' : 'Device';
    var br = /Edg\//.test(ua) ? 'Edge' : /SamsungBrowser/.test(ua) ? 'Samsung Internet' : /Firefox\//.test(ua) ? 'Firefox' : /Chrome\//.test(ua) ? 'Chrome' : /Safari\//.test(ua) ? 'Safari' : '';
    return os + (standalone ? ' · installed app' : br ? ' · ' + br : '');
  }

  btnTest.addEventListener('click', function () {
    btnTest.disabled = true;
    post(box.dataset.test).then(function (j) { say(j.message || 'Test sent.'); })
      .catch(function (e) { say(e.message); })
      .then(function () { btnTest.disabled = false; });
  });

  if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
    if (isIOS && !standalone) { say('Alerts are off on this device.'); iosNote.hidden = false; }
    else say('This browser cannot show alerts. Your bell list still gets every notification.');
    return;
  }

  var regReady = navigator.serviceWorker.register(document.documentElement.dataset.sw, { scope: document.documentElement.dataset.scope })
    .then(function () { return navigator.serviceWorker.ready; });

  function refresh() {
    return regReady.then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
      btnOn.hidden = btnOff.hidden = true;
      if (Notification.permission === 'denied') {
        say('Alerts are blocked for this app. Allow notifications for this site in the browser or phone settings, then reload this page.');
      } else if (sub) {
        say('On: this device gets alerts.');
        btnOff.hidden = false;
        post(box.dataset.subscribe, Object.assign(sub.toJSON(), { device: deviceName() })).catch(function () {});
      } else {
        say('Off: this device does not get alerts yet.');
        btnOn.hidden = false;
      }
    });
  }

  btnOn.addEventListener('click', function () {
    btnOn.disabled = true;
    say('Asking this device for permission…');
    Notification.requestPermission().then(function (p) {
      if (p !== 'granted') throw new Error('Alerts were not allowed on this device.');
      return regReady;
    }).then(function (reg) {
      var opts = { userVisibleOnly: true, applicationServerKey: keyBytes(box.dataset.vapid) };
      return reg.pushManager.subscribe(opts).catch(function () {
        // An old subscription with another key: drop it and try once more.
        return reg.pushManager.getSubscription().then(function (old) { return old ? old.unsubscribe() : null; })
          .then(function () { return reg.pushManager.subscribe(opts); });
      });
    }).then(function (sub) {
      return post(box.dataset.subscribe, Object.assign(sub.toJSON(), { device: deviceName() }));
    }).then(function () { return refresh(); })
      .catch(function (e) { say(e.message || 'Could not turn on alerts.'); })
      .then(function () { btnOn.disabled = false; });
  });

  btnOff.addEventListener('click', function () {
    btnOff.disabled = true;
    regReady.then(function (reg) { return reg.pushManager.getSubscription(); }).then(function (sub) {
      if (!sub) return null;
      return post(box.dataset.unsubscribe, { endpoint: sub.endpoint }).then(function () { return sub.unsubscribe(); });
    }).then(function () { return refresh(); })
      .catch(function (e) { say(e.message); })
      .then(function () { btnOff.disabled = false; });
  });

  refresh().catch(function (e) { say(e.message); });
})();
