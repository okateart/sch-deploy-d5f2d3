/* t341u: lista „Nadchodzące wydarzenia” (1/3 sekcji „Aktualności”) nie wyższa niż ogłoszenie w kolumnie 2/3.
   Serwer wypisuje do 7 wydarzeń; skrypt ukrywa końcowe wiersze (tylko całe), aż lista z nagłówkiem i linkiem „Cały kalendarz”
   zmieści się w wysokości ogłoszenia. Zawsze zostają co najmniej 3 wydarzenia. Na telefonie (układ jedna pod drugą, < 900 px)
   pokazuje 4 wydarzenia bez dopasowania wysokości. Bez JS CSS pokazuje 4. */
(function () {
  'use strict';
  var split = document.querySelector('#aktualnosci .akt-split');
  if (!split) return;
  var main = split.querySelector('.akt-main');
  var side = split.querySelector('.akt-nadch');
  var list = side && side.querySelector('.nadch-lista');
  if (!main || !side || !list) return;
  var rows = Array.prototype.slice.call(list.children);
  if (!rows.length) return;
  var MIN = 3, MOBILE = 4;
  var mq = window.matchMedia('(max-width: 899px)');

  function show(n) {
    rows.forEach(function (li, i) { li.hidden = i >= n; });
    list.classList.add('nadch-dopasowana');
    side.setAttribute('data-widoczne', String(Math.min(n, rows.length)));
  }

  /* dół ogłoszenia: najniższa krawędź treści pasów wyróżnionych aktualności (grafika + tekst z odstępami) */
  function announcementBottom() {
    var els = main.querySelectorAll('.feat-band .feat-in');
    var b = -Infinity;
    for (var i = 0; i < els.length; i++) b = Math.max(b, els[i].getBoundingClientRect().bottom);
    if (b === -Infinity) b = main.getBoundingClientRect().bottom;
    return b;
  }

  function fit() {
    if (mq.matches) { show(MOBILE); return; }
    var n = rows.length;
    show(n);
    var limit = announcementBottom();
    while (n > MIN && side.getBoundingClientRect().bottom > limit + 1) { n--; show(n); }
  }

  var raf = 0;
  function schedule() {
    if (raf) return;
    raf = (window.requestAnimationFrame || function (f) { return setTimeout(f, 16); })(function () { raf = 0; fit(); });
  }

  fit();
  window.addEventListener('resize', schedule);
  window.addEventListener('load', schedule);
  if (mq.addEventListener) mq.addEventListener('change', schedule); else if (mq.addListener) mq.addListener(schedule);
  main.querySelectorAll('img').forEach(function (img) {
    if (!img.complete) img.addEventListener('load', schedule);
  });
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(schedule);
  if (window.ResizeObserver) { var ro = new ResizeObserver(schedule); ro.observe(main); }
})();
