/* Karuzele na stronie głównej (aktualności, ostatnie kazania) – bez bibliotek.
   - PĘTLA: gdy kart jest więcej niż mieści się w rzędzie, lista jest powielana (kopie z aria-hidden); po ostatniej karcie wraca pierwsza,
     a po zatrzymaniu przewijania pozycja jest po cichu przenoszona z kopii do oryginału (bez skoku w obrazie).
   - ręcznie: palec / trackpad (scroll-snap), strzałki, kropki (po jednej na kartę), klawiatura (Tab po kartach przewija do aktywnej).
   - automatycznie (data-auto="1", co data-interval s): tylko gdy kart jest więcej niż widocznych; pauza po najechaniu myszą, fokusie z
     klawiatury (:focus-visible), dotknięciu, gdy karuzela jest poza ekranem lub karta w tle; przycisk „Wstrzymaj / Odtwórz” z napisem (WCAG 2.2.2).
   - prefers-reduced-motion: NIE wyłącza przesuwania, tylko je upraszcza – karty zmieniają się skokiem (bez animacji przewijania),
     wolniej (min. 8 s); przycisk „Wstrzymaj” jest cały czas widoczny. */
(function () {
  var mq = window.matchMedia ? matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  function reduce() { return !!mq.matches; }
  [].forEach.call(document.querySelectorAll('[data-carousel]'), init);

  function init(root) {
    var vp = root.querySelector('.car-viewport'), track = root.querySelector('.car-track'), ctl = root.querySelector('.car-ctl');
    var dotsBox = root.querySelector('.car-dots'), btnPause = root.querySelector('[data-car=pause]');
    var orig = [].slice.call(track.children), n = orig.length;
    if (!n) return;
    var wantAuto = root.getAttribute('data-auto') !== '0';
    var baseInterval = Math.max(3, Math.min(30, parseInt(root.getAttribute('data-interval'), 10) || 6)) * 1000;
    var userPaused = !wantAuto, hovering = false, focusIn = false, touching = false, inView = true, holdUntil = 0, timer = null;
    var all = orig.slice(), cloned = false, setW = 0, padL = 0, dots = [], st = null;

    function interval() { return reduce() ? Math.max(baseInterval, 8000) : baseInterval; }
    function behavior() { return reduce() ? 'auto' : 'smooth'; }
    function snap(v) { vp.style.scrollSnapType = v; }
    function jump(x) { snap('none'); vp.scrollTo({ left: x, behavior: 'auto' }); void vp.offsetWidth; snap(''); }

    function removeClones() {
      [].slice.call(track.querySelectorAll('.is-clone')).forEach(function (c) { c.remove(); });
      all = orig.slice(); cloned = false;
    }
    function mkClone(el) {
      var c = el.cloneNode(true); c.classList.add('is-clone'); c.setAttribute('aria-hidden', 'true'); c.removeAttribute('id');
      [].forEach.call(c.querySelectorAll('[id]'), function (x) { x.removeAttribute('id'); });
      [].forEach.call(c.querySelectorAll('a, button, input, [tabindex]'), function (x) { x.setAttribute('tabindex', '-1'); });
      return c;
    }
    function addClones() {
      var pre = orig.map(mkClone), post = orig.map(mkClone), first = orig[0];
      pre.forEach(function (c) { track.insertBefore(c, first); });
      post.forEach(function (c) { track.appendChild(c); });
      all = pre.concat(orig, post); cloned = true;
      setW = post[0].offsetLeft - orig[0].offsetLeft;
    }
    // indeks (0..n-1) karty najbliższej lewej krawędzi
    function nearest() {
      var l = vp.scrollLeft, best = 0, bd = 1e9;
      all.forEach(function (s, i) { var d = Math.abs(s.offsetLeft - padL - l); if (d < bd) { bd = d; best = i; } });
      return best;
    }
    function current() { var k = nearest(); return cloned ? ((k % n) + n) % n : Math.min(k, n - 1); }
    function normalize() {
      if (!cloned || touching) return;
      var l = vp.scrollLeft;
      if (l < setW - 2) jump(l + setW); else if (l >= 2 * setW - 2) jump(l - setW);
    }
    function goTo(slide) { vp.scrollTo({ left: Math.max(0, slide.offsetLeft - padL), behavior: behavior() }); }
    function step(dir) {
      var k = Math.min(Math.max(nearest() + dir, 0), all.length - 1);
      goTo(all[k]);
      if (reduce()) setTimeout(normalize, 30);
    }
    function goIndex(i) {
      var l = vp.scrollLeft, cand = cloned ? [all[i], all[i + n], all[i + 2 * n]] : [all[i]], best = cand[0], bd = 1e9;
      cand.forEach(function (s) { var d = Math.abs(s.offsetLeft - padL - l); if (d < bd) { bd = d; best = s; } });
      goTo(best);
    }
    function marks() { var c = current(); dots.forEach(function (d, i) { if (i === c) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); }); }
    function hold() { holdUntil = Date.now() + interval() * 2; }
    function buildDots() {
      dotsBox.innerHTML = ''; dots = [];
      for (var i = 0; i < n; i++) (function (i) {
        var b = document.createElement('button'); b.type = 'button'; b.className = 'car-dot';
        b.setAttribute('aria-label', 'Pozycja ' + (i + 1) + ' z ' + n);
        b.addEventListener('click', function () { hold(); goIndex(i); });
        dotsBox.appendChild(b); dots.push(b);
      })(i);
    }

    function layout() {
      removeClones(); snap('none'); vp.scrollLeft = 0; snap('');
      padL = orig[0].offsetLeft;
      var contentW = orig[n - 1].offsetLeft + orig[n - 1].offsetWidth - padL, visW = vp.clientWidth - 2 * padL;
      var fits = contentW <= visW + 2;
      ctl.hidden = fits; root.classList.toggle('car-static', fits);
      if (!fits) { addClones(); jump(setW); buildDots(); marks(); }
      schedule();
    }
    function schedule() {
      if (timer) { clearInterval(timer); timer = null; }
      var can = wantAuto && !userPaused && ctl.hidden === false && !hovering && !focusIn && !touching && inView && !document.hidden;
      track.setAttribute('aria-live', can ? 'off' : 'polite');
      root.setAttribute('data-playing', can ? '1' : '0');
      if (can) timer = setInterval(function () { if (Date.now() < holdUntil) return; step(1); }, interval());
    }

    root.querySelector('[data-car=prev]').addEventListener('click', function () { hold(); step(-1); });
    root.querySelector('[data-car=next]').addEventListener('click', function () { hold(); step(1); });
    function paintPause() {
      if (!btnPause) return;
      if (!wantAuto) { btnPause.hidden = true; return; }
      btnPause.hidden = false;
      if (!btnPause.querySelector('.lbl')) { var l = document.createElement('span'); l.className = 'lbl'; btnPause.appendChild(l); }
      btnPause.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
      btnPause.setAttribute('aria-label', userPaused ? 'Włącz automatyczne przesuwanie' : 'Wstrzymaj automatyczne przesuwanie');
      btnPause.firstElementChild.textContent = userPaused ? '▶' : '❚❚';
      btnPause.querySelector('.lbl').textContent = userPaused ? 'Odtwórz' : 'Wstrzymaj';
    }
    if (btnPause) btnPause.addEventListener('click', function () { userPaused = !userPaused; paintPause(); schedule(); });
    paintPause();
    if (mq.addEventListener) mq.addEventListener('change', schedule);

    function settled() { normalize(); marks(); }
    vp.addEventListener('scroll', function () { clearTimeout(st); st = setTimeout(settled, 110); }, { passive: true });
    if ('onscrollend' in window) vp.addEventListener('scrollend', settled);
    root.addEventListener('mouseenter', function () { hovering = true; schedule(); });
    root.addEventListener('mouseleave', function () { hovering = false; schedule(); });
    root.addEventListener('focusin', function (e) {
      var kb = true; try { kb = e.target.matches(':focus-visible'); } catch (x) {}
      focusIn = kb; schedule();
      var sl = e.target.closest && e.target.closest('.car-slide');
      if (sl && kb) { var l = vp.scrollLeft, o = sl.offsetLeft - padL; if (o < l - 2 || o + sl.offsetWidth > l + vp.clientWidth - 2 * padL + 2) goTo(sl); }
    });
    root.addEventListener('focusout', function () { setTimeout(function () { var kb = false; try { kb = root.contains(document.activeElement) && document.activeElement.matches(':focus-visible'); } catch (x) {} focusIn = kb; schedule(); }, 0); });
    vp.addEventListener('touchstart', function () { touching = true; hold(); schedule(); }, { passive: true });
    vp.addEventListener('touchend', function () { touching = false; hold(); schedule(); clearTimeout(st); st = setTimeout(settled, 160); }, { passive: true });
    vp.addEventListener('touchcancel', function () { touching = false; schedule(); }, { passive: true });
    vp.addEventListener('wheel', hold, { passive: true });
    document.addEventListener('visibilitychange', schedule);
    if ('IntersectionObserver' in window) new IntersectionObserver(function (en) { inView = en[0].isIntersecting; schedule(); }, { threshold: 0.2 }).observe(root);
    var rz, lastW = window.innerWidth; window.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(function () { if (window.innerWidth !== lastW) { lastW = window.innerWidth; layout(); } }, 150); });
    window.addEventListener('load', layout);
    layout();
  }
})();
