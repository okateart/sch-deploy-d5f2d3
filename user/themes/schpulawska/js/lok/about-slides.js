/* t330/t334/t335/t336: sekcja „O nas i kontakt” – pokaz slajdów.
   Ustawienia z panelu (data-efekt: przenikanie|przesuniecie|zoom|brak, data-czas 3–15 s, data-przejscie 0,3–3 s,
   data-zoom: brak|delikatny|mocny). Kolejne zdjęcie jest ładowane w tle, a pokaz przełącza się na nie dopiero,
   gdy jest w pełni wczytane i zdekodowane – nigdy nie widać obrazu wczytanego do połowy.
   Jedno zdjęcie albo prefers-reduced-motion: tylko pierwsze zdjęcie, bez animacji i zoomu. Bez kropek (t336). */
(function () {
  var root = document.querySelector('[data-about-slides]');
  if (!root) return;
  var slides = Array.prototype.slice.call(root.querySelectorAll('.about-slide'));
  if (slides.length < 2) return;
  var reduced = false;
  try { reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) {}
  if (reduced) return;

  function num(attr, def, min, max) {
    var v = parseFloat(String(root.getAttribute(attr) || '').replace(',', '.'));
    if (!(v > 0)) v = def;
    return Math.max(min, Math.min(max, v));
  }
  var efekt = root.getAttribute('data-efekt') || 'przenikanie';
  if (['przenikanie', 'przesuniecie', 'zoom', 'brak'].indexOf(efekt) < 0) efekt = 'przenikanie';
  var zoom = root.getAttribute('data-zoom') || 'brak';
  var HOLD = num('data-czas', 5.5, 3, 15) * 1000;
  var FADE = efekt === 'brak' ? 0 : num('data-przejscie', 1, 0.3, 3);
  root.classList.add('fx-' + efekt);
  if (zoom === 'delikatny' || zoom === 'mocny') root.classList.add('kb-' + zoom);
  root.style.setProperty('--ab-fade', FADE + 's');
  root.style.setProperty('--ab-hold', (HOLD / 1000 + FADE) + 's');

  var pending = {};
  /* zacznij ładować zdjęcie; zwraca Promise spełnione, gdy obraz jest wczytany i zdekodowany */
  function ready(el) {
    var img = el.querySelector('img');
    if (!img) return Promise.resolve(true);
    if (!img.getAttribute('src')) {
      var ss = img.getAttribute('data-srcset'), sz = img.getAttribute('data-sizes'), ds = img.getAttribute('data-src');
      if (ss) { if (sz) img.sizes = sz; img.srcset = ss; }
      if (ds) img.src = ds;
      img.loading = 'eager';
    }
    if (img.complete && img.naturalWidth > 0) {
      return img.decode ? img.decode().then(function () { return true; }, function () { return true; }) : Promise.resolve(true);
    }
    if (pending[slides.indexOf(el)]) return pending[slides.indexOf(el)];
    var p = new Promise(function (res) {
      function done() { img.removeEventListener('load', ok); img.removeEventListener('error', bad); }
      function ok() { done(); if (img.decode) img.decode().then(function () { res(true); }, function () { res(true); }); else res(true); }
      function bad() { done(); res(false); }
      img.addEventListener('load', ok);
      img.addEventListener('error', bad);
    });
    pending[slides.indexOf(el)] = p;
    return p;
  }

  var i = 0, timer = null, busy = false, want = null;
  function restart() {
    slides.forEach(function (s) { var im = s.querySelector('img'); if (im) { im.style.animation = 'none'; void im.offsetWidth; im.style.animation = ''; } });
  }
  function go(n) {
    n = (n + slides.length) % slides.length;
    if (n === i) return;
    if (busy) { want = n; return; }
    busy = true;
    ready(slides[n]).then(function (ok) {
      busy = false;
      if (ok) {
        var cur = slides[i], nxt = slides[n];
        cur.classList.remove('on');
        cur.classList.add('prev');
        nxt.classList.add('on');
        (function (c) { setTimeout(function () { c.classList.remove('prev'); }, Math.max(50, FADE * 1000 + 80)); })(cur);
        i = n;
      }
      ready(slides[(i + 1) % slides.length]);
      if (want !== null) { var w = want; want = null; go(w); }
    });
  }
  function stop() { if (timer) { clearInterval(timer); timer = null; } }
  function start() { if (!timer && !document.hidden) timer = setInterval(function () { go(i + 1); }, HOLD); }
  document.addEventListener('visibilitychange', function () { if (document.hidden) stop(); else start(); });
  ready(slides[0]);
  ready(slides[1]);
  start();
})();
