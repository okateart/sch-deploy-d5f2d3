/* t330: sekcja „O nas i kontakt” – kilka zdjęć z płynnym przenikaniem (co ok. 5,5 s, przejście 1 s).
   Jedno zdjęcie albo prefers-reduced-motion: tylko pierwsze zdjęcie, bez animacji. Kropki przełączają zdjęcie ręcznie. */
(function () {
  var root = document.querySelector('[data-about-slides]');
  if (!root) return;
  var slides = Array.prototype.slice.call(root.querySelectorAll('.about-slide'));
  var dots = Array.prototype.slice.call(root.querySelectorAll('[data-about-dot]'));
  if (slides.length < 2) return;
  var reduced = false;
  try { reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) {}
  function load(el) {
    var img = el && el.querySelector('img');
    if (img && !img.getAttribute('src') && img.getAttribute('data-src')) img.src = img.getAttribute('data-src');
  }
  var i = 0, timer = null, HOLD = 5500;
  function show(n) {
    n = (n + slides.length) % slides.length;
    if (n === i) return;
    load(slides[n]);
    slides[i].classList.remove('on');
    slides[n].classList.add('on');
    dots.forEach(function (d, k) { d.classList.toggle('on', k === n); d.setAttribute('aria-selected', k === n ? 'true' : 'false'); });
    i = n;
    load(slides[(i + 1) % slides.length]);
  }
  function stop() { if (timer) { clearInterval(timer); timer = null; } }
  function start() { if (!reduced && !timer && !document.hidden) timer = setInterval(function () { show(i + 1); }, HOLD); }
  if (reduced) { dots.forEach(function (d) { d.parentNode.hidden = true; }); return; }
  dots.forEach(function (d) {
    d.addEventListener('click', function () { stop(); show(parseInt(d.getAttribute('data-about-dot'), 10) || 0); start(); });
  });
  document.addEventListener('visibilitychange', function () { if (document.hidden) stop(); else start(); });
  load(slides[1]);
  start();
})();
