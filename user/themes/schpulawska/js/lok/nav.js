/* Płynna nawigacja: kliknięcie linku w obrębie lokalizacji podmienia tylko <main id="tresc"> (fetch + history.pushState),
   dzięki czemu pasek audio i element <audio> (poza <main>, tworzone przez player.js) grają bez przerwy.
   Po każdej podmianie: tytuł, opis, aktywne menu, przewijanie, style i skrypty strony są wczytywane od nowa
   (nasłuchy na document/window, interwały i obserwatory poprzedniej strony są sprzątane).
   Wyjątki (zwykła nawigacja): /panel, /admin, pliki do pobrania, .ics, linki zewnętrzne, przełącznik lokalizacji,
   modyfikatory klawiszy, target=_blank. Przy każdym błędzie – zwykłe przejście na stronę. */
(function () {
  'use strict';
  if (!window.fetch || !window.history || !history.pushState || !window.DOMParser || window.SCHNav) return;

  var PERSIST_JS = /\/js\/lok\/(menu|player|nav)\.js(\?|$)/;
  var PERSIST_CSS = /\/css\/(lok|lok-strony|lok-player)\.css(\?|$)|fonts\.googleapis\.com/;
  var SKIP_EXT = /\.(ics|pdf|zip|rar|7z|mp3|m4a|wav|mp4|mov|jpe?g|png|gif|webp|svg|docx?|xlsx?|pptx?|json|xml|txt|csv|vcf)$/i;
  var main = document.getElementById('tresc');
  if (!main) return;

  /* ---------- rejestr zasobów strony (do sprzątania przy podmianie) ---------- */
  var rec = null;
  var scope = { listeners: [], intervals: [], observers: [], nodes: [] };
  var bodyBefore = null;

  var addL = EventTarget.prototype.addEventListener;
  EventTarget.prototype.addEventListener = function (t, f, o) {
    if (rec && (this === document || this === window)) rec.listeners.push([this, t, f, o]);
    return addL.call(this, t, f, o);
  };
  var setI = window.setInterval;
  window.setInterval = function () {
    var id = setI.apply(window, arguments);
    if (rec) rec.intervals.push(id);
    return id;
  };
  ['IntersectionObserver', 'ResizeObserver', 'MutationObserver'].forEach(function (name) {
    var Orig = window[name];
    if (!Orig) return;
    window[name] = function () {
      var o = new (Function.prototype.bind.apply(Orig, [null].concat([].slice.call(arguments))))();
      if (rec) rec.observers.push(o);
      return o;
    };
    window[name].prototype = Orig.prototype;
  });

  function snapshotBody() { bodyBefore = [].slice.call(document.body.children); }
  function collectBodyNodes(s) {
    [].forEach.call(document.body.children, function (n) { if (bodyBefore.indexOf(n) < 0) s.nodes.push(n); });
  }
  function dispose(s) {
    s.listeners.forEach(function (l) { try { l[0].removeEventListener(l[1], l[2], l[3]); } catch (e) {} });
    s.intervals.forEach(function (id) { clearInterval(id); });
    s.observers.forEach(function (o) { try { o.disconnect(); } catch (e) {} });
    s.nodes.forEach(function (n) { if (n.parentNode) n.parentNode.removeChild(n); });
    s.listeners = []; s.intervals = []; s.observers = []; s.nodes = [];
  }

  /* ---------- pomocnicze ---------- */
  var homePath = (function () {
    try { return new URL((window.SCH_LINKS && window.SCH_LINKS.home) || '/', location.href).pathname.replace(/\/+$/, ''); } catch (e) { return ''; }
  })();
  var live = document.createElement('div');
  live.className = 'sr-only'; live.setAttribute('aria-live', 'polite'); live.id = 'nav-live';
  document.body.appendChild(live);

  function eligible(a, ev) {
    if (!a || ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) return null;
    if (a.target && a.target !== '_self') return null;
    if (a.hasAttribute('download') || a.hasAttribute('data-no-swap')) return null;
    if (/\bexternal\b/.test(a.getAttribute('rel') || '')) return null;
    if (a.closest('.loc-switch')) return null;
    var href = a.getAttribute('href');
    if (!href || href.charAt(0) === '#') return null;
    var u;
    try { u = new URL(a.href, location.href); } catch (e) { return null; }
    if (u.origin !== location.origin || !/^https?:$/.test(u.protocol)) return null;
    var p = u.pathname.replace(/\/+$/, '');
    if (homePath && p !== homePath && p.indexOf(homePath + '/') !== 0) return null;
    if (/^\/(panel|admin)(\/|$)/.test(u.pathname) || /\/(panel|admin)(\/|$)/.test(p.slice(homePath.length))) return null;
    if (SKIP_EXT.test(u.pathname) || /\/ics$/.test(u.pathname) || /\/(feed|api)(\/|$)/.test(p.slice(homePath.length))) return null;
    if (u.pathname === location.pathname && u.search === location.search && u.hash) return null; // kotwica na tej samej stronie
    return u;
  }

  function sameKey(doc) {
    var a = (doc.body.className.match(/\blok-(\w+)/) || [])[1], b = (document.body.className.match(/\blok-(\w+)/) || [])[1];
    return a && a === b && doc.documentElement.getAttribute('data-paleta') === document.documentElement.getAttribute('data-paleta');
  }

  function loadCss(doc) {
    var want = [].filter.call(doc.head.querySelectorAll('link[rel=stylesheet]'), function (l) { return !PERSIST_CSS.test(l.getAttribute('href') || ''); });
    var wantHrefs = want.map(function (l) { return new URL(l.getAttribute('href'), location.href).href; });
    var have = {};
    [].forEach.call(document.head.querySelectorAll('link[rel=stylesheet]'), function (l) { have[l.href] = l; });
    var waits = [];
    want.forEach(function (l, i) {
      var h = wantHrefs[i];
      if (have[h]) return;
      var n = document.createElement('link');
      n.rel = 'stylesheet'; n.href = h; n.setAttribute('data-nav-css', '');
      waits.push(new Promise(function (res) { n.onload = n.onerror = res; setTimeout(res, 4000); }));
      document.head.appendChild(n);
    });
    return { done: Promise.all(waits), wantHrefs: wantHrefs };
  }
  function pruneCss(wantHrefs) {
    [].forEach.call(document.head.querySelectorAll('link[rel=stylesheet]'), function (l) {
      var href = l.getAttribute('href') || '';
      if (PERSIST_CSS.test(href)) return;
      if (wantHrefs.indexOf(l.href) < 0) l.parentNode.removeChild(l);
    });
  }

  function syncHead(doc) {
    document.title = doc.title;
    var md = doc.querySelector('meta[name=description]'), cur = document.querySelector('meta[name=description]');
    if (md && cur) cur.setAttribute('content', md.getAttribute('content') || '');
    var rb = doc.querySelector('meta[name=robots]'), cr = document.querySelector('meta[name=robots]');
    if (rb && cr) cr.setAttribute('content', rb.getAttribute('content') || '');
  }
  function syncBodyClass(doc) {
    var old = [].filter.call(document.body.classList, function (c) { return /^t-/.test(c); });
    old.forEach(function (c) { document.body.classList.remove(c); });
    [].forEach.call(doc.body.classList, function (c) { if (/^t-/.test(c)) document.body.classList.add(c); });
  }
  function syncMenu(doc) {
    // Tylko linki menu: przełącznik lokalizacji i logo mają ten sam adres co „Witamy” i zawsze aria-current,
    // więc wcześniej „Witamy” zostawało podkreślone po przejściu na inną stronę.
    var nu = {};
    [].forEach.call(doc.querySelectorAll('.menu a'), function (a) { nu[a.getAttribute('href')] = a.hasAttribute('aria-current') ? a.getAttribute('aria-current') : null; });
    [].forEach.call(document.querySelectorAll('.menu a'), function (a) {
      var v = nu[a.getAttribute('href')];
      if (v) a.setAttribute('aria-current', v); else a.removeAttribute('aria-current');
    });
    // Przyciski menu rozwijanego („Co robimy”): stan bierzemy z nowej strony, żeby nie zostawał po wyjściu z podstrony.
    [].forEach.call(document.querySelectorAll('.menu .sub-btn'), function (btn) {
      var nb = btn.id ? doc.getElementById(btn.id) : null;
      var on = !!(nb && nb.classList.contains('is-current'));
      btn.classList.toggle('is-current', on);
      if (on) btn.setAttribute('data-current', 'true'); else btn.removeAttribute('data-current');
    });
  }

  function execScripts(root, extra) {
    // kolejność: skrypty z <main>, potem skrypty na końcu <body> nowej strony; trwałe (menu, player, nav) pomijamy
    var list = [];
    [].forEach.call(root.querySelectorAll('script'), function (s) { list.push(s); });
    (extra || []).forEach(function (s) { list.push(s); });
    var chain = Promise.resolve();
    list.forEach(function (old) {
      var src = old.getAttribute('src');
      var txt = old.textContent || '';
      if (src && PERSIST_JS.test(src)) return;
      if (!src && (/SCH_PLAYER_ITEMS/.test(txt) || /SCHNav\.ready/.test(txt))) return;
      chain = chain.then(function () {
        return new Promise(function (res) {
          var n = document.createElement('script');
          [].forEach.call(old.attributes, function (a) { n.setAttribute(a.name, a.value); });
          if (src) {
            n.async = false;
            n.onload = n.onerror = res;
            if (old.parentNode === document.body || !old.parentNode || !root.contains(old)) document.body.appendChild(n);
            else old.parentNode.replaceChild(n, old);
          } else {
            n.textContent = txt;
            try {
              if (root.contains(old)) old.parentNode.replaceChild(n, old); else document.body.appendChild(n);
            } catch (e) {}
            res();
          }
        });
      });
    });
    return chain;
  }

  var busy = null, seq = 0;
  function go(url, push, y) {
    var my = ++seq;
    if (busy) busy.abort();
    var ctl = window.AbortController ? new AbortController() : null;
    busy = ctl;
    document.documentElement.classList.add('sch-loading');
    var fail = function () { document.documentElement.classList.remove('sch-loading'); location.assign(url); };
    return fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'sch-nav' }, signal: ctl ? ctl.signal : undefined })
      .then(function (r) {
        var ct = r.headers.get('content-type') || '';
        if (!r.ok || ct.indexOf('text/html') < 0) throw new Error('nav');
        if (r.redirected) { var ru = new URL(r.url); if (ru.origin !== location.origin) throw new Error('origin'); url = r.url; }
        return r.text();
      })
      .then(function (html) {
        if (my !== seq) return;
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var nm = doc.getElementById('tresc');
        if (!nm || !sameKey(doc)) throw new Error('layout');
        var css = loadCss(doc);
        return css.done.then(function () {
          if (my !== seq) return;
          // zapamiętaj przewinięcie bieżącego wpisu
          try { history.replaceState({ sch: 1, y: window.pageYOffset }, '', location.href); } catch (e) {}
          if (push) history.pushState({ sch: 1, y: 0 }, '', url);
          dispose(scope);
          pruneCss(css.wantHrefs);
          syncHead(doc); syncBodyClass(doc); syncMenu(doc);
          main.innerHTML = '';
          [].forEach.call(nm.childNodes, function (c) { main.appendChild(document.importNode(c, true)); });
          // skrypty z końca <body> nowej strony (po stopce)
          var extra = [], foot = doc.querySelector('footer.foot'), after = false;
          [].forEach.call(doc.body.children, function (c) {
            if (c === foot) { after = true; return; }
            if (after && c.tagName === 'SCRIPT') extra.push(c);
          });
          scope = { listeners: [], intervals: [], observers: [], nodes: [] };
          snapshotBody();
          rec = scope;
          return execScripts(main, extra).then(function () {
            collectBodyNodes(scope);
            // „load” i „DOMContentLoaded” już minęły – skrypty strony czekające na nie uruchamiamy ręcznie
            var late = scope.listeners.filter(function (l) { return (l[0] === window && l[1] === 'load') || (l[0] === document && l[1] === 'DOMContentLoaded'); });
            rec = null;
            late.forEach(function (l) { try { typeof l[2] === 'function' ? l[2].call(l[0], new Event(l[1])) : l[2].handleEvent(new Event(l[1])); } catch (e) {} });
          });
        }).then(function () {
          if (my !== seq) return;
          document.documentElement.classList.remove('sch-loading');
          var h = new URL(url, location.href).hash;
          var target = h && document.getElementById(decodeURIComponent(h.slice(1)));
          if (target) target.scrollIntoView();
          else window.scrollTo(0, typeof y === 'number' ? y : 0);
          live.textContent = '';
          setTimeout(function () { live.textContent = document.title; }, 30);
          main.setAttribute('tabindex', '-1');
          try { main.focus({ preventScroll: true }); } catch (e) {}
          document.dispatchEvent(new CustomEvent('sch:navigate', { detail: { url: url } }));
          if (window.schReveal) try { window.schReveal(); } catch (e) {}
        });
      })
      .catch(function (err) {
        rec = null;
        if (err && err.name === 'AbortError') return;
        fail();
      });
  }

  document.addEventListener('click', function (ev) {
    var a = ev.target.closest && ev.target.closest('a[href]');
    var u = eligible(a, ev);
    if (!u) return;
    ev.preventDefault();
    go(u.href, true);
  });

  window.addEventListener('popstate', function (ev) {
    var st = ev.state;
    if (st && st.sch) go(location.href, false, st.y || 0);
    else if (!location.hash) go(location.href, false, 0);
  });

  try { history.scrollRestoration = 'manual'; } catch (e) {}
  try { history.replaceState({ sch: 1, y: 0 }, '', location.href); } catch (e) {}

  rec = scope; snapshotBody();
  window.SCHNav = {
    ready: function () { collectBodyNodes(scope); rec = null; },
    go: function (u) { return go(new URL(u, location.href).href, true); }
  };
})();
