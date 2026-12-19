/* Type to filter long machine lists (zul 19 Dec, update-49).
   Adds a search box above every machine dropdown (select[name=machine_id] or select[data-search]).
   Typing narrows the dropdown to matching machines; one match is picked straight away.
   "sl0412", "SL-0412" and "sl 0412" all find SL-0412; several words must all match (e.g. "gs 1930"). */
(function () {
  var norm = function (s) { return String(s).toLowerCase().replace(/[^a-z0-9]/g, ''); };

  function enhance(sel) {
    if (sel.dataset.searchReady) return;
    sel.dataset.searchReady = '1';
    var all = Array.prototype.slice.call(sel.options);
    var blank = all.filter(function (o) { return o.value === ''; })[0] || null;
    var blankText = blank ? blank.text : '';
    var items = all.filter(function (o) { return o.value !== ''; });
    if (items.length < 8) return; // short lists are fine as they are

    var input = document.createElement('input');
    input.type = 'search';
    input.className = 'select-search';
    input.autocomplete = 'off';
    input.placeholder = sel.dataset.search || 'Type machine ID or model to search';
    input.setAttribute('aria-label', 'Search machines');
    input.disabled = sel.disabled;
    var note = document.createElement('small');
    note.className = 'hint select-search-note';
    note.hidden = true;
    sel.parentNode.insertBefore(input, sel);
    sel.parentNode.insertBefore(note, sel.nextSibling);

    // The report form switches the list off for a client's machine: the search box follows.
    new MutationObserver(function () { input.disabled = sel.disabled; }).observe(sel, { attributes: true, attributeFilter: ['disabled'] });

    function pick(value) {
      if (sel.value === value) return;
      sel.value = value;
      sel.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function filter() {
      var words = input.value.toLowerCase().split(/\s+/).map(norm).filter(Boolean);
      var current = sel.value;
      var matches = words.length ? items.filter(function (o) {
        var t = norm(o.text);
        return words.every(function (w) { return t.indexOf(w) !== -1; });
      }) : items;
      var list = (blank ? [blank] : []).concat(matches);
      while (sel.options.length) sel.remove(0);
      list.forEach(function (o) { sel.add(o); });
      if (blank) blank.text = words.length ? (matches.length ? matches.length + ' found: choose one' : 'No machine matches "' + input.value.trim() + '"') : blankText;
      note.hidden = !words.length;
      note.textContent = words.length ? matches.length + ' of ' + items.length + ' machines match.' : '';
      if (words.length && matches.length === 1) pick(matches[0].value);
      else if (matches.some(function (o) { return o.value === current; })) sel.value = current;
      else pick('');
    }

    input.addEventListener('input', filter);
    input.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      e.preventDefault(); // don't send the form
      var first = items.filter(function (o) { return o.parentNode === sel; })[0];
      if (first) pick(first.value);
      sel.focus();
    });
  }

  function run() { document.querySelectorAll('select[name="machine_id"], select[data-search]').forEach(enhance); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
})();
