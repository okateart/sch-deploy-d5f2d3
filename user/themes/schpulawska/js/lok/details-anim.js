/* Płynne rozwijanie i zwijanie wszystkich <details> na stronach lokalizacji (akordeony „Poznaj nas”, „Czytaj opis” w Zespole,
   FAQ i filtry w grupach, „Dodaj do kalendarza”). Animacja wysokości + pojawianie się treści, ok. 320 ms.
   Po animacji wysokość wraca do auto. Przy prefers-reduced-motion działa natychmiast, jak dotąd. */
(function () {
  'use strict';
  var DUR = 320;
  var EASE = 'cubic-bezier(.4, 0, .2, 1)';
  var rm = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };

  function body(d) {
    var w = d.querySelector(':scope > .sch-dx');
    if (w) return w;
    w = document.createElement('div');
    w.className = 'sch-dx';
    var kids = Array.prototype.filter.call(d.childNodes, function (n) { return !(n.nodeType === 1 && n.tagName === 'SUMMARY'); });
    if (!kids.length) return null;
    d.insertBefore(w, kids[0]);
    kids.forEach(function (n) { w.appendChild(n); });
    return w;
  }

  function clear(w) {
    w.style.height = '';
    w.style.overflow = '';
    w.style.opacity = '';
    w.style.transition = '';
  }

  function stop(d) {
    if (d._schAnim) { d._schAnim.cancel(); d._schAnim = null; }
  }

  function animate(d, open) {
    var w = body(d);
    if (!w || rm.matches || !w.animate) {
      d.open = open;
      if (w) clear(w);
      return;
    }
    stop(d);
    var startH, startO;
    if (d.open && w.style.height) { startH = w.getBoundingClientRect().height; startO = parseFloat(getComputedStyle(w).opacity) || 0; }
    else if (d.open) { startH = w.getBoundingClientRect().height; startO = 1; }
    else { startH = 0; startO = 0; }
    d.open = true; /* treść musi być wyrenderowana, żeby zmierzyć wysokość */
    w.style.transition = 'none';
    w.style.overflow = 'hidden';
    var endH = open ? w.scrollHeight : 0;
    if (!open) { w.style.height = startH + 'px'; }
    var anim = w.animate(
      [{ height: startH + 'px', opacity: startO }, { height: endH + 'px', opacity: open ? 1 : 0 }],
      { duration: DUR, easing: EASE }
    );
    d._schAnim = anim;
    d.classList.toggle('sch-dx-closing', !open);
    var done = function () {
      if (d._schAnim !== anim) return;
      d._schAnim = null;
      if (!open) d.open = false;
      clear(w);
      d.classList.remove('sch-dx-closing');
    };
    anim.onfinish = done;
    anim.oncancel = function () {};
  }

  document.addEventListener('click', function (e) {
    var s = e.target.closest && e.target.closest('summary');
    if (!s) return;
    var d = s.parentElement;
    if (!d || d.tagName !== 'DETAILS' || s !== d.querySelector(':scope > summary')) return;
    if (rm.matches) return; /* natywne zachowanie */
    e.preventDefault();
    var willOpen = d.classList.contains('sch-dx-closing') || !d.open;
    animate(d, willOpen);
  });

  /* elementy dodane później (np. „Dodaj do kalendarza” w kalendarzu) też dostają opakowanie */
  function wrapAll(root) {
    (root || document).querySelectorAll('details').forEach(body);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { wrapAll(); });
  else wrapAll();
  window.SCHDetailsAnim = { wrapAll: wrapAll };
})();
