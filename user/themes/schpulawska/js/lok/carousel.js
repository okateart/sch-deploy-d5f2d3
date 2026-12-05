/* Karuzele na stronie głównej (aktualności, ostatnie kazania) – bez bibliotek.
   Pętla: oryginalne karty są powielane po obu stronach tyle razy, żeby kopie
   zawsze zakrywały co najmniej szerokość widoku plus jedną kartę (liczone
   z szerokości pojemnika i karty, ponownie przy zmianie rozmiaru okna).
   Po ostatniej karcie animacja jedzie na kopię pierwszej, potem pozycja jest
   po cichu przenoszona na oryginał (bez luki i bez widocznego skoku).
   Po zatrzymaniu karty dociągają się do krawędzi (lewa krawędź widoku nie
   tnie karty).
   Animacja: requestAnimationFrame, easeInOutCubic, ok. 700 ms; przy pętli
   scroll-snap jest wyłączony (dociągamy sami).
   Natywne przesuwanie (palec, trackpad, kółko) też zawija: pozycja w strefie
   kopii jest przenoszona o wielokrotność szerokości jednego zestawu.
   Auto: co data-interval sekund LICZONE OD KOŃCA animacji (domyślnie 3 s).
   Pauza: hover nad torem, przycisk Wstrzymaj, fokus klawiatury, dotyk, poza
   ekranem, karta w tle. Po „Odtwórz” rusza w ciągu 1 cyklu.
   Kliknięcia strzałek w trakcie animacji nie giną: dokładają się do celu.
   prefers-reduced-motion: skok bez animacji, interwał min. 8 s, Wstrzymaj zostaje. */
