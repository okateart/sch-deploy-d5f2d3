/* Przesuwanie palcem: między aktualnościami (pętla), w powiększeniu zdjęcia i zamykanie okna wideo (w dół).
   Tylko wyraźny ruch w poziomie (lub w dół w lightboxie/wideo) – pionowe przewijanie strony zostaje. */
(function () {
  var LB = null, lbs = [], lbi = 0, reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function goUrl(url) {
    if (!url) return;
    if (window.SCHNav && typeof window.SCHNav.go === 'function') window.SCHNav.go(url);
    else location.href = url;
  }

  function bindPages(root) {
    if (!root || root.getAttribute('data-swipe-on')) return;
    root.setAttribute('data-swipe-on', '1');
    if (!root.hasAttribute('tabindex')) root.setAttribute('tabindex', '0');
    var sx = null, sy = 0;
    root.addEventListener('pointerdown', function (e) {
      if (e.pointerType === 'mouse' && e.button !== 0) return;
      if (e.target.closest('a, button, input, textarea, select, .car, .lb')) return;
      sx = e.clientX; sy = e.clientY;
    }, { passive: true });
    function end(e) {
      if (sx == null) return;
      var dx = e.clientX - sx, dy = e.clientY - sy; sx = null;
      if (Math.abs(dx) < 60 || Math.abs(dx) < Math.abs(dy) * 1.5) return;
      goUrl(dx < 0 ? root.getAttribute('data-next') : root.getAttribute('data-prev'));
    }
    root.addEventListener('pointerup', end, { passive: true });
    root.addEventListener('pointercancel', function () { sx = null; }, { passive: true });
    root.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') { e.preventDefault(); goUrl(root.getAttribute('data-prev')); }
      else if (e.key === 'ArrowRight') { e.preventDefault(); goUrl(root.getAttribute('data-next')); }
    });
  }

  function lbBuild() {
    if (LB) return LB;
    LB = document.createElement('div');
    LB.className = 'lb';
    LB.hidden = true;
    LB.setAttribute('role', 'dialog');
    LB.setAttribute('aria-modal', 'true');
    LB.setAttribute('aria-label', 'Zdjęcie');
    LB.innerHTML = '<button type="button" class="btn lb-x" aria-label="Zamknij zdjęcie">×</button>' +
      '<img alt="">' +
      '<div class="lb-nav"><button type="button" class="btn" data-lb="-1" aria-label="Poprzednie zdjęcie">‹</button>' +
      '<button type="button" class="btn" data-lb="1" aria-label="Następne zdjęcie">›</button></div>';
    document.body.appendChild(LB);
    LB.querySelector('.lb-x').addEventListener('click', closeLb);
    LB.addEventListener('click', function (e) { if (e.target === LB) closeLb(); });
    LB.querySelector('.lb-nav').addEventListener('click', function (e) {
      var b = e.target.closest('[data-lb]'); if (!b) return;
      showLb(lbi + parseInt(b.getAttribute('data-lb'), 10));
    });
    var sx = null, sy = 0;
    LB.addEventListener('pointerdown', function (e) {
      if (e.target.closest('button')) return;
      sx = e.clientX; sy = e.clientY;
    }, { passive: true });
    LB.addEventListener('pointerup', function (e) {
      if (sx == null) return;
      var dx = e.clientX - sx, dy = e.clientY - sy; sx = null;
      if (dy > 80 && dy > Math.abs(dx) * 1.5) { closeLb(); return; }
      if (Math.abs(dx) > 50 && Math.abs(dx) > Math.abs(dy) * 1.5) showLb(lbi + (dx < 0 ? 1 : -1));
    }, { passive: true });
    document.addEventListener('keydown', function (e) {
      if (LB.hidden) return;
      if (e.key === 'Escape') closeLb();
      else if (e.key === 'ArrowLeft') showLb(lbi - 1);
      else if (e.key === 'ArrowRight') showLb(lbi + 1);
    });
    return LB;
  }
  /* t551u: zdjęcie pastora w pasie z cytatem (strona „Odwiedź nas”) nie powiększa się po kliknięciu */
  function bezPowiekszenia(img) { return !!img.closest('.on-pastor'); }

  function imgs() {
    var main = document.getElementById('tresc') || document;
    return [].filter.call(main.querySelectorAll('.prose img, .page-hero-img, .news-im img, .gcard img'), function (img) {
      return img.getAttribute('src') && !img.closest('a.brand, .logo, .schp') && !bezPowiekszenia(img);
    });
  }
  function showLb(i) {
    if (!lbs.length) return;
    lbi = (i + lbs.length) % lbs.length;
    var el = lbs[lbi];
    var box = lbBuild();
    var im = box.querySelector('img');
    im.src = el.currentSrc || el.src;
    im.alt = el.alt || '';
    box.hidden = false;
    box.querySelector('.lb-nav').hidden = lbs.length < 2;
  }
  function closeLb() { if (LB) LB.hidden = true; }
  function bindImgs(root) {
    (root || document).addEventListener('click', function (e) {
      var img = e.target.closest('.prose img, .page-hero-img, .news-im img, .gcard img');
      if (!img || img.closest('a:not(.news-hit)') || bezPowiekszenia(img)) return;
      if (img.closest('.car') && !img.closest('.news-im')) return;
      e.preventDefault();
      e.stopPropagation();
      lbs = imgs();
      var i = lbs.indexOf(img);
      if (i < 0) { lbs = [img]; i = 0; }
      showLb(i);
    });
  }

  function scan() {
    [].forEach.call(document.querySelectorAll('[data-swipe-pages]'), bindPages);
  }
  bindImgs(document);
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan);
  else scan();
  document.addEventListener('sch:navigate', function () { closeLb(); scan(); });
})();
