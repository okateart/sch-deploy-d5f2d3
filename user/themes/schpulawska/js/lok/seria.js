/* seria.html?s=<id>: opis, lista kazań, przycisk „Playlista na YouTube”. */
(function () {
  var L = window.SCH_LINKS, T = window.TL, SERIES = window.SCH_SERIES || [];
  var id = new URLSearchParams(location.search).get('s') || 'kwestia-zycia';
  var s = SERIES.filter(function (x) { return x.id === id; })[0] || SERIES.filter(function (x) { return x.id === 'kwestia-zycia'; })[0];
  var YT = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor" width="20" height="20"><path d="M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4A2.5 2.5 0 0 0 2.4 7.2C2 8.8 2 12 2 12s0 3.2.4 4.8a2.5 2.5 0 0 0 1.8 1.8C5.8 19 12 19 12 19s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8c.4-1.6.4-4.8.4-4.8s0-3.2-.4-4.8zM10 15V9l5.2 3z"/></svg>';
  document.title = s.title + ' – ' + (s.kind === 'pojedyncze' ? 'nauczanie bez serii' : 'seria nauczań') + ' – Społeczność Chrześcijańska Puławska, Mokotów';
  function playBtns(e) {
    var id = s.id + ':' + e.n;
    var out = '';
    if (e.video) out += '<button type="button" class="btn btn-primary" data-sch-play="watch" data-id="' + T.esc(id) + '">Obejrzyj</button>';
    if (e.audio) out += '<button type="button" class="btn btn-line" data-sch-play="listen" data-id="' + T.esc(id) + '">Posłuchaj</button>';
    return out;
  }
  /* Kolejność jak numeracja części: cz. 1 na górze (przy równym numerze starsze wyżej). „Nauczanie bez serii”: jak dotąd, od najnowszego. */
  function czBadge(s, e) {
    var c = e.czesc || 0;
    if (s.kind === 'pojedyncze' || !c) return '';
    return '<span class="scz" aria-hidden="true">cz. ' + c + '</span>';
  }
  function czLine(s, e) {
    var c = e.czesc || 0;
    if (s.kind === 'pojedyncze' || !c) return '';
    return '<p class="sr-only">' + T.esc(s.title) + ', część ' + c + '</p>';
  }
  var sorted = s.sermons.slice().sort(s.kind === 'pojedyncze'
    ? function (a, b) { return a.date < b.date ? 1 : a.date > b.date ? -1 : b.n - a.n; }
    : function (a, b) { return ((a.czesc || a.n) - (b.czesc || b.n)) || (a.date < b.date ? -1 : a.date > b.date ? 1 : a.n - b.n); });
  var rows = sorted.map(function (e) {
    var th = e.thumb ? '<img src="' + T.esc(e.thumb) + '" alt="">' : '<span class="gradbg" style="--g:' + T.grad(s.id) + '"></span>';
    var meta = [e.dateText, e.dur, e.passage].filter(Boolean).map(T.esc).join(' · ');
    var id = s.id + ':' + e.n;
    var btn = playBtns(e);
    var canWatch = !!e.video;
    return '<li class="srow' + (canWatch ? ' is-linked' : '') + '"' + (canWatch ? ' data-sch-play="watch" data-id="' + T.esc(id) + '"' : '') + '><span class="sth"' + (e.thumb ? ' style="--art:url(\'' + T.esc(e.thumb) + '\')"' : '') + '>' + th + '<span class="n">' + (e.thumb ? '' : '#' + e.n) + '</span>' + czBadge(s, e) + '</span><div>' + czLine(s, e) + '<h3>' + T.esc(e.title) + '</h3><p class="sm">' + T.esc(e.preacher) + '</p><p class="sm">' + meta + '</p>' + (e.opis ? '<p class="srow-opis">' + T.esc(e.opis) + '</p>' : '') + '</div><span class="go">' + btn + '</span></li>';
  }).join('');
  var descHtml = s.descHtml ? s.descHtml : '';
  function notSelf(x) { return x.id !== s.id; }
  var regular = SERIES.filter(function (x) { return notSelf(x) && x.kind !== 'pojedyncze'; });
  var singles = SERIES.filter(function (x) { return notSelf(x) && x.kind === 'pojedyncze'; });
  var others = regular.filter(function (x) { return x.yearGroup === s.yearGroup; }).slice(0, 4);
  if (others.length < 4) others = others.concat(regular.filter(function (x) { return others.indexOf(x) < 0; }).slice(0, 4 - others.length));
  if (others.length < 4) others = others.concat(singles.slice(0, 4 - others.length));
  document.getElementById('seria-root').innerHTML =
    '<nav class="crumbs" aria-label="Okruszki"><a href="' + L.home + '">Strona główna</a> › <a href="' + L.nauczanie + '">Nauczanie</a> › <a href="' + L.nauczanie + '#serie">Serie nauczań</a> › <span aria-current="page">' + T.esc(s.title) + '</span></nav>' +
    '<div class="sr-box"><div class="sr-cover"><div class="cover"' + (s.cover ? ' style="--art:url(\'' + T.esc(s.cover) + '\')"' : '') + '>' + T.cover(s) + '</div></div><div><p class="eyebrow">' + (s.kind === 'pojedyncze' ? 'Nauczanie bez serii' : 'Seria nauczań') + ' · ' + s.year + '</p><h1>' + T.esc(s.title) + '</h1>' +
    '<p class="sr-meta"><span class="chip">' + s.count + ' ' + T.plural(s.count, 'kazanie', 'kazania', 'kazań') + '</span>' + (s.sample ? '<span class="chip chip-hi" title="Dane przykładowe">PRZYKŁAD</span>' : '') + '</p>' +
    (descHtml ? '<div class="sr-desc">' + descHtml + '</div>' : '') + (s.speakers.length ? '<p class="sr-spk">Mówcy: ' + s.speakers.map(T.esc).join(', ') + '</p>' : '') +
    '<div class="row">' + (s.playlist && s.playlist !== '#' ? '<a class="btn btn-primary" href="' + T.esc(s.playlist) + '" rel="noopener" target="_blank">' + YT + ' Playlista na YouTube</a>' : '') + '<a class="btn btn-line" href="' + L.nauczanie + '#serie">← Wszystkie serie</a></div></div></div>' +
    '<h2 class="sr-h">' + (s.kind === 'pojedyncze' ? 'Nauczania' : 'Nauczania w serii') + '</h2><ul class="sr-list" data-sch-queue>' + rows + '</ul>' +
    '<div class="sr-others"><h2 class="sr-h">Inne serie</h2><ul class="sgrid">' + others.map(function (x) {
      return '<li><a href="' + L.seria + '?s=' + encodeURIComponent(x.id) + '"><span class="cover">' + T.cover(x, true) + '<span class="yc">' + x.year + '</span>' + (x.sample ? '<span class="ex">PRZYKŁAD</span>' : (x.kind === 'pojedyncze' ? '<span class="ex ex-single">Nauczanie bez serii</span>' : '')) + '</span><span class="sb"><b>' + T.esc(x.title) + '</b><span>' + x.count + ' ' + T.plural(x.count, 'kazanie', 'kazania', 'kazań') + '</span></span></a></li>'; }).join('') + '</ul></div>';
  if (window.schReveal) window.schReveal(document.getElementById('seria-root'));
  /* Klik w wiersz (poza przyciskami) otwiera odtwarzacz — obsługuje to player.js przez data-sch-play na <li>. */
})();
