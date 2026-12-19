/* Rental Track service worker (update-47): makes the app installable, shows phone/computer alerts,
   and shows a short "no connection" page instead of the browser's error when offline.
   Pages are never cached, so everyone always sees live data. */
var VERSION = 'rt-47';

self.addEventListener('install', function () { self.skipWaiting(); });
self.addEventListener('activate', function (e) { e.waitUntil(self.clients.claim()); });

self.addEventListener('fetch', function (e) {
  if (e.request.mode !== 'navigate') return;
  e.respondWith(fetch(e.request).catch(function () {
    return new Response(
      '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">' +
      '<title>No connection · Rental Track</title><style>body{font-family:system-ui,sans-serif;background:#f3f6fb;color:#1b2333;display:grid;place-items:center;min-height:100vh;margin:0;text-align:center;padding:24px}' +
      'button{margin-top:16px;height:44px;padding:0 20px;border:0;border-radius:12px;background:#1f5bc8;color:#fff;font-size:15px;font-weight:600}</style></head>' +
      '<body><div><h1 style="font-size:20px">No internet connection</h1><p>Rental Track needs a connection to show live jobs.<br>Check your data or Wi-Fi and try again.</p>' +
      '<button onclick="location.reload()">Try again</button></div></body></html>',
      { headers: { 'Content-Type': 'text/html; charset=utf-8' } });
  }));
});

self.addEventListener('push', function (e) {
  var d = {};
  try { d = e.data ? e.data.json() : {}; } catch (err) { d = { body: e.data ? e.data.text() : '' }; }
  var jobs = [self.registration.showNotification(d.title || 'Rental Track', {
    body: d.body || '',
    icon: 'img/rt-192.png',
    badge: 'img/rt-badge.png',
    tag: d.tag || undefined,
    renotify: !!d.tag,
    data: { url: d.url || './' }
  })];
  if (d.badge && self.navigator && 'setAppBadge' in self.navigator) jobs.push(self.navigator.setAppBadge(d.badge).catch(function () {}));
  e.waitUntil(Promise.all(jobs));
});

self.addEventListener('notificationclick', function (e) {
  e.notification.close();
  var url = new URL((e.notification.data && e.notification.data.url) || './', self.registration.scope).href;
  e.waitUntil(self.clients.matchAll({ type: 'window', includeUncontrolled: true }).then(function (list) {
    for (var i = 0; i < list.length; i++) {
      var c = list[i];
      if (c.url.indexOf(self.registration.scope) === 0 && 'focus' in c) {
        return c.focus().then(function (w) { return w && 'navigate' in w ? w.navigate(url) : null; });
      }
    }
    return self.clients.openWindow(url);
  }));
});