(function () {
  var mq = window.matchMedia ? matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  function reduce() { return !!mq.matches; }
  function ease(t) { return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; }

  function init(root) {
    var vp = root.querySelector('.car-viewport'), track = root.querySelector('.car-track'), ctl = root.querySelector('.car-ctl');
    var dotsBox = root.querySelector('.car-dots'), btnPause = root.querySelector('[data-car=pause]');
    var orig = [].slice.call(track.children).filter(function (s) { return !s.classList.contains('is-clone'); });
    var n = orig.length;
    if (!n) return;
    var wantAuto = root.getAttribute('data-auto') !== '0';
    var baseInterval = Math.max(2, Math.min(30, parseInt(root.getAttribute('data-interval'), 10) || 3)) * 1000;
    var userPaused = !wantAuto, hovering = false, focusIn = false, touching = false, inView = true;
    var all = orig.slice(), cloned = false, setW = 0, padL = 0, copies = 1, dots = [], anim = 0, timer = null, busy = false;
    var pending = 0, destLogical = null;

    function interval() { return reduce() ? Math.max(baseInterval, 8000) : baseInterval; }
    function duration() { return reduce() ? 0 : 700; }
    function snapDur() { return reduce() ? 0 : 280; }
    function snap(on) { vp.style.scrollSnapType = on ? '' : 'none'; }
    function jump(x) { snap(false); vp.scrollLeft = x; void vp.offsetWidth; }

    /* Wcięcie, do którego dociągamy lewą krawędź karty (padding / scroll-padding). */
    function viewPad() {
      var s = getComputedStyle(vp);
      var v = parseFloat(s.scrollPaddingInlineStart);
      if (!v) v = parseFloat(s.scrollPaddingLeft);
      if (!v) v = parseFloat(s.paddingLeft);
      return v || 0;
    }

    function mkClone(el) {
      var c = el.cloneNode(true);
      c.classList.add('is-clone');
      /* kopie nie przechodzą przez reveal (fx.js): bez tego zostają niewidoczne */
      [c].concat([].slice.call(c.querySelectorAll('.rv'))).forEach(function (x) { x.classList.remove('rv'); x.classList.add('in'); });
      c.setAttribute('aria-hidden', 'true');
      c.removeAttribute('id');
      [].forEach.call(c.querySelectorAll('[id]'), function (x) { x.removeAttribute('id'); });
      [].forEach.call(c.querySelectorAll('a, button, input, [tabindex]'), function (x) { x.setAttribute('tabindex', '-1'); });
      return c;
    }
    function removeClones() {
      [].slice.call(track.querySelectorAll('.is-clone')).forEach(function (c) { c.remove(); });
      all = orig.slice(); cloned = false; setW = 0; copies = 1;
    }
    function oneSetWidth() {
      if (!orig[0]) return 0;
      return orig[n - 1].offsetLeft + orig[n - 1].offsetWidth - orig[0].offsetLeft;
    }
    /* Ile pełnych zestawów po każdej stronie, by zakryć widok + jedną kartę. */
    function copiesNeeded() {
      var setPx = oneSetWidth();
      var cardW = orig[0] ? orig[0].offsetWidth : 0;
      var need = vp.clientWidth + cardW;
      if (setPx < 2) return 1;
      return Math.max(1, Math.ceil(need / setPx));
    }
    function addClones(minCopies) {
      copies = Math.max(minCopies || 1, copiesNeeded());
      var pre = [], post = [], first = orig[0], i, j;
      for (i = 0; i < copies; i++) {
        for (j = 0; j < n; j++) pre.push(mkClone(orig[j]));
      }
      for (i = 0; i < copies; i++) {
        for (j = 0; j < n; j++) post.push(mkClone(orig[j]));
      }
      pre.forEach(function (c) { track.insertBefore(c, first); });
      post.forEach(function (c) { track.appendChild(c); });
      all = pre.concat(orig, post);
      cloned = true;
      measure();
    }
    function copiesOf(logical) {
      var list = [], s;
      for (s = 0; s <= copies * 2; s++) {
        var el = all[s * n + logical];
        if (el) list.push(el);
      }
      return list;
    }
    function nearest() {
      var l = vp.scrollLeft, best = 0, bd = 1e9;
      all.forEach(function (s, i) {
        var d = Math.abs(targetLeft(s) - l);
        if (d < bd) { bd = d; best = i; }
      });
      return best;
    }
    function current() {
      var k = nearest();
      return cloned ? ((k % n) + n) % n : Math.min(k, n - 1);
    }
    function measure() {
      if (!cloned) { padL = orig[0] ? orig[0].offsetLeft : 0; setW = 0; return; }
      padL = all[0].offsetLeft;
      var mid = orig[0];
      var nextSet = all[(copies + 1) * n];
      setW = nextSet ? (nextSet.offsetLeft - mid.offsetLeft) : oneSetWidth();
    }
    var settling = false, scrollRaf = 0, scrollStopT = null;

    /* Przenosi scrollLeft z zestawu kopii na ten sam widok w zestawie oryginałów.
       Wolno wołać w trakcie gestu: skok o wielokrotność setW nie zmienia pikseli. */
    function midStart() {
      return targetLeft(orig[0]);
    }
    function normalize() {
      if (!cloned || busy || settling) return false;
      measure();
      if (setW < 2) return false;
      var l = vp.scrollLeft;
      var mid = midStart();
      var l2 = ((l - mid) % setW + setW) % setW + mid;
      if (Math.abs(l2 - l) < 1) return false;
      settling = true;
      jump(l2);
      settling = false;
      return true;
    }
    function marks() {
      var c = current();
      if (dots.pos) { dots.pos.textContent = (c + 1) + ' z ' + n; return; }
      dots.forEach(function (d, i) {
        if (i === c) d.setAttribute('aria-current', 'true');
        else d.removeAttribute('aria-current');
      });
    }
    function targetLeft(slide) {
      /* Mierzone z getBoundingClientRect, żeby lewa krawędź karty stanęła
         w miejscu paddingu (bez uciętej poprzedniej karty i bez podwójnego odjęcia). */
      var desired = vp.getBoundingClientRect().left + viewPad();
      return Math.max(0, vp.scrollLeft + slide.getBoundingClientRect().left - desired);
    }

    function animateTo(x, done, dur) {
      var from = vp.scrollLeft, d = dur == null ? duration() : dur;
      if (Math.abs(x - from) < 1 || d === 0) {
        jump(x); normalize(); marks(); if (done) done(); return;
      }
      busy = true; snap(false);
      var t0 = performance.now();
      anim++;
      var id = anim;
      function frame(now) {
        if (id !== anim) return;
        var p = Math.min(1, (now - t0) / d);
        vp.scrollLeft = from + (x - from) * ease(p);
        if (p < 1) requestAnimationFrame(frame);
        else {
          vp.scrollLeft = x;
          busy = false;
          normalize();
          marks();
          if (cloned) snap(false); else snap(true);
          if (done) done();
        }
      }
      requestAnimationFrame(frame);
    }
    function goTo(slide, done, dur) { measure(); animateTo(targetLeft(slide), done, dur); }
    function pickInDir(logical, dir) {
      var from = vp.scrollLeft, cands = cloned ? copiesOf(logical) : [all[logical]], best = null, bd = 1e9;
      cands.forEach(function (s) {
        if (!s) return;
        var d = targetLeft(s) - from;
        if (dir > 0 && d < -2) return;
        if (dir < 0 && d > 2) return;
        var ad = Math.abs(d);
        if (ad < bd) { bd = ad; best = s; }
      });
      if (best) return best;
      if (cloned) {
        var fallbacks = copiesOf(logical);
        return dir > 0 ? fallbacks[fallbacks.length - 1] : fallbacks[0];
      }
      return all[logical];
    }
    function cancelAnim() {
      if (!busy) return;
      anim++;
      busy = false;
    }
    function afterMove(done) {
      destLogical = null;
      if (pending) {
        var d = pending; pending = 0;
        moveBy(d, done);
      } else if (done) done();
    }
    function moveBy(delta, done) {
      if (!delta) { afterMove(done); return; }
      var dir = delta > 0 ? 1 : -1;
      var base = destLogical != null ? destLogical : current();
      var next = (base + delta) % n; if (next < 0) next += n;
      destLogical = next;
      cancelAnim();
      if (!cloned) {
        goTo(all[next], function () { afterMove(done); });
        return;
      }
      measure();
      normalize();
      goTo(pickInDir(next, dir), function () { afterMove(done); });
    }
    function step(dir, done) {
      pending += dir;
      var d = pending; pending = 0;
      moveBy(d, done);
    }
    function goIndex(i, done) {
      i = ((i % n) + n) % n;
      pending = 0;
      destLogical = i;
      cancelAnim();
      if (!cloned) { goTo(all[i], function () { destLogical = null; if (done) done(); }); return; }
      measure();
      var from = vp.scrollLeft, cands = copiesOf(i), best = cands[copies] || cands[0], bd = 1e9;
      cands.forEach(function (s) {
        if (!s) return;
        var d = Math.abs(targetLeft(s) - from);
        if (d < bd) { bd = d; best = s; }
      });
      /* przy skoku z ostatniej na pierwszą nie cofaj; z pierwszej na ostatnią nie jedź w przód przez cały zestaw */
      if (i === 0 && targetLeft(best) < from - 2) {
        cands.forEach(function (s) { if (targetLeft(s) >= from - 2) best = s; });
      }
      if (i === n - 1 && targetLeft(best) > from + 2) {
        cands.forEach(function (s) { if (targetLeft(s) <= from + 2) best = s; });
      }
      goTo(best, function () { destLogical = null; if (done) done(); });
    }

    /* Po gestu / zatrzymaniu: dociągnij do najbliższej krawędzi karty. */
    function settleAlign() {
      if (busy || touching || settling) return;
      normalize();
      if (!all.length) return;
      var i = nearest();
      var x = targetLeft(all[i]);
      if (Math.abs(vp.scrollLeft - x) > 2) animateTo(x, null, snapDur());
      else marks();
    }

    function buildDots() {
      dotsBox.innerHTML = ''; dots = [];
      if (n > 12) {
        var p = document.createElement('p');
        p.className = 'car-pos';
        p.setAttribute('aria-live', 'polite');
        dotsBox.appendChild(p);
        dots.pos = p;
        return;
      }
      for (var i = 0; i < n; i++) (function (i) {
        var b = document.createElement('button');
        b.type = 'button'; b.className = 'car-dot';
        b.setAttribute('aria-label', 'Pozycja ' + (i + 1) + ' z ' + n);
        b.addEventListener('click', function () { hold(); goIndex(i); });
        dotsBox.appendChild(b); dots.push(b);
      })(i);
    }

    function canPlay() {
      return wantAuto && !userPaused && !ctl.hidden && !hovering && !focusIn && !touching && inView && !document.hidden && !busy;
    }
    function clearTimer() { if (timer) { clearTimeout(timer); timer = null; } }
    function arm() {
      clearTimer();
      track.setAttribute('aria-live', canPlay() ? 'off' : 'polite');
      root.setAttribute('data-playing', canPlay() ? '1' : '0');
      if (!canPlay()) return;
      timer = setTimeout(function () {
        timer = null;
        if (!canPlay()) return;
        step(1, arm);
      }, interval());
    }
    function hold() { clearTimer(); arm(); }

    function layout() {
      var keep = 0;
      try { keep = current(); } catch (e) { keep = 0; }
      anim++; busy = false; clearTimer();
      root.classList.remove('car-loop');
      removeClones(); snap(false); vp.scrollLeft = 0;
      padL = orig[0].offsetLeft;
      var contentW = orig[n - 1].offsetLeft + orig[n - 1].offsetWidth - padL;
      var visW = vp.clientWidth - padL;
      var fits = n < 2 || contentW <= visW + 2;
      ctl.hidden = fits;
      root.classList.toggle('car-static', fits);
      if (!fits) {
        addClones(); measure();
        /* zabezpieczenie: za ostatnią kartą musi być zawsze co najmniej szerokość widoku treści */
        for (var guard = 0; guard < 6; guard++) {
          var lastOrig = orig[n - 1];
          var trailing = vp.scrollWidth - (targetLeft(lastOrig) + vp.clientWidth);
          var leading = targetLeft(orig[0]);
          if (trailing >= 0 && leading >= vp.clientWidth * 0.5) break;
          var more = copies + 1;
          removeClones(); addClones(more); measure();
        }
        var dest = orig[Math.min(keep, n - 1)] || orig[0];
        jump(targetLeft(dest));
        buildDots(); marks(); snap(false);
        root.classList.add('car-loop');
      } else { snap(true); root.classList.remove('car-loop'); }
      paintPause();
      arm();
    }

    function paintPause() {
      if (!btnPause) return;
      if (!wantAuto) { btnPause.hidden = true; return; }
      btnPause.hidden = false;
      if (!btnPause.querySelector('.lbl')) {
        var l = document.createElement('span'); l.className = 'lbl'; btnPause.appendChild(l);
      }
      btnPause.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
      btnPause.setAttribute('aria-label', userPaused ? 'Włącz automatyczne przesuwanie' : 'Wstrzymaj automatyczne przesuwanie');
      btnPause.firstElementChild.textContent = userPaused ? '▶' : '❚❚';
      btnPause.querySelector('.lbl').textContent = userPaused ? 'Odtwórz' : 'Wstrzymaj';
    }

    if (!root.hasAttribute('tabindex')) root.setAttribute('tabindex', '0');
    root.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') { e.preventDefault(); hold(); step(-1, arm); }
      else if (e.key === 'ArrowRight') { e.preventDefault(); hold(); step(1, arm); }
    });
    root.querySelector('[data-car=prev]').addEventListener('click', function () { hold(); step(-1, arm); });
    root.querySelector('[data-car=next]').addEventListener('click', function () { hold(); step(1, arm); });
    if (btnPause) btnPause.addEventListener('click', function () {
      userPaused = !userPaused; paintPause(); arm();
    });
    paintPause();
    if (mq.addEventListener) mq.addEventListener('change', function () { arm(); });

    function onScroll() {
      if (settling || busy) return;
      if (!scrollRaf) {
        scrollRaf = requestAnimationFrame(function () {
          scrollRaf = 0;
          normalize();
          marks();
        });
      }
      clearTimeout(scrollStopT);
      scrollStopT = setTimeout(function () {
        touching = false;
        settleAlign();
        arm();
      }, 220);
    }
    vp.addEventListener('scroll', onScroll, { passive: true });
    vp.addEventListener('scrollend', function () {
      touching = false;
      clearTimeout(scrollStopT);
      settleAlign();
      arm();
    });
    vp.addEventListener('mouseenter', function () { hovering = true; arm(); });
    vp.addEventListener('mouseleave', function () { hovering = false; arm(); });
    root.addEventListener('focusin', function (e) {
      if (e.target.closest('.car-ctl')) { focusIn = false; arm(); return; }
      var kb = true;
      try { kb = e.target.matches(':focus-visible'); } catch (x) {}
      focusIn = kb; arm();
    });
    root.addEventListener('focusout', function () {
      setTimeout(function () {
        var kb = false;
        try { kb = root.contains(document.activeElement) && document.activeElement.matches(':focus-visible'); } catch (x) {}
        focusIn = kb; arm();
      }, 0);
    });
    vp.addEventListener('touchstart', function () { touching = true; anim++; busy = false; clearTimer(); }, { passive: true });
    vp.addEventListener('pointerdown', function (e) {
      if (e.pointerType === 'touch' || e.pointerType === 'pen') { touching = true; anim++; busy = false; clearTimer(); }
    }, { passive: true });
    function endGesture() {
      setTimeout(function () { touching = false; settleAlign(); arm(); }, 320);
    }
    vp.addEventListener('touchend', endGesture, { passive: true });
    vp.addEventListener('touchcancel', endGesture, { passive: true });
    document.addEventListener('visibilitychange', arm);
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(function (en) { inView = en[0].isIntersecting; arm(); }, { threshold: 0.2 }).observe(root);
    }
    var lastW = window.innerWidth, rz;
    window.addEventListener('resize', function () {
      clearTimeout(rz);
      rz = setTimeout(function () { if (!root.isConnected) return; if (window.innerWidth !== lastW) { lastW = window.innerWidth; layout(); } }, 150);
    });
    window.addEventListener('load', layout);
    if ('ResizeObserver' in window) {
      var roT, lastTw = 0;
      new ResizeObserver(function () {
        var w = Math.round(vp.clientWidth);
        if (w === lastTw) return;
        clearTimeout(roT);
        roT = setTimeout(function () { lastTw = Math.round(vp.clientWidth); layout(); }, 80);
      }).observe(vp);
    }
    layout();
  }

  function scan(scope) {
    [].forEach.call((scope || document).querySelectorAll('[data-carousel]'), function (el) {
      if (el.getAttribute('data-car-ready')) return;
      if (!el.querySelector('.car-viewport') || !el.querySelector('.car-track')) return;
      el.setAttribute('data-car-ready', '1');
      init(el);
    });
  }
  window.SCHCarousel = { scan: scan };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { scan(); });
  else scan();
  document.addEventListener('sch:navigate', function () { scan(); });
})();
