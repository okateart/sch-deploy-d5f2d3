/* Karuzele na stronie głównej (aktualności, ostatnie kazania) – bez bibliotek.
   Pętla: lista jest powielana (kopie aria-hidden); po ostatniej karcie animacja jedzie na kopię pierwszej,
   a potem pozycja jest po cichu przenoszona na oryginał (bez luki i bez widocznego skoku).
   Animacja: requestAnimationFrame, easeInOutCubic, ok. 700 ms; przy pętli scroll-snap jest wyłączony.
   Natywne przesuwanie (palec, trackpad, kółko) też musi zawijać: przy każdym scrolle pozycja w strefie
   kopii jest natychmiast przenoszona o szerokość jednego zestawu (skok niewidoczny, karty są identyczne).
   Auto: co data-interval sekund LICZONE OD KOŃCA animacji (domyślnie 3 s). Pauza: hover nad torem,
   przycisk Wstrzymaj, fokus klawiatury, dotyk, poza ekranem, karta w tle. Po „Odtwórz” rusza w ciągu 1 cyklu.
   Kliknięcia strzałek w trakcie animacji nie giną: dokładają się do celu i animacja jedzie do nowej karty.
   prefers-reduced-motion: skok bez animacji, interwał min. 8 s, przycisk Wstrzymaj zostaje. */
