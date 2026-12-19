/* t359u: pokaz slajdów galerii podstrony. Kolejne zdjęcie jest wczytywane i dekodowane przed przełączeniem.
   data-czas (2–30 s), data-przejscie (0,2–5 s), klasa gs-fx-crossfade|zoom|slide|none. Strzałki: poprzednie/następne. */
(function () {
  document.querySelectorAll('[data-gs-pokaz]').forEach(function (root) {
    if (root.dataset.gsOk) return; root.dataset.gsOk = '1';
    var slides = [].slice.call(root.querySelectorAll('.gs-slajd'));
    if (slides.length < 2) return;
    function num(a, d, mn, mx) { var v = parseFloat(String(root.getAttribute(a) || '').replace(',', '.')); if (!(v > 0)) v = d; return Math.max(mn, Math.min(mx, v)); }
    var none = root.classList.contains('gs-fx-none');
    var HOLD = num('data-czas', 6, 2, 30) * 1000, FADE = none ? 0 : num('data-przejscie', 1, 0.2, 5);
    root.style.setProperty('--gs-fade', FADE + 's');
    root.style.setProperty('--gs-hold', (HOLD / 1000 + FADE) + 's');
    var reduced = false; try { reduced = matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) {}
    function ready(el) {
      var img = el.querySelector('img');
      if (!img.getAttribute('src') && img.getAttribute('data-src')) img.src = img.getAttribute('data-src');
      if (img.complete && img.naturalWidth > 0) return img.decode ? img.decode().then(function () {}, function () {}) : Promise.resolve();
      return new Promise(function (res) {
        img.addEventListener('load', function () { (img.decode ? img.decode() : Promise.resolve()).then(res, res); }, { once: true });
        img.addEventListener('error', res, { once: true });
      });
    }
    var i = 0, timer = null, busy = false;
    function go(n, dir) {
      if (busy) return; n = (n + slides.length) % slides.length; if (n === i) return;
      busy = true; clearTimeout(timer);
      ready(slides[n]).then(function () {
        var prev = slides[i], next = slides[n];
        root.classList.toggle('gs-wstecz', dir < 0);
        next.classList.add('on'); next.setAttribute('aria-hidden', 'false');
        prev.classList.remove('on'); prev.classList.add('off'); prev.setAttribute('aria-hidden', 'true');
        setTimeout(function () { prev.classList.remove('off'); }, FADE * 1000 + 50);
        i = n; busy = false;
        ready(slides[(i + 1) % slides.length]);
        plan();
      });
    }
    function plan() { clearTimeout(timer); if (!reduced) timer = setTimeout(function () { go(i + 1, 1); }, HOLD); }
    root.querySelector('[data-gs-prev]').addEventListener('click', function () { go(i - 1, -1); });
    root.querySelector('[data-gs-next]').addEventListener('click', function () { go(i + 1, 1); });
    document.addEventListener('visibilitychange', function () { if (document.hidden) clearTimeout(timer); else plan(); });
    ready(slides[1]); plan();
  });
})();
