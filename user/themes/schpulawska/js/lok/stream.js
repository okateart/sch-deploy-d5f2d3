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
  function flapHtml(ch) {
    ch = String(ch);
    return '<span class="flap-ch" data-ch="' + ch + '"><span class="flap-half flap-top">' + ch + '</span><span class="flap-half flap-bot"><i>' + ch + '</i></span></span>';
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
    for (var i = 0; i < nodes.length; i++) {
      if (nodes[i].getAttribute('data-ch') === v.charAt(i)) continue;
      nodes[i].setAttribute('data-ch', v.charAt(i));
      var top = nodes[i].querySelector('.flap-top');
      var bot = nodes[i].querySelector('.flap-bot i');
      if (reduced) { top.textContent = v.charAt(i); bot.textContent = v.charAt(i); }
      else {
        bot.textContent = v.charAt(i);
        nodes[i].classList.remove('is-flip');
        void nodes[i].offsetWidth;
        nodes[i].classList.add('is-flip');
        (function (node, ch, t) {
          window.setTimeout(function () { t.textContent = ch; node.classList.remove('is-flip'); }, 450);
        })(nodes[i], v.charAt(i), top);
      }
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
    if (forced || t.live) { setState('live'); embed(); return; }
    setState('wait');
    var s = Math.max(0, Math.floor((t.at - now) / 1000));
    var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), ss = s % 60;
    if (units.indexOf('d') >= 0) setNum('c-d', d);
    if (units.indexOf('h') >= 0) setNum('c-h', two(h));
    if (units.indexOf('m') >= 0) setNum('c-m', two(m));
    if (units.indexOf('s') >= 0) setNum('c-s', two(ss));
    var lab = sec.querySelectorAll('.count-unit span, .count > div > span');
    if (lab[0] && units.indexOf('d') >= 0) lab[0].textContent = plural(d, 'dzień', 'dni', 'dni');
    var hi = units.indexOf('d') >= 0 ? 1 : 0;
    if (lab[hi] && units.indexOf('h') >= 0) lab[hi].textContent = plural(h, 'godzina', 'godziny', 'godzin');
    if (lab[hi + 1] && units.indexOf('m') >= 0) lab[hi + 1].textContent = plural(m, 'minuta', 'minuty', 'minut');
    if (lab[hi + 2] && units.indexOf('s') >= 0) lab[hi + 2].textContent = plural(ss, 'sekunda', 'sekundy', 'sekund');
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
