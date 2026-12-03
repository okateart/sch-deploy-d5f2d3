/* Kalendarz (strona /kalendarz): „Najbliższe wydarzenia”, siatka miesiąca bez zdjęć, dymek z wydarzeniami dnia
   (zdjęcie, godzina, miejsce, opis) po najechaniu / fokusie / dotknięciu, filtr lokalizacji i okno szczegółów.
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
  var CAL = window.SCH_CAL || {}, SHOWPAST = !!CAL.past, NOW = new Date();
  var today = new Date(); today.setHours(0, 0, 0, 0);

  function timeRange(e) { return pad(e.d.getHours()) + ':' + pad(e.d.getMinutes()) + '–' + pad(e.e.getHours()) + ':' + pad(e.e.getMinutes()); }
  function dateLong(e) { return DOW[e.d.getDay()] + ', ' + e.d.getDate() + ' ' + MONGEN[e.d.getMonth()] + ' ' + e.d.getFullYear(); }
  function chips(e) { return e.scope === 'razem' ? '<span class="chip chip-scope" title="Pokazuje się na Mokotowie i Ursynowie">Mokotów + Ursynów</span>' : ''; }
  var idx = ev.slice().sort(function (a, b) { return a.d - b.d; });
  function id(e) { return idx.indexOf(e); }

  if (!idx.length) { $('cal-grid').innerHTML = '<li class="cal-empty">Brak nadchodzących wydarzeń w kalendarzu.</li>'; $('upcoming').innerHTML = '<p class="cal-empty">Brak nadchodzących wydarzeń.</p>'; return; }

  /* ---------- filtr lokalizacji ---------- */
  // Wydarzenie „razem” należy do obu lokalizacji; „mokotow”/„ursynow” tylko do jednej. Filtr ma sens tylko wtedy, gdy na stronie są
  // dane o drugiej lokalizacji (serwer wysyła je wyłącznie przy ustawieniu „Pokazuj też wydarzenia z innej lokalizacji”).
  var OTHER = SITE === 'mokotow' ? 'ursynow' : 'mokotow';
  var hasOther = idx.some(function (e) { return e.scope === OTHER; });
  var filter = 'all'; // domyślnie wszystko, co ustawienie lokalizacji pozwala pokazać
  function visible(e) { return filter === 'all' || e.scope === 'razem' || e.scope === filter; }
  function scopeChip(e) {
    if (e.scope === 'razem') return '<span class="chip chip-scope" title="Pokazuje się na Mokotowie i Ursynowie">Mokotów + Ursynów</span>';
    if (e.scope !== SITE) return '<span class="chip chip-other">Tylko ' + (LNAME[e.scope] || esc(e.scope)) + '</span>';
    return '';
  }
  function scopeCls(e) { return e.scope === 'razem' ? 'sc-razem' : (e.scope === SITE ? 'sc-own' : 'sc-other'); }
  function scopeText(e) { return e.scope === 'razem' ? 'wspólne: Mokotów i Ursynów' : 'tylko ' + (LNAME[e.scope] || e.scope); }

  var fbox = $('cal-filter');
  if (fbox && hasOther) {
    fbox.hidden = false;
    fbox.addEventListener('click', function (x) {
      var b = x.target.closest('button[data-f]'); if (!b) return;
      filter = b.getAttribute('data-f');
      [].forEach.call(fbox.querySelectorAll('button[data-f]'), function (o) { o.setAttribute('aria-pressed', o === b ? 'true' : 'false'); });
      closePop(); renderUpcoming(); render();
      var st = $('cal-status'); if (st) st.textContent = 'Filtr: ' + b.textContent.trim() + '. Wydarzeń w tym miesiącu: ' + monthCount() + '.';
    });
  } else if (fbox) { fbox.hidden = true; }
  var lgOther = $('lg-other'); if (lgOther) { lgOther.hidden = !hasOther; lgOther.textContent = 'tylko ' + LNAME[OTHER]; }

  /* ---------- najbliższe wydarzenia (lista) ---------- */
  function renderUpcoming() {
    var seen = {}, up = [];
    idx.forEach(function (e) { if (visible(e) && e.e >= NOW && !seen[e.title] && up.length < 6) { seen[e.title] = 1; up.push(e); } });
    up.sort(function (a, b) { return a.d - b.d; });
    $('upcoming').innerHTML = up.length ? up.map(function (e) {
      var sc = scopeChip(e);
      return '<button type="button" class="card ev-card" data-i="' + id(e) + '"><span class="im"><img src="' + e.img + '" alt="" loading="lazy"><span class="dbadge"><b>' + e.d.getDate() + '</b><span>' + MONS[e.d.getMonth()] + '</span></span></span>' +
        '<span class="cb"><b>' + esc(e.title) + '</b><span class="when">' + DOW[e.d.getDay()] + ', ' + timeRange(e) + ' · ' + esc(e.place) + '</span>' + (sc ? '<span class="chips">' + sc + '</span>' : '') + '</span></button>';
    }).join('') : '<p class="cal-empty">Brak nadchodzących wydarzeń dla tego filtra.</p>';
  }

  /* ---------- okno szczegółów ---------- */
  var dlg = $('evd');
  function open(e) {
    $('evd-img').src = e.img; $('evd-img').alt = '';
    $('evd-title').textContent = e.title;
    $('evd-when').textContent = dateLong(e) + ', ' + timeRange(e) + ' · ' + e.place;
    $('evd-desc').innerHTML = e.descHtml || ''; // HTML oczyszczony po stronie serwera (biała lista)
    $('evd-chips').innerHTML = e.scope === 'razem' ? scopeChip(e) : '<span class="chip">' + (e.scope === SITE ? 'Tylko ' + SNAME : LNAME[e.scope] || e.scope) + '</span>';
    if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
  }

  /* ---------- siatka miesiąca ---------- */
  var first = idx[0].d, last = idx[idx.length - 1].d;
  var nowM = today.getFullYear() * 12 + today.getMonth();
  // bez „minionych”: kalendarz zaczyna się od bieżącego miesiąca i nie da się cofnąć
  var minM = SHOWPAST ? first.getFullYear() * 12 + first.getMonth() : Math.min(nowM, first.getFullYear() * 12 + first.getMonth()), maxM = last.getFullYear() * 12 + last.getMonth();
  var cur = Math.min(Math.max(nowM, minM), maxM);
  var byDay = {};
  function index() { byDay = {}; idx.forEach(function (e) { if (visible(e)) (byDay[key(e.d)] = byDay[key(e.d)] || []).push(e); }); }
  function monthCount() { var n = 0, y = Math.floor(cur / 12), m = cur % 12; idx.forEach(function (e) { if (visible(e) && e.d.getFullYear() === y && e.d.getMonth() === m) n++; }); return n; }
  function plural(n) { return n === 1 ? 'wydarzenie' : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14) ? 'wydarzenia' : 'wydarzeń'); }
  function hm(e) { return pad(e.d.getHours()) + ':' + pad(e.d.getMinutes()); }

  function render() {
    index();
    var y = Math.floor(cur / 12), m = cur % 12;
    $('cal-title').textContent = MON[m] + ' ' + y;
    $('cal-prev').disabled = cur <= minM; $('cal-next').disabled = cur >= maxM;
    var start = new Date(y, m, 1), off = (start.getDay() + 6) % 7; start.setDate(1 - off);
    var html = '';
    for (var i = 0; i < 42; i++) {
      var d = new Date(start); d.setDate(start.getDate() + i);
      if (i >= 35 && d.getMonth() !== m) break;
      var k = key(d), evs = byDay[k] || [], cls = 'cal-day' + (d.getMonth() !== m ? ' out' : '') + ((d.getDay() === 0 || d.getDay() === 6) ? ' we' : '') + (d.getTime() === today.getTime() ? ' today' : '') + (evs.length ? ' has' : '');
      html += '<li class="' + cls + '" data-k="' + k + '"><span class="dn"><span class="sr-only">' + dateLong({ d: d }) + '</span><span aria-hidden="true">' + d.getDate() + '</span></span>';
      if (evs.length) {
        html += '<button type="button" class="cal-hit" data-day="' + k + '" aria-haspopup="true" aria-expanded="false" aria-label="' + esc(dateLong({ d: d }) + ': ' + evs.length + ' ' + plural(evs.length) + ': ' + evs.map(function (e) { return e.title + ' ' + hm(e); }).join(', ')) + '"></button>';
        html += '<span class="cps" aria-hidden="true">';
        evs.slice(0, 2).forEach(function (e) { html += '<span class="cp ' + scopeCls(e) + (e.e < NOW ? ' past' : '') + '"><i>' + hm(e) + '</i> ' + esc(e.title) + '</span>'; });
        if (evs.length > 2) html += '<span class="more-ev">+' + (evs.length - 2) + ' więcej</span>';
        html += '</span><span class="cds" aria-hidden="true">' + evs.slice(0, 4).map(function (e) { return '<span class="cd ' + scopeCls(e) + '"></span>'; }).join('') + (evs.length > 4 ? '<b>+</b>' : '') + '</span>';
      }
      html += '</li>';
    }
    $('cal-grid').innerHTML = html;
    var nn = $('cal-none'); if (nn) { nn.hidden = monthCount() > 0; nn.textContent = 'Brak wydarzeń w tym miesiącu' + (filter !== 'all' ? ' dla wybranego filtra' : '') + '.'; }
  }

  /* ---------- dymek z wydarzeniami dnia ---------- */
  var pop = $('cal-pop'), dayPanel = $('cal-day'), openBtn = null, pinned = false, hideT = null, showT = null;
  function inline() { return window.matchMedia('(max-width: 719px), (hover: none)').matches; }
  function dayHtml(k) {
    var evs = byDay[k] || []; if (!evs.length) return '';
    var d = evs[0].d;
    return '<h4 class="pv-h">' + DOW[d.getDay()].charAt(0).toUpperCase() + DOW[d.getDay()].slice(1) + ', ' + d.getDate() + ' ' + MONGEN[d.getMonth()] + '</h4>' + evs.map(function (e) {
      var sc = scopeChip(e), desc = (e.desc || '').replace(/\s+/g, ' ').trim(); if (desc.length > 150) desc = desc.slice(0, 147).replace(/\s+\S*$/, '') + '…';
      return '<article class="pv-ev ' + scopeCls(e) + '"><img src="' + esc(e.img) + '" alt="" loading="lazy" width="320" height="180"><div class="pv-b">' +
        '<h5>' + esc(e.title) + '</h5><p class="pv-when">' + hm(e) + '–' + pad(e.e.getHours()) + ':' + pad(e.e.getMinutes()) + (e.place ? ' · ' + esc(e.place) : '') + '</p>' +
        (sc ? '<p class="chips">' + sc + '</p>' : '') + (desc ? '<p class="pv-d">' + esc(desc) + '</p>' : '') +
        '<button type="button" class="pv-more" data-i="' + id(e) + '">Szczegóły<span class="sr-only"> wydarzenia ' + esc(e.title) + '</span> →</button></div></article>';
    }).join('');
  }
  function place(btn) {
    var cell = btn.closest('.cal-day').getBoundingClientRect(), vw = document.documentElement.clientWidth, vh = window.innerHeight, w = pop.offsetWidth, h = pop.offsetHeight, g = 8, left, top;
    if (cell.right + g + w <= vw - g) left = cell.right + g;
    else if (cell.left - g - w >= g) left = cell.left - g - w;
    else left = Math.min(Math.max(g, cell.left + cell.width / 2 - w / 2), vw - w - g);
    var sideways = left >= cell.right || left + w <= cell.left;
    top = sideways ? cell.top : (cell.bottom + g + h <= vh - g ? cell.bottom + g : cell.top - g - h);
    top = Math.min(Math.max(g, top), Math.max(g, vh - h - g));
    pop.style.left = left + 'px'; pop.style.top = top + 'px';
  }
  function showDay(btn, pin) {
    clearTimeout(hideT); clearTimeout(showT);
    var k = btn.getAttribute('data-day'), html = dayHtml(k); if (!html) return;
    if (openBtn && openBtn !== btn) openBtn.setAttribute('aria-expanded', 'false');
    openBtn = btn; pinned = !!pin; btn.setAttribute('aria-expanded', 'true');
    [].forEach.call(document.querySelectorAll('.cal-day.sel'), function (c) { c.classList.remove('sel'); });
    btn.closest('.cal-day').classList.add('sel');
    if (inline()) {
      pop.hidden = true; dayPanel.innerHTML = html; dayPanel.hidden = false;
      var r = dayPanel.getBoundingClientRect(); if (r.bottom > window.innerHeight || r.top < 0) dayPanel.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
    } else {
      dayPanel.hidden = true; pop.innerHTML = html; pop.hidden = false; pop.setAttribute('aria-label', 'Wydarzenia: ' + btn.getAttribute('aria-label').split(':')[0]); place(btn);
    }
  }
  function closePop(refocus) {
    clearTimeout(hideT); clearTimeout(showT);
    if (pop) pop.hidden = true; if (dayPanel) dayPanel.hidden = true;
    [].forEach.call(document.querySelectorAll('.cal-day.sel'), function (c) { c.classList.remove('sel'); });
    if (openBtn) { openBtn.setAttribute('aria-expanded', 'false'); if (refocus && document.body.contains(openBtn)) openBtn.focus(); }
    openBtn = null; pinned = false;
  }
  function softHide() { if (pinned) return; clearTimeout(hideT); hideT = setTimeout(function () { if (!pinned && !pop.matches(':hover') && !(pop.contains(document.activeElement))) closePop(); }, 220); }

  var grid = $('cal-grid');
  grid.addEventListener('mouseover', function (x) { if (inline()) return; var b = x.target.closest('.cal-day.has'); if (!b) return; var btn = b.querySelector('.cal-hit'); if (btn === openBtn && !pop.hidden) { clearTimeout(hideT); return; } clearTimeout(showT); showT = setTimeout(function () { showDay(btn, false); }, 90); });
  grid.addEventListener('mouseout', function (x) { if (inline()) return; var b = x.target.closest('.cal-day.has'); if (b && !b.contains(x.relatedTarget)) { clearTimeout(showT); softHide(); } });
  grid.addEventListener('focusin', function (x) { var btn = x.target.closest('.cal-hit'); if (btn && !inline()) showDay(btn, false); });
  grid.addEventListener('focusout', function (x) { if (!inline() && x.target.closest('.cal-hit') && !(x.relatedTarget && pop.contains(x.relatedTarget))) softHide(); });
  grid.addEventListener('click', function (x) {
    var btn = x.target.closest('.cal-hit'); if (!btn) return;
    if (openBtn === btn && pinned && (inline() ? !dayPanel.hidden : !pop.hidden)) { closePop(); return; }
    showDay(btn, true);
  });
  pop.addEventListener('mouseenter', function () { clearTimeout(hideT); });
  pop.addEventListener('mouseleave', softHide);
  pop.addEventListener('focusout', function (x) { if (!pop.contains(x.relatedTarget) && x.relatedTarget !== openBtn) softHide(); });
  document.addEventListener('keydown', function (x) { if (x.key === 'Escape' && openBtn && !(dlg && dlg.open)) closePop(true); });
  document.addEventListener('click', function (x) {
    var m = x.target.closest('[data-i]'); if (m) { open(idx[+m.getAttribute('data-i')]); return; }
    if (x.target === dlg) { dlg.close(); return; }
    if (openBtn && !x.target.closest('#cal-pop, #cal-day, .cal-hit')) closePop();
  });
  // przy przewijaniu dymek podąża za dniem (a gdy dzień wyjedzie poza ekran – zamyka się)
  window.addEventListener('scroll', function () {
    if (!openBtn || inline() || pop.hidden) return;
    var r = openBtn.getBoundingClientRect(); if (r.bottom < 0 || r.top > window.innerHeight) closePop(); else place(openBtn);
  }, { passive: true });
  pop.addEventListener('load', function () { if (openBtn && !pop.hidden) place(openBtn); }, true);
  window.addEventListener('resize', function () { closePop(); });

  $('cal-prev').addEventListener('click', function () { if (cur > minM) { cur--; closePop(); render(); } });
  $('cal-next').addEventListener('click', function () { if (cur < maxM) { cur++; closePop(); render(); } });
  $('cal-today').addEventListener('click', function () { cur = Math.min(Math.max(nowM, minM), maxM); closePop(); render(); });
  renderUpcoming();
  render();
})();
