/* Menu mobilne, „Najbliższe wydarzenia”, kalendarz miesiąca z miniaturami i okno szczegółów.
   Dane: window.SCH_EVENTS (events-data.js). Pole scope = „Gdzie pokazać”: razem | mokotow | ursynow. */
(function () {
  var SITE = (window.SCH_SITE || {}).key || 'mokotow', SNAME = (window.SCH_SITE || {}).name || 'Mokotów', LNAME = { mokotow: 'Mokotów', ursynow: 'Ursynów' };
  var MON = ['styczeń','luty','marzec','kwiecień','maj','czerwiec','lipiec','sierpień','wrzesień','październik','listopad','grudzień'];
  var MONS = ['STY','LUT','MAR','KWI','MAJ','CZE','LIP','SIE','WRZ','PAŹ','LIS','GRU'];
  var DOW = ['niedziela','poniedziałek','wtorek','środa','czwartek','piątek','sobota'];
  var MONGEN = ['stycznia','lutego','marca','kwietnia','maja','czerwca','lipca','sierpnia','września','października','listopada','grudnia'];
  function $(id) { return document.getElementById(id); }
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function key(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); }
  function parse(s) { var m = s.match(/(\d+)-(\d+)-(\d+) (\d+):(\d+)/); return new Date(+m[1], m[2] - 1, +m[3], +m[4], +m[5]); }
  function esc(s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  // wydarzenia dla tej strony: wspólne + tylko Mokotów (wpisy „tylko Ursynów” są odfiltrowane)
  var ev = (window.SCH_EVENTS || []).filter(function (e) { return true; }).map(function (e) { e.d = parse(e.start); e.e = parse(e.end); return e; });
  var byDay = {};
  ev.forEach(function (e) { (byDay[key(e.d)] = byDay[key(e.d)] || []).push(e); });
  var CAL = window.SCH_CAL || {}, SHOWPAST = !!CAL.past, NOW = new Date();
  var today = new Date(); today.setHours(0, 0, 0, 0);

  function timeRange(e) { return pad(e.d.getHours()) + ':' + pad(e.d.getMinutes()) + '–' + pad(e.e.getHours()) + ':' + pad(e.e.getMinutes()); }
  function dateLong(e) { return DOW[e.d.getDay()] + ', ' + e.d.getDate() + ' ' + MONGEN[e.d.getMonth()] + ' ' + e.d.getFullYear(); }
  function chips(e) { return e.scope === 'razem' ? '<span class="chip chip-scope" title="Pokazuje się na Mokotowie i Ursynowie">Mokotów + Ursynów</span>' : ''; }
  var idx = ev.slice().sort(function (a, b) { return a.d - b.d; });
  function id(e) { return idx.indexOf(e); }

  // najbliższe: pierwsze wystąpienie każdego rodzaju wydarzenia, max 6 (różnorodność zamiast powtarzanych spotkań)
  var seen = {}, up = [];
  idx.forEach(function (e) { if (e.e >= NOW && !seen[e.title] && up.length < 6) { seen[e.title] = 1; up.push(e); } });
  up.sort(function (a, b) { return a.d - b.d; });
  $('upcoming').innerHTML = up.map(function (e) {
    return '<button type="button" class="card ev-card" data-i="' + id(e) + '"><span class="im"><img src="' + e.img + '" alt="" loading="lazy"><span class="dbadge"><b>' + e.d.getDate() + '</b><span>' + MONS[e.d.getMonth()] + '</span></span></span>' +
      '<span class="cb"><b>' + esc(e.title) + '</b><span class="when">' + DOW[e.d.getDay()] + ', ' + timeRange(e) + ' · ' + esc(e.place) + '</span>' + (e.scope === 'razem' ? '<span class="chips">' + chips(e) + '</span>' : '') + '</span></button>';
  }).join('');

  // okno szczegółów
  var dlg = $('evd');
  function open(e) {
    $('evd-img').src = e.img; $('evd-img').alt = '';
    $('evd-title').textContent = e.title;
    $('evd-when').textContent = dateLong(e) + ', ' + timeRange(e) + ' · ' + e.place;
    $('evd-desc').innerHTML = e.descHtml || ''; // HTML oczyszczony po stronie serwera (biała lista)
    $('evd-chips').innerHTML = e.scope === 'razem' ? chips(e) : '<span class="chip">' + (e.scope === SITE ? 'Tylko ' + SNAME : LNAME[e.scope] || e.scope) + '</span>';
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
  }
  document.addEventListener('click', function (x) {
    var b = x.target.closest('[data-i]'); if (b) open(idx[+b.getAttribute('data-i')]);
    if (x.target === dlg) dlg.close();
  });

  // kalendarz miesiąca
  if (!idx.length) { $('cal-grid').innerHTML = '<li class="cal-empty">Brak nadchodzących wydarzeń w kalendarzu.</li>'; $('upcoming').innerHTML = '<p class="cal-empty">Brak nadchodzących wydarzeń.</p>'; return; }
  var first = idx[0].d, last = idx[idx.length - 1].d;
  var nowM = today.getFullYear() * 12 + today.getMonth();
  // bez „minionych”: kalendarz zaczyna się od bieżącego miesiąca i nie da się cofnąć
  var minM = SHOWPAST ? first.getFullYear() * 12 + first.getMonth() : Math.min(nowM, first.getFullYear() * 12 + first.getMonth()), maxM = last.getFullYear() * 12 + last.getMonth();
  var cur = Math.min(Math.max(today.getFullYear() * 12 + today.getMonth(), minM), maxM);
  function render() {
    var y = Math.floor(cur / 12), m = cur % 12;
    $('cal-title').textContent = MON[m] + ' ' + y;
    $('cal-prev').disabled = cur <= minM; $('cal-next').disabled = cur >= maxM;
    var start = new Date(y, m, 1), off = (start.getDay() + 6) % 7; start.setDate(1 - off);
    var html = '';
    for (var i = 0; i < 42; i++) {
      var d = new Date(start); d.setDate(start.getDate() + i);
      if (i >= 35 && d.getMonth() !== m) break;
      var evs = byDay[key(d)] || [], cls = 'cal-day' + (d.getMonth() !== m ? ' out' : '') + ((d.getDay() === 0 || d.getDay() === 6) ? ' we' : '') + (d.getTime() === today.getTime() ? ' today' : '');
      html += '<li class="' + cls + '"><span class="dn"><span class="sr-only">' + dateLong({ d: d }) + '</span><span aria-hidden="true">' + d.getDate() + '</span></span>';
      evs.slice(0, 2).forEach(function (e) {
        html += '<button type="button" class="ce' + (e.e < NOW ? ' past' : '') + (e.scope === 'razem' ? ' sh' : '') + '" data-i="' + id(e) + '" aria-label="' + esc(e.title) + ', ' + pad(e.d.getHours()) + ':' + pad(e.d.getMinutes()) + (e.scope === 'razem' ? ', wspólne: Mokotów i Ursynów' : '') + '"><img src="' + e.img + '" alt="" loading="lazy"><span class="ct">' + esc(e.title) + '<i>' + pad(e.d.getHours()) + ':' + pad(e.d.getMinutes()) + '</i></span></button>';
      });
      if (evs.length > 2) html += '<span class="more-ev">+' + (evs.length - 2) + ' więcej</span>';
      html += '</li>';
    }
    $('cal-grid').innerHTML = html;
  }
  $('cal-prev').addEventListener('click', function () { if (cur > minM) { cur--; render(); } });
  $('cal-next').addEventListener('click', function () { if (cur < maxM) { cur++; render(); } });
  $('cal-today').addEventListener('click', function () { cur = Math.min(Math.max(today.getFullYear() * 12 + today.getMonth(), minM), maxM); render(); });
  render();
})();