(function () {
  var mq = window.matchMedia ? matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  function reduce() { return !!mq.matches; }
  function ease(t) { return t < 0.5 ? 4 * t * t * t : 1 - Math.pow(-2 * t + 2, 3) / 2; }
  [].forEach.call(document.querySelectorAll('[data-carousel]'), init);

  function init(root) {
    var vp = root.querySelector('.car-viewport'), track = root.querySelector('.car-track'), ctl = root.querySelector('.car-ctl');
    var dotsBox = root.querySelector('.car-dots'), btnPause = root.querySelector('[data-car=pause]');
    var orig = [].slice.call(track.children).filter(function (s) { return !s.classList.contains('is-clone'); });
    var n = orig.length;
    if (!n) return;
    var wantAuto = root.getAttribute('data-auto') !== '0';
    var baseInterval = Math.max(2, Math.min(30, parseInt(root.getAttribute('data-interval'), 10) || 3)) * 1000;
    var userPaused = !wantAuto, hovering = false, focusIn = false, touching = false, inView = true;
    var all = orig.slice(), cloned = false, setW = 0, padL = 0, dots = [], anim = 0, timer = null, busy = false;
    var pending = 0, destLogical = null;

    function interval() { return reduce() ? Math.max(baseInterval, 8000) : baseInterval; }
    function duration() { return reduce() ? 0 : 700; }
    function snap(on) { vp.style.scrollSnapType = on ? '' : 'none'; }
    function jump(x) { snap(false); vp.scrollLeft = x; void vp.offsetWidth; }

    function mkClone(el) {
      var c = el.cloneNode(true);
      c.classList.add('is-clone');
      c.setAttribute('aria-hidden', 'true');
      c.removeAttribute('id');
      [].forEach.call(c.querySelectorAll('[id]'), function (x) { x.removeAttribute('id'); });
      [].forEach.call(c.querySelectorAll('a, button, input, [tabindex]'), function (x) { x.setAttribute('tabindex', '-1'); });
      return c;
    }
    function removeClones() {
      [].slice.call(track.querySelectorAll('.is-clone')).forEach(function (c) { c.remove(); });
      all = orig.slice(); cloned = false; setW = 0;
    }
    function addClones() {
      var pre = orig.map(mkClone), post = orig.map(mkClone), first = orig[0];
      pre.forEach(function (c) { track.insertBefore(c, first); });
      post.forEach(function (c) { track.appendChild(c); });
      all = pre.concat(orig, post);
      cloned = true;
      padL = pre[0].offsetLeft;
      setW = post[0].offsetLeft - orig[0].offsetLeft;
    }
    function nearest() {
      var l = vp.scrollLeft, best = 0, bd = 1e9;
      all.forEach(function (s, i) {
        var d = Math.abs(s.offsetLeft - padL - l);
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
      setW = all[n * 2].offsetLeft - orig[0].offsetLeft;
    }
    var settling = false, scrollRaf = 0, scrollStopT = null;
    /* Przenosi scrollLeft z zestawu kopii na ten sam widok w zestawie oryginałów. Wolno wołać
       w trakcie gestu: skok o setW nie zmienia pikseli (pre/orig/post są identyczne). */
    function normalize() {
      if (!cloned || busy || settling) return false;
      measure();
      if (setW < 2) return false;
      var l = vp.scrollLeft;
      var l2 = ((l - setW) % setW + setW) % setW + setW;
      if (Math.abs(l2 - l) < 1) return false;
      settling = true;
      jump(l2);
      settling = false;
      return true;
    }
    function marks() {
      var c = current();
      dots.forEach(function (d, i) {
        if (i === c) d.setAttribute('aria-current', 'true');
        else d.removeAttribute('aria-current');
      });
    }
    function targetLeft(slide) { return Math.max(0, slide.offsetLeft - padL); }

    function animateTo(x, done) {
      var from = vp.scrollLeft, dur = duration();
      if (Math.abs(x - from) < 1 || dur === 0) {
        jump(x); normalize(); marks(); if (done) done(); return;
      }
      busy = true; snap(false);
      var t0 = performance.now();
      anim++;
      var id = anim;
      function frame(now) {
        if (id !== anim) return;
        var p = Math.min(1, (now - t0) / dur);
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
    function goTo(slide, done) { measure(); animateTo(targetLeft(slide), done); }
    function pickInDir(logical, dir) {
      var from = vp.scrollLeft, cands, best = null, bd = 1e9;
      if (cloned) cands = [all[logical], all[logical + n], all[logical + 2 * n]];
      else cands = [all[logical]];
      cands.forEach(function (s) {
        if (!s) return;
        var d = targetLeft(s) - from;
        if (dir > 0 && d < -2) return;
        if (dir < 0 && d > 2) return;
        var ad = Math.abs(d);
        if (ad < bd) { bd = ad; best = s; }
      });
      if (best) return best;
      /* awaryjnie: kopia w kierunku zawinięcia (post przy next, pre przy prev) */
      if (cloned) return dir > 0 ? (all[logical + 2 * n] || all[logical + n]) : all[logical];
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
    /* dir to suma kroków (może być >1, gdy kolejne kliknięcia przyszły w trakcie ruchu). */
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
      var from = vp.scrollLeft, cands = [all[i], all[i + n], all[i + 2 * n]], best = cands[1] || cands[0], bd = 1e9;
      cands.forEach(function (s) {
        if (!s) return;
        var d = Math.abs(targetLeft(s) - from);
        if (d < bd) { bd = d; best = s; }
      });
      /* przy skoku z ostatniej na pierwszą (i=0) wybierz kopię z przodu, nie cofaj */
      if (i === 0 && targetLeft(best) < from - 2 && all[i + 2 * n]) best = all[i + 2 * n];
      if (i === n - 1 && targetLeft(best) > from + 2 && all[i]) best = all[i];
      goTo(best, function () { destLogical = null; if (done) done(); });
    }

    function buildDots() {
      dotsBox.innerHTML = ''; dots = [];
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
        step(1, arm); // kolejny cykl od końca animacji
      }, interval());
    }
    function hold() { /* po ręcznym ruchu: jeden pełny interwał od końca animacji */ clearTimer(); arm(); }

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
        normalize();
        marks();
        arm();
      }, 220);
    }
    vp.addEventListener('scroll', onScroll, { passive: true });
    vp.addEventListener('scrollend', function () {
      touching = false;
      clearTimeout(scrollStopT);
      normalize();
      marks();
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
      /* Momentum może jeszcze chwilę iść; normalize jest też na scroll/scrollend. */
      setTimeout(function () { touching = false; normalize(); marks(); arm(); }, 320);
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
      rz = setTimeout(function () { if (window.innerWidth !== lastW) { lastW = window.innerWidth; layout(); } }, 150);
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
})();
