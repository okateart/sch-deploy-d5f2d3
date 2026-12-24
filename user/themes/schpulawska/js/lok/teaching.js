/* nauczanie.html: baner (slajdy), filtr lat, wyszukiwarka po stronie klienta, siatka serii. */
(function () {
  var T = window.TL, SERIES = window.SCH_SERIES || [];
  var $ = function (id) { return document.getElementById(id); };

  /* ---- baner ---- */
  var slides = [].slice.call(document.querySelectorAll('.slide')), i = 0, timer = null, paused = false, hover = false;
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var dots = $('tb-dots'), pp = $('tb-pp'), banner = $('baner');
  slides.forEach(function (s, n) {
    var b = document.createElement('button'); b.type = 'button'; b.className = 'tb-dot'; b.setAttribute('aria-label', 'Slajd ' + (n + 1) + ' z ' + slides.length);
    b.addEventListener('click', function () { go(n); }); dots.appendChild(b);
  });
  function go(n) {
    i = (n + slides.length) % slides.length;
    slides.forEach(function (s, k) { s.classList.toggle('is-on', k === i); s.setAttribute('aria-hidden', k === i ? 'false' : 'true'); [].forEach.call(s.querySelectorAll('a,button'), function (el) { if (el.classList.contains('sl-cover')) return; el.tabIndex = k === i ? 0 : -1; }); });
    [].forEach.call(dots.children, function (d, k) { if (k === i) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); });
  }
  function sched() { clearTimeout(timer); if (!paused && !hover && !reduce) timer = setTimeout(function () { go(i + 1); sched(); }, 6500); }
  function setPaused(p) { paused = p; pp.setAttribute('aria-pressed', p); pp.setAttribute('aria-label', p ? 'Wznów automatyczne przewijanie' : 'Zatrzymaj automatyczne przewijanie'); pp.firstChild.textContent = p ? '▶' : '❚❚'; sched(); }
  $('tb-prev').addEventListener('click', function () { go(i - 1); sched(); });
  $('tb-next').addEventListener('click', function () { go(i + 1); sched(); });
  pp.addEventListener('click', function () { setPaused(!paused); });
  banner.addEventListener('mouseenter', function () { hover = true; sched(); });
  banner.addEventListener('mouseleave', function () { hover = false; sched(); });
  banner.addEventListener('focusin', function () { hover = true; clearTimeout(timer); });
  banner.addEventListener('focusout', function () { hover = false; sched(); });
  banner.addEventListener('keydown', function (e) { if (e.key === 'ArrowLeft') { go(i - 1); sched(); } if (e.key === 'ArrowRight') { go(i + 1); sched(); } });
  /* przesunięcie palcem (lub myszą) w poziomie zmienia slajd; pionowe przewijanie strony zostaje bez zmian (touch-action: pan-y) */
  var track = $('tb-track'), sx = null, sy = 0, swiped = 0;
  track.addEventListener('pointerdown', function (e) { if (e.pointerType === 'mouse' && e.button !== 0) return; sx = e.clientX; sy = e.clientY; });
  track.addEventListener('pointercancel', function () { sx = null; });
  track.addEventListener('pointerup', function (e) {
    if (sx === null) return;
    var dx = e.clientX - sx, dy = e.clientY - sy; sx = null;
    if (Math.abs(dx) > 45 && Math.abs(dx) > Math.abs(dy) * 1.5) { swiped = Date.now(); go(i + (dx < 0 ? 1 : -1)); sched(); }
  });
  track.addEventListener('click', function (e) { if (Date.now() - swiped < 400) { e.preventDefault(); e.stopPropagation(); } }, true);
  track.addEventListener('dragstart', function (e) { e.preventDefault(); });
  /* ukryta karta nie przewija slajdów w tle */
  document.addEventListener('visibilitychange', function () { if (document.hidden) clearTimeout(timer); else sched(); });
  go(0); if (reduce) setPaused(true); else sched();

  /* ---- liczniki w banerze: krótkie „dobicie” do wartości policzonej przez serwer (bez ruchu przy reduced-motion) ---- */
  (function () {
    var nums = [].slice.call(document.querySelectorAll('.tb-num[data-count]'));
    if (!nums.length || reduce || !('IntersectionObserver' in window)) return;
    function fmt(n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, '\u00A0'); }
    var io = new IntersectionObserver(function (es) {
      es.forEach(function (en) {
        if (!en.isIntersecting) return;
        io.unobserve(en.target);
        var el = en.target, to = +el.getAttribute('data-count'), final = el.textContent, t0 = null;
        function step(t) {
          if (t0 === null) t0 = t;
          var k = Math.min(1, (t - t0) / 900), v = Math.round(to * (1 - Math.pow(1 - k, 3)));
          el.textContent = k < 1 ? fmt(v) : final;
          if (k < 1) requestAnimationFrame(step);
        }
        requestAnimationFrame(step);
      });
    }, { threshold: .4 });
    nums.forEach(function (n) { io.observe(n); });
  })();

  /* ---- serie ---- */
  // filtr lat budowany z danych (nic wpisanego na stałe): lata, w których są serie; najstarsze grupowane jako „… i starsze”
  var YEARS = [['all', 'Wszystkie']], yset = {}, oldMax = 0;
  SERIES.forEach(function (s) { if (s.yearGroup === 'starsze') oldMax = Math.max(oldMax, +s.year || 0); else yset[s.yearGroup] = 1; });
  Object.keys(yset).sort(function (a, b) { return b - a; }).forEach(function (y) { YEARS.push([y, y]); });
  if (oldMax) YEARS.push(['starsze', oldMax + ' i starsze']);
  var year = 'all', q = '', shown = 12, PAGE = 12, preacher = '';
  var yb = $('years');
  YEARS.forEach(function (y) {
    var b = document.createElement('button'); b.type = 'button'; b.className = 'yr'; b.textContent = y[1]; b.setAttribute('data-y', y[0]); b.setAttribute('aria-pressed', y[0] === 'all');
    b.addEventListener('click', function () { year = y[0]; shown = preacher ? KZ_PAGE : PAGE; [].forEach.call(yb.children, function (c) { c.setAttribute('aria-pressed', c === b); }); render(); });
    yb.appendChild(b);
  });
  SERIES.forEach(function (s) {
    s._h = T.norm([s.title, s.speakers.join(' '), s.passages.join(' '), s.desc, s.sermons.map(function (e) { return e.title + ' ' + e.preacher + ' ' + e.passage; }).join(' '), s.year].join(' '));
  });
  $('q').addEventListener('input', function (e) { q = T.norm(e.target.value).trim(); shown = preacher ? KZ_PAGE : PAGE; render(); trSearch(e.target.value); });

  /* ---- wyszukiwanie w treści nauczań (transkrypcje, po stronie serwera) ---- */
  var trBox = $('tr-wyn'), trT = null, trReq = 0, ITEMS = {};
  (window.SCH_PLAYER_ITEMS || []).forEach(function (it) { ITEMS[it.id] = it; });
  function trEsc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function trFmt(s) { s = Math.max(0, Math.floor(s)); var h = Math.floor(s / 3600), m = Math.floor(s / 60) % 60, x = s % 60; return (h ? h + ':' + String(m).padStart(2, '0') : m) + ':' + String(x).padStart(2, '0'); }
  function trMark(txt, raw) {
    var MAP = { a: '[aą]', c: '[cć]', e: '[eę]', l: '[lł]', n: '[nń]', o: '[oó]', s: '[sś]', z: '[zźż]' };
    var out = trEsc(txt);
    raw.toLowerCase().split(/[^0-9a-ząćęłńóśźż]+/i).filter(function (w) { return w.length >= 2; }).forEach(function (w) {
      var src = w.normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/ł/g, 'l').split('').map(function (c) { return MAP[c] || c.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }).join('');
      try { out = out.replace(new RegExp('(' + src + ')', 'gi'), '<mark>$1</mark>'); } catch (e) {}
    });
    return out;
  }
  function trSearch(raw) {
    if (!trBox) return;
    clearTimeout(trT);
    raw = (raw || '').trim();
    if (raw.replace(/\s/g, '').length < 3) { trBox.hidden = true; trReq++; return; }
    trT = setTimeout(function () {
      var my = ++trReq;
      $('tr-wyn-info').textContent = 'Szukam w treści nauczań…'; trBox.hidden = false;
      fetch(trBox.getAttribute('data-api') + '&q=' + encodeURIComponent(raw)).then(function (r) { return r.json(); }).then(function (d) {
        if (my !== trReq) return;
        var w = d.wyniki || [];
        $('tr-wyn-info').textContent = w.length ? 'Liczba nauczań, w których pada „' + raw + '”: ' + w.length + (w.length >= 30 ? ' (pokazujemy 30 najnowszych)' : '') + '. Kliknij fragment, żeby obejrzeć od tego miejsca.' : 'W treści nauczań nie ma „' + raw + '”.';
        $('tr-wyn-list').innerHTML = w.map(function (x) {
          var it = ITEMS[x.id] || {};
          return '<li class="tr-hit"><p class="tr-hit-h"><b>' + trEsc(x.title) + '</b><span>' + trEsc([it.czesc && it.kind !== 'pojedyncze' ? x.series + ' · cz. ' + it.czesc : x.series, x.preacher, x.dateText].filter(Boolean).join(' · ')) + '</span></p><ul>' +
            x.trafienia.map(function (h) {
              var href = it.video ? 'https://www.youtube.com/watch?v=' + encodeURIComponent(it.video) + '&t=' + Math.floor(h.t) + 's' : '#';
              return '<li><a class="tr-hit-a" href="' + href + '" data-sch-play="watch" data-id="' + trEsc(x.id) + '" data-t="' + h.t + '" data-tr><span class="tr-hit-t">' + trFmt(h.t) + '</span> ' + trMark(h.tekst, raw) + '</a></li>';
            }).join('') + '</ul></li>';
        }).join('');
        var none = $('none'); if (none && w.length) none.textContent = 'Brak serii o takim tytule lub mówcy – zobacz niżej fragmenty nauczań, w których to pada.';
      }).catch(function () { if (my === trReq) trBox.hidden = true; });
    }, 350);
  }
  $('more').addEventListener('click', function () { shown += preacher ? KZ_PAGE : PAGE; render(true); });

  function hit(s, words) { // co pasuje poza tytułem serii (podpowiedź)
    if (!words.length) return '';
    var tn = T.norm(s.title);
    if (words.every(function (w) { return tn.indexOf(w) > -1; })) return '';
    for (var k = 0; k < s.sermons.length; k++) {
      var e = s.sermons[k], h = T.norm(e.title + ' ' + e.preacher + ' ' + e.passage);
      if (words.every(function (w) { return h.indexOf(w) > -1; })) return 'Pasuje: ' + (e.passage && words.some(function (w) { return T.norm(e.passage).indexOf(w) > -1; }) ? e.passage : e.title);
    }
    return '';
  }
  // Lista kaznodziejów pod filtrem lat: unikalni mówcy z kazań (bez pustych), alfabetycznie po nazwisku.
  var psel = $('kaznodzieja');
  function pkey(n) { var w = String(n).trim().split(/\s+/); return w[w.length - 1] + ' ' + n; }
  function hasPreacher(s, name) {
    if ((s.speakers || []).indexOf(name) > -1) return true;
    return (s.sermons || []).some(function (e) { return String(e.preacher || '').trim() === name; });
  }
  if (psel) {
    var names = {};
    SERIES.forEach(function (s) {
      (s.sermons || []).forEach(function (e) { var n = String(e.preacher || '').replace(/\s+/g, ' ').trim(); if (n) names[n] = 1; });
      (s.speakers || []).forEach(function (n) { n = String(n || '').replace(/\s+/g, ' ').trim(); if (n) names[n] = 1; });
    });
    Object.keys(names).sort(function (a, b) { return pkey(a).localeCompare(pkey(b), 'pl'); }).forEach(function (n) {
      var o = document.createElement('option'); o.value = n; o.textContent = n; psel.appendChild(o);
    });
    psel.addEventListener('change', function () { preacher = psel.value; shown = preacher ? KZ_PAGE : PAGE; render(); });
  }
  [$('res'), $('none')].forEach(function (box) { box.addEventListener('click', function (e) {
    if (!e.target.closest('[data-kz-reset]')) return;
    preacher = ''; if (psel) psel.value = ''; q = ''; $('q').value = ''; year = 'all';
    [].forEach.call(yb.children, function (c) { c.setAttribute('aria-pressed', c.getAttribute('data-y') === 'all'); });
    shown = PAGE; render(); trSearch('');
    if (psel) psel.focus();
  }); });

  /* ---- wybrany kaznodzieja: zamiast serii pokazujemy jego pojedyncze kazania (od najnowszych) ---- */
  var KZ_PAGE = 20;
  function inYear(s, e) {
    if (year === 'all') return true;
    if (year === 'starsze') return (+(e.date || '').slice(0, 4) || +s.year || 0) <= oldMax;
    return s.yearGroup === year;
  }
  function kzRow(x) {
    var s = x.s, e = x.e, id = s.id + ':' + e.n;
    var th = e.thumb ? '<img src="' + T.esc(e.thumb) + '" alt="" loading="lazy">' : '<span class="gradbg" style="--g:' + T.grad(s.id) + '"></span>';
    var meta = [e.dateText, e.dur, e.passage].filter(Boolean).map(T.esc).join(' · ');
    var seria = s.kind === 'pojedyncze' ? '<span class="kz-seria kz-single">Nauczanie bez serii</span>'
      : '<a class="kz-seria" href="' + window.SCH_LINKS.seria + '?s=' + encodeURIComponent(s.id) + '">Seria: ' + T.esc(s.title) + '</a>';
    var btn = '';
    if (e.video) btn += '<button type="button" class="btn btn-primary" data-sch-play="watch" data-id="' + T.esc(id) + '">Obejrzyj</button>';
    if (e.audio) btn += '<button type="button" class="btn btn-line" data-sch-play="listen" data-id="' + T.esc(id) + '">Posłuchaj</button>';
    if (!btn && e.url && e.url !== '#') btn = '<a class="btn btn-line" href="' + T.esc(e.url) + '" rel="noopener" target="_blank">Otwórz nagranie</a>';
    return '<li class="srow kz-row' + (e.video ? ' is-linked" data-sch-play="watch" data-id="' + T.esc(id) : '') + '"><span class="sth"' + (e.thumb ? ' style="--art:url(\'' + T.esc(e.thumb) + '\')"' : '') + '>' + th + (s.kind !== 'pojedyncze' && e.czesc ? '<span class="scz" aria-hidden="true">cz. ' + e.czesc + '</span>' : '') + '</span>' +
      '<div>' + (s.kind !== 'pojedyncze' && e.czesc ? '<p class="sr-only">' + T.esc(s.title) + ', część ' + e.czesc + '</p>' : '') + '<h3>' + T.esc(e.title) + '</h3><p class="sm">' + T.esc(e.preacher || preacher) + '</p><p class="sm">' + meta + '</p><p class="sm kz-sl">' + seria + '</p></div><span class="go">' + btn + '</span></li>';
  }
  function renderPreacher(words) {
    var all = [];
    SERIES.forEach(function (s) {
      (s.sermons || []).forEach(function (e) {
        if (String(e.preacher || '').replace(/\s+/g, ' ').trim() !== preacher || !inYear(s, e)) return;
        if (words.length) {
          var h = T.norm([e.title, e.preacher, e.passage, s.title, e.opis || ''].join(' '));
          if (!words.every(function (w) { return h.indexOf(w) > -1; })) return;
        }
        all.push({ s: s, e: e });
      });
    });
    all.sort(function (a, b) { return a.e.date < b.e.date ? 1 : a.e.date > b.e.date ? -1 : b.e.n - a.e.n; });
    $('sgrid').classList.add('kz-list');
    $('sgrid').setAttribute('data-sch-queue', '');
    $('sgrid').innerHTML = all.slice(0, shown).map(kzRow).join('');
    var n = all.length;
    var extra = [];
    if (year !== 'all') extra.push('rok:\u00a0' + (year === 'starsze' ? oldMax + '\u00a0i starsze' : year));
    if (q) extra.push('„' + $('q').value.trim() + '”');
    var reset = '<button type="button" class="kz-reset" data-kz-reset>Pokaż wszystkie serie</button>';
    $('res').innerHTML = n
      ? '<b class="kz-count">Kazania: ' + T.esc(preacher) + ' (' + n + ')</b>' + (extra.length ? ' <span class="kz-extra">· ' + T.esc(extra.join(' · ')) + '</span>' : '') + ' ' + reset
      : '<b class="kz-count">Kazania: ' + T.esc(preacher) + ' (0)</b> ' + reset;
    var none = $('none');
    none.hidden = n > 0;
    if (!n) none.innerHTML = 'Brak kazań kaznodziei ' + T.esc(preacher) + (extra.length ? ' dla wybranych filtrów (' + T.esc(extra.join(', ')) + ')' : '') + '. <button type="button" class="btn btn-line kz-none-reset" data-kz-reset>Wyczyść filtry</button>';
    $('more').parentNode.hidden = n <= shown;
    if (window.schReveal) window.schReveal($('sgrid'));
  }

  function render(keepFocus) {
    var words = q ? q.split(/\s+/) : [];
    if (preacher) { renderPreacher(words); return; }
    $('sgrid').classList.remove('kz-list'); $('sgrid').removeAttribute('data-sch-queue');
    var list = SERIES.filter(function (s) { return (year === 'all' || s.yearGroup === year) && (!preacher || hasPreacher(s, preacher)) && words.every(function (w) { return s._h.indexOf(w) > -1; }); });
    list.sort(function (a, b) {
      var ap = a.kind === 'pojedyncze', bp = b.kind === 'pojedyncze';
      if (ap !== bp) return ap ? 1 : -1;
      return 0;
    });
    var part = list.slice(0, shown);
    $('sgrid').innerHTML = part.map(function (s) {
      var h = hit(s, words);
      var badge = s.sample ? '<span class="ex">PRZYKŁAD</span>' : (s.kind === 'pojedyncze' ? '<span class="ex ex-single">Nauczanie bez serii</span>' : '');
      return '<li class="' + (s.kind === 'pojedyncze' ? 'is-single' : '') + '"><a href="' + window.SCH_LINKS.seria + '?s=' + encodeURIComponent(s.id) + '"><span class="cover"' + (s.cover ? ' style="--art:url(\'' + T.esc(s.cover) + '\')"' : '') + '>' + T.cover(s, true) + '<span class="yc">' + s.year + '</span>' + badge + '</span><span class="sb"><b>' + T.esc(s.title) + '</b><span>' + s.count + ' ' + T.plural(s.count, 'kazanie', 'kazania', 'kazań') + (T.spk(s) ? ' · ' + T.esc(T.spk(s)) : '') + '</span>' + (h ? '<span class="hit">' + T.esc(h) + '</span>' : '') + '</span></a></li>';
    }).join('');
    var nSer = list.filter(function (s) { return s.kind !== 'pojedyncze'; }).length;
    var nSing = list.length - nSer;
    var bits = [];
    if (nSer) bits.push(nSer + ' ' + T.plural(nSer, 'serię', 'serie', 'serii'));
    if (nSing) bits.push(nSing + ' ' + T.plural(nSing, 'zbiór nauczania bez serii', 'zbiory nauczania bez serii', 'zbiorów nauczania bez serii'));
    $('res').textContent = bits.length ? 'Znaleziono ' + bits.join(' i ') + (q ? ' dla „' + $('q').value.trim() + '”' : '') + '.' : '';
    $('none').hidden = list.length > 0;
    $('more').parentNode.hidden = list.length <= shown;
    if (window.schReveal) window.schReveal($('sgrid'));
  }
  render();
})();
