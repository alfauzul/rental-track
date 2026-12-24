/* Side menu editor (update-91): tick to show, drag or arrows to move. The rows on the page are the state;
   on submit they become order[] and hidden[]. An item moves only within its own list. */
(function () {
  document.querySelectorAll('[data-menu-editor]').forEach(function (form) {
    var dragged = null;

    function refresh() {
      form.querySelectorAll('li').forEach(function (li) {
        var row = li.querySelector('.me-row');
        row.querySelector('[data-me="up"]').disabled = !li.previousElementSibling;
        row.querySelector('[data-me="down"]').disabled = !li.nextElementSibling;
        li.classList.toggle('off', !row.querySelector('input').checked);
      });
    }

    form.addEventListener('change', refresh);
    form.addEventListener('click', function (e) {
      var b = e.target.closest('[data-me]');
      if (!b) return;
      var li = b.closest('li'), what = b.dataset.me;
      if (what === 'open') {
        var sub = li.querySelector('.me-sub');
        sub.hidden = !sub.hidden;
        b.setAttribute('aria-expanded', String(!sub.hidden));
        return;
      }
      if (what === 'up' && li.previousElementSibling) li.previousElementSibling.before(li);
      if (what === 'down' && li.nextElementSibling) li.nextElementSibling.after(li);
      refresh();
      // At the end of the list this arrow is off, so keep the keyboard on the other one.
      (b.disabled ? li.querySelector('[data-me="' + (what === 'up' ? 'down' : 'up') + '"]') : b).focus();
    });

    form.querySelectorAll('li').forEach(function (li) { li.draggable = true; });
    form.addEventListener('dragstart', function (e) {
      dragged = e.target.closest && e.target.closest('li');
      if (!dragged) return;
      e.dataTransfer.effectAllowed = 'move';
      e.dataTransfer.setData('text/plain', dragged.dataset.key);
      dragged.classList.add('dragging');
    });
    form.addEventListener('dragover', function (e) {
      if (!dragged) return;
      var over = e.target.closest('li');
      while (over && over.parentNode !== dragged.parentNode) over = over.parentNode.closest('li');
      if (!over) return;
      e.preventDefault();
      if (over === dragged) return;
      var r = over.getBoundingClientRect();
      if (e.clientY < r.top + r.height / 2) { if (over.previousElementSibling !== dragged) over.before(dragged); }
      else if (over.nextElementSibling !== dragged) over.after(dragged);
    });
    form.addEventListener('drop', function (e) { if (dragged) e.preventDefault(); });
    form.addEventListener('dragend', function () {
      if (dragged) dragged.classList.remove('dragging');
      dragged = null;
      refresh();
    });

    form.addEventListener('submit', function (e) {
      var ask = e.submitter && e.submitter.dataset.ask;
      if (ask && !window.confirm(ask)) { e.preventDefault(); return; }
      var box = form.querySelector('[data-me-inputs]');
      box.replaceChildren();
      function add(name, value) {
        var i = document.createElement('input');
        i.type = 'hidden'; i.name = name; i.value = value;
        box.append(i);
      }
      form.querySelectorAll('li').forEach(function (li) {
        add('order[]', li.dataset.key);
        if (!li.querySelector('.me-row input').checked) add('hidden[]', li.dataset.key);
      });
    });
    refresh();
  });
})();
