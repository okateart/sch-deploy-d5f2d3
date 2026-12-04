/* Łagodne wjeżdżanie sekcji i kart przy przewijaniu (IntersectionObserver). Tylko opacity/transform.
   Bez JS albo przy prefers-reduced-motion treść jest widoczna od razu. window.schReveal(root) dla treści tworzonej później. */
(function () {
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var SEL = '.sec-head, .feat-sermon, .sub, .card, .news, .series li, .cal, .poradnia, .about, .social-in, .foot-in, .tools, .sgrid li, .pod, .sr-box, .srow, .car';
  var io = ('IntersectionObserver' in window) && !reduce ? new IntersectionObserver(function (es) {
    es.forEach(function (e) { if (e.isIntersecting) { e.target.classList.add('in'); io.unobserve(e.target); } });
  }, { rootMargin: '0px 0px -8% 0px', threshold: .08 }) : null;
  window.schReveal = function (root) {
    (root || document).querySelectorAll(SEL).forEach(function (el, i) {
      if (el.classList.contains('rv')) return;
      /* karty w karuzeli (i ich kopie) nie mają własnego reveal: IntersectionObserver nie widzi kopii poza ekranem,
         więc zostawały z opacity 0 (puste miejsce na końcu pętli). Wjeżdża cała karuzela (.car). */
      if (el.closest('.car-slide')) return;
      el.classList.add('rv');
      var sib = el.parentNode ? Array.prototype.indexOf.call(el.parentNode.children, el) : 0;
      el.style.setProperty('--d', Math.min(sib, 5) * 0.09 + 's');
      if (io) io.observe(el); else el.classList.add('in');
    });
  };
  window.schReveal();
})();
