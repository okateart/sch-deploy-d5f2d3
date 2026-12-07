/* Łagodne wjeżdżanie sekcji i kart przy przewijaniu (IntersectionObserver). Tylko opacity/transform.
   Bez JS albo przy prefers-reduced-motion treść jest widoczna od razu. window.schReveal(root) dla treści tworzonej później. */
(function () {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var SEL = '.sec-head, .feat-sermon, .sub, .card, .news, .series li, .cal, .poradnia, .about, .social-in, .tools, .sgrid li, .pod, .sr-box, .srow, .car';
  var io = ('IntersectionObserver' in window) && !reduce ? new IntersectionObserver(function (es) {
    es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } });
  }, { rootMargin: '0px 0px -8% 0px', threshold: .08 }) : null;
  window.schReveal = function (root) {
    /* Stopka jest poza <main> i zostaje przy płynnym przejściu. Nie animujemy jej wjeżdżania:
       po kliknięciu w Aktualności (i inne podstrony) stary obserwator jest zdejmowany, a .foot-in
       z klasą .rv bez .in zostawało niewidoczne (opacity 0) do końca wizyty. */
    (root || document).querySelectorAll('.foot-in.rv').forEach(function (el) {
      el.classList.remove('rv');
      el.style.removeProperty('--d');
    });
    (root || document).querySelectorAll(SEL).forEach(function (el, i) {
      /* karty w karuzeli (i ich kopie) nie mają własnego reveal: IntersectionObserver nie widzi kopii poza ekranem,
         więc zostawały z opacity 0 (puste miejsce na końcu pętli). Wjeżdża cała karuzela (.car). */
      if (el.closest('.car-slide')) return;
      if (el.classList.contains('rv')) {
        /* po podmianie <main> ten sam element poza treścią może mieć .rv bez obserwatora */
        if (!el.classList.contains('in') && io) io.observe(el);
        return;
      }
      el.classList.add('rv');
      var sib = el.parentNode ? Array.prototype.indexOf.call(el.parentNode.children, el) : 0;
      el.style.setProperty('--d', Math.min(sib, 5) * 0.09 + 's');
      if (io) io.observe(el); else el.classList.add('in');
    });
  };
  window.schReveal();
})();

/* Klik karty aktualności nie odpala się po przeciągnięciu (karuzela palcem/trackpadem). */
(function () {
  var TH = 10;
  document.addEventListener('pointerdown', function (e) {
    var a = e.target.closest && e.target.closest('.news .news-hit, .news .news-go');
    if (!a) return;
    var x = e.clientX, y = e.clientY, moved = false;
    function mv(ev) {
      if (Math.abs(ev.clientX - x) > TH || Math.abs(ev.clientY - y) > TH) moved = true;
    }
    function up() {
      document.removeEventListener('pointermove', mv);
      document.removeEventListener('pointerup', up, true);
      if (moved) {
        a.addEventListener('click', function stop(ev) {
          ev.preventDefault();
          ev.stopPropagation();
          a.removeEventListener('click', stop, true);
        }, true);
      }
    }
    document.addEventListener('pointermove', mv);
    document.addEventListener('pointerup', up, true);
  }, true);
})();
