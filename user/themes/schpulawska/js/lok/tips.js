/* Dymki przy seriach i kazaniach: hover, fokus klawiatury, na telefonie pierwsze dotknięcie.
   aria-describedby, Esc, pozycja góra/dół w granicach ekranu, pointer-events: none (nie zasłania kliknięć). */
(function () {
  var TIP_ID = 'sch-tip';
  var hideT, cur = null, openedByTouch = false;
  function byId(id) { return document.getElementById(id); }
  function tipEl() {
    var el = byId(TIP_ID);
    if (el) return el;
    el = document.createElement('div');
    el.id = TIP_ID; el.className = 'tip'; el.setAttribute('role', 'tooltip');
    el.setAttribute('aria-hidden', 'true');
    document.body.appendChild(el);
    return el;
  }
  function lookup(key) {
    var p = String(key || '').split(':'), list = window.SCH_SERIES || [];
    if (p.length < 2) return null;
    var s = null, i;
    for (i = 0; i < list.length; i++) if (list[i].id === p[1]) { s = list[i]; break; }
    if (!s) return null;
    if (p[0] === 'series') {
      return { kind: s.kind === 'pojedyncze' ? 'Nauczanie bez serii' : 'Seria', title: s.title, meta: [s.count + ' ' + (s.count === 1 ? 'kazanie' : (s.count % 10 > 1 && s.count % 10 < 5 && (s.count % 100 < 12 || s.count % 100 > 14) ? 'kazania' : 'kazań')), (s.speakers || []).slice(0, 3).join(', ')].filter(Boolean).join(' · '), opis: s.opis, fragmenty: s.fragmenty || [], sample: !!(s.opisSample || s.fragmentySample) };
    }
    var e = null;
    for (i = 0; i < s.sermons.length; i++) if (String(s.sermons[i].n) === String(p[2])) { e = s.sermons[i]; break; }
    if (!e) return null;
    return { kind: 'Nauczanie', title: e.title, meta: [e.preacher, e.dateText, e.dur, e.passage].filter(Boolean).join(' · '), opis: e.opis, fragmenty: e.fragmenty || [], sample: !!(e.opisSample || e.fragmentySample) };
  }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function render(d) {
    var html = '<p class="tip-kicker">' + esc(d.kind) + '</p><p class="tip-title">' + esc(d.title) + '</p>';
    if (d.meta) html += '<p class="tip-meta">' + esc(d.meta) + '</p>';
    if (d.opis) html += '<p class="tip-desc">' + esc(d.opis) + '</p>';
    (d.fragmenty || []).slice(0, 2).forEach(function (f) { html += '<blockquote>' + esc(f) + '</blockquote>'; });
    if (d.sample) html += '<p class="tip-note">Opis lub cytat przykładowy</p>';
    return html;
  }
  function place(anchor) {
    var el = tipEl(), r = anchor.getBoundingClientRect(), vw = window.innerWidth, vh = window.innerHeight, gap = 12;
    var head = document.getElementById('top');
    var topSafe = ((head && head.getBoundingClientRect().bottom) || 0) + 8;
    el.style.left = '0px'; el.style.top = '0px';
    var tw = el.offsetWidth, th = el.offsetHeight;
    var left = r.left + r.width / 2 - tw / 2;
    left = Math.max(8, Math.min(left, vw - tw - 8));
    var spaceAbove = r.top - topSafe;
    var spaceBelow = vh - 8 - r.bottom;
    var top, pos;
    if (spaceAbove >= th + gap && spaceAbove >= spaceBelow) { top = r.top - th - gap; pos = 'top'; }
    else { top = r.bottom + gap; pos = 'bottom'; if (top + th > vh - 8) top = Math.max(topSafe, vh - th - 8); }
    el.style.left = Math.round(left) + 'px';
    el.style.top = Math.round(top) + 'px';
    el.setAttribute('data-place', pos);
    var arrow = r.left + r.width / 2 - left;
    arrow = Math.max(16, Math.min(arrow, tw - 16));
    el.style.setProperty('--arrow', Math.round(arrow) + 'px');
  }
  function hide() {
    clearTimeout(hideT);
    var el = tipEl();
    el.classList.remove('is-on');
    el.setAttribute('aria-hidden', 'true');
    if (cur) { cur.removeAttribute('aria-describedby'); cur = null; }
    openedByTouch = false;
  }
  function show(anchor) {
    var d = lookup(anchor.getAttribute('data-tip'));
    if (!d || (!d.opis && !(d.fragmenty && d.fragmenty.length))) return;
    clearTimeout(hideT);
    var el = tipEl();
    if (cur && cur !== anchor) cur.removeAttribute('aria-describedby');
    cur = anchor;
    el.innerHTML = render(d);
    anchor.setAttribute('aria-describedby', TIP_ID);
    el.setAttribute('aria-hidden', 'false');
    place(anchor);
    requestAnimationFrame(function () { el.classList.add('is-on'); });
  }
  function onEnter(e) {
    if (e.pointerType === 'touch') return; // telefon: obsługa w click
    var a = e.target.closest('[data-tip]');
    if (a) show(a);
  }
  function onLeave(e) {
    if (e.pointerType === 'touch') return;
    var a = e.target.closest('[data-tip]');
    if (!a) return;
    hideT = setTimeout(hide, 120);
  }
  document.addEventListener('pointerover', onEnter);
  document.addEventListener('pointerout', onLeave);
  document.addEventListener('focusin', function (e) {
    var a = e.target.closest('[data-tip]');
    if (a) show(a);
  });
  document.addEventListener('focusout', function (e) {
    hideT = setTimeout(function () {
      if (cur && !cur.contains(document.activeElement)) hide();
    }, 80);
  });
  document.addEventListener('click', function (e) {
    var a = e.target.closest('[data-tip]');
    var coarse = window.matchMedia && window.matchMedia('(hover: none), (pointer: coarse)').matches;
    var d = a && lookup(a.getAttribute('data-tip'));
    if (a && coarse && d && (d.opis || (d.fragmenty && d.fragmenty.length))) { // tylko gdy jest co pokazać
      if (cur !== a) { e.preventDefault(); e.stopPropagation(); show(a); openedByTouch = true; return; }
      // drugie dotknięcie tej samej karty: idź do linku (nie blokuj)
      hide();
      return;
    }
    if (!a) hide();
  }, true);
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && cur) { hide(); } });
  window.addEventListener('scroll', function () { if (cur) hide(); }, { passive: true, capture: true });
  window.addEventListener('resize', function () { if (cur) hide(); });
})();
