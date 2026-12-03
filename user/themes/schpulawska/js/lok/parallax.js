/* Paralaksa: tło sekcji (hero i pasy zdjęciowe) przesuwa się wolniej niż treść. Bez bibliotek, tylko transform: translate3d (GPU).
   Elementy: [data-px="współczynnik"] (typowo 0.15–0.25) – kontener .px-bg ze zdjęciem, większy od sekcji o ok. 30%, więc nie widać krawędzi.
   Mechanika: IntersectionObserver wybiera widoczne elementy, a requestAnimationFrame uaktualnia je podczas przewijania.
   Wyłączone (zdjęcie stoi w miejscu): prefers-reduced-motion, ekrany dotykowe (pointer: coarse / hover: none) i wąskie (< 900 px) –
   tam paralaksa i tak się szarpie, a iOS ignoruje background-attachment: fixed. Ustawienie „Efekt paralaksy” (Strona główna) usuwa atrybuty data-px. */
(function () {
  var els = [].slice.call(document.querySelectorAll('[data-px]'));
  if (!els.length || !('IntersectionObserver' in window)) return;
  var off = window.matchMedia('(prefers-reduced-motion: reduce), (pointer: coarse), (hover: none), (max-width: 899px)');
  var visible = new Set(), ticking = false, active = false, io;

  // zapas tła nad i pod sekcją: tyle, ile maksymalnie może się przesunąć (k * (wysokość ekranu + sekcji) / 2)
  function size() {
    var vh = window.innerHeight;
    els.forEach(function (el) {
      var h = el.parentElement.offsetHeight, k = parseFloat(el.getAttribute('data-px')) || 0.2, ext = Math.ceil(k * (vh + h) / 2) + 6;
      el.style.top = el.style.bottom = (-ext) + 'px';
    });
  }
  function update() {
    ticking = false;
    var vh = window.innerHeight;
    visible.forEach(function (el) {
      var host = el.parentElement, r = host.getBoundingClientRect(), k = parseFloat(el.getAttribute('data-px')) || 0.2;
      var d = (r.top + r.height / 2) - vh / 2;               // odległość środka sekcji od środka ekranu
      var max = (el.offsetHeight - r.height) / 2;             // zapas tła nad i pod sekcją (por. size())
      var y = Math.max(-max, Math.min(max, -d * k));
      el.style.transform = 'translate3d(0,' + y.toFixed(1) + 'px,0)';
    });
  }
  function req() { if (!ticking) { ticking = true; requestAnimationFrame(update); } }
  function start() {
    if (active) return; active = true;
    size();
    io = new IntersectionObserver(function (en) {
      en.forEach(function (e) { var t = e.target; if (e.isIntersecting) { visible.add(t); t.classList.add('is-px'); } else { visible.delete(t); t.classList.remove('is-px'); } });
      req();
    }, { rootMargin: '10% 0px 10% 0px' });
    els.forEach(function (el) { io.observe(el); });
    window.addEventListener('scroll', req, { passive: true });
    window.addEventListener('resize', onResize);
    window.addEventListener('load', onResize);
  }
  function onResize() { size(); req(); }
  function stop() {
    if (!active) return; active = false;
    if (io) io.disconnect(); visible.clear();
    window.removeEventListener('scroll', req); window.removeEventListener('resize', onResize); window.removeEventListener('load', onResize);
    els.forEach(function (el) { el.style.transform = ''; el.style.top = el.style.bottom = ''; el.classList.remove('is-px'); });
  }
  function apply() { if (off.matches) stop(); else start(); }
  if (off.addEventListener) off.addEventListener('change', apply);
  apply();
})();
