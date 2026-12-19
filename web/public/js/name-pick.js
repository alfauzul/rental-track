/* Pick-from-list boxes (zul 19 Dec, update-57).
   Android Chrome's own suggestion list (<datalist>) sometimes shows the names but does not put the
   chosen one in the box. This replaces it, for every <input list="...">, with the app's own list:
   type to narrow it ("2cool", "2 cool" and "2COOL PROD" all match), tap a name to fill the box.
   Typing a name that is not on the list still works as before. */
(function () {
  var norm = function (s) { return String(s).toLowerCase().replace(/[^a-z0-9]/g, ''); };
  var MAX = 60;

  function enhance(input) {
    if (input.dataset.pickReady) return;
    var dl = document.getElementById(input.getAttribute('list'));
    if (!dl) return;
    input.dataset.pickReady = '1';
    var names = Array.prototype.map.call(dl.options, function (o) { return o.value; }).filter(Boolean);
    var keys = names.map(norm);
    input.removeAttribute('list');
    input.setAttribute('autocomplete', 'off');
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');

    var box = document.createElement('div');
    box.className = 'name-pick-list';
    box.setAttribute('role', 'listbox');
    box.hidden = true;
    var host = input.parentNode;
    if (getComputedStyle(host).position === 'static') host.style.position = 'relative';
    input.insertAdjacentElement('afterend', box);
    var active = -1;

    function place() {
      box.style.top = (input.offsetTop + input.offsetHeight + 4) + 'px';
      box.style.left = input.offsetLeft + 'px';
      box.style.width = input.offsetWidth + 'px';
    }

    function render() {
      var words = input.value.toLowerCase().split(/\s+/).map(norm).filter(Boolean);
      var whole = norm(input.value);
      var hits = [];
      for (var i = 0; i < names.length && hits.length < MAX; i++) {
        var k = keys[i];
        var ok = !words.length || k.indexOf(whole) !== -1 || words.every(function (w) { return k.indexOf(w) !== -1; });
        if (ok) hits.push(names[i]);
      }
      box.innerHTML = '';
      active = -1;
      if (!hits.length || (hits.length === 1 && hits[0] === input.value)) { close(); return; }
      hits.forEach(function (name) {
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'name-pick-item';
        b.setAttribute('role', 'option');
        b.textContent = name;
        // pointerdown, not click: picks before the box loses focus, and works with Android's keyboard open.
        b.addEventListener('pointerdown', function (e) { e.preventDefault(); choose(name); });
        b.addEventListener('click', function (e) { e.preventDefault(); choose(name); });
        box.appendChild(b);
      });
      place();
      box.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    }

    function close() { box.hidden = true; input.setAttribute('aria-expanded', 'false'); active = -1; }

    function choose(name) {
      input.value = name;
      close();
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function move(step) {
      var items = box.querySelectorAll('.name-pick-item');
      if (!items.length) return;
      if (active >= 0) items[active].classList.remove('on');
      active = (active + step + items.length) % items.length;
      items[active].classList.add('on');
      items[active].scrollIntoView({ block: 'nearest' });
    }

    input.addEventListener('focus', render);
    input.addEventListener('input', function (e) { if (e.isTrusted) render(); });
    input.addEventListener('blur', function () { setTimeout(close, 150); });
    input.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowDown') { e.preventDefault(); if (box.hidden) render(); else move(1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); move(-1); }
      else if (e.key === 'Escape') { close(); }
      else if (e.key === 'Enter' && !box.hidden && active >= 0) {
        e.preventDefault();
        choose(box.querySelectorAll('.name-pick-item')[active].textContent);
      }
    });
  }

  function init() { document.querySelectorAll('input[list]').forEach(enhance); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
