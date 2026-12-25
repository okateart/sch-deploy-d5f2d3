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
  function addCalHtml(e, compact) {
    var id = e && e.id, start = e && e.start;
    if (!id || !start || !/\d{1,2}:\d{2}/.test(start)) return '';
    var cal = window.SCH_CAL || {}, base = (cal.icsBase) || ((window.SCH_SITE && window.SCH_SITE.key) ? '/' + window.SCH_SITE.key + '/kalendarz/ics' : '/mokotow/kalendarz/ics');
    var href = base + '?id=' + encodeURIComponent(id) + '&d=' + encodeURIComponent(String(start).slice(0, 10));
    return '<details class="cal-add' + (compact ? ' cal-add-sm' : '') + '">' +
      '<summary class="btn btn-line">Dodaj do kalendarza</summary>' +
      '<div class="cal-add-menu" role="group" aria-label="Wybierz kalendarz">' +
      '<a href="' + esc(href) + '" download>Plik .ics (Apple, Outlook)</a>' +
      '<a href="' + esc(href + '&dest=google') + '" target="_blank" rel="noopener">Google Kalendarz</a>' +
      '</div></details>';
  }

  // wydarzenia dla tej strony: wspólne + tylko Mokotów (wpisy „tylko Ursynów” są odfiltrowane)
  var ev = (window.SCH_EVENTS || []).filter(function (e) { return true; }).map(function (e) { e.d = parse(e.start); e.e = parse(e.end); return e; });
  var CAL = window.SCH_CAL || {}, SHOWPAST = !!CAL.past, NOW = new Date();
  var today = new Date(); today.setHours(0, 0, 0, 0);

  /* ---------- kolory: wyróżnienie wydarzenia + domyślne zielenie (niedziele, święta) ----------
     Paleta (tło, tekst główny, metadane, obramowania) jest liczona na serwerze z kontrastem WCAG; tu tylko ją stosujemy. */
  var KOL = CAL.kol || {}, FEST = {};
  (KOL.swieta || []).forEach(function (x) { FEST[x] = 1; });
  var OKR = KOL.okr || {}, OKD = KOL.okd || {};
  function kv(p) { return p ? '--kb:' + p.bg + ';--kf:' + p.fg + ';--km:' + p.meta + ';--kl:' + p.line + (p.img ? ';--ki:url(&quot;' + String(p.img).replace(/["'()\s<>&]/g, encodeURIComponent) + '&quot;);--kio:' + (+p.op || 0) : '') : ''; }
  function kAttr(p, cls) { return p ? ' class="' + cls + ' kc' + (p.ciemne ? ' kc-dark' : '') + '" style="' + kv(p) + '"' : ' class="' + cls + '"'; }
  function dayPal(d, evs) {
    for (var i = 0; i < evs.length; i++) if (evs[i].kol) return evs[i].kol;
    if (FEST[key(d)] && KOL.sw) return KOL.sw;
    var oi = OKD[key(d)]; if (oi !== undefined && OKR[oi] && OKR[oi].pal) return OKR[oi].pal; // okresy: Adwent, Post, własne
    if (d.getDay() === 0 && KOL.nd) return KOL.nd;
    return null;
  }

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
      return '<article' + kAttr(e.kol, 'card ev-card') + '><button type="button" class="ev-card-hit" data-i="' + id(e) + '"><span class="im"><img src="' + e.img + '" alt="" loading="lazy"><span class="dbadge"><b>' + e.d.getDate() + '</b><span>' + MONS[e.d.getMonth()] + '</span></span></span>' +
        '<span class="cb"><b>' + esc(e.title) + '</b><span class="when">' + DOW[e.d.getDay()] + ', ' + timeRange(e) + ' · ' + esc(e.place) + '</span>' + (e.rytm ? '<span class="rytm">↻ ' + esc(e.rytm) + '</span>' : '') + (sc ? '<span class="chips">' + sc + '</span>' : '') + '</span></button>' +
        '<div class="ev-card-actions">' + addCalHtml(e, true) + '</div></article>';
    }).join('') : '<p class="cal-empty">Brak nadchodzących wydarzeń dla tego filtra.</p>';
  }

  /* ---------- okno szczegółów ---------- */
  var dlg = $('evd');
  function open(e) {
    $('evd-img').src = e.img; $('evd-img').alt = '';
    $('evd-title').textContent = e.title;
    var eb = dlg.querySelector('.evd-b'); if (eb) { eb.className = 'evd-b' + (e.kol ? ' kc' + (e.kol.ciemne ? ' kc-dark' : '') : ''); if (e.kol) eb.setAttribute('style', kv(e.kol).replace(/&quot;/g, '"')); else eb.removeAttribute('style'); }
    $('evd-when').textContent = dateLong(e) + ', ' + timeRange(e) + ' · ' + e.place;
    var ry = $('evd-rytm'); if (ry) { ry.textContent = e.rytm ? 'Powtarza się: ' + e.rytm : ''; ry.hidden = !e.rytm; }
    $('evd-desc').innerHTML = e.descHtml || ''; // HTML oczyszczony po stronie serwera (biała lista)
    $('evd-chips').innerHTML = e.scope === 'razem' ? scopeChip(e) : '<span class="chip">' + (e.scope === SITE ? 'Tylko ' + SNAME : LNAME[e.scope] || e.scope) + '</span>';
    var addBox = $('evd-add'); if (addBox) addBox.innerHTML = addCalHtml(e, false);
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
      var pal = dayPal(d, evs); if (pal) cls += ' kc' + (pal.ciemne ? ' kc-dark' : '');
      html += '<li class="' + cls + '" data-k="' + k + '"' + (pal ? ' style="' + kv(pal) + '"' : '') + '><span class="dn"><span class="sr-only">' + dateLong({ d: d }) + '</span><span aria-hidden="true">' + d.getDate() + '</span></span>';
      if (evs.length) {
        html += '<button type="button" class="cal-hit" data-day="' + k + '" aria-haspopup="true" aria-expanded="false" aria-label="' + esc(dateLong({ d: d }) + ': ' + evs.length + ' ' + plural(evs.length) + ': ' + evs.map(function (e) { return e.title + ' ' + hm(e); }).join(', ')) + '"></button>';
        html += '<span class="cps" aria-hidden="true">';
        evs.slice(0, 2).forEach(function (e) { html += '<span class="cp ' + scopeCls(e) + (e.kol ? ' kp' : '') + (e.e < NOW ? ' past' : '') + '"' + (e.kol ? ' style="' + kv(e.kol) + '"' : '') + '><i>' + hm(e) + '</i> ' + esc(e.title) + '</span>'; });
        if (evs.length > 2) html += '<span class="more-ev' + (evs.slice(2).every(function (e) { return e.e < NOW; }) ? ' past' : '') + '">+' + (evs.length - 2) + ' więcej</span>';
        html += '</span><span class="cds" aria-hidden="true">' + evs.slice(0, 3).map(function (e) { return '<span class="cd ' + scopeCls(e) + (e.e < NOW ? ' past' : '') + '"></span>'; }).join('') + (evs.length > 3 ? '<b>+' + (evs.length - 3) + '</b>' : '') + '</span>';
      }
      html += '</li>';
    }
    $('cal-grid').innerHTML = html;
    var lo = $('lg-okr'); if (lo) { // legenda okresów widocznych w tym miesiącu
      var seen = {}, lh = '';
      for (var dd = 1; dd <= 31; dd++) { var dt = new Date(y, m, dd); if (dt.getMonth() !== m) break; var oi = OKD[key(dt)]; if (oi !== undefined && OKR[oi] && !FEST[key(dt)] && !seen[oi]) { seen[oi] = 1; lh += '<span><i class="cd cd-sq" style="background:' + OKR[oi].pal.bg + '"></i> ' + esc(OKR[oi].nazwa) + '</span>'; } }
      lo.innerHTML = lh; lo.hidden = !lh;
    }
    var nn = $('cal-none'); if (nn) { nn.hidden = monthCount() > 0; nn.textContent = 'Brak wydarzeń w tym miesiącu' + (filter !== 'all' ? ' dla wybranego filtra' : '') + '.'; }
  }

  /* ---------- dymek z wydarzeniami dnia ---------- */
  var pop = $('cal-pop'), dayPanel = $('cal-day'), openBtn = null, pinned = false, hideT = null, showT = null;
  function inline() { return window.matchMedia('(max-width: 719px), (hover: none)').matches; }
  function dayHtml(k) {
    var evs = byDay[k] || []; if (!evs.length) return '';
    var d = evs[0].d;
    var title = DOW[d.getDay()].charAt(0).toUpperCase() + DOW[d.getDay()].slice(1) + ', ' + d.getDate() + ' ' + MONGEN[d.getMonth()];
    return '<div class="pv-bar"><h4 class="pv-h">' + title + '</h4><button type="button" class="cal-pop-x" aria-label="Zamknij">×</button></div>' + evs.map(function (e) {
      var sc = scopeChip(e), desc = (e.desc || '').replace(/\s+/g, ' ').trim(); if (desc.length > 150) desc = desc.slice(0, 147).replace(/\s+\S*$/, '') + '…';
      return '<article class="pv-ev ' + scopeCls(e) + '"><img src="' + esc(e.img) + '" alt="" loading="lazy" width="320" height="180"><div' + kAttr(e.kol, 'pv-b') + '>' +
        '<h5>' + esc(e.title) + '</h5><p class="pv-when">' + hm(e) + '–' + pad(e.e.getHours()) + ':' + pad(e.e.getMinutes()) + (e.place ? ' · ' + esc(e.place) : '') + '</p>' +
        (sc ? '<p class="chips">' + sc + '</p>' : '') + (desc ? '<p class="pv-d">' + esc(desc) + '</p>' : '') +
        '<div class="pv-actions"><button type="button" class="pv-more" data-i="' + id(e) + '">Szczegóły<span class="sr-only"> wydarzenia ' + esc(e.title) + '</span> →</button>' + addCalHtml(e, true) + '</div></div></article>';
    }).join('');
  }
  function setInteractive(on) {
    if (!pop) return;
    if (on) pop.classList.add('is-interactive');
    else pop.classList.remove('is-interactive');
  }
  function place(btn) {
    /* Dymek w luzie nad/pod rzędem (albo poza siatką). Nigdy z boku komórki i nigdy na sąsiednich dniach.
       Gdy mało miejsca, skracamy wysokość dymka, zamiast wsuwać go na siatkę. */
    var cellEl = btn.closest('.cal-day');
    var cell = cellEl.getBoundingClientRect();
    var days = grid ? [].slice.call(grid.querySelectorAll('.cal-day')) : [cellEl];
    var i = days.indexOf(cellEl);
    var rowEls = (i >= 0) ? days.slice(Math.floor(i / 7) * 7, Math.floor(i / 7) * 7 + 7) : [cellEl];
    var rowR = { top: cell.top, bottom: cell.bottom };
    rowEls.forEach(function (el) {
      var r = el.getBoundingClientRect();
      if (r.top < rowR.top) rowR.top = r.top;
      if (r.bottom > rowR.bottom) rowR.bottom = r.bottom;
    });
    var gridR = grid ? grid.getBoundingClientRect() : rowR;
    var vw = document.documentElement.clientWidth, vh = window.innerHeight, g = 10;
    pop.style.maxHeight = '';
    var w = pop.offsetWidth, h = pop.offsetHeight;
    var left = Math.min(Math.max(g, cell.left + cell.width / 2 - w / 2), Math.max(g, vw - w - g));
    function overlaps(top, height) {
      var box = { l: left, t: top, r: left + w, b: top + height }, n = 0;
      days.forEach(function (el) {
        if (el === cellEl) return;
        var r = el.getBoundingClientRect();
        if (!(r.right < box.l || r.left > box.r || r.bottom < box.t || r.top > box.b)) n++;
      });
      return n;
    }
    var slots = [
      { side: 'below', edge: rowR.bottom, dir: 1 },
      { side: 'above', edge: rowR.top, dir: -1 },
      { side: 'below-grid', edge: gridR.bottom, dir: 1 },
      { side: 'above-grid', edge: gridR.top, dir: -1 }
    ];
    var best = null, bestScore = 1e9;
    slots.forEach(function (s) {
      var room = s.dir > 0 ? (vh - g - (s.edge + g)) : (s.edge - g - g);
      if (room < 120) return;
      var usedH = Math.min(h, room);
      var top = s.dir > 0 ? s.edge + g : s.edge - g - usedH;
      if (top < g) { usedH -= (g - top); top = g; }
      if (usedH < 120) return;
      var o = overlaps(top, usedH);
      var score = o * 1000 + (s.side.indexOf('grid') >= 0 ? 20 : 0) + (s.dir < 0 ? 1 : 0) - usedH / 80;
      if (score < bestScore) { bestScore = score; best = { side: s.side, top: top, usedH: usedH }; }
    });
    if (!best) {
      var room = Math.max(120, vh - g - (rowR.bottom + g));
      best = { side: 'below', top: rowR.bottom + g, usedH: Math.min(h, room) };
    }
    /* Jeśli nadal nachodzi na inne dni, zsunąć na zewnątrz siatki (w prawo / w lewo). */
    if (overlaps(best.top, best.usedH)) {
      if (gridR.right + g + w <= vw - g) left = gridR.right + g;
      else if (gridR.left - g - w >= g) left = gridR.left - g - w;
    }
    pop.style.maxHeight = best.usedH + 'px';
    pop.style.left = left + 'px';
    pop.style.top = best.top + 'px';
    pop.setAttribute('data-side', best.side);
  }
  function showDay(btn, pin) {
    clearTimeout(hideT); clearTimeout(showT);
    /* Przypięty dymek zmienia się tylko po kliknięciu (albo Esc / × / klik poza). */
    if (pinned && !pin) return;
    var k = btn.getAttribute('data-day'), html = dayHtml(k); if (!html) return;
    if (openBtn && openBtn !== btn) { openBtn.setAttribute('aria-expanded', 'false'); var prev = openBtn.closest('.cal-day'); if (prev) prev.classList.remove('is-pinned'); }
    openBtn = btn; pinned = !!pin; btn.setAttribute('aria-expanded', 'true');
    [].forEach.call(document.querySelectorAll('.cal-day.sel, .cal-day.is-pinned'), function (c) { c.classList.remove('sel'); c.classList.remove('is-pinned'); });
    btn.closest('.cal-day').classList.add('sel');
    if (pinned) btn.closest('.cal-day').classList.add('is-pinned');
    var label = 'Wydarzenia: ' + (btn.getAttribute('aria-label') || '').split(':')[0];
    if (inline() || pinned) {
      /* Telefon bez zmian (panel pod siatką). Na pulpicie po kliknięciu też panel pod siatką — da się przewinąć bez przechodzenia przez inne dni. */
      setInteractive(false);
      pop.hidden = true;
      dayPanel.innerHTML = html; dayPanel.hidden = false; dayPanel.setAttribute('aria-label', label);
      var r = dayPanel.getBoundingClientRect();
      if (r.bottom > window.innerHeight || r.top < 0) dayPanel.scrollIntoView({ block: 'nearest', behavior: reduceMotion() ? 'auto' : 'smooth' });
    } else {
      dayPanel.hidden = true; pop.innerHTML = html; pop.hidden = false; pop.setAttribute('aria-label', label); place(btn); requestAnimationFrame(function () { if (openBtn === btn && !pop.hidden) place(btn); });
      setInteractive(false);
    }
  }
  function reduceMotion() { try { return window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) { return false; } }
  function closePop(refocus) {
    clearTimeout(hideT); clearTimeout(showT);
    if (pop) { pop.hidden = true; setInteractive(false); } if (dayPanel) dayPanel.hidden = true;
    [].forEach.call(document.querySelectorAll('.cal-day.sel'), function (c) { c.classList.remove('sel'); });
    if (openBtn) {
      openBtn.setAttribute('aria-expanded', 'false');
      var cell = openBtn.closest('.cal-day'); if (cell) cell.classList.remove('is-pinned');
      if (refocus && document.body.contains(openBtn)) openBtn.focus();
    }
    openBtn = null; pinned = false;
  }
  function softHide() { if (pinned) return; clearTimeout(hideT); hideT = setTimeout(function () { if (!pinned && !pop.matches(':hover') && !(pop.contains(document.activeElement))) closePop(); }, 300); }
  function inPopOrCorridor(x, y) {
    if (!openBtn || !pop || pop.hidden) return false;
    var c = openBtn.closest('.cal-day').getBoundingClientRect(), p = pop.getBoundingClientRect();
    if (x >= p.left && x <= p.right && y >= p.top && y <= p.bottom) return true;
    var left = Math.min(c.left, p.left) - 10, right = Math.max(c.right, p.right) + 10, top, bottom;
    if (p.bottom <= c.top + 10) { top = p.bottom; bottom = c.top; }
    else if (p.top >= c.bottom - 10) { top = c.bottom; bottom = p.top; }
    else if (p.right <= c.left + 10) { left = p.right; right = c.left; top = Math.min(c.top, p.top) - 10; bottom = Math.max(c.bottom, p.bottom) + 10; }
    else if (p.left >= c.right - 10) { left = c.right; right = p.left; top = Math.min(c.top, p.top) - 10; bottom = Math.max(c.bottom, p.bottom) + 10; }
    else { top = Math.min(c.top, p.top); bottom = Math.max(c.bottom, p.bottom); }
    return x >= left && x <= right && y >= top && y <= bottom;
  }

  var grid = $('cal-grid');
  grid.addEventListener('mouseover', function (x) {
    if (inline() || pinned) return;
    var b = x.target.closest('.cal-day.has'); if (!b) return;
    var btn = b.querySelector('.cal-hit');
    if (btn === openBtn && !pop.hidden) { clearTimeout(hideT); clearTimeout(showT); return; }
    clearTimeout(hideT); clearTimeout(showT);
    /* Podgląd: zwłoka, a gdy kursor idzie do dymka (korytarz) — nie przełączaj od razu. */
    var delay = (openBtn && !pop.hidden) ? 300 : 180;
    showT = setTimeout(function () { if (!pinned) showDay(btn, false); }, delay);
  });
  grid.addEventListener('mouseout', function (x) { if (inline() || pinned) return; var b = x.target.closest('.cal-day.has'); if (b && !b.contains(x.relatedTarget)) { clearTimeout(showT); softHide(); } });
  grid.addEventListener('focusin', function (x) { var btn = x.target.closest('.cal-hit'); if (btn && !inline() && !pinned) { showDay(btn, false); setInteractive(true); } });
  grid.addEventListener('focusout', function (x) { if (!inline() && !pinned && x.target.closest('.cal-hit') && !(x.relatedTarget && pop.contains(x.relatedTarget))) softHide(); });
  grid.addEventListener('click', function (x) {
    var btn = x.target.closest('.cal-hit'); if (!btn) return;
    if (openBtn === btn && pinned && !dayPanel.hidden) { closePop(); return; }
    showDay(btn, true);
  });
  function onCloseX(e) {
    var xbtn = e.target.closest('.cal-pop-x'); if (!xbtn) return;
    e.preventDefault(); e.stopPropagation(); closePop(true);
  }
  pop.addEventListener('click', onCloseX);
  dayPanel.addEventListener('click', onCloseX);
  pop.addEventListener('mouseenter', function () { clearTimeout(hideT); clearTimeout(showT); setInteractive(true); });
  pop.addEventListener('mouseleave', function () { if (!pinned) setInteractive(false); softHide(); });
  document.addEventListener('mousemove', function (e) {
    if (!openBtn || inline() || pinned) return;
    if (inPopOrCorridor(e.clientX, e.clientY)) { clearTimeout(hideT); clearTimeout(showT); }
    if (pop.hidden) return;
    var r = pop.getBoundingClientRect();
    var inside = e.clientX >= r.left && e.clientX <= r.right && e.clientY >= r.top && e.clientY <= r.bottom;
    if (!inside) return;
    setInteractive(true); clearTimeout(hideT);
  }, { passive: true });
  pop.addEventListener('focusout', function (x) { if (!pop.contains(x.relatedTarget) && x.relatedTarget !== openBtn) softHide(); });
  document.addEventListener('keydown', function (x) { if (x.key === 'Escape' && openBtn && !(dlg && dlg.open)) closePop(true); });
  document.addEventListener('click', function (x) {
    if (x.target.closest('.cal-add')) return;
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
  /* t518u: ?w=<wydarzenie>&d=RRRR-MM-DD (link ze strony głównej) – otwórz miesiąc tego terminu, podświetl dzień i pokaż szczegóły.
     Brak wydarzenia (usunięte, inna nazwa) – sam miesiąc z daty. */
  var Q = new URLSearchParams(location.search), qW = Q.get('w'), qD = Q.get('d'), qE = null;
  if (qD && /^\d{4}-\d{2}-\d{2}$/.test(qD)) {
    var qm = qD.split('-'), qM = +qm[0] * 12 + (+qm[1] - 1);
    if (qM >= minM && qM <= maxM) cur = qM;
    if (qW) for (var qi = 0; qi < idx.length; qi++) if (idx[qi].id === qW && key(idx[qi].d) === qD) { qE = idx[qi]; break; }
    if (!qE && qW) for (qi = 0; qi < idx.length; qi++) if (idx[qi].id === qW && idx[qi].d >= today) { qE = idx[qi]; break; }
    if (qE) cur = Math.min(Math.max(qE.d.getFullYear() * 12 + qE.d.getMonth(), minM), maxM);
  }
  renderUpcoming();
  render();
  if (qD) {
    var calBox = $('cal'); if (calBox && calBox.scrollIntoView) calBox.scrollIntoView({ block: 'start' });
    var qDay = qE ? key(qE.d) : qD, qCell = grid.querySelector('[data-k="' + qDay + '"]') || null;
    if (qCell) { var qLi = qCell.closest('.cal-day') || qCell; qLi.classList.add('sel'); }
    if (qE) open(qE);
  }
})();
