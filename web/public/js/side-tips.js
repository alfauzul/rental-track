/* Side menu tooltips (update-90): what each page is for, shown beside the item on mouse hover or keyboard focus.
   One box on the page itself, because the menu scrolls and would cut off a box inside it. Texts come from data-tip. */
(function () {
  var side = document.querySelector('.side');
  if (!side) return;
  var tip = document.createElement('div');
  tip.className = 'side-tip';
  tip.id = 'side-tip';
  tip.setAttribute('role', 'tooltip');
  tip.hidden = true;
  document.body.appendChild(tip);
  var current = null, timer = null;

  function hide() {
    clearTimeout(timer);
    if (current) current.removeAttribute('aria-describedby');
    current = null;
    tip.hidden = true;
  }
  function show(el) {
    tip.textContent = el.dataset.tip;
    tip.hidden = false;
    var r = el.getBoundingClientRect(), h = tip.offsetHeight;
    tip.style.left = (r.right + 8) + 'px';
    tip.style.top = Math.max(8, Math.min(window.innerHeight - h - 8, r.top + (r.height - h) / 2)) + 'px';
    el.setAttribute('aria-describedby', tip.id);
  }
  function start(el, wait) {
    if (el === current) return;
    hide();
    if (!el) return;
    current = el;
    timer = setTimeout(function () { show(el); }, wait);
  }

  side.addEventListener('pointerover', function (e) {
    if (e.pointerType === 'mouse') start(e.target.closest('[data-tip]'), 200);
  });
  side.addEventListener('pointerleave', hide);
  side.addEventListener('focusin', function (e) {
    var el = e.target.closest('[data-tip]');
    if (el && el.matches(':focus-visible')) start(el, 0);
  });
  side.addEventListener('focusout', hide);
  side.addEventListener('scroll', hide);
  side.addEventListener('click', hide);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') hide(); });
})();
