/* t438u: na szerokich ekranach (html[data-szer="ogr"]) górna część strony ma ograniczoną szerokość, a po bokach jest
   to samo zdjęcie hero – mocno rozmyte i przyciemnione (jeden element, dwa obrazki do przenikania). */
(function () {
  var html = document.documentElement;
  if (html.getAttribute('data-szer') !== 'ogr') return;
  var hero = document.querySelector('.hero-wrap') || document.querySelector('.hero');
  if (!hero) return;
  var boki = document.createElement('div');
  boki.className = 'hero-boki'; boki.setAttribute('aria-hidden', 'true');
  var rozmyte = html.getAttribute('data-boki') !== 'kolor';
  var a, b;
  if (rozmyte) { a = document.createElement('img'); b = document.createElement('img'); a.alt = b.alt = ''; a.className = 'on'; boki.appendChild(a); boki.appendChild(b); }
  document.body.insertBefore(boki, document.body.firstChild);
  function wys() { var r = hero.getBoundingClientRect(); boki.style.height = Math.round(r.bottom + window.scrollY) + 'px'; }
  function flt() { var f = getComputedStyle(hero).getPropertyValue('--hero-filter').trim(); boki.style.setProperty('--boki-flt', f || 'none'); }
  function src(el) { var i = el && el.querySelector('img'); if (!i) return ''; return i.getAttribute('data-src-m') || el.getAttribute('data-src-m') || i.currentSrc || i.getAttribute('src') || i.getAttribute('data-src') || ''; }
  function ustaw(el) {
    if (!rozmyte) return;
    var s = src(el); if (!s) return;
    var cur = a.classList.contains('on') ? a : b, nxt = cur === a ? b : a;
    if (!cur.getAttribute('src')) { cur.src = s; return; }
    nxt.onload = function () { nxt.classList.add('on'); cur.classList.remove('on'); };
    nxt.src = s;
  }
  ustaw(hero.querySelector('.hero-slide.on') || hero.querySelector('.hero-slide'));
  flt(); wys();
  document.addEventListener('hero-slide', function (e) { ustaw(e.detail && e.detail.el); });
  window.addEventListener('resize', wys, { passive: true });
  window.addEventListener('load', wys);
  if (window.ResizeObserver) new ResizeObserver(wys).observe(hero);
  window.addEventListener('message', function () { window.setTimeout(function () { flt(); wys(); }, 60); });
})();
