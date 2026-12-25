/* Odtwarzacz nauczań na stronie: wideo (YouTube IFrame API, youtube-nocookie) i audio (HTML5, enclosure z podcastu).
   Kolejka: następne według daty publikacji do przodu w liście, z której zaczęto (seria: cz. 1→2→3), bez zapętlenia.
   Audio: prędkość 0.75–2×, ±10 s, pasek postępu, Media Session, zapamiętane miejsce (localStorage). */
(function () {
  /* Podgląd w panelu (iframe srcdoc / ?podglad): bez paska audio, bez wznawiania z localStorage i bez Media Session. */
  if (window.SCH_PREVIEW || /[?&]podglad(=|&|$)/.test(location.search)) return;
  var RATES = [0.75, 1, 1.25, 1.5, 1.75, 2];
  var STORE = 'sch-player-resume';
  var ITEMS = window.SCH_PLAYER_ITEMS || [];
  var byId = {};
  ITEMS.forEach(function (it) { byId[it.id] = it; });

  var root, audioEl, ytPlayer = null, ytReady = false, ytWait = [];
  var audioItem = null, lastFocus = null;
  var mode = '', current = null, contextIds = [], played = {}, rate = 1, seekLock = false;

  function $(sel, el) { return (el || document).querySelector(sel); }
  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function itemOf(id) { return byId[id] || null; }
  function rateText(r) { return (Number(r) === 1 ? '1×' : String(r).replace('.', ',') + '×'); }
  function uniqueIds(ids) {
    var seen = {}, out = [];
    (ids || []).forEach(function (id) {
      if (id && !seen[id]) { seen[id] = 1; out.push(id); }
    });
    return out;
  }

  /* ---------- wygląd paska audio: magnetofon szpulowy + mini analizator ---------- */
  var ICON_DOWN = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M6 9l6 6 6-6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  var ICON_UP = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true"><path d="M6 15l6-6 6 6" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>';
  var REEL = { L: [52, 46], R: [188, 46], min: 12, max: 38 };
  function reelSvg(side) {
    var c = REEL[side], holes = '';
    for (var k = 0; k < 3; k++) {
      var a = k * 120 * Math.PI / 180, hx = c[0] + Math.cos(a) * 25, hy = c[1] + Math.sin(a) * 25;
      holes += '<circle cx="' + hx.toFixed(1) + '" cy="' + hy.toFixed(1) + '" r="8.5" class="rl-hole"/>';
    }
    return '<circle cx="' + c[0] + '" cy="' + c[1] + '" r="' + REEL.max + '" class="rl-pack" data-pack="' + side + '"/>' +
      '<g class="rl-rot" data-rot="' + side + '">' +
        '<circle cx="' + c[0] + '" cy="' + c[1] + '" r="41" class="rl-flange"/>' + holes +
        '<circle cx="' + c[0] + '" cy="' + c[1] + '" r="9" class="rl-hub"/>' +
        '<path d="M' + c[0] + ' ' + (c[1] - 9) + 'v-4M' + (c[0] + 7.8) + ' ' + (c[1] + 4.5) + 'l3.5 2M' + (c[0] - 7.8) + ' ' + (c[1] + 4.5) + 'l-3.5 2" class="rl-key"/>' +
        '<circle cx="' + c[0] + '" cy="' + c[1] + '" r="2.6" class="rl-axle"/>' +
      '</g>';
  }
  function deckSvg() {
    return '<svg class="schp-reels" viewBox="0 0 240 96" focusable="false">' +
      '<path class="rl-tape" d=""/>' + reelSvg('L') + reelSvg('R') +
      '<rect x="106" y="80" width="28" height="11" rx="2.5" class="rl-head"/>' +
      '<circle cx="98" cy="86" r="3.2" class="rl-guide"/><circle cx="142" cy="86" r="3.2" class="rl-guide"/>' +
      '</svg>';
  }
  var deck = { p: 0, ang: { L: 0, R: 0 }, moving: false, raf: 0, last: 0, bars: [], viz: null, ctx: null, w: 0, h: 0, ph: Math.random() * 10 };
  var reduceMotion = window.matchMedia ? window.matchMedia('(prefers-reduced-motion: reduce)') : { matches: false };
  function packR(side) { var f = side === 'L' ? 1 - deck.p : deck.p; return Math.sqrt(REEL.min * REEL.min + (REEL.max * REEL.max - REEL.min * REEL.min) * clamp(f, 0, 1)); }
  function drawDeck() {
    if (!root) return;
    var rl = packR('L'), rr = packR('R');
    var pl = root.querySelector('[data-pack="L"]'), pr = root.querySelector('[data-pack="R"]'), tp = root.querySelector('.rl-tape');
    if (!pl) return;
    pl.setAttribute('r', rl.toFixed(2)); pr.setAttribute('r', rr.toFixed(2));
    // taśma: z dołu lewej szpuli przez prowadnicę i głowicę do dołu prawej
    tp.setAttribute('d', 'M' + (REEL.L[0] - rl * 0.35).toFixed(1) + ' ' + (REEL.L[1] + rl * 0.94).toFixed(1) + ' L98 89.2 L142 89.2 L' + (REEL.R[0] + rr * 0.35).toFixed(1) + ' ' + (REEL.R[1] + rr * 0.94).toFixed(1));
    ['L', 'R'].forEach(function (s) { var g = root.querySelector('[data-rot="' + s + '"]'); if (g) g.setAttribute('transform', 'rotate(' + deck.ang[s].toFixed(2) + ' ' + REEL[s][0] + ' ' + REEL[s][1] + ')'); });
    var mp = root.querySelector('.schp-mprog i'); if (mp) mp.style.width = (deck.p * 100).toFixed(2) + '%';
  }
  /* Analizator: serwer podcastu (anchor.fm → cloudfront) nie wysyła nagłówków CORS, więc Web Audio AnalyserNode
     nie może czytać próbek (crossOrigin zablokowałby odtwarzanie). Słupki są więc animowane „na wzór mowy”:
     tempo sylab rośnie z prędkością odtwarzania, przy pauzie opadają do zera. */
  function vizSize() {
    var c = deck.viz; if (!c) return;
    var r = c.getBoundingClientRect(), d = Math.min(window.devicePixelRatio || 1, 2);
    if (!r.width) return;
    if (deck.w !== Math.round(r.width * d) || deck.h !== Math.round(r.height * d)) { deck.w = c.width = Math.round(r.width * d); deck.h = c.height = Math.round(r.height * d); }
  }
  function drawViz(t, dt) {
    var c = deck.viz, x = deck.ctx; if (!c || !x || !c.offsetParent) return false;
    vizSize();
    var n = 24, live = deck.moving && !reduceMotion.matches, any = false, rr = rate || 1;
    if (deck.bars.length !== n) { deck.bars = []; for (var k = 0; k < n; k++) deck.bars.push(0); }
    var s = t / 1000 * rr, syl = 0.55 + 0.45 * Math.sin(s * 2 * Math.PI * 3.9 + deck.ph) * Math.sin(s * 2 * Math.PI * 0.37 + 1.3);
    var phrase = Math.sin(s * 2 * Math.PI * 0.11 + deck.ph) > -0.82 ? 1 : 0.12; // krótkie „pauzy oddechu”
    x.clearRect(0, 0, deck.w, deck.h);
    var gap = Math.max(1, deck.w / n * 0.28), bw = deck.w / n - gap;
    var g = x.createLinearGradient(0, deck.h, 0, 0); g.addColorStop(0, '#c98a3c'); g.addColorStop(0.6, '#e8cd96'); g.addColorStop(1, '#fff3d6');
    x.fillStyle = g;
    for (var i = 0; i < n; i++) {
      var f = i / (n - 1), prof = Math.exp(-Math.pow((f - 0.22) / 0.26, 2)) * 0.95 + 0.25 * (1 - f);
      var noise = 0.6 + 0.4 * Math.sin(s * (7.3 + i * 1.7) + i * 2.1) * Math.sin(s * (2.9 + i * 0.61));
      var target = live ? clamp(prof * Math.abs(syl) * phrase * noise * 1.15, 0.04, 1) : 0;
      var v = deck.bars[i]; v += (target - v) * Math.min(1, dt / (target > v ? 70 : 190)); deck.bars[i] = v;
      if (v > 0.012) any = true;
      var h = Math.max(deck.h * 0.06, v * deck.h);
      x.fillRect(i * (bw + gap) + gap / 2, deck.h - h, bw, h);
    }
    return live || any;
  }
  function loop(t) {
    deck.raf = 0;
    var dt = deck.last ? Math.min(100, t - deck.last) : 16; deck.last = t;
    var spin = deck.moving && !reduceMotion.matches && !document.hidden;
    if (spin) {
      // stała prędkość taśmy: mniejszy nawój kręci się szybciej; tempo × prędkość odtwarzania
      var w = 360 / 2.4 * (rate || 1) * dt / 1000;
      deck.ang.L -= w * 26 / packR('L'); deck.ang.R -= w * 26 / packR('R');
      drawDeck();
    }
    var more = drawViz(t, dt);
    if ((spin || more) && !document.hidden) deck.raf = requestAnimationFrame(loop); else deck.last = 0;
  }
  function kick() { if (!deck.raf && !document.hidden) { deck.last = 0; deck.raf = requestAnimationFrame(loop); } }
  function setMoving(on) { deck.moving = !!on; if (root) root.classList.toggle('schp-moving', deck.moving); kick(); }
  function setMini(on, keep) {
    var bar = $('.schp-bar', root), b = $('.schp-mini', root);
    bar.classList.toggle('is-mini', on);
    b.setAttribute('aria-expanded', on ? 'false' : 'true');
    b.setAttribute('aria-label', on ? 'Rozwiń odtwarzacz' : 'Zwiń odtwarzacz');
    b.title = on ? 'Rozwiń pełny odtwarzacz' : 'Zwiń do małego paska';
    b.innerHTML = on ? ICON_UP : ICON_DOWN;
    if (!keep) try { localStorage.setItem('sch-player-mini', on ? '1' : '0'); } catch (e) {}
    var rm = $('.schp-rate-menu', root); if (rm) { rm.hidden = true; var rb = $('.schp-rate', root); if (rb) rb.setAttribute('aria-expanded', 'false'); }
    padBar(); kick();
  }
  function padBar() {
    var bar = root && $('.schp-bar', root);
    if (!bar || bar.hidden) return;
    document.documentElement.style.setProperty('--schp-h', bar.offsetHeight + 'px');
  }

  /* ---------- transkrypcja (automatyczna) zsynchronizowana z wideo i – gdy długości się zgadzają – z audio ---------- */
  var TR_NAMES = { pl: 'Polski (oryginał)', en: 'English', ru: 'Русский', uk: 'Українська', be: 'Беларуская' };
  var tr = { el: null, vid: '', lang: 'pl', data: null, flat: [], idx: -1, open: false, userScroll: 0, cache: {}, timer: 0, req: 0 };
  try { tr.lang = localStorage.getItem('sch-tr-lang') || 'pl'; } catch (e) {}
  function trApi() { return ((window.SCH_LINKS && window.SCH_LINKS.api) || '/api-feed') + '/transkrypcja'; }
  function trBuild() {
    if (tr.el) return tr.el;
    var s = document.createElement('section');
    s.className = 'schp-tr'; s.id = 'schp-tr'; s.hidden = true;
    s.innerHTML = '<button type="button" class="schp-tr-head" data-act="tr" aria-expanded="false" aria-controls="schp-tr-body">' +
        '<span class="schp-tr-h">Transkrypcja</span><small class="schp-tr-lbl">automatyczna, może zawierać błędy</small><span class="schp-tr-chev" aria-hidden="true">' + ICON_DOWN + '</span></button>' +
      '<div class="schp-tr-body" id="schp-tr-body" hidden>' +
        '<div class="schp-tr-bar"><label class="schp-tr-langw">Język <select class="schp-tr-lang" aria-label="Język tekstu"></select></label><span class="schp-tr-note" role="status"></span></div>' +
        '<div class="schp-tr-txt" tabindex="0" aria-label="Tekst nauczania"></div>' +
      '</div>';
    s.addEventListener('click', function (ev) {
      var z = ev.target.closest('[data-t]');
      if (!z || !s.contains(z)) return;
      trSeek(parseFloat(z.getAttribute('data-t')) || 0);
    });
    s.querySelector('.schp-tr-lang').addEventListener('change', function (e) {
      tr.lang = e.target.value; try { localStorage.setItem('sch-tr-lang', tr.lang); } catch (x) {}
      trLoad(true);
    });
    var txt = s.querySelector('.schp-tr-txt');
    ['wheel', 'touchmove', 'keydown'].forEach(function (n) { txt.addEventListener(n, function () { tr.userScroll = Date.now(); }, { passive: true }); });
    tr.el = s;
    return s;
  }
  function trItem() { return mode === 'listen' ? (audioItem || current) : current; }
  function trAudioMap() { // dopasowanie nagrania podcastu do czasów transkrypcji z filmu: t_yt = (t_audio - offset) / skala
    var d = tr.data;
    if (!d) return null;
    var sc = parseFloat(d.audio_skala), off = parseFloat(d.audio_offset);
    if (!isFinite(sc) || sc < 0.5 || sc > 2 || !isFinite(off)) return null;
    return { scale: sc, offset: off };
  }
  function trAudioSync() { // mapowanie offset+skala albo zbliżona długość (różnica ≤ 1%)
    if (!tr.data || !audioEl) return false;
    if (trAudioMap()) return true;
    var vd = tr.data.wideo_dlugosc || 0, ad = audioEl.duration;
    return !!(vd && isFinite(ad) && ad > 0 && Math.abs(ad - vd) / vd <= 0.01);
  }
  function trNow() {
    if (mode === 'watch') { try { return ytPlayer && ytPlayer.getCurrentTime ? ytPlayer.getCurrentTime() || 0 : -1; } catch (e) { return -1; } }
    if (mode === 'listen' && trAudioSync()) {
      var t = audioEl.currentTime || 0, m = trAudioMap();
      return m ? (t - m.offset) / m.scale : t;
    }
    return -1;
  }
  function trSeek(t) {
    if (mode === 'watch' && ytPlayer && ytPlayer.seekTo) { try { ytPlayer.seekTo(t, true); ytPlayer.playVideo && ytPlayer.playVideo(); } catch (e) {} }
    else if (mode === 'listen' && trAudioSync()) {
      var m = trAudioMap();
      audioEl.currentTime = m ? (t * m.scale + m.offset) : t;
      if (audioEl.paused) toggle();
    }
    tr.userScroll = 0; trTick(true);
  }
  function trPlace() { // panel w oknie wideo albo nad paskiem audio
    var s = trBuild(), slot = mode === 'watch' ? $('.schp-trslot', root) : $('.schp-trdock', root);
    if (s.parentNode !== slot) slot.appendChild(s);
    var it = trItem(), has = !!(it && it.video && it.tr && it.tr.length);
    s.hidden = !has;
    var bb = $('.schp-trbtn', root); if (bb) bb.hidden = !has;
    if (!has) { // kazanie bez transkrypcji: usuń tekst poprzedniego, żeby nie został w panelu
      tr.req++;
      if (tr.vid !== '' || tr.data) {
        tr.vid = ''; tr.data = null; tr.flat = []; tr.idx = -1;
        s.querySelector('.schp-tr-txt').innerHTML = '';
      }
    }
    var dock = $('.schp-trdock', root);
    dock.hidden = !(mode === 'listen' && has && tr.open);
    if (bb) bb.setAttribute('aria-expanded', String(mode === 'listen' && has && tr.open));
    if (has && tr.open) trLoad(false);
  }
  function trSetOpen(on) {
    tr.open = on;
    var s = trBuild(), h = s.querySelector('.schp-tr-head');
    h.setAttribute('aria-expanded', String(on));
    s.querySelector('.schp-tr-body').hidden = !on;
    s.classList.toggle('is-open', on);
    try { localStorage.setItem('sch-tr-open', on ? '1' : '0'); } catch (e) {}
    trPlace(); padBar();
    if (on) trTick(true);
  }
  function trToggle() { trSetOpen(!tr.open); }
  function trToggleDock() { trSetOpen(!tr.open); }
  function trLoad(force) {
    var it = trItem(); if (!it || !it.video) return;
    var langs = it.tr || [], lang = langs.indexOf(tr.lang) >= 0 ? tr.lang : 'pl';
    var sel = tr.el.querySelector('.schp-tr-lang');
    sel.innerHTML = langs.map(function (l) { return '<option value="' + l + '"' + (l === lang ? ' selected' : '') + '>' + esc(TR_NAMES[l] || l) + (l === 'pl' ? '' : ' – tłumaczenie automatyczne') + '</option>'; }).join('');
    tr.el.querySelector('.schp-tr-langw').hidden = langs.length < 2;
    tr.el.querySelector('.schp-tr-lbl').textContent = lang === 'pl' ? 'automatyczna, może zawierać błędy' : 'tłumaczenie automatyczne, może zawierać błędy';
    tr.el.querySelector('.schp-tr-txt').setAttribute('lang', lang); // np. lang="ru" dla tłumaczenia rosyjskiego
    var k = it.video + '.' + lang;
    if (!force && tr.vid === k && tr.data) { trNote(); return; }
    tr.vid = k; tr.data = null; tr.flat = []; tr.idx = -1;
    var box = tr.el.querySelector('.schp-tr-txt');
    box.innerHTML = '<p class="schp-tr-wait">Wczytuję tekst…</p>';
    var my = ++tr.req;
    var done = function (d) {
      if (my !== tr.req) return;
      tr.cache[k] = d; tr.data = d;
      var html = '';
      (d.akapity || []).forEach(function (a) {
        if (!a.length) return;
        html += '<p><button type="button" class="schp-tr-t" data-t="' + a[0][0] + '" aria-label="Przejdź do ' + fmt(a[0][0]) + '">' + fmt(a[0][0]) + '</button> ' +
          a.map(function (z) { return '<span class="schp-tr-s" data-t="' + z[0] + '">' + esc(z[1]) + '</span>'; }).join(' ') + '</p>';
      });
      box.innerHTML = html || '<p class="schp-tr-wait">Brak tekstu.</p>';
      tr.flat = [].slice.call(box.querySelectorAll('.schp-tr-s')).map(function (n) { return [parseFloat(n.getAttribute('data-t')), n]; });
      trNote(); trTick(true);
    };
    if (tr.cache[k]) { done(tr.cache[k]); return; }
    fetch(trApi() + '?v=' + encodeURIComponent(it.video) + '&l=' + encodeURIComponent(lang)).then(function (r) { if (!r.ok) throw 0; return r.json(); })
      .then(done).catch(function () { if (my === tr.req) box.innerHTML = '<p class="schp-tr-wait">Nie udało się wczytać tekstu.</p>'; });
  }
  function trNote() {
    if (!tr.el) return;
    var n = tr.el.querySelector('.schp-tr-note');
    if (mode === 'listen' && tr.data && audioEl && isFinite(audioEl.duration) && audioEl.duration > 0 && !trAudioSync())
      n.textContent = 'Nagranie audio ma inną długość niż film, więc tekst nie podąża za dźwiękiem.';
    else n.textContent = '';
    tr.el.classList.toggle('no-sync', mode === 'listen' && !trAudioSync());
  }
  function trTick(force) {
    if (!tr.open || !tr.flat.length || !tr.el || tr.el.hidden) return;
    var now = trNow(); if (now < 0) return;
    var lo = 0, hi = tr.flat.length - 1, i = -1;
    while (lo <= hi) { var mid = (lo + hi) >> 1; if (tr.flat[mid][0] <= now + 0.25) { i = mid; lo = mid + 1; } else hi = mid - 1; }
    if (i === tr.idx && !force) return;
    if (tr.idx >= 0 && tr.flat[tr.idx]) tr.flat[tr.idx][1].classList.remove('is-now');
    tr.idx = i;
    if (i < 0) return;
    var n = tr.flat[i][1]; n.classList.add('is-now');
    if (Date.now() - tr.userScroll > 5000) {
      var box = tr.el.querySelector('.schp-tr-txt'), top = n.offsetTop - box.offsetTop;
      if (top < box.scrollTop + 8 || top > box.scrollTop + box.clientHeight * 0.66) box.scrollTo({ top: Math.max(0, top - box.clientHeight * 0.3), behavior: reduceMotion.matches ? 'auto' : 'smooth' });
    }
  }

  function build() {
    if (root) return;
    root = document.createElement('div');
    root.id = 'sch-player';
    root.className = 'schp';
    root.hidden = true;
    root.innerHTML =
      '<div class="schp-video" hidden>' +
        '<div class="schp-modal" role="dialog" aria-modal="true" aria-labelledby="schp-mtitle" tabindex="-1">' +
          '<div class="schp-vid-head"><p class="schp-kicker">Oglądasz</p><button type="button" class="schp-x" data-act="close" aria-label="Zamknij okno z wideo">×</button></div>' +
          '<div class="schp-stage"><div id="schp-yt"></div></div>' +
          '<div class="schp-vid-meta"><span class="schp-vcz schp-cz" hidden></span><b class="schp-vtitle" id="schp-mtitle"></b><span class="schp-vsub"></span></div>' +
          '<div class="schp-vid-ctl">' +
            '<button type="button" class="btn btn-line" data-act="prev">‹ Poprzednie</button>' +
            '<button type="button" class="btn btn-line" data-act="next">Następne ›</button>' +
          '</div>' +
          '<div class="schp-trslot"></div>' +
          '<ol class="schp-queue" aria-label="Kolejka nauczań"></ol>' +
        '</div>' +
      '</div>' +
      '<div class="schp-trdock" hidden></div>' +
      '<div class="schp-bar" hidden role="region" aria-label="Odtwarzacz audio">' +
        '<div class="schp-deck" aria-hidden="true">' + deckSvg() + '<img class="schp-art" alt=""></div>' +
        '<div class="schp-info"><span class="schp-akick">Słuchasz</span><span class="schp-acz schp-cz" hidden></span><b class="schp-atitle"></b><span class="schp-asub"></span>' +
          '<canvas class="schp-viz" aria-hidden="true"></canvas></div>' +
        '<div class="schp-ctl">' +
          '<button type="button" data-act="prev" aria-label="Poprzednie nauczanie">‹</button>' +
          '<button type="button" data-act="back10" aria-label="Cofnij 10 sekund">−10</button>' +
          '<button type="button" class="schp-pp" data-act="play" aria-label="Odtwórz">▶</button>' +
          '<button type="button" data-act="fwd10" aria-label="Do przodu 10 sekund">+10</button>' +
          '<button type="button" data-act="next" aria-label="Następne nauczanie">›</button>' +
        '</div>' +
        '<div class="schp-prog">' +
          '<span class="schp-tcur">0:00</span>' +
          '<input type="range" class="schp-seek" min="0" max="0" step="0.1" value="0" aria-label="Postęp">' +
          '<span class="schp-tdur">0:00</span>' +
        '</div>' +
        '<div class="schp-rate-wrap">' +
          '<span class="schp-rate-l">Prędkość</span>' +
          '<button type="button" class="schp-rate" aria-haspopup="listbox" aria-expanded="false" aria-controls="schp-rate-menu" aria-label="Prędkość odtwarzania">1×</button>' +
          '<ul class="schp-rate-menu" id="schp-rate-menu" role="listbox" aria-label="Prędkość odtwarzania" hidden>' +
            RATES.map(function (r) { return '<li><button type="button" role="option" data-rate="' + r + '" aria-selected="' + (r === 1 ? 'true' : 'false') + '">' + rateText(r) + '</button></li>'; }).join('') +
          '</ul>' +
        '</div>' +
        '<button type="button" class="schp-trbtn" data-act="trbar" aria-expanded="false" aria-controls="schp-tr" title="Tekst nauczania (transkrypcja)" hidden>Tekst</button>' +
        '<div class="schp-tools">' +
          '<button type="button" class="schp-mini" data-act="mini" aria-expanded="true" aria-label="Zwiń odtwarzacz" title="Zwiń do małego paska">' + ICON_DOWN + '</button>' +
          '<button type="button" class="schp-x" data-act="close" aria-label="Zamknij odtwarzacz">×</button>' +
        '</div>' +
        '<div class="schp-mprog" aria-hidden="true"><i></i></div>' +
      '</div>';
    document.body.appendChild(root);
    audioEl = document.createElement('audio');
    audioEl.id = 'schp-audio';
    audioEl.preload = 'none';
    audioEl.setAttribute('playsinline', '');
    document.body.appendChild(audioEl);
    deck.viz = $('.schp-viz', root); deck.ctx = deck.viz.getContext && deck.viz.getContext('2d');
    drawDeck();
    try { if (localStorage.getItem('sch-player-mini') === '1') setMini(true, true); } catch (e) {}
    if (window.ResizeObserver) new ResizeObserver(padBar).observe($('.schp-bar', root));
    setInterval(function () { trTick(false); }, 400);
    audioEl.addEventListener('loadedmetadata', trNote);
    try { tr.open = localStorage.getItem('sch-tr-open') === '1'; } catch (e) {}
    document.addEventListener('visibilitychange', kick); // tylko animacja szpul; audio gra dalej przy zablokowanym ekranie
    audioEl.addEventListener('playing', function () { setMoving(true); });
    audioEl.addEventListener('waiting', function () { setMoving(false); });
    audioEl.addEventListener('pause', function () { setMoving(false); });
    audioEl.addEventListener('ended', function () { setMoving(false); });
    /* Gdy przeglądarka nie może wczytać pliku (np. blokada reklam/śledzenia), pokaż to zamiast milczącego 0:00. */
    audioEl.addEventListener('error', function () {
      setMoving(false); setPlaying(false);
      var s = $('.schp-asub', root);
      if (s && mode === 'listen') s.textContent = 'Nie udało się wczytać nagrania. Spróbuj jeszcze raz albo wybierz „Obejrzyj”.';
    });

    root.addEventListener('click', function (ev) {
      var btn = ev.target.closest('[data-act]');
      if (!btn) return;
      var act = btn.getAttribute('data-act');
      if (act === 'close') { if (btn.closest('.schp-video')) closeVideo(); else close(); }
      else if (act === 'play') toggle();
      else if (act === 'back10') skip(-10);
      else if (act === 'fwd10') skip(10);
      else if (act === 'prev') goAdj(-1);
      else if (act === 'next') goAdj(1);
      else if (act === 'trbar') trToggleDock();
      else if (act === 'tr') trToggle();
      else if (act === 'mini') setMini(!$('.schp-bar', root).classList.contains('is-mini'));
    });
    root.addEventListener('click', function (ev) {
      var vid = $('.schp-video', root);
      if (ev.target === vid) closeVideo();
    });
    (function () {
      var vid = $('.schp-video', root), sx = null, sy = 0;
      vid.addEventListener('pointerdown', function (e) {
        if (e.target.closest('iframe, button, a, input, select, textarea, .schp-tr, .schp-vid-ctl, .schp-queue, .schp-stage')) return;
        sx = e.clientX; sy = e.clientY;
      }, { passive: true });
      vid.addEventListener('pointerup', function (e) {
        if (sx == null) return;
        var dx = e.clientX - sx, dy = e.clientY - sy; sx = null;
        if (dy > 80 && dy > Math.abs(dx) * 1.5) closeVideo();
      }, { passive: true });
      vid.addEventListener('pointercancel', function () { sx = null; }, { passive: true });
    })();
    root.addEventListener('click', function (ev) {
      var q = ev.target.closest('[data-qid]');
      if (!q) return;
      start(q.getAttribute('data-qid'), mode, contextIds);
    });
    var seek = $('.schp-seek', root);
    seek.addEventListener('input', function () { seekLock = true; if (mode === 'listen') tapeFx.scrub(parseFloat(seek.value) || 0); $('.schp-tcur', root).textContent = fmt(parseFloat(seek.value) || 0); });
    seek.addEventListener('change', function () {
      if (audioEl && mode === 'listen') audioEl.currentTime = clamp(parseFloat(seek.value) || 0, 0, audioEl.duration || 0);
      seekLock = false; tapeFx.stop();
    });
    ['pointerup', 'touchend', 'blur'].forEach(function (evn) {
      seek.addEventListener(evn, function () { if (seekLock) { seekLock = false; tapeFx.stop(); } }, { passive: true });
    });
    var rateBtn = $('.schp-rate', root);
    var rateMenu = $('.schp-rate-menu', root);
    function closeRate() {
      if (!rateMenu || rateMenu.hidden) return;
      rateMenu.hidden = true;
      if (rateBtn) rateBtn.setAttribute('aria-expanded', 'false');
    }
    function syncRate() {
      if (rateBtn) rateBtn.textContent = rateText(rate);
      if (!rateMenu) return;
      rateMenu.querySelectorAll('[data-rate]').forEach(function (b) {
        b.setAttribute('aria-selected', parseFloat(b.getAttribute('data-rate')) === rate ? 'true' : 'false');
      });
    }
    function applyRate(r) {
      rate = RATES.indexOf(r) >= 0 ? r : 1;
      if (audioEl) audioEl.playbackRate = rate;
      syncRate();
      closeRate();
      posState();
      save();
    }
    if (rateBtn) rateBtn.addEventListener('click', function (ev) {
      ev.stopPropagation();
      var open = rateMenu.hidden;
      rateMenu.hidden = !open;
      rateBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
      if (open) {
        var on = rateMenu.querySelector('[data-rate][aria-selected="true"]') || rateMenu.querySelector('[data-rate]');
        if (on) on.focus();
      }
    });
    if (rateMenu) rateMenu.addEventListener('click', function (ev) {
      var b = ev.target.closest('[data-rate]');
      if (!b) return;
      ev.stopPropagation();
      applyRate(parseFloat(b.getAttribute('data-rate')) || 1);
    });
    document.addEventListener('pointerdown', function (ev) {
      if (!rateMenu || rateMenu.hidden) return;
      if (!ev.target.closest('.schp-rate-wrap')) closeRate();
    });
    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && rateMenu && !rateMenu.hidden) { ev.preventDefault(); closeRate(); rateBtn && rateBtn.focus(); }
    });
    audioEl.addEventListener('timeupdate', onTime);
    audioEl.addEventListener('loadedmetadata', function () {
      audioEl.playbackRate = rate;
      onTime();
    });
    audioEl.addEventListener('play', function () { setPlaying(true); posState(); });
    audioEl.addEventListener('pause', function () { setPlaying(false); });
    audioEl.addEventListener('ended', function () { finishAndNext(); });
    document.addEventListener('keydown', function (ev) {
      if (root.hidden) return;
      var vid = $('.schp-video', root);
      if (vid.hidden) return; // Esc zamyka tylko okno wideo; pasek audio zamyka się krzyżykiem
      if (ev.key === 'Escape') { ev.preventDefault(); closeVideo(); return; }
      if (ev.key === 'Tab') { // fokus zostaje w oknie
        var f = [].filter.call(vid.querySelectorAll('button:not([disabled]), [data-qid], iframe, [tabindex="0"]'), function (n) { return n.offsetParent !== null; });
        if (!f.length) return;
        var first = f[0], last = f[f.length - 1], a = document.activeElement;
        if (!vid.contains(a)) { ev.preventDefault(); first.focus(); }
        else if (ev.shiftKey && a === first) { ev.preventDefault(); last.focus(); }
        else if (!ev.shiftKey && a === last) { ev.preventDefault(); first.focus(); }
      }
    });
  }

  function fmt(sec) {
    if (!isFinite(sec) || sec < 0) sec = 0;
    var s = Math.floor(sec % 60), m = Math.floor(sec / 60) % 60, h = Math.floor(sec / 3600);
    var mm = (h ? String(m).padStart(2, '0') : String(m)), ss = String(s).padStart(2, '0');
    return h ? h + ':' + mm + ':' + ss : mm + ':' + ss;
  }
  function clamp(n, a, b) { return Math.max(a, Math.min(b, n)); }

  /* Lista, z której zaczęto: ta sama seria, albo jawny zestaw id. Chronologicznie (stare → nowe). */
  function resolveContext(id, ctx) {
    var it = itemOf(id);
    var list;
    if (ctx && ctx.length) {
      list = ctx.map(itemOf).filter(Boolean);
      if (!list.some(function (x) { return x.id === id; }) && it) list = ITEMS.filter(function (x) { return x.sid === it.sid; });
    } else if (it) {
      list = ITEMS.filter(function (x) { return x.sid === it.sid; });
    } else list = ITEMS.slice();
    return list.slice().sort(function (a, b) {
      if (a.date !== b.date) return (a.date || '') < (b.date || '') ? -1 : 1;
      return (a.n || 0) - (b.n || 0);
    });
  }

  function nextItem(dir, manual) {
    if (!current) return null;
    var list = resolveContext(current.id, contextIds);
    var pos = -1;
    for (var i = 0; i < list.length; i++) if (list[i].id === current.id) { pos = i; break; }
    if (pos < 0) return null;
    if (dir > 0) {
      for (var j = pos + 1; j < list.length; j++) {
        if (!manual && played[list[j].id]) continue;
        if (mode === 'watch' && !list[j].video) continue;
        if (mode === 'listen' && !list[j].audio) continue;
        return list[j];
      }
      return null;
    }
    for (var k = pos - 1; k >= 0; k--) {
      if (mode === 'watch' && !list[k].video) continue;
      if (mode === 'listen' && !list[k].audio) continue;
      return list[k];
    }
    return null;
  }

  function loadYtApi(cb) {
    if (ytReady && window.YT && window.YT.Player) { cb(); return; }
    ytWait.push(cb);
    if (window._schYtLoading) return;
    window._schYtLoading = true;
    var prev = window.onYouTubeIframeAPIReady;
    window.onYouTubeIframeAPIReady = function () {
      ytReady = true;
      if (typeof prev === 'function') prev();
      var q = ytWait.splice(0);
      q.forEach(function (fn) { fn(); });
    };
    var s = document.createElement('script');
    s.src = 'https://www.youtube.com/iframe_api';
    document.head.appendChild(s);
  }

  function ensureYt(videoId, startAt) {
    loadYtApi(function () {
      var origin = location.origin;
      if (ytPlayer && ytPlayer.loadVideoById) {
        ytPlayer.loadVideoById({ videoId: videoId, startSeconds: startAt || 0 });
        return;
      }
      ytPlayer = new window.YT.Player('schp-yt', {
        videoId: videoId,
        host: 'https://www.youtube-nocookie.com',
        playerVars: {
          autoplay: 1, rel: 0, modestbranding: 1, playsinline: 1, origin: origin, enablejsapi: 1
        },
        events: {
          onReady: function (e) {
            if (startAt) e.target.seekTo(startAt, true);
            e.target.playVideo();
          },
          onStateChange: function (e) {
            if (e.data === window.YT.PlayerState.ENDED) finishAndNext();
          }
        }
      });
    });
  }

  function start(id, m, ctx, opts) {
    opts = opts || {};
    build();
    var it = itemOf(id);
    if (!it) return;
    if (m === 'watch' && !it.video) m = it.audio ? 'listen' : '';
    if (m === 'listen' && !it.audio) m = it.video ? 'watch' : '';
    if (!m) return;
    if (current && current.id !== it.id) played[current.id] = true;
    current = it;
    mode = m;
    contextIds = uniqueIds((ctx && ctx.length >= 2) ? ctx : resolveContext(id, null).map(function (x) { return x.id; }));
    root.hidden = false;
    document.documentElement.classList.add('schp-on');
    document.documentElement.classList.toggle('schp-video-on', m === 'watch');
    // audioItem musi być aktualne przed renderMeta(): przycisk „Tekst” i panel transkrypcji w trybie słuchania
    // biorą nagranie z audioItem (trItem), inaczej pokazywały transkrypcję poprzedniego nagrania.
    if (m === 'listen') audioItem = it;
    renderMeta();
    setTimeout(padBar, 0);
    if (m === 'watch') {
      tapeFx.stop();
    pauseAudio(); // pasek audio zostaje pod oknem, wstrzymany
      var wasOpen = !$('.schp-video', root).hidden;
      if (!wasOpen) lastFocus = document.activeElement;
      $('.schp-video', root).hidden = false;
      $('.schp-bar', root).hidden = !audioItem;
      ensureYt(it.video, opts.t || 0);
      if (!wasOpen) { var mo = $('.schp-modal', root); setTimeout(function () { var x = $('.schp-video .schp-x', root); (x || mo).focus(); }, 30); }
    } else {
      if (ytPlayer && ytPlayer.pauseVideo) try { ytPlayer.pauseVideo(); } catch (e) {}
      $('.schp-video', root).hidden = true;
      $('.schp-bar', root).hidden = false;
      tapeFx.stop();
      if (audioEl.src !== it.audio) audioEl.src = it.audio;
      tapeFx.setSrc(it.audio);
      audioEl.playbackRate = rate;
      var t = opts.t || 0;
      var playp = audioEl.play();
      if (playp && playp.catch) playp.catch(function () {});
      if (t) {
        var seekWhen = function () {
          audioEl.currentTime = t;
          audioEl.playbackRate = rate;
          audioEl.removeEventListener('loadedmetadata', seekWhen);
        };
        if (audioEl.readyState >= 1) seekWhen();
        else audioEl.addEventListener('loadedmetadata', seekWhen);
      }
    }
    mediaSession();
    save();
  }

  function renderMeta() {
    if (!current) return;
    var cz = function (x) { return x && x.czesc && x.kind !== 'pojedyncze' ? x.series + ' · cz. ' + x.czesc : ''; };
    var sub = [cz(current) ? '' : current.series, current.preacher, current.dateText].filter(Boolean).join(' · ');
    $('.schp-vtitle', root).textContent = current.title;
    $('.schp-vsub', root).textContent = sub;
    var vk = $('.schp-vcz', root); if (vk) { vk.textContent = cz(current); vk.hidden = !cz(current); }
    var ai = mode === 'listen' ? current : audioItem;
    if (ai) {
      $('.schp-atitle', root).textContent = ai.title;
      $('.schp-asub', root).textContent = [cz(ai) ? '' : ai.series, ai.preacher, ai.dateText].filter(Boolean).join(' · ');
      var ak = $('.schp-acz', root); if (ak) { ak.textContent = cz(ai); ak.hidden = !cz(ai); }
    }
    var art = $('.schp-art', root);
    if (ai && (ai.cover || ai.thumb)) { art.src = ai.cover || ai.thumb; art.hidden = false; }
    else { art.removeAttribute('src'); art.hidden = true; }
    var rb = $('.schp-rate', root); if (rb) rb.textContent = rateText(rate);
    if (root) root.querySelectorAll('.schp-rate-menu [data-rate]').forEach(function (b) { b.setAttribute('aria-selected', parseFloat(b.getAttribute('data-rate')) === rate ? 'true' : 'false'); });
    var qel = $('.schp-queue', root);
    var list = resolveContext(current.id, contextIds);
    qel.innerHTML = list.map(function (x) {
      var on = x.id === current.id ? ' is-on' : '';
      var ok = (mode === 'watch' && x.video) || (mode === 'listen' && x.audio);
      return '<li class="schp-q' + on + (ok ? '' : ' is-off') + '" data-qid="' + esc(x.id) + '"><span class="schp-qn">' + esc(x.n || '') + '</span><span><b>' + esc(x.title) + '</b><small>' + esc(x.dateText || x.date || '') + (x.preacher ? ' · ' + esc(x.preacher) : '') + '</small></span></li>';
    }).join('');
    var hasNext = !!nextItem(1, true), hasPrev = !!nextItem(-1, true);
    root.querySelectorAll('[data-act="next"]').forEach(function (b) { b.disabled = !hasNext; });
    root.querySelectorAll('[data-act="prev"]').forEach(function (b) { b.disabled = !hasPrev; });
    trPlace();
  }

  function pauseAudio() {
    if (audioEl && !audioEl.paused) audioEl.pause();
  }
  function toggle() {
    if (mode !== 'listen' || !audioEl) return;
    if (audioEl.paused) { var p = audioEl.play(); if (p && p.catch) p.catch(function () {}); }
    else audioEl.pause();
  }

  /* t484u: przyspieszony podgląd samego kazania podczas przewijania (±10 s i przeciąganie suwaka).
     Drugi, ukryty element <audio id="schp-scrub-audio"> (preload=metadata, preservesPitch=false) nie psuje stanu głównego odtwarzacza.
     Ograniczenia przeglądarek: Gecko (Firefox) wycisza dźwięk powyżej 4×, WebKit/Safari (iOS) bezpiecznie trzyma do 4× (fallback 2×),
     Chromium pozwala do 8× (limit 16×). W razie błędu/braku wsparcia – po prostu cisza. */
  var tapeFx = (function () {
    var cfg = window.SCH_PLAYER_CFG || {};
    var on = cfg.dzwiek !== false;
    var vol = typeof cfg.glosnosc === 'number' ? clamp(cfg.glosnosc, 0, 1) : 0.6;
    var cfgTempo = typeof cfg.tempo === 'number' ? cfg.tempo : 5;
    var ua = (navigator && navigator.userAgent) || '';
    var isGecko = /Firefox/i.test(ua);
    var isSafari = (/iPad|iPhone|iPod/i.test(ua)) || (/AppleWebKit/i.test(ua) && !/Chrome|Chromium|Edg|OPR|Android/i.test(ua));
    var maxRate = (isGecko || isSafari) ? 4 : 8;
    var scrubEl = null, curSrc = '';
    var sweepTimer = 0, fadeTimer = 0, stopTimer = 0;
    var mutedByUs = false, prevMainMuted = false, restoreTarget = null;
    var scrubbing = false, lastV = null, lastT = 0, lastSeekAt = 0;
    var st = window.SCH_TAPE_FX = {
      enabled: on, volume: vol, tempo: cfgTempo, maxRate: maxRate,
      sweeps: 0, scrubs: 0, active: false, lastRate: 0,
      preservesPitch: true, lastStart: 0, lastEnd: 0, advanced: 0,
      errors: 0, mode: 'kazanie'
    };

    function disablePitch(el) {
      try {
        if ('preservesPitch' in el) el.preservesPitch = false;
        if ('webkitPreservesPitch' in el) el.webkitPreservesPitch = false;
        if ('mozPreservesPitch' in el) el.mozPreservesPitch = false;
      } catch (e) {}
    }

    function setRate(el, r) {
      var target = clamp(r, 1.25, maxRate);
      try { el.playbackRate = target; }
      catch (e1) {
        try { el.playbackRate = Math.min(target, 4); }
        catch (e2) { try { el.playbackRate = 2; } catch (e3) { st.errors++; } }
      }
      st.lastRate = el.playbackRate || 1;
      st.preservesPitch = !!el.preservesPitch;
    }

    function ensureEl() {
      if (!on || vol <= 0) return null;
      if (!scrubEl) {
        scrubEl = document.createElement('audio');
        scrubEl.id = 'schp-scrub-audio';
        scrubEl.preload = 'metadata';
        scrubEl.setAttribute('playsinline', '');
        scrubEl.style.display = 'none';
        disablePitch(scrubEl);
        scrubEl.addEventListener('error', function () { st.errors++; });
        document.body.appendChild(scrubEl);
      }
      return scrubEl;
    }

    function setSrc(url) {
      curSrc = url || '';
      if (!scrubEl || !curSrc) return;
      if (scrubEl.src !== curSrc) {
        try { scrubEl.pause(); } catch (e) {}
        scrubEl.src = curSrc;
        disablePitch(scrubEl);
      }
    }

    function prime(url) {
      if (url) curSrc = url;
      var el = ensureEl();
      if (!el) return;
      if (curSrc && el.src !== curSrc) el.src = curSrc;
      disablePitch(el);
    }

    function muteMain() {
      if (!audioEl || mutedByUs) return;
      prevMainMuted = !!audioEl.muted;
      audioEl.muted = true;
      mutedByUs = true;
    }

    function unmuteMain(reposition) {
      if (!audioEl || !mutedByUs) return;
      if (typeof reposition === 'number' && !audioEl.paused && isFinite(audioEl.duration)) {
        audioEl.currentTime = clamp(reposition, 0, audioEl.duration || 0);
      }
      audioEl.muted = prevMainMuted;
      mutedByUs = false;
      restoreTarget = null;
    }

    function clearTimers() {
      if (sweepTimer) { clearTimeout(sweepTimer); sweepTimer = 0; }
      if (fadeTimer) { clearInterval(fadeTimer); fadeTimer = 0; }
      if (stopTimer) { clearTimeout(stopTimer); stopTimer = 0; }
    }

    function fadeOutAndPause(el, ms, done) {
      if (fadeTimer) { clearInterval(fadeTimer); fadeTimer = 0; }
      var startVol = el.volume, steps = Math.max(1, Math.round(ms / 25)), i = 0;
      fadeTimer = setInterval(function () {
        i++;
        try { el.volume = Math.max(0, startVol * (1 - i / steps)); } catch (e) {}
        if (i >= steps) {
          clearInterval(fadeTimer); fadeTimer = 0;
          try {
            st.lastEnd = el.currentTime || 0;
            st.advanced = Math.max(0, st.lastEnd - st.lastStart);
            el.pause();
          } catch (e) {}
          st.active = false;
          if (done) done();
        }
      }, 25);
    }

    function sweep(fromT, toT, dir) {
      var el = ensureEl();
      if (!el || !audioEl) return;
      var src = curSrc || audioEl.currentSrc || audioEl.src;
      if (!src) return;
      if (el.src !== src) el.src = src;
      clearTimers();
      scrubbing = false;
      var dur = isFinite(audioEl.duration) ? audioEl.duration : 0;
      var startPos = clamp(dir > 0 ? fromT : toT, 0, dur || 0);
      var wasPlaying = !audioEl.paused;
      if (wasPlaying) { muteMain(); restoreTarget = toT; }
      disablePitch(el);
      setRate(el, cfgTempo * (dir < 0 ? 0.9 : 1));
      try { el.volume = vol; } catch (e) {}
      try { el.currentTime = startPos; } catch (e) {}
      st.sweeps++;
      st.active = true;
      st.lastStart = startPos;
      st.lastEnd = startPos;
      st.advanced = 0;
      var p = el.play();
      if (p && p.catch) p.catch(function () {
        st.errors++;
        st.active = false;
        unmuteMain(restoreTarget);
      });
      sweepTimer = setTimeout(function () {
        sweepTimer = 0;
        fadeOutAndPause(el, 80, function () { unmuteMain(restoreTarget); });
      }, 560);
    }

    function scrubMove(v) {
      var el = ensureEl();
      if (!el || !audioEl) return;
      var src = curSrc || audioEl.currentSrc || audioEl.src;
      if (!src) return;
      if (el.src !== src) el.src = src;
      if (sweepTimer) { clearTimeout(sweepTimer); sweepTimer = 0; }
      if (fadeTimer) { clearInterval(fadeTimer); fadeTimer = 0; }
      var now = performance.now();
      var dur = isFinite(audioEl.duration) ? audioEl.duration : 0;
      var pos = clamp(v, 0, dur || 0);
      if (!scrubbing) {
        scrubbing = true;
        st.scrubs++;
        muteMain();
        lastV = pos; lastT = now; lastSeekAt = 0;
        st.lastStart = pos;
      }
      var dt = Math.max(16, now - lastT);
      var speed = clamp(Math.abs(pos - lastV) / dt * 4, 0, 1);
      lastV = pos; lastT = now;
      disablePitch(el);
      setRate(el, 1.8 + speed * (Math.max(2.5, Math.min(cfgTempo, maxRate)) - 1.8));
      try { el.volume = clamp(vol * (0.45 + 0.55 * speed), 0, 1); } catch (e) {}
      if (!lastSeekAt || (now - lastSeekAt) >= 120 || Math.abs(pos - (el.currentTime || 0)) > 2) {
        try { el.currentTime = pos; } catch (e) {}
        lastSeekAt = now;
      }
      st.active = true;
      if (el.paused) {
        var p = el.play();
        if (p && p.catch) p.catch(function () { st.errors++; });
      }
      if (stopTimer) clearTimeout(stopTimer);
      stopTimer = setTimeout(function () {
        stopTimer = 0;
        if (scrubEl && !scrubEl.paused) fadeOutAndPause(scrubEl, 120);
      }, 150);
    }

    function stop() {
      clearTimers();
      scrubbing = false;
      lastV = null;
      if (scrubEl) {
        try {
          if (!scrubEl.paused) {
            st.lastEnd = scrubEl.currentTime || 0;
            st.advanced = Math.max(0, st.lastEnd - st.lastStart);
            scrubEl.pause();
          }
        } catch (e) {}
      }
      st.active = false;
      unmuteMain(null);
    }

    return { setSrc: setSrc, prime: prime, sweep: sweep, scrub: scrubMove, stop: stop };
  })();
  function skip(delta) {
    if (mode !== 'listen' || !audioEl) return;
    var dur = isFinite(audioEl.duration) ? audioEl.duration : 0;
    var fromT = audioEl.currentTime || 0;
    var toT = clamp(fromT + delta, 0, dur || 0);
    audioEl.currentTime = toT;
    tapeFx.sweep(fromT, toT, delta);
  }
  function goAdj(dir) {
    var n = nextItem(dir, true);
    if (n) start(n.id, mode, contextIds);
  }
  function finishAndNext() {
    if (current) played[current.id] = true;
    var n = nextItem(1);
    if (n) start(n.id, mode, contextIds);
    else { save(); setPlaying(false); }
  }
  function setPlaying(on) {
    var b = $('.schp-pp', root);
    if (b) { b.textContent = on ? '❚❚' : '▶'; b.setAttribute('aria-label', on ? 'Wstrzymaj' : 'Odtwórz'); }
    try { if (navigator.mediaSession) navigator.mediaSession.playbackState = on ? 'playing' : 'paused'; } catch (e) {}
  }
  function onTime() {
    if (!audioEl || mode !== 'listen' || seekLock) return;
    var dur = isFinite(audioEl.duration) ? audioEl.duration : 0;
    var cur = audioEl.currentTime || 0;
    var seek = $('.schp-seek', root);
    seek.max = dur || 0;
    seek.value = cur;
    $('.schp-tcur', root).textContent = fmt(cur);
    $('.schp-tdur', root).textContent = fmt(dur);
    deck.p = dur ? clamp(cur / dur, 0, 1) : 0;
    if (!deck.raf) drawDeck();
    if (Math.floor(cur) % 5 === 0) save();
    posState();
  }
  function artList(it) {
    var out = [], seen = {};
    (it ? [it.cover, it.thumb] : []).forEach(function (u) {
      if (!u || seen[u]) return;
      seen[u] = 1;
      var src = u;
      if (/^\/(?!\/)/.test(src)) src = (location.origin || '') + src;
      var typ = /\.png(\?|$)/i.test(u) ? 'image/png' : (/\.webp(\?|$)/i.test(u) ? 'image/webp' : 'image/jpeg');
      out.push({ src: src, sizes: '512x512', type: typ });
    });
    return out;
  }
  function posState() {
    if (!navigator.mediaSession || typeof navigator.mediaSession.setPositionState !== 'function') return;
    if (mode !== 'listen' || !audioEl) return;
    var dur = audioEl.duration;
    if (!isFinite(dur) || dur <= 0) return;
    try {
      navigator.mediaSession.setPositionState({
        duration: dur,
        playbackRate: audioEl.playbackRate || rate || 1,
        position: Math.min(Math.max(0, audioEl.currentTime || 0), dur)
      });
    } catch (e) {}
  }
  function mediaSession() {
    if (!navigator.mediaSession || !current) return;
    try {
      navigator.mediaSession.metadata = new window.MediaMetadata({
        title: current.title,
        artist: current.preacher || '',
        album: current.series || 'Nauczanie · SCh Puławska',
        artwork: artList(current)
      });
    } catch (e) {}
    function bind(name, fn) { try { navigator.mediaSession.setActionHandler(name, fn); } catch (e) {} }
    bind('play', function () { if (mode === 'listen') toggle(); else if (ytPlayer && ytPlayer.playVideo) ytPlayer.playVideo(); });
    bind('pause', function () { if (mode === 'listen') { if (!audioEl.paused) audioEl.pause(); } else if (ytPlayer && ytPlayer.pauseVideo) ytPlayer.pauseVideo(); });
    bind('previoustrack', function () { goAdj(-1); });
    bind('nexttrack', function () { goAdj(1); });
    bind('seekbackward', function () { skip(-10); });
    bind('seekforward', function () { skip(10); });
    bind('seekto', function (d) {
      if (mode !== 'listen' || !audioEl) return;
      var t = d && isFinite(d.seekTime) ? d.seekTime : 0;
      audioEl.currentTime = clamp(t, 0, audioEl.duration || 0);
      posState();
    });
    posState();
  }
  function save() {
    if (!current) return;
    var t = 0;
    if (mode === 'listen' && audioEl) t = audioEl.currentTime || 0;
    else if (mode === 'watch' && ytPlayer && ytPlayer.getCurrentTime) try { t = ytPlayer.getCurrentTime() || 0; } catch (e) {}
    try {
      localStorage.setItem(STORE, JSON.stringify({ id: current.id, mode: mode, t: t, rate: rate, ctx: contextIds, ts: Date.now() }));
    } catch (e) {}
  }
  /* Zamknięcie okna z wideo: wideo staje, a jeśli wcześniej było audio, pasek wraca (wstrzymany). */
  function closeVideo() {
    if (!root) return;
    save();
    if (ytPlayer && ytPlayer.stopVideo) try { ytPlayer.stopVideo(); } catch (e) {}
    $('.schp-video', root).hidden = true;
    document.documentElement.classList.remove('schp-video-on');
    if (audioItem && audioEl && audioEl.src) {
      current = audioItem; mode = 'listen';
      $('.schp-bar', root).hidden = false;
      renderMeta(); setPlaying(!audioEl.paused); onTime();
    } else {
      root.hidden = true;
      document.documentElement.classList.remove('schp-on');
    }
    var lf = lastFocus; lastFocus = null;
    if (lf && lf.focus && document.contains(lf)) try { lf.focus({ preventScroll: true }); } catch (e) {}
  }
  function close() {
    save();
    var rm = root && $('.schp-rate-menu', root); if (rm) { rm.hidden = true; var rb = $('.schp-rate', root); if (rb) rb.setAttribute('aria-expanded', 'false'); }
    pauseAudio();
    if (ytPlayer && ytPlayer.stopVideo) try { ytPlayer.stopVideo(); } catch (e) {}
    if (root) root.hidden = true;
    audioItem = null;
    document.documentElement.classList.remove('schp-on', 'schp-video-on');
  }

  function idsFromEl(el) {
    var wrap = el.closest('[data-sch-queue]') || el.closest('.sr-list') || el.closest('#kazania') || el.closest('#car-kaz') || el.closest('.feat-sermon');
    if (!wrap) return [];
    return uniqueIds([].map.call(wrap.querySelectorAll('[data-id]'), function (n) { return n.getAttribute('data-id'); }));
  }

  document.addEventListener('click', function (ev) {
    // zwykły link wewnątrz klikalnego wiersza (np. „Seria: …” na liście kaznodziei) prowadzi pod swój adres, nie uruchamia odtwarzacza
    var lnk = ev.target.closest('a[href]');
    if (lnk && !lnk.hasAttribute('data-sch-play')) return;
    var a = ev.target.closest('[data-sch-play]');
    if (!a) return;
    var id = a.getAttribute('data-id');
    var m = a.getAttribute('data-sch-play');
    if (!id) return;
    ev.preventDefault();
    if (m === 'listen') tapeFx.prime(); // gest użytkownika: AudioContext + leniwe wczytanie nagrań przewijania
    ev.stopPropagation();
    played = {};
    var at = parseFloat(a.getAttribute('data-t') || '') || 0;
    if (a.hasAttribute('data-tr')) { build(); trBuild(); tr.open = false; trSetOpen(true); }
    start(id, m, idsFromEl(a), at ? { t: at } : null);
  });

  window.SCHPlayer = { isPlaying: function () { return !!(audioEl && !audioEl.paused); }, watch: function (id, ctx) { played = {}; start(id, 'watch', ctx); }, listen: function (id, ctx) { played = {}; start(id, 'listen', ctx); }, close: close };

  /* Po przejściu na inną podstronę pokaż pasek wstrzymany, żeby można było kontynuować. */
  try {
    var st = JSON.parse(localStorage.getItem(STORE) || 'null');
    if (st && st.id && itemOf(st.id) && (Date.now() - (st.ts || 0)) < 1000 * 60 * 60 * 24) {
      rate = RATES.indexOf(st.rate) >= 0 ? st.rate : 1;
      var bootResume = function () {
        build();
        current = itemOf(st.id);
        mode = st.mode === 'watch' ? 'listen' : (st.mode || 'listen'); // nie autoplay wideo bez gestu; pasek audio do wznowienia
        if (st.mode === 'watch' && current.video) {
          /* pokaż pasek z przyciskiem kontynuacji oglądania */
          mode = 'listen';
        }
        contextIds = st.ctx || [];
        audioItem = current.audio ? current : null;
        root.hidden = false;
        document.documentElement.classList.add('schp-on');
        $('.schp-video', root).hidden = true;
        $('.schp-bar', root).hidden = false;
        renderMeta();
        if (current.audio && st.mode === 'listen') {
          audioEl.src = current.audio;
          audioEl.playbackRate = rate;
          var resumeT = st.t || 0;
          audioEl.addEventListener('loadedmetadata', function once() {
            audioEl.currentTime = resumeT;
            audioEl.playbackRate = rate;
            audioEl.removeEventListener('loadedmetadata', once);
            onTime();
          });
        }
        var pp = $('.schp-pp', root);
        if (pp) {
          pp.setAttribute('aria-label', 'Kontynuuj');
          var orig = pp.getAttribute('data-act');
          pp.addEventListener('click', function resumeOnce(ev) {
            ev.stopPropagation();
            if (st.mode === 'watch' && current.video) start(current.id, 'watch', contextIds, { t: st.t || 0 });
            else start(current.id, 'listen', contextIds, { t: st.t || 0 });
            pp.removeEventListener('click', resumeOnce);
            pp.setAttribute('data-act', orig || 'play');
          }, { once: true });
        }
      };
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bootResume);
      else bootResume();
    }
  } catch (e) {}
})();
