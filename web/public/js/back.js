// The back arrow goes to the page the person came from (update-125).
//
// Each browser tab keeps the pages it went through (the "trail") in sessionStorage. The arrow, and Cancel on a form,
// open the page before this one, with the same tab, filters, page number and scroll position. When there is none
// (opened from a phone alert, an email or a new tab) the link in the page is used, e.g. the list the record belongs to.
//
// - Tabs, filters and page numbers are the same page: they do not add to the trail.
// - A form that was saved leaves the trail, and so does a record that was deleted.
// - Home starts a new trail. Going back to the HR or Service dashboard drops the pages opened from it.
(function () {
  var root = document.documentElement, scope = new URL(root.dataset.scope || '/', location.href).pathname, user = root.dataset.uid || '';
  var KEY = 'rt-trail', NEXT = 'rt-next', MAX = 60;
  var HUBS = ['hr', 'service'];
  // Pages for entering something, by their address.
  var FORM = /(^|\/)(new|edit|done|transporter|swap)$/;

  var arrow = document.querySelector('a[aria-label="Back"]');
  var cancels = [].filter.call(document.querySelectorAll('.form-actions a.btn.ghost'), function (a) { return /^(Cancel|Back)$/.test(a.textContent.trim()); });

  function read(name, none) { try { return JSON.parse(sessionStorage.getItem(name)) || none; } catch (e) { return none; } }
  function write(name, value) { try { sessionStorage.setItem(name, JSON.stringify(value)); } catch (e) { /* private mode: the links in the page still work */ } }
  function rel(path) { return (path.indexOf(scope) === 0 ? path.slice(scope.length) : path).replace(/^\/+|\/+$/g, ''); }

  var here = rel(location.pathname);
  // Two pages can share an address: a day of the Timesheet and its list (the arrow points to the same address), and the
  // two steps of a new rental job (only the second has Cancel).
  var id = here + (arrow && arrow.pathname === location.pathname ? '#part' : cancels.length ? '#form' : '');

  function isForm(e) { return FORM.test(e.id.split('#')[0]); }
  function dropForms(list) { while (list.length && isForm(list[list.length - 1])) list.pop(); }
  function trail() { var t = read(KEY, {}); return t.user === user && Array.isArray(t.list) ? t.list : []; }

  function arrive(viaHistory) {
    var list = trail(), next = read(NEXT, null), at = -1, y = null, i;
    write(NEXT, null);
    var top = function () { return list[list.length - 1]; };

    if (viaHistory) {
      // The browser's or phone's own back button.
      for (i = list.length - 1; i >= 0 && at < 0; i--) if (list[i].id === id) at = i;
      if (at >= 0) list = list.slice(0, at + 1);
    } else if (next && next.how === 'back') {
      // This page takes the place of the one asked for, also when the server sent us somewhere else.
      if (list[next.to] && list[next.to].id === id) y = list[next.to].y;
      list = list.slice(0, Math.max(next.to, 0));
    } else if (next && next.how === 'tab') {
      list.pop();
    } else if (next && next.how === 'sent' && !(top() && top().id === id)) {
      if (next.gone !== null && here !== next.gone && here.indexOf(next.gone + '/') !== 0) {
        list = list.filter(function (e) { var p = e.id.split('#')[0]; return p !== next.gone && p.indexOf(next.gone + '/') !== 0; });
      }
      dropForms(list);
    }

    if (here === '') list = [];
    if (HUBS.indexOf(here) >= 0) for (i = 0; i < list.length; i++) if (list[i].id === id) { list = list.slice(0, i + 1); break; }
    if (top() && top().id === id) list.pop();
    list.push({ id: id, url: location.pathname + location.search, y: y || 0 });
    write(KEY, { user: user, list: list.slice(-MAX) });

    if (y) {
      var restore = function () { if (window.scrollY < 5) window.scrollTo(0, y); };
      restore();
      window.addEventListener('load', restore, { once: true });
    }
  }

  // Where "back" leads: the place in the trail, or -1 to use the link in the page. Cancel also leaves the steps before a form.
  function target(cancel) {
    var list = trail();
    if (!list.length || list[list.length - 1].id !== id) return { to: -1 };
    list.pop();
    if (cancel) dropForms(list);
    return { to: list.length - 1, url: list.length ? list[list.length - 1].url : null };
  }

  document.addEventListener('click', function (e) {
    write(NEXT, null);
    var a = e.target.closest && e.target.closest('a[href]');
    if (!a || e.button || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
    var cancel = cancels.indexOf(a) >= 0;
    if (a === arrow || cancel) {
      e.preventDefault();
      var t = target(cancel);
      write(NEXT, { how: 'back', to: t.to });
      // Replace, so the phone's own back button does not return to the page just left.
      location.replace(t.url || a.href);
    } else if (a.closest('.seg-tabs')) {
      write(NEXT, { how: 'tab' });
    }
  }, true);

  document.addEventListener('submit', function (e) {
    var f = e.target, method = f.querySelector('input[name="_method"]');
    if (e.defaultPrevented || (f.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
    var gone = method && method.value.toUpperCase() === 'DELETE' ? rel(new URL(f.getAttribute('action') || location.href, location.href).pathname) : null;
    write(NEXT, { how: 'sent', gone: gone });
  });

  window.addEventListener('pagehide', function () {
    var list = trail(), last = list[list.length - 1];
    if (!last || last.id !== id) return;
    last.y = Math.round(window.scrollY);
    last.url = location.pathname + location.search; // a live filter may have changed it
    write(KEY, { user: user, list: list });
  });
  // Shown again from the browser's memory, without loading.
  window.addEventListener('pageshow', function (e) { if (e.persisted) arrive(true); });

  var nav = performance.getEntriesByType && performance.getEntriesByType('navigation')[0];
  arrive(!!nav && nav.type === 'back_forward');
})();
