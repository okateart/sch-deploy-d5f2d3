/* Transmisja: odliczanie do startu (domyślnie niedziela 10:00, Europe/Warsaw) albo okno z transmisją YouTube w czasie nadawania (domyślnie 10:00–12:00).
   Dzień i godziny zmienia się w panelu (atrybuty data-day, data-start, data-end sekcji #transmisja).
   Iframe (youtube-nocookie) jest tworzony dopiero w czasie transmisji. Podgląd: ?live=1 wymusza stan „trwa”. */
(function () {
  var TZ = 'Europe/Warsaw';
  var sec = document.getElementById('transmisja');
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
  function setState(s) { if (sec.getAttribute('data-state') !== s) { sec.setAttribute('data-state', s); if (s === 'live') document.documentElement.setAttribute('data-live', ''); else document.documentElement.removeAttribute('data-live'); } }
  function setNum(id, v) { var el = document.getElementById(id); v = String(v); if (el.textContent === v) return; el.textContent = v; if (!el.hasAttribute('data-init')) { el.setAttribute('data-init', ''); return; } el.classList.remove('flip'); void el.offsetWidth; el.classList.add('flip'); }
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
    setNum('c-d', d);
    setNum('c-h', two(h));
    setNum('c-m', two(m));
    setNum('c-s', two(ss));
    var lab = sec.querySelectorAll('.count span');
    lab[0].textContent = plural(d, 'dzień', 'dni', 'dni');
    lab[1].textContent = plural(h, 'godzina', 'godziny', 'godzin');
    lab[2].textContent = plural(m, 'minuta', 'minuty', 'minut');
    lab[3].textContent = plural(ss, 'sekunda', 'sekundy', 'sekund');
    document.getElementById('c-when').textContent = 'Start: ' + new Date(t.at).toLocaleDateString('pl-PL', { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'long' }) + ', godz. ' + new Date(t.at).toLocaleTimeString('pl-PL', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
    if (m !== lastMin) { lastMin = m; document.getElementById('c-sr').textContent = 'Do transmisji: ' + d + ' ' + plural(d, 'dzień', 'dni', 'dni') + ', ' + h + ' godz., ' + m + ' min.'; }
  }
  tick(); setInterval(tick, 1000);
})();
