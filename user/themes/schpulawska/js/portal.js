/* Transmisja: odliczanie do startu (domyślnie niedziela 10:00, Europe/Warsaw) albo okno z transmisją YouTube w czasie nadawania (domyślnie 10:00–12:00).
   Dzień i godziny zmienia się w panelu (atrybuty data-day, data-start, data-end sekcji #transmisja).
   Iframe (youtube-nocookie) jest tworzony dopiero w czasie transmisji. Podgląd: ?live=1 wymusza stan „trwa”. */
(function () {
  var TZ = 'Europe/Warsaw';
  var sec = document.getElementById('transmisja');
  if (!sec) return; // t426u: blok można ukryć w panelu
  var KLAPKI = sec.getAttribute('data-zegar') === 'klapki';
  var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  var U = {}; try { U = JSON.parse(sec.getAttribute('data-u') || '{}') || {}; } catch (e) {}
  /* split-flap jak na /mokotow (js/lok/stream.js) */
  function half(cls, ch) { return '<span class="flap-half ' + cls + '"><i>' + ch + '</i></span>'; }
  function flapHtml(ch) { return '<span class="flap-ch" data-ch="' + ch + '">' + half('flap-top st-top', ch) + half('flap-bot st-bot', ch) + '</span>'; }
  function flapFinish(n) { if (n._t) { clearTimeout(n._t); n._t = 0; } var ch = n.getAttribute('data-ch'); n.querySelector('.st-top i').textContent = ch; n.querySelector('.st-bot i').textContent = ch; n.querySelectorAll('.fl').forEach(function (f) { f.remove(); }); }
  function setNum(id, v) {
    var el = document.getElementById(id); v = String(v);
    if (!KLAPKI) { if (el.textContent !== v) el.textContent = v; return; }
    var cur = el.getAttribute('data-val'); if (cur === v) return;
    if (!el.querySelector('.flap-ch') || (cur && cur.length !== v.length)) { el.innerHTML = v.split('').map(flapHtml).join(''); el.setAttribute('data-val', v); return; }
    var nodes = el.querySelectorAll('.flap-ch'), anim = !reduced && !document.hidden;
    for (var i = 0; i < nodes.length; i++) {
      var n = nodes[i], nw = v.charAt(i); flapFinish(n);
      var old = n.getAttribute('data-ch'); if (old === nw) continue;
      n.setAttribute('data-ch', nw);
      if (!anim) { flapFinish(n); continue; }
      n.querySelector('.st-top i').textContent = nw;
      n.insertAdjacentHTML('beforeend', half('flap-top fl fl-top', old) + half('flap-bot fl fl-bot', nw));
      n._t = setTimeout((function (x) { return function () { x._t = 0; flapFinish(x); }; })(n), 620);
    }
    el.setAttribute('data-val', v);
  }
  function hm(v, def) { var m = /^(\d{1,2})[:.](\d{2})$/.exec(String(v || '').trim()); return m ? Math.min(23, +m[1]) * 60 + Math.min(59, +m[2]) : def; }
  var dayAttr = parseInt(sec.getAttribute('data-day'), 10);
  var DAY = (dayAttr >= 0 && dayAttr <= 6) ? dayAttr : 0;   // 0 = niedziela
  var START = hm(sec.getAttribute('data-start'), 600), END = hm(sec.getAttribute('data-end'), 720); // minuty od północy
  if (END <= START) END = START + 120;
  var channel = sec.getAttribute('data-channel');
  var fmt = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });
  function wall(t) { // „ścienny” czas Warszawy zapisany jako UTC
    var p = {}; fmt.formatToParts(new Date(t)).forEach(function (x) { p[x.type] = +x.value; });
    return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);
  }
  function target(now) {
    var w = wall(now), d = new Date(w), dow = d.getUTCDay(), mod = d.getUTCHours() * 60 + d.getUTCMinutes();
    var live = dow === DAY && mod >= START && mod < END;
    var days = (DAY - dow + 7) % 7;
    if (days === 0 && mod >= END) days = 7;
    var tw = Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() + days, Math.floor(START / 60), START % 60, 0);
    var guess = now + (tw - w), inst = tw - (wall(guess) - Math.floor(guess / 1000) * 1000);
    return { live: live, at: inst, today: days === 0 };
  }
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function plural(n, a, b, c) { return n === 1 ? a : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 10 || n % 100 >= 20)) ? b : c; }
  var forced = new URLSearchParams(location.search).get('live') === '1';
  var embedded = false, lastMin = -1;
  function setState(s) { if (sec.getAttribute('data-state') !== s) sec.setAttribute('data-state', s); }
  function embed() {
    if (embedded) return; embedded = true;
    var f = document.createElement('iframe');
    f.src = 'https://www.youtube-nocookie.com/embed/live_stream?channel=' + encodeURIComponent(channel);
    f.title = 'Transmisja nabożeństwa na żywo – kanał SCh Puławska na YouTube';
    f.allow = 'accelerometer; autoplay; encrypted-media; picture-in-picture; fullscreen';
    f.allowFullscreen = true; f.referrerPolicy = 'strict-origin-when-cross-origin';
    document.getElementById('player').appendChild(f);
  }
  function tick() {
    var now = Date.now(), t = target(now);
    if (forced || t.live) { setState('live'); embed(); return; }
    setState('wait');
    var s = Math.max(0, Math.floor((t.at - now) / 1000));
    var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), ss = s % 60;
    setNum('c-d', d); setNum('c-h', two(h)); setNum('c-m', two(m)); setNum('c-s', two(ss));
    var lab = sec.querySelectorAll('.count > div > span');
    lab[0].textContent = U.d || plural(d, 'dzień', 'dni', 'dni');
    lab[1].textContent = U.h || plural(h, 'godzina', 'godziny', 'godzin');
    lab[2].textContent = U.m || plural(m, 'minuta', 'minuty', 'minut');
    lab[3].textContent = U.s || plural(ss, 'sekunda', 'sekundy', 'sekund');
    var cw = document.getElementById('c-when');
    if (cw) cw.textContent = 'Start: ' + new Date(t.at).toLocaleDateString('pl-PL', { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'long' }) + ', godz. ' + new Date(t.at).toLocaleTimeString('pl-PL', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
    if (m !== lastMin) { lastMin = m; document.getElementById('c-sr').textContent = 'Do transmisji: ' + d + ' ' + plural(d, 'dzień', 'dni', 'dni') + ', ' + h + ' godz., ' + m + ' min.'; }
  }
  tick(); setInterval(tick, 1000);
})();
