/* Odtwarzacz nauczań na stronie: wideo (YouTube IFrame API, youtube-nocookie) i audio (HTML5, enclosure z podcastu).
   Kolejka: następne według daty publikacji do przodu w liście, z której zaczęto (seria: cz. 1→2→3), bez zapętlenia.
   Audio: prędkość 0.75–2×, ±10 s, pasek postępu, Media Session, zapamiętane miejsce (localStorage). */
(function () {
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
  function uniqueIds(ids) {
    var seen = {}, out = [];
    (ids || []).forEach(function (id) {
      if (id && !seen[id]) { seen[id] = 1; out.push(id); }
    });
    return out;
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
          '<div class="schp-vid-meta"><b class="schp-vtitle" id="schp-mtitle"></b><span class="schp-vsub"></span></div>' +
          '<div class="schp-vid-ctl">' +
            '<button type="button" class="btn btn-line" data-act="prev">‹ Poprzednie</button>' +
            '<button type="button" class="btn btn-line" data-act="next">Następne ›</button>' +
          '</div>' +
          '<ol class="schp-queue" aria-label="Kolejka nauczań"></ol>' +
        '</div>' +
      '</div>' +
      '<div class="schp-bar" hidden>' +
        '<img class="schp-art" alt="">' +
        '<div class="schp-info"><b class="schp-atitle"></b><span class="schp-asub"></span></div>' +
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
        '<label class="schp-rate-wrap">Prędkość <select class="schp-rate" aria-label="Prędkość odtwarzania">' +
          RATES.map(function (r) { return '<option value="' + r + '"' + (r === 1 ? ' selected' : '') + '>' + (r === 1 ? '1×' : r + '×') + '</option>'; }).join('') +
        '</select></label>' +
        '<button type="button" class="schp-x" data-act="close" aria-label="Zamknij odtwarzacz">×</button>' +
      '</div>';
    document.body.appendChild(root);
    audioEl = document.createElement('audio');
    audioEl.id = 'schp-audio';
    audioEl.preload = 'none';
    audioEl.setAttribute('playsinline', '');
    document.body.appendChild(audioEl);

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
    });
    root.addEventListener('click', function (ev) {
      var vid = $('.schp-video', root);
      if (ev.target === vid) closeVideo();
    });
    root.addEventListener('click', function (ev) {
      var q = ev.target.closest('[data-qid]');
      if (!q) return;
      start(q.getAttribute('data-qid'), mode, contextIds);
    });
    var seek = $('.schp-seek', root);
    seek.addEventListener('input', function () { seekLock = true; $('.schp-tcur', root).textContent = fmt(parseFloat(seek.value) || 0); });
    seek.addEventListener('change', function () {
      if (audioEl && mode === 'listen') audioEl.currentTime = clamp(parseFloat(seek.value) || 0, 0, audioEl.duration || 0);
      seekLock = false;
    });
    $('.schp-rate', root).addEventListener('change', function (e) {
      rate = parseFloat(e.target.value) || 1;
      if (audioEl) audioEl.playbackRate = rate;
      save();
    });
    audioEl.addEventListener('timeupdate', onTime);
    audioEl.addEventListener('loadedmetadata', function () {
      audioEl.playbackRate = rate;
      onTime();
    });
    audioEl.addEventListener('play', function () { setPlaying(true); });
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
    renderMeta();
    if (m === 'watch') {
      pauseAudio(); // pasek audio zostaje pod oknem, wstrzymany
      var wasOpen = !$('.schp-video', root).hidden;
      if (!wasOpen) lastFocus = document.activeElement;
      $('.schp-video', root).hidden = false;
      $('.schp-bar', root).hidden = !audioItem;
      ensureYt(it.video, opts.t || 0);
      if (!wasOpen) { var mo = $('.schp-modal', root); setTimeout(function () { var x = $('.schp-video .schp-x', root); (x || mo).focus(); }, 30); }
    } else {
      audioItem = it;
      if (ytPlayer && ytPlayer.pauseVideo) try { ytPlayer.pauseVideo(); } catch (e) {}
      $('.schp-video', root).hidden = true;
      $('.schp-bar', root).hidden = false;
      if (audioEl.src !== it.audio) audioEl.src = it.audio;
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
    var sub = [current.series, current.preacher, current.dateText].filter(Boolean).join(' · ');
    $('.schp-vtitle', root).textContent = current.title;
    $('.schp-vsub', root).textContent = sub;
    var ai = mode === 'listen' ? current : audioItem;
    if (ai) {
      $('.schp-atitle', root).textContent = ai.title;
      $('.schp-asub', root).textContent = [ai.series, ai.preacher, ai.dateText].filter(Boolean).join(' · ');
    }
    var art = $('.schp-art', root);
    if (ai && ai.thumb) { art.src = ai.thumb; art.hidden = false; }
    else { art.removeAttribute('src'); art.hidden = true; }
    $('.schp-rate', root).value = String(rate);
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
  }

  function pauseAudio() {
    if (audioEl && !audioEl.paused) audioEl.pause();
  }
  function toggle() {
    if (mode !== 'listen' || !audioEl) return;
    if (audioEl.paused) { var p = audioEl.play(); if (p && p.catch) p.catch(function () {}); }
    else audioEl.pause();
  }
  function skip(delta) {
    if (mode !== 'listen' || !audioEl) return;
    var dur = isFinite(audioEl.duration) ? audioEl.duration : 0;
    audioEl.currentTime = clamp((audioEl.currentTime || 0) + delta, 0, dur || 0);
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
    if (navigator.mediaSession) navigator.mediaSession.playbackState = on ? 'playing' : 'paused';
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
    if (Math.floor(cur) % 5 === 0) save();
  }
  function mediaSession() {
    if (!navigator.mediaSession || !current) return;
    var art = current.thumb ? [{ src: current.thumb, sizes: '512x512', type: 'image/jpeg' }] : [];
    try {
      navigator.mediaSession.metadata = new window.MediaMetadata({
        title: current.title,
        artist: current.preacher || '',
        album: current.series || 'Nauczanie · SCh Puławska',
        artwork: art
      });
      navigator.mediaSession.setActionHandler('play', function () { if (mode === 'listen') toggle(); else if (ytPlayer && ytPlayer.playVideo) ytPlayer.playVideo(); });
      navigator.mediaSession.setActionHandler('pause', function () { if (mode === 'listen') { if (!audioEl.paused) audioEl.pause(); } else if (ytPlayer && ytPlayer.pauseVideo) ytPlayer.pauseVideo(); });
      navigator.mediaSession.setActionHandler('previoustrack', function () { goAdj(-1); });
      navigator.mediaSession.setActionHandler('nexttrack', function () { goAdj(1); });
      navigator.mediaSession.setActionHandler('seekbackward', function () { skip(-10); });
      navigator.mediaSession.setActionHandler('seekforward', function () { skip(10); });
    } catch (e) {}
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
    var a = ev.target.closest('[data-sch-play]');
    if (!a) return;
    var id = a.getAttribute('data-id');
    var m = a.getAttribute('data-sch-play');
    if (!id) return;
    ev.preventDefault();
    ev.stopPropagation();
    played = {};
    start(id, m, idsFromEl(a));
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
