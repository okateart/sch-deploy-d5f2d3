/* Transmisja: odliczanie (tygodniowo albo jednorazowo, Europe/Warsaw) i okno YouTube.
   Style zegara: klapkowy, cyfrowy, minimalny, kafelki. ?live=1 wymusza stan „trwa”. */
(function () {
  var TZ = 'Europe/Warsaw';
  var sec = document.getElementById('transmisja');
  if (!sec) return;
  function hm(v, def) { var m = /^(\d{1,2})[:.](\d{2})$/.exec(String(v || '').trim()); return m ? Math.min(23, +m[1]) * 60 + Math.min(59, +m[2]) : def; }
  var typ = sec.getAttribute('data-typ') || 'tygodniowy';
  var dayAttr = parseInt(sec.getAttribute('data-day'), 10);
  var DAY = (dayAttr >= 0 && dayAttr <= 6) ? dayAttr : 0;
  var START = hm(sec.getAttribute('data-start'), 600), END = hm(sec.getAttribute('data-end'), 720);
  if (END <= START) END = START + 120;
  var oneOff = String(sec.getAttribute('data-jednorazowo') || '').trim();
  var po = sec.getAttribute('data-po') || 'tygodniowy';
  var styl = sec.getAttribute('data-styl') || 'minimalny';
  var units = (sec.getAttribute('data-jednostki') || 'd,h,m,s').split(',');
  var channel = sec.getAttribute('data-channel');
  var reduced = false;
  try { reduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches; } catch (e) {}
  var fmt = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit' });
  function wall(t) {
    var p = {}; fmt.formatToParts(new Date(t)).forEach(function (x) { p[x.type] = +x.value; });
    return Date.UTC(p.year, p.month - 1, p.day, p.hour, p.minute, p.second);
  }
  function parseLocal(s) {
    var m = /^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/.exec(s);
    if (!m) return 0;
    var guess = Date.UTC(+m[1], +m[2] - 1, +m[3], +m[4], +m[5], 0);
    return guess - (wall(guess) - guess);
  }
  function weeklyTarget(now) {
    var w = wall(now), d = new Date(w), dow = d.getUTCDay(), mod = d.getUTCHours() * 60 + d.getUTCMinutes();
    var live = dow === DAY && mod >= START && mod < END;
    var days = (DAY - dow + 7) % 7;
    if (days === 0 && mod >= END) days = 7;
    var tw = Date.UTC(d.getUTCFullYear(), d.getUTCMonth(), d.getUTCDate() + days, Math.floor(START / 60), START % 60, 0);
    var guess = now + (tw - w), inst = tw - (wall(guess) - Math.floor(guess / 1000) * 1000);
    return { live: live, at: inst, today: days === 0 };
  }
  function target(now) {
    if (typ === 'jednorazowy' && oneOff) {
      var at = parseLocal(oneOff);
      if (at) {
        var end = at + (END - START) * 60 * 1000;
        if (now < at) return { live: false, at: at, today: false, one: true };
        if (now >= at && now < end) return { live: true, at: at, today: true, one: true };
        if (po === 'ukryj') return { hide: true, live: false, at: at };
        return weeklyTarget(now);
      }
    }
    return weeklyTarget(now);
  }
  function two(n) { return (n < 10 ? '0' : '') + n; }
  function plural(n, a, b, c) { return n === 1 ? a : (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 10 || n % 100 >= 20)) ? b : c; }
  var forced = new URLSearchParams(location.search).get('live') === '1';
  var embedded = false, lastMin = -1;

  function setState(s) {
    if (sec.getAttribute('data-state') !== s) {
      sec.setAttribute('data-state', s);
      if (s === 'live') document.documentElement.setAttribute('data-live', '');
      else document.documentElement.removeAttribute('data-live');
    }
  }
  /* Split-flap (audyt 12/2026): statyczna góra = NOWA cyfra, statyczny dół = STARA aż do końca opadania;
     klapka górna (stara) opada do -90°, potem klapka dolna (nowa) opada z 90° do 0 i przykrywa stary dół.
     Dolna połowa nigdy nie jest pusta. Szybkie zmiany: poprzednia animacja jest najpierw domykana. */
  function half(cls, ch) { return '<span class="flap-half ' + cls + '"><i>' + ch + '</i></span>'; }
  function flapHtml(ch) {
    ch = String(ch);
    return '<span class="flap-ch" data-ch="' + ch + '">' + half('flap-top st-top', ch) + half('flap-bot st-bot', ch) + '</span>';
  }
  function flapFinish(node) {
    if (node._flapT) { window.clearTimeout(node._flapT); node._flapT = 0; }
    var ch = node.getAttribute('data-ch');
    node.querySelector('.st-top i').textContent = ch;
    node.querySelector('.st-bot i').textContent = ch;
    var f = node.querySelectorAll('.fl');
    for (var k = 0; k < f.length; k++) f[k].parentNode.removeChild(f[k]);
    node.classList.remove('is-flip');
  }
  function setFlap(el, v) {
    v = String(v);
    var cur = el.getAttribute('data-val');
    if (cur === v) return;
    if (!el.querySelector('.flap-ch') || (cur && cur.length !== v.length)) {
      el.innerHTML = v.split('').map(flapHtml).join('');
      el.setAttribute('data-val', v);
      return;
    }
    var nodes = el.querySelectorAll('.flap-ch');
    var animate = !reduced && !document.hidden;
    for (var i = 0; i < nodes.length; i++) {
      var node = nodes[i], nw = v.charAt(i);
      if (node.classList.contains('is-flip')) flapFinish(node);
      var old = node.getAttribute('data-ch');
      if (old === nw) continue;
      node.setAttribute('data-ch', nw);
      if (!animate) { flapFinish(node); continue; }
      node.querySelector('.st-top i').textContent = nw;   // pod spodem: nowa góra
      node.insertAdjacentHTML('beforeend', half('flap-top fl fl-top', old) + half('flap-bot fl fl-bot', nw));
      void node.offsetWidth;
      node.classList.add('is-flip');
      node._flapT = window.setTimeout((function (n) { return function () { n._flapT = 0; flapFinish(n); }; })(node), 620);
    }
    el.setAttribute('data-val', v);
  }
  function setNum(id, v) {
    var el = document.getElementById(id);
    if (!el) return;
    v = String(v);
    if (styl === 'klapkowy') { setFlap(el, v); return; }
    if (el.textContent === v) return;
    el.textContent = v;
    if (reduced) return;
    if (!el.hasAttribute('data-init')) { el.setAttribute('data-init', ''); return; }
    el.classList.remove('flip'); void el.offsetWidth; el.classList.add('flip');
  }
  function embed() {
    if (embedded) return; embedded = true;
    var box = document.getElementById('player');
    if (!box || !channel) return;
    var f = document.createElement('iframe');
    f.src = 'https://www.youtube-nocookie.com/embed/live_stream?channel=' + encodeURIComponent(channel);
    f.title = 'Transmisja nabożeństwa na żywo – kanał SCh Puławska na YouTube';
    f.allow = 'accelerometer; autoplay; encrypted-media; picture-in-picture; fullscreen';
    f.allowFullscreen = true; f.referrerPolicy = 'strict-origin-when-cross-origin';
    box.appendChild(f);
  }
  function tick() {
    var now = Date.now(), t = target(now);
    if (t.hide && !forced) {
      sec.classList.add('is-hidden');
      sec.setAttribute('hidden', '');
      return;
    }
    sec.classList.remove('is-hidden');
    sec.removeAttribute('hidden');
    if (window.SCH_PV_LIVE) { setState('live'); return; } // t429u: podgląd w panelu – „jak w trakcie transmisji”, bez osadzania YouTube
    if (forced || t.live) { setState('live'); embed(); return; }
    setState('wait');
    var s = Math.max(0, Math.floor((t.at - now) / 1000));
    var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), ss = s % 60;
    if (units.indexOf('d') >= 0) setNum('c-d', d);
    if (units.indexOf('h') >= 0) setNum('c-h', two(h));
    if (units.indexOf('m') >= 0) setNum('c-m', two(m));
    if (units.indexOf('s') >= 0) setNum('c-s', two(ss));
    var labs = { d: plural(d, 'dzień', 'dni', 'dni'), h: plural(h, 'godzina', 'godziny', 'godzin'), m: plural(m, 'minuta', 'minuty', 'minut'), s: plural(ss, 'sekunda', 'sekundy', 'sekund') };
    sec.querySelectorAll('.count-unit').forEach(function (u) {
      var k = u.getAttribute('data-u');
      var lab = u.querySelector(':scope > span');
      if (lab && labs[k]) lab.textContent = labs[k];
    });
    var when = document.getElementById('c-when');
    if (when) when.textContent = 'Start: ' + new Date(t.at).toLocaleDateString('pl-PL', { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'long' }) + ', godz. ' + new Date(t.at).toLocaleTimeString('pl-PL', { timeZone: TZ, hour: '2-digit', minute: '2-digit' });
    if (m !== lastMin) {
      lastMin = m;
      var sr = document.getElementById('c-sr');
      if (sr) sr.textContent = 'Do transmisji: ' + d + ' ' + plural(d, 'dzień', 'dni', 'dni') + ', ' + h + ' godz., ' + m + ' min.';
    }
  }
  tick(); setInterval(tick, 1000);
})();
