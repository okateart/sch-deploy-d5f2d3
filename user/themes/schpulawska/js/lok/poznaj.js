/* „Poznaj nas”: pasek tematów przykleja się pod nagłówkiem strony, podświetla bieżącą sekcję i przewija się do niej płynnie. */
(function () {
  var nav = document.querySelector('[data-pn-nav]');
  if (!nav) return;
  var links = [].slice.call(nav.querySelectorAll('[data-pn-link]'));
  var secs = [].slice.call(document.querySelectorAll('[data-pn-sec]'));
  var top = document.querySelector('.top');
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function metrics() {
    var h = top ? Math.round(top.getBoundingClientRect().height) : 0;
    document.documentElement.style.setProperty('--pn-top', h + 'px');
    document.documentElement.style.setProperty('--pn-nav-h', Math.round(nav.getBoundingClientRect().height) + 'px');
  }
  metrics();
  window.addEventListener('resize', metrics);
  window.addEventListener('load', metrics);

  var cur = '';
  function mark(id) {
    if (id === cur) return;
    cur = id;
    links.forEach(function (a) {
      var on = a.getAttribute('data-pn-link') === id;
      a.classList.toggle('is-on', on);
      if (on) { a.setAttribute('aria-current', 'location'); } else { a.removeAttribute('aria-current'); }
      if (on && nav.firstElementChild && nav.firstElementChild.scrollWidth > nav.firstElementChild.clientWidth) {
        var box = nav.firstElementChild;
        box.scrollTo({ left: a.offsetLeft - (box.clientWidth - a.offsetWidth) / 2, behavior: reduce ? 'auto' : 'smooth' });
      }
    });
  }
  function onScroll() {
    var line = (top ? top.getBoundingClientRect().height : 0) + nav.getBoundingClientRect().height + 40, id = '';
    secs.forEach(function (s) { if (s.getBoundingClientRect().top <= line) id = s.id; });
    mark(id);
  }
  window.addEventListener('scroll', onScroll, { passive: true });
  onScroll();

  nav.addEventListener('click', function (e) {
    var a = e.target.closest('[data-pn-link]');
    if (!a) return;
    var t = document.getElementById(a.getAttribute('data-pn-link'));
    if (!t) return;
    e.preventDefault();
    t.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth', block: 'start' });
    if (history.replaceState) history.replaceState(null, '', '#' + t.id);
  });
})();
