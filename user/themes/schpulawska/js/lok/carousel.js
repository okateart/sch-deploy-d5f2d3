/* Karuzela aktualności na stronie głównej.
   - ręcznie: palec / trackpad (scroll-snap), strzałki, kropki, klawiatura (Tab po kartach przewija do aktywnej karty);
   - automatycznie (co data-interval sekund), tylko gdy karty nie mieszczą się w rzędzie; pauza po najechaniu, fokusie,
     dotknięciu, gdy karuzela jest poza ekranem albo karta przeglądarki w tle; przycisk „Wstrzymaj”;
   - prefers-reduced-motion: bez automatycznego przesuwania i bez płynnej animacji. */
(function () {
  var root = document.querySelector('[data-carousel]');
  if (!root) return;
  var vp = root.querySelector('.car-viewport'), track = root.querySelector('.car-track');
  var slides = [].slice.call(track.children), ctl = root.querySelector('.car-ctl');
  var dotsBox = root.querySelector('.car-dots'), btnPause = root.querySelector('[data-car=pause]');
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  var interval = Math.max(3, Math.min(30, parseInt(root.getAttribute('data-interval'), 10) || 6)) * 1000;
  var wantAuto = root.getAttribute('data-auto') !== '0' && !reduce;
  var userPaused = !wantAuto, hovering = false, focusIn = false, touching = false, inView = true, holdUntil = 0, timer = null, dots = [];

  function maxLeft() { return vp.scrollWidth - vp.clientWidth; }
  function firstLeft() { return slides[0].offsetLeft; }
  function target(i) { return Math.min(Math.max(0, slides[i].offsetLeft - firstLeft()), maxLeft()); }
  // indeks pierwszej karty, od której przewinięcie sięga końca (tyle kropek ma sens)
  function reach() { var m = maxLeft(); for (var i = 0; i < slides.length; i++) if (slides[i].offsetLeft - firstLeft() >= m - 2) return i; return slides.length - 1; }
  function current() {
    var l = vp.scrollLeft, best = 0, bd = 1e9;
    if (l >= maxLeft() - 2) return reach();
    slides.forEach(function (s, i) { var d = Math.abs(s.offsetLeft - firstLeft() - l); if (d < bd) { bd = d; best = i; } });
    return Math.min(best, reach());
  }
  function go(i) { vp.scrollTo({ left: target(i), behavior: reduce ? 'auto' : 'smooth' }); }
  function next(wrap) { if (vp.scrollLeft >= maxLeft() - 2) { if (wrap) go(0); return; } go(Math.min(current() + 1, reach())); }
  function prev() { if (vp.scrollLeft <= 2) { go(reach()); return; } go(Math.max(current() - 1, 0)); }
  function marks() { var c = current(); dots.forEach(function (d, i) { if (i === c) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); }); }
  function hold() { holdUntil = Date.now() + interval * 2; }
  function buildDots() {
    var n = reach() + 1; dotsBox.innerHTML = ''; dots = [];
    for (var i = 0; i < n; i++) (function (i) {
      var b = document.createElement('button'); b.type = 'button'; b.className = 'car-dot';
      b.setAttribute('aria-label', 'Aktualność ' + (i + 1) + ' z ' + slides.length);
      b.addEventListener('click', function () { hold(); go(i); });
      dotsBox.appendChild(b); dots.push(b);
    })(i);
  }

  function layout() {
    var fits = maxLeft() <= 4;
    ctl.hidden = fits; root.classList.toggle('car-static', fits);
    if (!fits) { buildDots(); marks(); }
    schedule();
  }
  function schedule() {
    if (timer) { clearInterval(timer); timer = null; }
    var can = !userPaused && ctl.hidden === false && !hovering && !focusIn && !touching && inView && !document.hidden;
    track.setAttribute('aria-live', can ? 'off' : 'polite');
    if (can) timer = setInterval(function () { if (Date.now() < holdUntil) return; next(true); }, interval);
  }

  root.querySelector('[data-car=prev]').addEventListener('click', function () { hold(); prev(); });
  root.querySelector('[data-car=next]').addEventListener('click', function () { hold(); next(true); });
  function paintPause() {
    btnPause.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
    btnPause.setAttribute('aria-label', userPaused ? 'Włącz automatyczne przesuwanie' : 'Wstrzymaj automatyczne przesuwanie');
    btnPause.firstElementChild.textContent = userPaused ? '▶' : '❚❚';
  }
  btnPause.addEventListener('click', function () { userPaused = !userPaused; paintPause(); schedule(); });
  paintPause();

  var st; vp.addEventListener('scroll', function () { clearTimeout(st); st = setTimeout(marks, 60); }, { passive: true });
  root.addEventListener('mouseenter', function () { hovering = true; schedule(); });
  root.addEventListener('mouseleave', function () { hovering = false; schedule(); });
  root.addEventListener('focusin', function (e) {
    focusIn = true; schedule();
    var sl = e.target.closest && e.target.closest('.car-slide');
    if (sl) { var i = slides.indexOf(sl), l = vp.scrollLeft, o = sl.offsetLeft - firstLeft(); if (o < l - 2 || o + sl.offsetWidth > l + vp.clientWidth + 2) go(i); }
  });
  root.addEventListener('focusout', function () { setTimeout(function () { focusIn = root.contains(document.activeElement); schedule(); }, 0); });
  vp.addEventListener('touchstart', function () { touching = true; hold(); schedule(); }, { passive: true });
  vp.addEventListener('touchend', function () { touching = false; hold(); schedule(); }, { passive: true });
  vp.addEventListener('wheel', hold, { passive: true });
  document.addEventListener('visibilitychange', schedule);
  if ('IntersectionObserver' in window) new IntersectionObserver(function (en) { inView = en[0].isIntersecting; schedule(); }, { threshold: 0.2 }).observe(root);
  var rz; window.addEventListener('resize', function () { clearTimeout(rz); rz = setTimeout(layout, 150); });
  window.addEventListener('load', layout);
  layout();
})();
