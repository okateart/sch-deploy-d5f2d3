/* Tło strony głównej: kilka zdjęć, czas i efekt przejścia. Prefetch tylko następnego. */
(function () {
  var root = document.querySelector('[data-hero-slides]');
  if (!root) return;
  var slides = Array.prototype.slice.call(root.querySelectorAll('.hero-slide'));
  if (!slides.length) return;
  var reduced = false;
  try { reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) {}
  var efekt = root.getAttribute('data-efekt') || 'crossfade';
  var fade = parseFloat(root.getAttribute('data-przejscie') || '1.2');
  if (!(fade > 0)) fade = 1.2;
  root.style.setProperty('--hero-fade', fade + 's');
  function srcOf(el) {
    var img = el.querySelector('img');
    if (!img) return;
    if (img.getAttribute('src')) return;
    var ds = img.getAttribute('data-src');
    var dss = img.getAttribute('data-srcset');
    if (ds) img.src = ds;
    if (dss) img.srcset = dss;
  }
  if (slides.length < 2 || reduced) {
    srcOf(slides[0]);
    slides.forEach(function (s, i) { s.classList.toggle('on', i === 0); });
    return;
  }
  var i = 0;
  function holdOf(el) {
    var n = parseFloat(el.getAttribute('data-czas') || root.getAttribute('data-czas') || '8');
    return Math.max(2, n) * 1000;
  }
  function go() {
    var next = (i + 1) % slides.length;
    srcOf(slides[next]);
    var after = slides[(next + 1) % slides.length];
    /* prefetch only the one that will follow */
    if (after !== slides[i]) { /* warm decode after swap */ }
    var cur = slides[i];
    var nxt = slides[next];
    if (efekt === 'slide') {
      nxt.classList.remove('is-out');
      nxt.classList.add('on');
      cur.classList.add('is-out');
      cur.classList.remove('on');
      window.setTimeout(function () { cur.classList.remove('is-out'); }, fade * 1000 + 40);
    } else if (efekt === 'none') {
      nxt.classList.add('on');
      cur.classList.remove('on');
    } else {
      /* t369u: wychodzący slajd dostaje is-out na czas przenikania, żeby zoom nie wracał do skali 1 */
      cur.classList.add('is-out');
      nxt.classList.remove('is-out');
      nxt.classList.add('on');
      cur.classList.remove('on');
      window.setTimeout(function () { if (!cur.classList.contains('on')) cur.classList.remove('is-out'); }, fade * 1000 + 80);
    }
    i = next;
    try { root.dispatchEvent(new CustomEvent('hero-slide', { bubbles: true, detail: { el: slides[i] } })); } catch (e) {}
    srcOf(slides[(i + 1) % slides.length]);
    window.setTimeout(go, holdOf(slides[i]));
  }
  srcOf(slides[0]);
  srcOf(slides[1]);
  window.setTimeout(go, holdOf(slides[0]));
})();
