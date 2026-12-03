/* Wspólne funkcje Nauczania: okładki (prawdziwe albo generowane), escapowanie, normalizacja tekstu do wyszukiwania. */
window.TL = (function () {
  var G = ['linear-gradient(145deg,#7d0b0b,#E31B1B)', 'linear-gradient(145deg,#3a0707,#b10e0e)', 'linear-gradient(145deg,#5b1020,#d6402f)', 'linear-gradient(145deg,#2c1010,#8f1d1d)', 'linear-gradient(145deg,#a11a24,#ff7a59)', 'linear-gradient(145deg,#1d1d1d,#7d0b0b)'];
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function hash(s) { var h = 0; for (var i = 0; i < s.length; i++) h = (h * 31 + s.charCodeAt(i)) >>> 0; return h; }
  function grad(s) { return G[hash(s) % G.length]; }
  function norm(s) { return String(s || '').toLowerCase().replace(/ł/g, 'l').normalize('NFD').replace(/[\u0300-\u036f]/g, ''); }
  function cover(s, lazy) {
    if (s.cover) return '<img src="' + esc(s.cover) + '" alt=""' + (lazy ? ' loading="lazy"' : '') + '>';
    return '<span class="gen" style="--g:' + grad(s.id) + '"><b>' + esc(s.title.replace('Przykładowa seria · ', '')) + '</b><small>SCh Puławska · ' + s.year + '</small></span>';
  }
  function spk(s) { return s.speakers.length ? s.speakers[0] + (s.speakers.length > 1 ? ' i inni' : '') : ''; }
  function plural(n, a, b, c) { return n === 1 ? a : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 10 || n % 100 >= 20)) ? b : c; }
  return { esc: esc, grad: grad, norm: norm, cover: cover, spk: spk, plural: plural };
})();
