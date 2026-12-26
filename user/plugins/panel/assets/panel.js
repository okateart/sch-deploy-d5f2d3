/* SZC-52: wspólny odczyt odpowiedzi JSON panelu. Gdy serwer odda stronę HTML (wygasła sesja, za duży plik, błąd),
   nie pokazujemy surowego „Unexpected token '<'…”, tylko zrozumiały komunikat po polsku. */
(function () {
  window.schPanelJson = function (r) {
    return r.text().then(function (txt) {
      var ct = String(r.headers.get('content-type') || '').toLowerCase();
      var j = null;
      if (ct.indexOf('json') >= 0 || /^\s*[\[{]/.test(txt)) { try { j = JSON.parse(txt); } catch (e) { j = null; } }
      // ostrzeżenie PHP wypisane przed odpowiedzią (np. „POST Content-Length … exceeds the limit” przy display_errors)
      var zaDuzyPost = /POST Content-Length of \d+ bytes exceeds the limit/i.test(txt);
      if (!j) { var k = txt.search(/[\[{]/); if (k > 0 && /<br|Warning/i.test(txt.slice(0, k))) { try { j = JSON.parse(txt.slice(k)); } catch (e) { j = null; } } }
      if (j && typeof j === 'object') return { ok: r.ok, status: r.status, j: j };
      var msg;
      if (r.status === 401 || r.status === 403 || /Logowanie do panelu/i.test(txt)) msg = 'Sesja wygasła – zaloguj się ponownie. Otwórz panel w nowej karcie, zaloguj się, a potem wróć tutaj i spróbuj jeszcze raz.';
      else if (r.status === 413 || zaDuzyPost) msg = 'Plik jest za duży dla serwera. Wybierz mniejsze zdjęcie albo mniej zdjęć naraz.';
      else if (r.status >= 500) msg = 'Serwer nie mógł wykonać tej czynności. Spróbuj jeszcze raz za chwilę.';
      else msg = 'Panel odpowiedział nieoczekiwanie (strona zamiast wyniku). Odśwież stronę i spróbuj jeszcze raz. Jeśli to się powtarza, zaloguj się ponownie.';
      var err = new Error(msg); err.schPanel = true; throw err;
    });
  };
  /* Przygotowanie zdjęć przed wysłaniem AJAX: zmniejszenie w przeglądarce (ta sama funkcja co przy polach formularza). */
  window.schPanelPrzygotujPliki = function (files) {
    var prep = window.schPanelZmniejszPliki;
    if (!prep) return Promise.resolve(files);
    return prep(files).catch(function () { return files; });
  };
})();

// Panel redaktora: podgląd zdjęcia, edytor WYSIWYG (TinyMCE), emoji, ostrzeżenie przed utratą zmian.
(function () {
  var f = document.getElementById('zdjecie'), pv = document.getElementById('preview');
  if (f && pv) f.addEventListener('change', function () {
    var file = f.files && f.files[0];
    if (!file) return;
    if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { pv.innerHTML = '<p class="msg err">To nie jest zdjęcie JPG, PNG ani WEBP. Wybierz inny plik.</p>'; f.value = ''; return; }
    if (file.size > 12 * 1048576) { pv.innerHTML = '<p class="msg err">Zdjęcie jest za duże (ponad 12 MB). Wybierz mniejsze.</p>'; f.value = ''; return; }
    var r = new FileReader();
    r.onload = function () { pv.innerHTML = ''; var i = new Image(); i.src = r.result; i.alt = 'Podgląd wybranego zdjęcia'; pv.appendChild(i); var p = document.createElement('p'); p.className = 'hint'; p.textContent = 'Nowe zdjęcie zostanie zapisane po kliknięciu „Zapisz”.'; pv.appendChild(p); };
    r.readAsDataURL(file);
  });
  var me = document.currentScript, ASSETS = me && me.dataset.assets, TOKEN = me && me.dataset.token;
  function markDirty() { dirty = true; }

  /* ---- emoji w polach zwykłego tekstu (karty, dymki) ---- */
  var EMOJI = '😀 😃 😄 😁 😊 🙂 😉 😍 🥰 😘 😇 🤗 🤩 😎 🥳 😂 🤣 😅 😢 😭 🙏 🙌 👏 👍 👋 🤝 💪 ✌️ 👌 ❤️ 🧡 💛 💚 💙 💜 🤍 💖 🔥 ✨ ⭐ 🌟 🎉 🎊 🎁 🎶 🎵 🎤 🎸 📖 📚 ✝️ 🕊️ 🕯️ 🌿 🌸 🌻 🌞 ☀️ 🌈 ☁️ ❄️ 📅 🕒 📍 🏠 ☕ 🍰 🍎 🥖 🚗 🚌 📢 📣 📝 ✅ ➡️ ❓ ❗ 💡 🎓 👨‍👩‍👧‍👦 👶 🧒 👧 🧑'.split(' ');
  document.querySelectorAll('textarea[data-emoji]').forEach(function (ta) {
    var wrap = document.createElement('div'); wrap.className = 'emoji-box';
    var btn = document.createElement('button'); btn.type = 'button'; btn.className = 'emoji-btn'; btn.textContent = '😊 Wstaw emoji'; btn.setAttribute('aria-expanded', 'false');
    var grid = document.createElement('div'); grid.className = 'emoji-grid'; grid.hidden = true; grid.setAttribute('role', 'group'); grid.setAttribute('aria-label', 'Emoji');
    EMOJI.forEach(function (e) { var b = document.createElement('button'); b.type = 'button'; b.textContent = e; b.title = e; grid.appendChild(b); });
    btn.addEventListener('click', function () { grid.hidden = !grid.hidden; btn.setAttribute('aria-expanded', String(!grid.hidden)); });
    grid.addEventListener('click', function (ev) {
      var b = ev.target.closest('button'); if (!b) return;
      var st = ta.selectionStart == null ? ta.value.length : ta.selectionStart, en = ta.selectionEnd == null ? st : ta.selectionEnd;
      ta.value = ta.value.slice(0, st) + b.textContent + ta.value.slice(en);
      ta.focus(); ta.selectionStart = ta.selectionEnd = st + b.textContent.length; markDirty();
    });
    wrap.appendChild(btn); wrap.appendChild(grid); ta.parentNode.insertBefore(wrap, ta.nextSibling);
  });

  /* ---- edytor WYSIWYG (TinyMCE, z tego samego serwera – bez zewnętrznych skryptów) ---- */
  function toEmbed(u) {
    u = (u || '').trim();
    var m = u.match(/src\s*=\s*["']([^"']+)["']/i); if (m) u = m[1].replace(/&amp;/g, '&');
    var y = u.match(/(?:youtube\.com\/(?:watch\?(?:.*&)?v=|embed\/|shorts\/)|youtu\.be\/)([\w-]{11})/); if (y) return 'https://www.youtube-nocookie.com/embed/' + y[1];
    var v = u.match(/vimeo\.com\/(?:video\/)?(\d+)/); if (v) return 'https://player.vimeo.com/video/' + v[1];
    if (/^https?:\/\/(www\.)?google\.com\/maps\/embed/.test(u) || /^https?:\/\/maps\.google\.com\/maps\?/.test(u)) return u.replace(/^http:/, 'https:');
    return '';
  }
  var COLORS = ['E31B1B', 'Czerwony', 'B10E0E', 'Ciemnoczerwony', '1A1A1A', 'Czarny', '5C5C5C', 'Szary', 'FFFFFF', 'Biały', 'F5A623', 'Pomarańczowy',
    'F2C200', 'Żółty', '2E9E4F', 'Zielony', '0B7A75', 'Morski', '1E6FD9', 'Niebieski', '6A3DB8', 'Fioletowy', 'D6336C', 'Różowy',
    'FCE9E7', 'Jasnoróżowy', 'FFF3BF', 'Jasnożółty', 'D3F9D8', 'Jasnozielony', 'D0EBFF', 'Jasnoniebieski', 'E5DBFF', 'Jasnofioletowy', 'F1F3F5', 'Jasnoszary'];
  var CONTENT_CSS = 'blockquote,.kt-park,.kk,.kt-karta,.ws-konto{display:flow-root}body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;font-size:17px;line-height:1.7;color:#1a1a1a;margin:12px 14px}' +
    'h2{font-size:1.5em;margin:1.4em 0 .5em}h3{font-size:1.2em;margin:1.2em 0 .4em}h4{font-size:.85em;letter-spacing:.1em;text-transform:uppercase;color:#b10e0e;margin:1.2em 0 .3em}' +
    'a{color:#0A5CA3}a.btn{display:inline-flex;align-items:center;justify-content:center;gap:.4em;min-height:42px;padding:.55em 1.2em;border-radius:.9rem .9rem .9rem .2rem;text-decoration:none;font-weight:700;font-size:.92em;border:2px solid #0A5CA3;color:#08487F;background:#fff}a.btn-primary{background:#0A5CA3;border-color:#0A5CA3;color:#fff}a.btn-line{background:#fff;border-color:#0A5CA3;color:#08487F}a.btn-soft{background:#E8F1FA;border-color:transparent;color:#08487F}a.btn-link{background:transparent;border-color:transparent;color:#0A5CA3;padding:.25em .15em;min-height:0}a.btn-link::after{content:" →"}' +
    'body{display:flow-root}img{max-width:100%;height:auto;border-radius:0}img.img-lewo{float:left;margin:.25em 1.4em .9em 0;max-width:48%}img.img-prawo{float:right;margin:.25em 0 .9em 1.4em;max-width:48%}img.img-srodek{display:block;float:none;margin:1em auto}img.img-maly{width:180px}img.img-sredni{width:280px}img.img-duzy{width:420px}img.img-pelny{width:100%;float:none;margin:1em 0}blockquote{margin:1.2em 0;padding:var(--cyt-pad,.2em 0 .2em 1.2em);border-left:var(--cyt-pasek-gr,3px) solid var(--cyt-pasek,#0A5CA3);background:var(--cyt-tlo,transparent);font-family:var(--cyt-serif,Georgia,"Times New Roman",serif);font-style:var(--cyt-styl,italic);font-size:var(--cyt-rozm,1rem);line-height:1.75;color:var(--cyt-kolor,#2b2b2b);text-align:var(--cyt-wyr,left)}blockquote p{margin:0 0 .5em}blockquote cite{display:block;margin-top:.6em;font-family:system-ui,sans-serif;font-style:var(--cyt-ref-styl,normal);font-weight:700;font-size:.8em;letter-spacing:.12em;text-transform:var(--cyt-ref-tt,uppercase);color:var(--cyt-gold,#0A5CA3)}blockquote cite::before{content:"— "}' +
    'table{border-collapse:collapse;width:100%}td,th{border:1px solid #d9d1c7;padding:.4em .6em}.embed{margin:1em 0}.embed iframe{width:100%;height:300px;border:0;background:#ddd}' +
    '.kk-siatka{clear:both;display:grid;grid-template-columns:repeat(auto-fill,minmax(min(100%,14.5rem),18.75rem));gap:12px;margin:1em 0}.kk{background:#fff;border:1px solid #d6dce2;border-left:4px solid #0A5CA3;border-radius:5px;padding:12px 15px;box-shadow:0 4px 14px -8px rgba(10,40,80,.24)}.kk p{margin:0 0 .3em;line-height:1.45}' +
    '.kk-etykieta{font-size:.72em;letter-spacing:.09em;text-transform:uppercase;font-weight:700;color:#0A5CA3}.kk-osoba{font-weight:800;font-size:1.02em;color:#08487F}.kk-dane{font-size:.92em}.kk-dane a{display:block;color:#08487F}.kk-akcje{display:flex;gap:7px;flex-wrap:wrap;margin-top:.6em!important}' +
    'a.kk-btn{display:inline-flex;align-items:center;justify-content:center;min-height:32px;padding:.3em .85em;border-radius:.55rem .55rem .55rem .15rem;font-weight:700;font-size:.84em;text-decoration:none;border:2px solid #0A5CA3;color:#08487F;background:transparent}a.kk-btn-tel{background:#0A5CA3;color:#fff}.kk.kk-s-line a.kk-btn{background:#fff;color:#08487F;border-color:#0A5CA3}.kk.kk-s-soft a.kk-btn{background:#E8F1FA;color:#08487F;border-color:transparent}.kk.kk-s-link a.kk-btn{background:transparent;color:#0A5CA3;border-color:transparent;padding:.2em .1em;min-height:0}.kk.kk-s-link a.kk-btn::after{content:" →"}.kk::before{content:"Karta kontaktu";display:block;font-size:10px;color:#6c7d8e;letter-spacing:.08em;text-transform:uppercase;margin-bottom:4px}' +
    '.ws-konta,.kt-lok{display:grid;grid-template-columns:repeat(auto-fill,minmax(260px,1fr));gap:14px;margin:1em 0}.ws-konto,.kt-karta{position:relative;background:#fff;border:1px solid #d0d0d0;border-radius:14px 14px 14px 0;padding:14px 16px 14px 20px;box-shadow:0 8px 18px -12px rgba(60,40,20,.35)}.kt-karta{border-left:5px solid #0A5CA3}.ws-konto p,.kt-karta p{margin:0 0 .2em}' +
    '.ws-etykieta,.kt-etykieta,.kt-biuro-t,.kt-park-t{font-weight:700;font-size:.74em;letter-spacing:.1em;text-transform:uppercase;color:#0A5CA3}.ws-nr{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin-top:.7em;padding:.55em .7em;background:#f1f1f1;border-radius:9px 9px 9px 0}.ws-nr-l{flex-basis:100%;font-weight:700;font-size:.7em;letter-spacing:.1em;text-transform:uppercase;color:#5c5c5c}.ws-nr-v{font-family:ui-monospace,Menlo,Consolas,monospace;font-weight:600}.ws-kopiuj{border:2px solid #333;background:transparent;border-radius:9px 9px 9px 2px;padding:.2em .8em;font-weight:700}.ws-tytul{font-weight:700;margin-top:.5em!important}' +
    'h2.kt-nazwa{font-size:1.7em;margin:0 0 .3em;font-weight:800}.kt-biuro{margin-top:.8em;padding-top:.7em;border-top:1px solid #d0d0d0}.kk.kk-w-karcie{border:0;box-shadow:none;padding:0;background:transparent;margin-top:.4em}.kk.kk-w-karcie::before{content:none}.kt-nw{white-space:nowrap}' +
    '.kt-park{background:#ededed;border:1px solid #d0d0d0;border-left:5px solid #0A5CA3;border-radius:14px 14px 14px 0;padding:12px 16px;margin:1em 0}.kt-park p{margin:0}' +
    '.ws-konto::after,.kt-karta::after,.kt-park::after{content:"kliknij, aby edytować";position:absolute;right:8px;top:6px;font:10px system-ui;color:#aaa;letter-spacing:.05em}.kt-park{position:relative}';
  /* t365u: jedno okno wyboru ze wspólnej galerii (/panel/galeria/lista) dla edytora tekstu.
     Wybrane zdjęcie serwer kopiuje do katalogu strony (jak „Wybierz z galerii”), więc adres działa wszędzie. */
  function galeriaWybierz(ed, up, done) {
    var baseUrl = (document.querySelector('meta[name="panel-base"]') || {}).content;
    if (!baseUrl) baseUrl = up.replace(/\/obraz\/.*$/, '');
    var listUrl = baseUrl + '/galeria/lista';
    var uploadUrl = baseUrl + '/galeria/wgraj';
    var dlg = ed.windowManager.open({
      title: 'Wybierz ze wspólnej galerii', size: 'large',
      body: { type: 'panel', items: [{ type: 'htmlpanel', html: '<div class="tgal" data-tgal><p>Wczytuję galerię…</p></div>' }] },
      buttons: [{ type: 'cancel', text: 'Anuluj' }]
    });
    var root = document.querySelector('.tox-dialog [data-tgal]');
    function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
    function loadTgal(highlightIds, msg, isErr) {
      var hi = new Set(highlightIds || []);
      fetch(listUrl, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) { return window.schPanelJson(r).then(function (x) { return x.j; }); }).then(function (j) {
        var z = (j && j.zdjecia) || [];
        if (hi.size) {
          z = z.slice().sort(function (a, b) { return (hi.has(b.id) ? 1 : 0) - (hi.has(a.id) ? 1 : 0); });
        }
        var nZ = 0, nG = 0;
        z.forEach(function (x) { if (x.kat === 'grafika') nG++; else nZ++; });
        var topHtml = '<div class="tgal-top">'
          + '<div class="tgal-tabs" role="group" aria-label="Podział galerii">'
          + '<button type="button" class="tgal-tab" data-tgal-kat="" aria-pressed="true">Wszystkie <small>' + z.length + '</small></button>'
          + '<button type="button" class="tgal-tab" data-tgal-kat="zdjecie" aria-pressed="false">Zdjęcia <small>' + nZ + '</small></button>'
          + '<button type="button" class="tgal-tab" data-tgal-kat="grafika" aria-pressed="false">Grafiki <small>' + nG + '</small></button>'
          + '</div>'
          + '<button type="button" class="tgal-up-btn" data-tgal-up>＋ Wgraj nową grafikę z dysku</button>'
          + '<input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple hidden data-tgal-file>'
          + '</div>'
          + (msg ? '<p class="tgal-up-msg' + (isErr ? ' err' : '') + '" data-tgal-msg>' + esc(msg) + '</p>' : '<p class="tgal-up-msg" data-tgal-msg hidden></p>');
        if (!z.length) {
          root.innerHTML = topHtml + '<p>Galeria jest na razie pusta. Kliknij „Wgraj nową grafikę z dysku” powyżej albo otwórz <a href="' + esc(j.adres) + '" target="_blank">Galerię</a>.</p>';
        } else {
          root.innerHTML = topHtml + '<input type="search" class="tgal-q" placeholder="Szukaj po nazwie lub tagu…" aria-label="Szukaj w galerii"><div class="tgal-grid">' + z.map(function (x) {
            var k = x.kat === 'grafika' ? 'grafika' : 'zdjecie';
            var cls = 'tgal-it' + (hi.has(x.id) ? ' is-new' : '');
            return '<button type="button" class="' + cls + '" data-id="' + esc(x.id) + '" data-kat="' + k + '" data-alt="' + esc(x.nazwa) + '" data-q="' + esc((x.q || x.nazwa + ' ' + (x.tagi || []).join(' ')).toLowerCase()) + '"><img src="' + esc(x.mini) + '" alt="" loading="lazy"><em class="tgal-kat ' + k + '">' + (k === 'grafika' ? 'Grafika' : 'Zdjęcie') + (hi.has(x.id) ? ' · nowe' : '') + '</em><span>' + esc(x.nazwa) + '</span></button>';
          }).join('') + '</div>';
        }
        var upBtn = root.querySelector('[data-tgal-up]');
        var upInp = root.querySelector('[data-tgal-file]');
        var msgEl = root.querySelector('[data-tgal-msg]');
        if (upBtn && upInp) {
          upBtn.addEventListener('click', function () { upInp.value = ''; upInp.click(); });
          upInp.addEventListener('change', function () {
            if (!upInp.files || !upInp.files.length) return;
            upBtn.disabled = true; upBtn.textContent = 'Wgrywam do galerii…';
            var wybrane = Array.prototype.slice.call(upInp.files);
            window.schPanelPrzygotujPliki(wybrane).then(function (pliki) {
            var fd = new FormData();
            fd.append('_t', TOKEN);
            for (var i = 0; i < pliki.length; i++) fd.append('pliki[]', pliki[i]);
            return fetch(uploadUrl, { method: 'POST', body: fd, credentials: 'same-origin' });
            })
              .then(function (r) { return window.schPanelJson(r); })
              .then(function (res) {
                if (!res.ok || !res.j || !res.j.ok) throw new Error((res.j && res.j.blad) || 'Nie udało się wgrać pliku.');
                var ids = (res.j.dodane || []).map(function (x) { return x.id; });
                loadTgal(ids, 'Dodano do galerii — kliknij miniaturę poniżej, aby wstawić do treści.', false);
              })
              .catch(function (err) {
                upBtn.disabled = false; upBtn.textContent = '＋ Wgraj nową grafikę z dysku';
                if (msgEl) { msgEl.hidden = false; msgEl.className = 'tgal-up-msg err'; msgEl.textContent = (err && err.schPanel && err.message) || (err && err.message && !/JSON|token|fetch/i.test(err.message) ? err.message : '') || 'Nie udało się wgrać pliku. Sprawdź połączenie i spróbuj jeszcze raz.'; }
              });
          });
        }
        var q = root.querySelector('.tgal-q'), curKat = '';
        function filterTgal() {
          if (!q) return;
          var v = q.value.trim().toLowerCase();
          root.querySelectorAll('.tgal-it').forEach(function (b) {
            var okQ = !v || b.getAttribute('data-q').indexOf(v) >= 0;
            var okK = !curKat || b.getAttribute('data-kat') === curKat;
            b.hidden = !(okQ && okK);
          });
        }
        if (q) { q.addEventListener('input', filterTgal); q.focus(); }
        root.querySelectorAll('[data-tgal-kat]').forEach(function (tb) {
          tb.addEventListener('click', function () {
            curKat = tb.getAttribute('data-tgal-kat') || '';
            root.querySelectorAll('[data-tgal-kat]').forEach(function (o) { o.setAttribute('aria-pressed', o === tb ? 'true' : 'false'); });
            filterTgal();
          });
        });
      }).catch(function () { root.innerHTML = '<p>Nie udało się wczytać galerii. Odśwież stronę i spróbuj ponownie.</p>'; });
    }
    root.addEventListener('click', function (e) {
      var b = e.target.closest('.tgal-it'); if (!b) return;
      root.querySelectorAll('.tgal-it').forEach(function (x) { x.disabled = true; }); b.classList.add('on'); b.querySelector('span').textContent = 'Kopiuję…';
      var fd = new FormData(); fd.append('_t', TOKEN); fd.append('galeria_id', b.getAttribute('data-id'));
      fetch(up, { method: 'POST', body: fd, credentials: 'same-origin' }).then(function (r) { return window.schPanelJson(r).then(function (x) { return x.j; }); }).then(function (r) {
        if (!r.location) throw new Error(r.error || 'Nie udało się dodać zdjęcia.');
        dlg.close(); done(r.location, b.getAttribute('data-alt')); ed.fire('change'); markDirty();
      }).catch(function (err) { ed.notificationManager.open({ text: err.message || 'Nie udało się dodać zdjęcia.', type: 'error', timeout: 5000 }); root.querySelectorAll('.tgal-it').forEach(function (x) { x.disabled = false; }); });
    });
    loadTgal([], '', false);
  }

  function initEditors() {
    var tas = document.querySelectorAll('textarea.wysiwyg');
    if (!tas.length) return;
    if (!window.tinymce) return; // bez edytora zostaje zwykłe pole (kod HTML)
    var small = window.innerWidth < 700;
    tas.forEach(function (ta) {
      var full = ta.dataset.mode !== 'mini', up = ta.dataset.upload || '', links = [];
      try { links = JSON.parse(ta.dataset.links || '[]'); } catch (e) {}
      var cfg = {
        target: ta, language: 'pl', language_url: ASSETS + '/tinymce/langs/pl.js', license_key: 'gpl',
        base_url: ASSETS + '/tinymce', suffix: '.min', skin_url: ASSETS + '/tinymce/skins/ui/oxide',
        content_css: ASSETS + '/tinymce/skins/content/default/content.min.css', content_style: CONTENT_CSS + ((document.querySelector('meta[name="cyt-css"]') || {}).content || ''),
        menubar: false, branding: false, promotion: false, statusbar: true, elementpath: false, resize: true,
        height: full ? (small ? 420 : 520) : (small ? 260 : 300), min_height: 200,
        toolbar_mode: small ? 'wrap' : 'sliding', browser_spellcheck: true, text_patterns: false, contextmenu: false,
        plugins: 'lists link autolink emoticons' + (full ? ' table' : '') + (full && up ? ' image' : ''),
        toolbar: full
          ? 'undo redo | blocks | bold italic underline strikethrough | forecolor backcolor | emoticons | alignleft aligncenter alignright | bullist numlist | link przycisk ' + (up ? 'image z_galerii ' : '') + 'obraz_opcje kontakt adres ramka konto cytat osadz table | hr | removeformat'
          : 'bold italic underline | forecolor backcolor | emoticons | bullist numlist | link | removeformat',
        block_formats: 'Akapit=p; Śródtytuł=h2; Podtytuł=h3; Mały podtytuł=h4',
        color_map: COLORS, color_cols: 6, custom_colors: true,
        valid_styles: { '*': 'color,background-color,text-align,text-decoration', 'img': 'width' },
        extended_valid_elements: 'button[type|class|data-kopiuj],div[class],iframe[src|title|loading|allowfullscreen|width|height],a[href|target|rel|class],img[src|alt|title|width|height|class|style]',
        convert_urls: false, entity_encoding: 'raw', link_title: false, link_default_target: '', link_list: links,
        link_target_list: [{ title: 'Ta sama karta', value: '' }, { title: 'Nowa karta', value: '_blank' }],
        link_assume_external_targets: 'https',
        table_default_attributes: {}, table_default_styles: {}, table_appearance_options: false, table_advtab: false, table_cell_advtab: false, table_row_advtab: false, table_resize_bars: false,
        image_advtab: false, image_dimensions: false, image_caption: false, image_description: true, image_uploadtab: !!up, paste_data_images: !!up, automatic_uploads: !!up,
        /* t365u: przy polu „Źródło” w oknie obrazu – wybór ze wspólnej galerii panelu (ta sama co „Wybierz z galerii”) */
        file_picker_types: up ? 'image' : '',
        file_picker_callback: up ? function (cb) { galeriaWybierz(window.tinymce.activeEditor, up, function (loc, alt) { cb(loc, { alt: alt }); }); } : undefined,
        images_upload_handler: function (blob) {
          return new Promise(function (resolve, reject) {
            var fd = new FormData(); fd.append('_t', TOKEN); fd.append('file', blob.blob(), blob.filename());
            fetch(up, { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return window.schPanelJson(r); })
              .then(function (x) { if (x.ok && x.j.location) resolve(x.j.location); else reject({ message: x.j.error || 'Nie udało się wgrać zdjęcia.', remove: true }); })
              .catch(function (err) { reject({ message: (err && err.schPanel && err.message) || 'Brak połączenia. Spróbuj jeszcze raz.', remove: true }); });
          });
        },
        setup: function (ed) {
          ed.on('dirty', markDirty);
          function openBtnDialog() {
            var a = ed.dom.getParent(ed.selection.getNode(), 'a');
            if (!a) { ed.notificationManager.open({ text: 'Najpierw zaznacz tekst i dodaj link (przycisk „Link”), potem kliknij „Przycisk”.', type: 'info', timeout: 5000 }); return; }
            var cur = 'btn btn-primary';
            if (ed.dom.hasClass(a, 'btn-line')) cur = 'btn btn-line';
            else if (ed.dom.hasClass(a, 'btn-soft')) cur = 'btn btn-soft';
            else if (ed.dom.hasClass(a, 'btn-link')) cur = 'btn btn-link';
            else if (ed.dom.hasClass(a, 'btn')) cur = 'btn btn-primary';
            ed.windowManager.open({
              title: 'Styl przycisku',
              body: { type: 'panel', items: [
                { type: 'listbox', name: 'styl', label: 'Wygląd przycisku (zgodny ze stroną)', items: [
                  { text: 'Domyślny (ze strony – wypełniony)', value: 'btn btn-primary' },
                  { text: 'Obrys (biały z kolorową ramką)', value: 'btn btn-line' },
                  { text: 'Jasny / delikatny', value: 'btn btn-soft' },
                  { text: 'Link ze strzałką →', value: 'btn btn-link' },
                  { text: 'Zwykły link (usuń wygląd przycisku)', value: '' }
                ] }
              ] },
              initialData: { styl: cur },
              buttons: [{ type: 'cancel', text: 'Anuluj' }, { type: 'submit', text: 'Zastosuj', buttonType: 'primary' }],
              onSubmit: function (api) {
                var st = api.getData().styl || '';
                ed.undoManager.transact(function () { ed.dom.setAttrib(a, 'class', st || null); });
                ed.nodeChanged(); ed.fire('change'); markDirty();
                api.close();
              }
            });
          }
          ed.ui.registry.addToggleButton('przycisk', {
            text: 'Przycisk', tooltip: 'Zamień zaznaczony link w przycisk i wybierz jego styl',
            onAction: openBtnDialog,
            onSetup: function (api) { var h = function () { api.setActive(!!ed.dom.getParent(ed.selection.getNode(), 'a.btn')); }; ed.on('NodeChange', h); return function () { ed.off('NodeChange', h); }; }
          });
          ed.ui.registry.addButton('przycisk_styl', { text: 'Styl przycisku', tooltip: 'Zmień wygląd przycisku', onAction: openBtnDialog });
          ed.ui.registry.addButton('przycisk_usun', { text: 'Zwykły link', tooltip: 'Usuń styl przycisku (zostaw zwykły link)', onAction: function () {
            var a = ed.dom.getParent(ed.selection.getNode(), 'a.btn'); if (!a) return;
            ed.undoManager.transact(function () { ed.dom.setAttrib(a, 'class', null); });
            ed.nodeChanged(); ed.fire('change'); markDirty();
          } });
          ed.ui.registry.addContextToolbar('przycisk_ctx', {
            predicate: function (n) { return n.nodeName !== 'IMG' && !!ed.dom.getParent(n, 'a.btn'); },
            items: 'przycisk_styl przycisk_usun', position: 'node', scope: 'node'
          });
          /* t354u: ustawianie położenia i rozmiaru grafik (pasek kontekstowy po kliknięciu w obrazek + okno „Układ grafiki”) */
          var IMG_POS = ['img-lewo', 'img-srodek', 'img-prawo'];
          var IMG_SIZ = ['img-maly', 'img-sredni', 'img-duzy', 'img-pelny'];
          function selImg() {
            var n = ed.selection.getNode();
            return (n && n.nodeName === 'IMG') ? n : null;
          }
          function setImgPos(cls) {
            var img = selImg(); if (!img) return;
            ed.undoManager.transact(function () {
              IMG_POS.forEach(function (c) { ed.dom.removeClass(img, c); });
              if (cls) ed.dom.addClass(img, cls);
            });
            ed.nodeChanged(); ed.fire('change'); markDirty();
          }
          function setImgSize(cls, customW) {
            var img = selImg(); if (!img) return;
            ed.undoManager.transact(function () {
              IMG_SIZ.forEach(function (c) { ed.dom.removeClass(img, c); });
              ed.dom.setStyle(img, 'width', customW || '');
              ed.dom.setAttrib(img, 'width', null);
              ed.dom.setAttrib(img, 'height', null);
              if (cls) ed.dom.addClass(img, cls);
            });
            ed.nodeChanged(); ed.fire('change'); markDirty();
          }
          function openImgDialog() {
            var img = selImg();
            if (!img) { ed.notificationManager.open({ text: 'Najpierw kliknij wybraną grafikę w treści, potem ustaw jej położenie i rozmiar.', type: 'info', timeout: 5000 }); return; }
            var curPos = IMG_POS.filter(function (c) { return ed.dom.hasClass(img, c); })[0] || '';
            var curSiz = IMG_SIZ.filter(function (c) { return ed.dom.hasClass(img, c); })[0] || '';
            var curW = img.style && img.style.width ? img.style.width : '';
            if (curW && !curSiz) curSiz = 'wlasny';
            ed.windowManager.open({
              title: 'Układ i rozmiar grafiki',
              body: { type: 'panel', items: [
                { type: 'listbox', name: 'pos', label: 'Położenie i opływanie tekstu', items: [
                  { text: 'Domyślnie (w kolumnie, bez opływania)', value: '' },
                  { text: 'Po lewej (tekst opływa z prawej)', value: 'img-lewo' },
                  { text: 'Po prawej (tekst opływa z lewej)', value: 'img-prawo' },
                  { text: 'Na środku (bez opływania)', value: 'img-srodek' }
                ] },
                { type: 'listbox', name: 'siz', label: 'Rozmiar grafiki', items: [
                  { text: 'Naturalny / domyślny', value: '' },
                  { text: 'Mały (180 px)', value: 'img-maly' },
                  { text: 'Średni (280 px)', value: 'img-sredni' },
                  { text: 'Duży (420 px)', value: 'img-duzy' },
                  { text: 'Pełna szerokość (100%)', value: 'img-pelny' },
                  { text: 'Własna szerokość (wpisz poniżej)', value: 'wlasny' }
                ] },
                { type: 'input', name: 'w', label: 'Własna szerokość (np. 220px lub 35%)' },
                { type: 'input', name: 'alt', label: 'Opis grafiki (tekst alternatywny)' }
              ] },
              initialData: { pos: curPos, siz: curSiz, w: curW, alt: img.getAttribute('alt') || '' },
              buttons: [{ type: 'cancel', text: 'Anuluj' }, { type: 'submit', text: 'Zastosuj', buttonType: 'primary' }],
              onSubmit: function (api) {
                var d = api.getData();
                var cw = (d.w || '').trim();
                if (d.siz === 'wlasny' || (cw && d.siz === '')) {
                  if (!/^\d{2,4}(px|%)$/i.test(cw)) { ed.notificationManager.open({ text: 'Podaj szerokość np. 220px albo 35%.', type: 'error', timeout: 4000 }); return; }
                  setImgSize('', cw.toLowerCase());
                } else {
                  setImgSize(d.siz, '');
                }
                setImgPos(d.pos);
                ed.dom.setAttrib(img, 'alt', d.alt || '');
                api.close();
              }
            });
          }
          ed.ui.registry.addButton('obraz_opcje', { text: 'Układ grafiki', tooltip: 'Położenie względem tekstu i rozmiar wybranej grafiki', onAction: openImgDialog });
          [['img_lewo', '← Po lewej', 'img-lewo'], ['img_srodek', 'Na środku', 'img-srodek'], ['img_prawo', 'Po prawej →', 'img-prawo']].forEach(function (it) {
            ed.ui.registry.addToggleButton(it[0], {
              text: it[1], tooltip: it[1],
              onAction: function () { var img = selImg(); setImgPos(img && ed.dom.hasClass(img, it[2]) ? '' : it[2]); },
              onSetup: function (api) { var h = function () { var img = selImg(); api.setActive(!!(img && ed.dom.hasClass(img, it[2]))); }; ed.on('NodeChange', h); return function () { ed.off('NodeChange', h); }; }
            });
          });
          [['img_maly', 'Mały', 'img-maly'], ['img_sredni', 'Średni', 'img-sredni'], ['img_duzy', 'Duży', 'img-duzy'], ['img_pelny', 'Pełny', 'img-pelny']].forEach(function (it) {
            ed.ui.registry.addToggleButton(it[0], {
              text: it[1], tooltip: 'Rozmiar: ' + it[1],
              onAction: function () { var img = selImg(); setImgSize(img && ed.dom.hasClass(img, it[2]) ? '' : it[2], ''); },
              onSetup: function (api) { var h = function () { var img = selImg(); api.setActive(!!(img && ed.dom.hasClass(img, it[2]))); }; ed.on('NodeChange', h); return function () { ed.off('NodeChange', h); }; }
            });
          });
          ed.ui.registry.addContextToolbar('obraz_uklad', {
            predicate: function (node) { return node.nodeName === 'IMG'; },
            items: 'img_lewo img_srodek img_prawo | img_maly img_sredni img_duzy img_pelny | obraz_opcje',
            position: 'node', scope: 'node'
          });
          /* t357u: wstawianie karty kontaktu (jak u pastorów) */
          if (up) ed.ui.registry.addButton('z_galerii', {
            text: 'Z galerii', tooltip: 'Wstaw zdjęcie ze wspólnej galerii panelu',
            onAction: function () { galeriaWybierz(ed, up, function (loc, alt) { ed.insertContent('<img src="' + ed.dom.encode(loc) + '" alt="' + ed.dom.encode(alt || '') + '">'); }); }
          });
          ed.ui.registry.addButton('kontakt', {
            text: 'Karta kontaktu', tooltip: 'Wstaw kartę kontaktu z przyciskami „Zadzwoń” i „Napisz”',
            onAction: function () {
              ed.windowManager.open({
                title: 'Karta kontaktu',
                body: { type: 'panel', items: [
                  { type: 'input', name: 'rola', label: 'Etykieta / rola (np. Duszpasterz Starszego Pokolenia)' },
                  { type: 'input', name: 'osoba', label: 'Imię i nazwisko' },
                  { type: 'input', name: 'tel', label: 'Telefon' },
                  { type: 'input', name: 'mail', label: 'E-mail' },
                  { type: 'listbox', name: 'btnStyl', label: 'Styl przycisków', items: [
                    { text: 'Domyślny (ze strony)', value: '' },
                    { text: 'Obrys', value: 'kk-s-line' },
                    { text: 'Jasny / delikatny', value: 'kk-s-soft' },
                    { text: 'Link ze strzałką →', value: 'kk-s-link' }
                  ] }
                ] },
                initialData: { btnStyl: '' },
                buttons: [{ type: 'cancel', text: 'Anuluj' }, { type: 'submit', text: 'Wstaw', buttonType: 'primary' }],
                onSubmit: function (api) {
                  var d = api.getData(), esc = function (s) { return ed.dom.encode((s || '').trim()); };
                  if (!d.osoba.trim() && !d.tel.trim() && !d.mail.trim()) { ed.notificationManager.open({ text: 'Wpisz przynajmniej imię i nazwisko, telefon lub e-mail.', type: 'error', timeout: 4000 }); return; }
                  var telRaw = (d.tel || '').trim(), telHref = telRaw.replace(/[^0-9+]/g, ''), mail = (d.mail || '').trim();
                  if (telHref && telHref.charAt(0) !== '+' && telHref.length === 9) telHref = '+48' + telHref;
                  var kkCls = 'kk' + (d.btnStyl ? ' ' + d.btnStyl : '');
                  var h = '<div class="kk-siatka"><div class="' + kkCls + '">';
                  if (d.rola.trim()) h += '<p class="kk-etykieta">' + esc(d.rola) + '</p>';
                  if (d.osoba.trim()) h += '<p class="kk-osoba">' + esc(d.osoba) + '</p>';
                  if (telRaw || mail) h += '<p class="kk-dane">' + (telRaw ? '<a href="tel:' + esc(telHref) + '">' + esc(telRaw) + '</a>' : '') + (mail ? '<a href="mailto:' + esc(mail) + '">' + esc(mail) + '</a>' : '') + '</p>';
                  if (telRaw || mail) {
                    h += '<p class="kk-akcje">';
                    if (telRaw) h += '<a class="kk-btn kk-btn-tel" href="tel:' + esc(telHref) + '">Zadzwoń</a> ';
                    if (mail) h += '<a class="kk-btn kk-btn-mail" href="mailto:' + esc(mail) + '">Napisz</a>';
                    h += '</p>';
                  }
                  h += '</div></div><p></p>';
                  ed.insertContent(h);
                  api.close();
                }
              });
            }
          });

          /* t495u–t497u: bloki treści – konto do wpłat, cytat biblijny, karta adresowa, ramka informacyjna, edycja karty kontaktu */
          var BLK = (function () {
            var enc = function (s) { return ed.dom.encode(String(s == null ? '' : s).trim()); };
            var lines = function (s) { return String(s || '').split(/\n/).map(function (x) { return x.trim(); }).filter(Boolean); };
            var txt = function (n) { return n ? (n.textContent || '').replace(/\u00a0/g, ' ').replace(/\s+/g, ' ').trim() : ''; };
            var near = function (sel) { return ed.dom.getParent(ed.selection.getNode(), sel); };
            function put(node, html, wrapCls, wrapSel) {
              ed.undoManager.transact(function () {
                if (node) { ed.dom.setOuterHTML(node, html); }
                else {
                  var w = wrapSel ? near(wrapSel) : null;
                  var cur = near(wrapSel ? wrapSel + ' > *' : '__none__');
                  if (cur) cur.insertAdjacentHTML('afterend', html);
                  else if (w) w.insertAdjacentHTML('beforeend', html);
                  else ed.insertContent(wrapCls ? '<div class="' + wrapCls + '">' + html + '</div><p></p>' : html + '<p></p>');
                }
              });
              ed.nodeChanged(); ed.fire('change'); markDirty();
            }
            function remove(sel, wrapSel) {
              var n = near(sel); if (!n) return;
              ed.undoManager.transact(function () {
                var w = wrapSel ? ed.dom.getParent(n, wrapSel) : null;
                ed.dom.remove(n);
                if (w && !w.children.length) ed.dom.remove(w);
              });
              ed.nodeChanged(); ed.fire('change'); markDirty();
            }
            function isEmptyNode(el) {
              if (!el) return false;
              if (el.nodeType === 3) return !(el.nodeValue || '').replace(/[\s\u00a0]+/g, '');
              if (el.nodeType !== 1 || el.nodeName !== 'P') return false;
              if (el.querySelector('img,iframe,table,hr')) return false;
              return !(el.textContent || '').replace(/[\s\u00a0]+/g, '');
            }
            function findPrevWrap(node, o) {
              if (!o.wrap || !node) return null;
              var blk = ed.dom.getParent(node, o.sel);
              if (!blk) return null;
              var w = ed.dom.getParent(blk, o.wrapSel);
              var cur = w || blk;
              var empties = [];
              var p = cur.previousSibling;
              while (p && isEmptyNode(p)) { empties.push(p); p = p.previousSibling; }
              if (!p || p.nodeType !== 1) return null;
              if (p.matches && (p.matches(o.wrapSel) || p.matches(o.sel))) {
                return { blk: blk, w: w, prev: p, empties: empties };
              }
              return null;
            }
            function canDetachBlock(node, o) {
              if (!o.wrap || !node) return false;
              var blk = ed.dom.getParent(node, o.sel);
              var w = blk ? ed.dom.getParent(blk, o.wrapSel) : null;
              return !!(w && w.children.length > 1);
            }
            function mergeWithPrev(o) {
              var info = findPrevWrap(ed.selection.getNode(), o);
              if (!info) return;
              ed.undoManager.transact(function () {
                info.empties.forEach(function (e) { if (e.parentNode) e.parentNode.removeChild(e); });
                var target = info.prev;
                if (!target.matches(o.wrapSel)) {
                  var nw = ed.getDoc().createElement('div');
                  nw.className = o.wrap;
                  target.parentNode.insertBefore(nw, target);
                  nw.appendChild(target);
                  target = nw;
                }
                target.appendChild(info.blk);
                if (info.w && !info.w.children.length) ed.dom.remove(info.w);
              });
              ed.selection.select(info.blk); ed.selection.collapse(true);
              ed.nodeChanged(); ed.fire('change'); markDirty();
            }
            function detachFromRow(o) {
              var blk = near(o.sel);
              var w = blk ? ed.dom.getParent(blk, o.wrapSel) : null;
              if (!blk || !w || w.children.length <= 1) return;
              ed.undoManager.transact(function () {
                var nw = ed.getDoc().createElement('div');
                nw.className = o.wrap;
                w.insertAdjacentElement('afterend', nw);
                nw.appendChild(blk);
              });
              ed.selection.select(blk); ed.selection.collapse(true);
              ed.nodeChanged(); ed.fire('change'); markDirty();
            }
            function def(o) {
              function open(forceNew) {
                var node = forceNew ? null : near(o.sel);
                ed.windowManager.open({
                  title: (node ? 'Edytuj: ' : '') + o.title, size: o.size || 'normal',
                  body: { type: 'panel', items: o.items },
                  initialData: node ? o.parse(node) : (o.empty || {}),
                  buttons: [{ type: 'cancel', text: 'Anuluj' }, { type: 'submit', text: node ? 'Zapisz zmiany' : 'Wstaw', buttonType: 'primary' }],
                  onSubmit: function (api) {
                    var r = o.build(api.getData());
                    if (r.err) { ed.notificationManager.open({ text: r.err, type: 'error', timeout: 5000 }); return; }
                    put(node, r.html, o.wrap, o.wrapSel); api.close();
                  }
                });
              }
              ed.ui.registry.addButton(o.name, { text: o.text, tooltip: o.tooltip, onAction: function () { open(false); } });
              ed.ui.registry.addButton(o.name + '_ed', { text: 'Edytuj', tooltip: 'Edytuj wszystkie pola tego bloku', onAction: function () { open(false); } });
              ed.ui.registry.addButton(o.name + '_del', { text: 'Usuń', tooltip: 'Usuń ten blok', onAction: function () { remove(o.sel, o.wrapSel); } });
              if (o.wrap) {
                ed.ui.registry.addButton(o.name + '_add', { text: 'Dodaj obok', tooltip: 'Dodaj kolejny taki blok obok', onAction: function () { open(true); } });
                ed.ui.registry.addButton(o.name + '_join', { text: 'Przesuń obok poprzedniej', tooltip: 'Przenieś tę ramkę obok poprzedniej ramki w jednym rzędzie', onAction: function () { mergeWithPrev(o); } });
                ed.ui.registry.addButton(o.name + '_split', { text: 'Odłącz', tooltip: 'Wyjmij tę ramkę z rzędu do osobnego wiersza poniżej', onAction: function () { detachFromRow(o); } });
                var matchBlk = function (n) { return n.nodeName !== 'IMG' && !!ed.dom.getParent(n, o.sel); };
                ed.ui.registry.addContextToolbar(o.name + '_ctx_jd', {
                  predicate: function (n) { return matchBlk(n) && !!findPrevWrap(n, o) && canDetachBlock(n, o); },
                  items: o.name + '_ed ' + o.name + '_add ' + o.name + '_join ' + o.name + '_split ' + o.name + '_del', position: 'node', scope: 'node'
                });
                ed.ui.registry.addContextToolbar(o.name + '_ctx_j', {
                  predicate: function (n) { return matchBlk(n) && !!findPrevWrap(n, o) && !canDetachBlock(n, o); },
                  items: o.name + '_ed ' + o.name + '_add ' + o.name + '_join ' + o.name + '_del', position: 'node', scope: 'node'
                });
                ed.ui.registry.addContextToolbar(o.name + '_ctx_d', {
                  predicate: function (n) { return matchBlk(n) && !findPrevWrap(n, o) && canDetachBlock(n, o); },
                  items: o.name + '_ed ' + o.name + '_add ' + o.name + '_split ' + o.name + '_del', position: 'node', scope: 'node'
                });
                ed.ui.registry.addContextToolbar(o.name + '_ctx', {
                  predicate: function (n) { return matchBlk(n) && !findPrevWrap(n, o) && !canDetachBlock(n, o); },
                  items: o.name + '_ed ' + o.name + '_add ' + o.name + '_del', position: 'node', scope: 'node'
                });
              } else {
                ed.ui.registry.addContextToolbar(o.name + '_ctx', { predicate: function (n) { return n.nodeName !== 'IMG' && !!ed.dom.getParent(n, o.sel); }, items: o.name + '_ed ' + o.name + '_del', position: 'node', scope: 'node' });
              }
            }
            /* numer konta: 26 cyfr (PL) lub IBAN, kontrola sumy mod 97 */
            function iban(raw) {
              var v = String(raw || '').toUpperCase().replace(/[\s\u00a0-]/g, '');
              var pl = /^\d{26}$/.test(v), full = pl ? 'PL' + v : v;
              if (!/^[A-Z]{2}\d{2}[A-Z0-9]{11,30}$/.test(full)) return { err: 'Numer konta: wpisz 26 cyfr (np. 86 1240 1112 …) albo pełny IBAN (np. PL86…).' };
              if (/^PL/.test(full) && full.length !== 28) return { err: 'Polski numer konta ma 26 cyfr (bez „PL”). Sprawdź, czy żadnej nie brakuje.' };
              var s = (full.slice(4) + full.slice(0, 4)).replace(/[A-Z]/g, function (c) { return String(c.charCodeAt(0) - 55); }), m = 0;
              for (var i = 0; i < s.length; i++) m = (m * 10 + +s[i]) % 97;
              if (m !== 1) return { err: 'Numer konta ma błąd (nie zgadza się suma kontrolna). Sprawdź cyfry.' };
              var head = pl ? v.slice(0, 2) : full.slice(0, 4), rest = pl ? v.slice(2) : full.slice(4), g = [head];
              for (var j = 0; j < rest.length; j += 4) g.push(rest.slice(j, j + 4));
              return { html: g.map(function (x) { return '<span>' + x + '</span>'; }).join(' ') };
            }
            def({ name: 'konto', text: 'Konto do wpłat', tooltip: 'Wstaw kartę konta z numerem i przyciskiem „Kopiuj”', title: 'Konto do wpłat',
              sel: '.ws-konto', wrap: 'ws-konta', wrapSel: '.ws-konta',
              items: [
                { type: 'input', name: 'et', label: 'Nazwa konta (mały napis, np. Konto na wpłaty w PLN)' },
                { type: 'input', name: 'odb', label: 'Nazwa odbiorcy' },
                { type: 'textarea', name: 'opis', label: 'Adres / opis (każdy wiersz osobno, np. adres, bank, SWIFT)' },
                { type: 'input', name: 'nr', label: 'Numer konta (26 cyfr albo IBAN – odstępy dodadzą się same)' },
                { type: 'input', name: 'tyt', label: 'Tytułem (opcjonalnie)' }
              ],
              parse: function (n) {
                var od = n.querySelectorAll('.ws-odbiorca'), t = txt(n.querySelector('.ws-tytul')).replace(/^Tytułem:\s*/i, '');
                return { et: txt(n.querySelector('.ws-etykieta')), odb: txt(od[0]), opis: [].slice.call(od, 1).map(txt).join('\n'), nr: txt(n.querySelector('.ws-nr-v')), tyt: t };
              },
              build: function (d) {
                if (!String(d.nr || '').trim()) return { err: 'Wpisz numer konta.' };
                var nr = iban(d.nr); if (nr.err) return nr;
                var h = '<div class="ws-konto">';
                if (d.et.trim()) h += '<p class="ws-etykieta">' + enc(d.et) + '</p>';
                if (d.odb.trim()) h += '<p class="ws-odbiorca">' + enc(d.odb) + '</p>';
                lines(d.opis).forEach(function (l) { h += '<p class="ws-odbiorca">' + enc(l) + '</p>'; });
                h += '<div class="ws-nr"><span class="ws-nr-l">Nr konta</span><span class="ws-nr-v">' + nr.html + '</span><button type="button" class="ws-kopiuj" data-kopiuj>Kopiuj</button></div>';
                if (d.tyt.trim()) h += '<p class="ws-tytul">Tytułem: ' + enc(d.tyt) + '</p>';
                return { html: h + '</div>' };
              } });
            def({ name: 'cytat', text: 'Cytat biblijny', tooltip: 'Wstaw cytat z odnośnikiem (np. Jan 3,16). Wygląd ustawisz w „Wygląd całej strony”.', title: 'Cytat biblijny',
              sel: 'blockquote',
              items: [
                { type: 'textarea', name: 't', label: 'Treść cytatu (pusty wiersz = nowy akapit)' },
                { type: 'input', name: 'ref', label: 'Odnośnik (np. 2 List do Koryntian 9,7–9) – można zostawić puste' }
              ],
              parse: function (n) {
                var c = n.querySelector('cite'), ps = [].slice.call(n.querySelectorAll('p'));
                var body = ps.length ? ps.map(txt).filter(Boolean).join('\n\n') : txt(n).replace(txt(c), '').trim();
                return { t: body, ref: txt(c).replace(/^[—–-]\s*/, '') };
              },
              build: function (d) {
                var ps = String(d.t || '').split(/\n\s*\n/).map(function (x) { return x.trim(); }).filter(Boolean);
                if (!ps.length) return { err: 'Wpisz treść cytatu.' };
                return { html: '<blockquote>' + ps.map(function (p) { return '<p>' + enc(p).replace(/\n/g, '<br>') + '</p>'; }).join('') + (d.ref.trim() ? '<cite>' + enc(d.ref.replace(/^[—–-]\s*/, '')) + '</cite>' : '') + '</blockquote>' };
              } });
            function telHref(t) { var h = String(t || '').replace(/[^0-9+]/g, ''); if (h && h.charAt(0) !== '+' && h.length === 9) h = '+48' + h; return h; }
            function kkHtml(tel, mail, cls, prefix) {
              tel = String(tel || '').trim(); mail = String(mail || '').trim(); if (!tel && !mail) return '';
              var th = telHref(tel), h = '<div class="' + cls + '"><p class="kk-dane">';
              if (tel) h += '<a href="tel:' + enc(th) + '">' + (prefix ? 'T: ' : '') + enc(tel) + '</a>';
              if (mail) h += '<a href="mailto:' + enc(mail) + '">' + (prefix ? 'e-mail: ' : '') + enc(mail) + '</a>';
              h += '</p><p class="kk-akcje">';
              if (tel) h += '<a class="kk-btn kk-btn-tel" href="tel:' + enc(th) + '">Zadzwoń</a>';
              if (mail) h += '<a class="kk-btn kk-btn-mail" href="mailto:' + enc(mail) + '">Napisz</a>';
              return h + '</p></div>';
            }
            function kkParse(n) {
              var t = n && n.querySelector('a[href^="tel:"]'), m = n && n.querySelector('a[href^="mailto:"]');
              return { tel: txt(t).replace(/^T:\s*/i, ''), mail: m ? m.getAttribute('href').replace(/^mailto:/i, '') : '' };
            }
            function adres(a) { /* kod pocztowy + miasto nie łamią się */
              return enc(a).replace(/(\d{2}-\d{3})\s+([^,]+)$/, function (x, k, c) { return '<span class="kt-nw">' + k + '&nbsp;' + c + '</span>'; });
            }
            def({ name: 'adres', text: 'Karta adresowa', tooltip: 'Karta miejsca: nazwa, adres i opcjonalnie biuro z telefonem i e-mailem', title: 'Karta adresowa', size: 'medium',
              sel: '.kt-karta', wrap: 'kt-lok', wrapSel: '.kt-lok',
              items: [
                { type: 'input', name: 'et', label: 'Mały napis nad nazwą (np. Społeczność Chrześcijańska Puławska)' },
                { type: 'input', name: 'nazwa', label: 'Nazwa (np. Mokotów)' },
                { type: 'input', name: 'adr', label: 'Adres (np. ul. Puławska 114, 02-620 Warszawa)' },
                { type: 'input', name: 'bt', label: 'Biuro – nagłówek (np. Biuro Kościoła; puste = bez sekcji biura)' },
                { type: 'textarea', name: 'bo', label: 'Biuro – opis (każdy wiersz osobno: piętro, godziny…)' },
                { type: 'input', name: 'tel', label: 'Telefon (przycisk „Zadzwoń”)' },
                { type: 'input', name: 'mail', label: 'E-mail (przycisk „Napisz”)' }
              ],
              parse: function (n) {
                var b = n.querySelector('.kt-biuro'), k = kkParse(n.querySelector('.kk')), op = [];
                if (b) [].forEach.call(b.querySelectorAll(':scope > p'), function (p) { if (!p.classList.contains('kt-biuro-t')) op.push(txt(p)); });
                return { et: txt(n.querySelector('.kt-etykieta')), nazwa: txt(n.querySelector('.kt-nazwa')), adr: txt(n.querySelector('.kt-adres')), bt: txt(b && b.querySelector('.kt-biuro-t')), bo: op.join('\n'), tel: k.tel, mail: k.mail };
              },
              build: function (d) {
                if (!d.nazwa.trim() && !d.adr.trim()) return { err: 'Wpisz przynajmniej nazwę albo adres.' };
                var h = '<div class="kt-karta">';
                if (d.et.trim()) h += '<p class="kt-etykieta">' + enc(d.et) + '</p>';
                if (d.nazwa.trim()) h += '<h2 class="kt-nazwa">' + enc(d.nazwa) + '</h2>';
                if (d.adr.trim()) h += '<p class="kt-adres">' + adres(d.adr) + '</p>';
                var kk = kkHtml(d.tel, d.mail, 'kk kk-w-karcie', true), op = lines(d.bo);
                if (d.bt.trim() || op.length || kk) {
                  h += '<div class="kt-biuro">' + (d.bt.trim() ? '<p class="kt-biuro-t">' + enc(d.bt) + '</p>' : '');
                  op.forEach(function (l) { h += '<p>' + enc(l) + '</p>'; });
                  h += kk + '</div>';
                }
                return { html: h + '</div>' };
              } });
            def({ name: 'ramka', text: 'Ramka informacyjna', tooltip: 'Szara ramka z niebieskim paskiem: mały nagłówek i tekst', title: 'Ramka informacyjna',
              sel: '.kt-park',
              items: [
                { type: 'input', name: 'n', label: 'Mały nagłówek (np. Specjalne miejsca parkingowe)' },
                { type: 'textarea', name: 't', label: 'Tekst (pusty wiersz = nowy akapit)' }
              ],
              parse: function (n) { var ps = [].slice.call(n.querySelectorAll('p')).filter(function (p) { return !p.classList.contains('kt-park-t'); }); return { n: txt(n.querySelector('.kt-park-t')), t: ps.map(txt).join('\n\n') }; },
              build: function (d) {
                var ps = String(d.t || '').split(/\n\s*\n/).map(function (x) { return x.trim(); }).filter(Boolean);
                if (!ps.length && !d.n.trim()) return { err: 'Wpisz nagłówek albo tekst ramki.' };
                return { html: '<div class="kt-park">' + (d.n.trim() ? '<p class="kt-park-t">' + enc(d.n) + '</p>' : '') + ps.map(function (p) { return '<p>' + enc(p).replace(/\n/g, '<br>') + '</p>'; }).join('') + '</div>' };
              } });
            /* edycja istniejącej „Karty kontaktu” (kk w kk-siatka) – każde pole */
            def({ name: 'kontakt_e', text: 'Karta kontaktu', tooltip: 'Edytuj kartę kontaktu', title: 'Karta kontaktu',
              sel: '.kk-siatka > .kk', wrap: 'kk-siatka', wrapSel: '.kk-siatka',
              items: [
                { type: 'input', name: 'rola', label: 'Etykieta / rola' },
                { type: 'input', name: 'osoba', label: 'Imię i nazwisko' },
                { type: 'input', name: 'tel', label: 'Telefon' },
                { type: 'input', name: 'mail', label: 'E-mail' },
                { type: 'listbox', name: 'btnStyl', label: 'Styl przycisków', items: [
                  { text: 'Domyślny (ze strony)', value: '' },
                  { text: 'Obrys', value: 'kk-s-line' },
                  { text: 'Jasny / delikatny', value: 'kk-s-soft' },
                  { text: 'Link ze strzałką →', value: 'kk-s-link' }
                ] }
              ],
              parse: function (n) {
                var k = kkParse(n);
                var bs = n.classList.contains('kk-s-line') ? 'kk-s-line' : (n.classList.contains('kk-s-soft') ? 'kk-s-soft' : (n.classList.contains('kk-s-link') ? 'kk-s-link' : ''));
                return { rola: txt(n.querySelector('.kk-etykieta')), osoba: txt(n.querySelector('.kk-osoba')), tel: k.tel, mail: k.mail, btnStyl: bs };
              },
              build: function (d) {
                if (!d.osoba.trim() && !d.tel.trim() && !d.mail.trim()) return { err: 'Wpisz przynajmniej imię i nazwisko, telefon lub e-mail.' };
                var kkCls = 'kk' + (d.btnStyl ? ' ' + d.btnStyl : '');
                var h = '<div class="' + kkCls + '">' + (d.rola.trim() ? '<p class="kk-etykieta">' + enc(d.rola) + '</p>' : '') + (d.osoba.trim() ? '<p class="kk-osoba">' + enc(d.osoba) + '</p>' : '');
                var inner = kkHtml(d.tel, d.mail, 'x', false).replace(/^<div class="x">|<\/div>$/g, '');
                return { html: h + inner + '</div>' };
              } });
            return true;
          })();
          ed.ui.registry.addButton('osadz', {
            text: 'Mapa / film', tooltip: 'Wstaw mapę Google albo film z YouTube / Vimeo',
            onAction: function () {
              ed.windowManager.open({
                title: 'Wstaw mapę lub film',
                body: { type: 'panel', items: [
                  { type: 'input', name: 'u', label: 'Link do filmu albo kod mapy' },
                  { type: 'htmlpanel', html: '<p>Film: wklej zwykły link z YouTube lub Vimeo.<br>Mapa: w Google Maps kliknij „Udostępnij” → „Umieść mapę” → „Kopiuj HTML” i wklej tutaj.</p>' }
                ] },
                buttons: [{ type: 'cancel', text: 'Anuluj' }, { type: 'submit', text: 'Wstaw', buttonType: 'primary' }],
                onSubmit: function (api) {
                  var src = toEmbed(api.getData().u);
                  if (!src) { ed.notificationManager.open({ text: 'Nie rozpoznaję tego linku. Dozwolone: YouTube, Vimeo i mapy Google.', type: 'error', timeout: 6000 }); return; }
                  ed.insertContent('<div class="embed"><iframe src="' + ed.dom.encode(src) + '" title="Osadzona treść" loading="lazy" allowfullscreen></iframe></div><p></p>');
                  api.close();
                }
              });
            }
          });
        }
      };
      tinymce.init(cfg);
    });
  }
  initEditors();
  var dirty = false, form = document.querySelector('form.form');
  window.schPanelDirty = function (v) { if (arguments.length) dirty = !!v; return dirty; };
  if (form) {
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('click', function (e) {
      var b = e.target.closest('button[type=submit]');
      if (b) form.setAttribute('data-submitter', b.getAttribute('name') || 'stay');
    });
    form.addEventListener('pointerdown', function (e) {
      var b = e.target.closest('button[type=submit]');
      if (!b || b.getAttribute('name') !== '_wroc') return;
      if (!form.querySelector('input[type="hidden"][name="_wroc"]')) {
        var h = document.createElement('input');
        h.type = 'hidden'; h.name = '_wroc'; h.value = '1';
        form.appendChild(h);
      }
    }, true);
    form.addEventListener('submit', function (e) {
      var stay = form.querySelector('[data-save-stay]');
      var wroc = (e.submitter && e.submitter.getAttribute('name') === '_wroc') || form.getAttribute('data-submitter') === '_wroc' || !!(form.querySelector('input[type="hidden"][name="_wroc"]'));
      if (wroc) { dirty = false; return; }
      if (!stay) {
        dirty = false;
        var b = e.submitter || form.querySelector('button[type=submit]');
        if (b && b.tagName === 'BUTTON' && b.getAttribute('name') !== '_wroc') { if (b === e.submitter && b.name) { var hv = document.createElement('input'); hv.type = 'hidden'; hv.name = b.name; hv.value = b.value; form.appendChild(hv); } b.disabled = true; if (!b.dataset.oldlabel) b.dataset.oldlabel = b.textContent; b.textContent = 'Zapisuję…'; }
      }
    });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  }
})();
// Sortowanie list: zmiana wyboru od razu odświeża listę.
document.querySelectorAll('select[data-auto]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });

// Powtarzalne wiersze (lista małych grup i podobne pola).
document.querySelectorAll('.g-ed').forEach(function (box) {
  box.addEventListener('click', function (e) {
    var add = e.target.closest('[data-add-row]');
    var del = e.target.closest('[data-del-row]');
    if (add) {
      var rows = box.querySelector('.g-ed-rows');
      var tpl = box.querySelector('template');
      if (!rows || !tpl) return;
      var max = -1;
      rows.querySelectorAll('[name]').forEach(function (el) {
        var m = String(el.name).match(/\[(\d+)\]/);
        if (m) max = Math.max(max, parseInt(m[1], 10));
      });
      rows.insertAdjacentHTML('beforeend', tpl.innerHTML.replace(/__i__/g, String(max + 1)));
      var form = box.closest('form');
      if (form) form.dispatchEvent(new Event('input', { bubbles: true }));
    }
    if (del) {
      var row = del.closest('.g-ed-row');
      if (row) row.remove();
      var form = box.closest('form');
      if (form) form.dispatchEvent(new Event('input', { bubbles: true }));
    }
  });
});

/* Chips: „Inne” dopisuje zaznaczoną opcję w tym wierszu i w innych takich samych polach. */
document.addEventListener('click', function (e) {
  var add = e.target.closest('[data-chip-add]');
  if (!add) return;
  var box = add.closest('[data-chips]');
  if (!box) return;
  var inp = box.querySelector('[data-chip-new]');
  var val = (inp && inp.value ? inp.value : '').trim();
  if (!val) { if (inp) inp.focus(); return; }
  function hasVal(root, v) {
    var found = false;
    root.querySelectorAll('input[type=checkbox],input[type=radio]').forEach(function (el) {
      if (el.value === v) found = true;
    });
    return found;
  }
  function addChip(root, v, check) {
    if (hasVal(root, v)) {
      if (check) root.querySelectorAll('input[type=checkbox],input[type=radio]').forEach(function (el) { if (el.value === v) el.checked = true; });
      return;
    }
    var opts = root.querySelector('.chip-opts');
    if (!opts) return;
    var first = opts.querySelector('input');
    var name = first ? first.getAttribute('name') : '';
    var type = first ? first.getAttribute('type') : 'checkbox';
    var lab = document.createElement('label');
    lab.className = 'chip-opt';
    var id = 'chip-' + Math.random().toString(36).slice(2, 10);
    lab.setAttribute('for', id);
    lab.innerHTML = '<input id="' + id + '" type="' + type + '"' + (name ? ' name="' + name.replace(/"/g, '&quot;') + '"' : '') + ' value=""> ' ;
    var input = lab.querySelector('input');
    input.value = v;
    if (check) input.checked = true;
    lab.appendChild(document.createTextNode(' ' + v));
    opts.appendChild(lab);
  }
  addChip(box, val, true);
  var key = box.getAttribute('data-chips-key');
  if (key) {
    document.querySelectorAll('[data-chips][data-chips-key="' + key.replace(/"/g, '\\"') + '"]').forEach(function (other) {
      if (other !== box) addChip(other, val, false);
    });
    document.querySelectorAll('.g-ed template').forEach(function (tpl) {
      var probe = document.createElement('div');
      probe.innerHTML = tpl.innerHTML;
      var inner = probe.querySelector('[data-chips][data-chips-key="' + key.replace(/"/g, '\\"') + '"]');
      if (inner && !hasVal(inner, val)) {
        addChip(inner, val, false);
        tpl.innerHTML = probe.innerHTML;
      }
    });
  }
  inp.value = '';
  inp.focus();
  var form = box.closest('form');
  if (form) form.dispatchEvent(new Event('input', { bubbles: true }));
});
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Enter') return;
  var inp = e.target.closest('[data-chip-new]');
  if (!inp) return;
  e.preventDefault();
  var box = inp.closest('[data-chips]');
  var btn = box && box.querySelector('[data-chip-add]');
  if (btn) btn.click();
});
document.addEventListener('change', function (e) {
  var sel = e.target.closest('[data-select-inne-sel]');
  if (!sel) return;
  var wrap = sel.closest('[data-select-inne]');
  var txt = wrap && wrap.querySelector('[data-select-inne-txt]');
  if (!txt) return;
  var inne = sel.value === '__inne__';
  txt.hidden = !inne;
  if (inne) txt.focus();
});

document.addEventListener('change', function (e) {
  var r = e.target.closest('[data-powtarzaj-opt]');
  if (!r) return;
  var wrap = document.querySelector('[data-dni-wrap]');
  if (!wrap) return;
  wrap.hidden = r.value === 'nie';
});


/* ---- Galeria: edytor tagów ---- */
(function () {
  function norm(s) {
    s = (s || '').replace(/[,;<>"\r\n\0]+/g, ' ').replace(/\s+/g, ' ').trim().replace(/^#+/, '').trim();
    return s.slice(0, 40).toLowerCase();
  }
  function tagsOf(box) {
    return [].map.call(box.querySelectorAll('[data-te-chips] [data-tag]'), function (c) { return c.getAttribute('data-tag'); });
  }
  function sync(box) { box.querySelector('[data-te-val]').value = tagsOf(box).join(','); }
  function add(box, raw) {
    String(raw || '').split(/[,;\n]+/).forEach(function (part) {
      var t = norm(part);
      if (!t || tagsOf(box).indexOf(t) >= 0 || tagsOf(box).length >= 20) return;
      var chip = document.createElement('span');
      chip.className = 'tg-chip x'; chip.setAttribute('data-tag', t);
      chip.appendChild(document.createTextNode(t + ' '));
      var b = document.createElement('button'); b.type = 'button'; b.setAttribute('data-te-del', ''); b.setAttribute('aria-label', 'Usuń tag ' + t); b.textContent = '×';
      chip.appendChild(b);
      box.querySelector('[data-te-chips]').appendChild(chip);
    });
    sync(box);
  }
  window.SCH_TAGEDIT = {
    set: function (box, tags) { box.querySelector('[data-te-chips]').innerHTML = ''; (tags || []).forEach(function (t) { add(box, t); }); sync(box); },
    add: add, tags: tagsOf
  };
  document.addEventListener('click', function (e) {
    var box = e.target.closest('[data-tagedit]'); if (!box) return;
    if (e.target.closest('[data-te-del]')) { var c = e.target.closest('[data-tag]'); if (c) c.remove(); sync(box); return; }
    if (e.target.closest('[data-te-add]')) { var i = box.querySelector('[data-te-in]'); add(box, i.value); i.value = ''; i.focus(); }
  });
  document.addEventListener('keydown', function (e) {
    var i = e.target.closest && e.target.closest('[data-te-in]'); if (!i) return;
    if (e.key === 'Enter' || e.key === ',') { e.preventDefault(); var box = i.closest('[data-tagedit]'); add(box, i.value); i.value = ''; }
  });
  // wpisany, ale niedodany tag też ma się zapisać przy wysyłce formularza
  document.addEventListener('submit', function (e) {
    e.target.querySelectorAll('[data-tagedit]').forEach(function (box) {
      var i = box.querySelector('[data-te-in]'); if (i && i.value.trim()) { add(box, i.value); i.value = ''; }
    });
  }, true);
  // wybór z listy podpowiedzi (datalist) dodaje od razu
  document.addEventListener('change', function (e) {
    var i = e.target.closest && e.target.closest('[data-te-in]'); if (!i) return;
    var list = document.getElementById(i.getAttribute('list') || '');
    if (list && [].some.call(list.options, function (o) { return o.value === i.value; })) { add(i.closest('[data-tagedit]'), i.value); i.value = ''; }
  });
})();

/* ---- Galeria: powiększenie po najechaniu myszką (popover) oraz lightbox (oko / długie przytrzymanie) ---- */
(function () {
  var grid = document.querySelector('[data-gal-grid]');
  if (!grid) return;
  var fine = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
  var pop = document.createElement('div'); pop.className = 'gal-pop'; pop.hidden = true; pop.setAttribute('role', 'presentation');
  pop.innerHTML = '<img alt=""><div class="cap"></div>';
  var lb = document.createElement('div'); lb.className = 'gal-lb'; lb.hidden = true; lb.setAttribute('role', 'dialog'); lb.setAttribute('aria-modal', 'true'); lb.setAttribute('aria-label', 'Powiększone zdjęcie');
  lb.innerHTML = '<img alt=""><div class="cap"></div><button type="button" class="btn ghost" data-lb-close>Zamknij</button>';
  document.body.appendChild(pop); document.body.appendChild(lb);
  var pimg = pop.querySelector('img'), pcap = pop.querySelector('.cap'), limg = lb.querySelector('img'), lcap = lb.querySelector('.cap');
  var timer = null, curItem = null, suppressClick = 0, lastFocus = null;

  function place(x, y) {
    var vw = window.innerWidth, vh = window.innerHeight, r = pop.getBoundingClientRect(), m = 14;
    var left = x + 18, top = y + 18;
    if (left + r.width > vw - m) left = Math.max(m, x - r.width - 18);
    if (top + r.height > vh - m) top = Math.max(m, vh - r.height - m);
    if (left + r.width > vw - m) left = Math.max(m, vw - r.width - m);
    pop.style.left = Math.round(left) + 'px'; pop.style.top = Math.round(top) + 'px';
  }
  function hidePop() { clearTimeout(timer); timer = null; curItem = null; pop.hidden = true; }
  var lx = 0, ly = 0;
  function showPop(item, x, y) {
    curItem = item; lx = x; ly = y;
    pcap.textContent = item.getAttribute('data-info') || '';
    pop.hidden = true;
    pimg.onload = function () { if (curItem === item) { pop.hidden = false; pop.style.left = '-9999px'; pop.style.top = '0px'; place(lx, ly); } };
    pimg.onerror = function () { if (curItem === item) hidePop(); };
    pimg.removeAttribute('src');
    pimg.src = item.getAttribute('data-full') || '';
    if (pimg.complete && pimg.naturalWidth) pimg.onload();
  }
  function openLb(item) {
    lastFocus = document.activeElement; hidePop();
    limg.src = item.getAttribute('data-full') || ''; lcap.textContent = item.getAttribute('data-info') || '';
    lb.hidden = false; document.body.style.overflow = 'hidden';
    var c = lb.querySelector('[data-lb-close]'); if (c) c.focus();
  }
  function closeLb() { lb.hidden = true; limg.removeAttribute('src'); document.body.style.overflow = ''; if (lastFocus && lastFocus.focus) try { lastFocus.focus(); } catch (e) {} }
  lb.addEventListener('click', function (e) { if (e.target === lb || e.target.closest('[data-lb-close]') || e.target === limg) closeLb(); });
  window.addEventListener('keydown', function (e) { if (e.key === 'Escape') { if (!lb.hidden) closeLb(); hidePop(); } });
  window.addEventListener('scroll', hidePop, { passive: true });

  if (fine) {
    grid.addEventListener('pointerover', function (e) {
      if (e.pointerType && e.pointerType !== 'mouse') return;
      var img = e.target.closest('.sel img'); if (!img) return;
      var item = img.closest('[data-gi]'); if (!item || item === curItem) return;
      clearTimeout(timer); var x = e.clientX, y = e.clientY;
      timer = setTimeout(function () { showPop(item, x, y); }, 250);
    });
    grid.addEventListener('pointermove', function (e) {
      if (!curItem) return;
      if (!e.target.closest('.sel img')) { hidePop(); return; }
      lx = e.clientX; ly = e.clientY;
      if (!pop.hidden) place(lx, ly);
    });
    grid.addEventListener('pointerout', function (e) {
      var img = e.target.closest && e.target.closest('.sel img'); if (!img) return;
      if (e.relatedTarget && img.contains(e.relatedTarget)) return;
      hidePop();
    });
    grid.addEventListener('pointerdown', hidePop);
  }
  // oko (każde urządzenie)
  grid.addEventListener('click', function (e) {
    var eye = e.target.closest('[data-gal-zoom]');
    if (eye) { e.preventDefault(); openLb(eye.closest('[data-gi]')); return; }
    if (suppressClick && Date.now() < suppressClick && e.target.closest('.sel')) { e.preventDefault(); e.stopPropagation(); }
  }, true);
  // długie przytrzymanie na dotyku
  var lp = null, lpStart = null;
  grid.addEventListener('pointerdown', function (e) {
    if (e.pointerType === 'mouse') return;
    var img = e.target.closest('.sel img'); if (!img) return;
    var item = img.closest('[data-gi]'); lpStart = { x: e.clientX, y: e.clientY };
    clearTimeout(lp);
    lp = setTimeout(function () { lp = null; suppressClick = Date.now() + 700; openLb(item); }, 520);
  });
  function cancelLp() { clearTimeout(lp); lp = null; }
  grid.addEventListener('pointermove', function (e) { if (lp && lpStart && (Math.abs(e.clientX - lpStart.x) > 10 || Math.abs(e.clientY - lpStart.y) > 10)) cancelLp(); });
  grid.addEventListener('pointerup', cancelLp); grid.addEventListener('pointercancel', cancelLp);
  grid.addEventListener('contextmenu', function (e) { if (e.target.closest('.sel img')) e.preventDefault(); });
})();

/* ---- Galeria: filtr (wyszukiwarka + tagi), zaznaczanie, okno tagów ---- */
(function () {
  function lower(s) { return (s || '').toLowerCase(); }
  document.querySelectorAll('[data-galfilter]').forEach(function (root) {
    var q = root.querySelector('[data-gf-q]'), items = [].slice.call(root.querySelectorAll('[data-gi]'));
    var cnt = root.querySelector('[data-gf-count]'), empty = root.querySelector('[data-gf-empty]');
    function active(attr) { return [].map.call(root.querySelectorAll('[' + attr + '][aria-pressed=true]'), function (b) { return b.getAttribute(attr); }); }
    function activeKat() {
      var b = root.querySelector('[data-gf-kat][aria-pressed=true]');
      return b ? (b.getAttribute('data-gf-kat') || '') : '';
    }
    function apply() {
      var words = lower(q ? q.value : '').split(/\s+/).filter(Boolean), tags = active('data-gf-tag'), src = active('data-gf-src'), orr = active('data-gf-or'), kat = activeKat(), shown = 0;
      items.forEach(function (it) {
        var itags = (it.getAttribute('data-tags') || '').split('|').filter(Boolean), hay = it.getAttribute('data-q') || '';
        var ok = words.every(function (w) { return hay.indexOf(w) >= 0; }) &&
          tags.every(function (t) { return t === '__brak' ? itags.length === 0 : itags.indexOf(t) >= 0; }) &&
          (!src.length || src.indexOf(it.getAttribute('data-src')) >= 0) &&
          (!orr.length || orr.indexOf(it.getAttribute('data-or')) >= 0) &&
          (!kat || it.getAttribute('data-kat') === kat);
        it.hidden = !ok; if (ok) shown++;
      });
      if (cnt) cnt.textContent = (words.length || tags.length || src.length || orr.length || kat) ? 'Pokazano ' + shown + ' z ' + items.length + '.' : '';
      if (empty) empty.hidden = shown > 0;
    }
    root._galApply = apply;
    if (q) q.addEventListener('input', apply);
    root.addEventListener('click', function (e) {
      var kb = e.target.closest('[data-gf-kat]');
      if (kb && root.contains(kb)) {
        root.querySelectorAll('[data-gf-kat]').forEach(function (o) { o.setAttribute('aria-pressed', o === kb ? 'true' : 'false'); });
        apply();
        return;
      }
      var b = e.target.closest('[data-gf-tag],[data-gf-src],[data-gf-or]'); if (!b || !root.contains(b)) return;
      if (b.hasAttribute('data-gf-or')) root.querySelectorAll('[data-gf-or]').forEach(function (o) { if (o !== b) o.setAttribute('aria-pressed', 'false'); });
      if (b.hasAttribute('data-gf-src')) root.querySelectorAll('[data-gf-src]').forEach(function (o) { if (o !== b) o.setAttribute('aria-pressed', 'false'); });
      b.setAttribute('aria-pressed', b.getAttribute('aria-pressed') === 'true' ? 'false' : 'true');
      apply();
    });
    root.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target === q) e.preventDefault(); });
  });

  var main = document.querySelector('.gal-main');
  if (main) {
    var cntEl = main.querySelector('[data-gal-cnt]');
    function upd() {
      var n = main.querySelectorAll('[data-gal-sel]:checked').length;
      if (cntEl) cntEl.textContent = 'Zaznaczono: ' + n;
      var bk = main.querySelector('[data-gal-bulk]'); if (bk) bk.hidden = n === 0;
    }
    main.addEventListener('change', function (e) { if (e.target.matches('[data-gal-sel]')) upd(); });
    main.addEventListener('click', function (e) {
      var tb = e.target.closest('[data-gal-kat-toggle]'); if (!tb) return;
      var it = tb.closest('[data-gi]'), url = main.getAttribute('data-kat-url');
      if (!it || !url) return;
      var cur = it.getAttribute('data-kat') === 'grafika' ? 'grafika' : 'zdjecie';
      var next = cur === 'grafika' ? 'zdjecie' : 'grafika';
      var fd = new FormData();
      var tok = main.querySelector('input[name="_t"]'); if (tok) fd.append('_t', tok.value);
      fd.append('id', it.getAttribute('data-id'));
      fd.append('kat', next);
      tb.disabled = true;
      fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
        .then(function (r) { return window.schPanelJson(r).then(function (x) { return x.j; }); })
        .then(function (j) {
          tb.disabled = false;
          if (!j || !j.ok) { alert((j && j.blad) || 'Nie udało się zmienić kategorii.'); return; }
          it.setAttribute('data-kat', next);
          var bd = it.querySelector('[data-gal-kat-badge]');
          if (bd) { bd.className = 'gal-kat-badge ' + next; bd.textContent = next === 'grafika' ? 'Grafika' : 'Zdjęcie'; }
          tb.textContent = next === 'grafika' ? '→ Zdjęcia' : '→ Grafiki';
          if (j.counts) {
            ['wszystkie', 'zdjecie', 'grafika'].forEach(function (k) {
              var el = main.querySelector('[data-kat-cnt="' + k + '"]');
              if (el && typeof j.counts[k] === 'number') el.textContent = String(j.counts[k]);
            });
          }
          if (typeof main._galApply === 'function') main._galApply();
        })
        .catch(function (err) { tb.disabled = false; alert((err && err.schPanel && err.message) || 'Błąd połączenia przy zmianie kategorii.'); });
    });
    main.addEventListener('click', function (e) {
      var d = e.target.closest('[data-gal-del]'); if (!d) return;
      var n = main.querySelectorAll('[data-gal-sel]:checked').length;
      if (!n) { e.preventDefault(); alert('Najpierw zaznacz zdjęcia (kliknij miniaturę).'); return; }
      if (!confirm('Usunąć zaznaczone zdjęcia z galerii? Zdjęcia użyte na stronie zostaną na swoich miejscach.')) e.preventDefault();
    });
    var dlg = document.getElementById('gal-dlg');
    if (dlg) {
      var box = dlg.querySelector('[data-tagedit]'), sugBox = dlg.querySelector('[data-dlg-sug]'), sugList = dlg.querySelector('[data-dlg-sug-list]');
      main.addEventListener('click', function (e) {
        var b = e.target.closest('[data-gal-edit]'); if (!b) return;
        var it = b.closest('[data-gi]');
        dlg.querySelector('[data-dlg-id]').value = it.getAttribute('data-id');
        dlg.querySelector('[data-dlg-img]').src = it.querySelector('img').src;
        dlg.querySelector('[data-dlg-title]').textContent = it.getAttribute('data-label');
        var curKat = it.getAttribute('data-kat') || 'zdjecie';
        dlg.querySelectorAll('[data-dlg-kat]').forEach(function (r) { r.checked = r.getAttribute('data-dlg-kat') === curKat; });
        dlg.querySelector('[data-dlg-use]').textContent = (it.querySelector('.use') || {}).textContent || '';
        window.SCH_TAGEDIT.set(box, (it.getAttribute('data-tags') || '').split('|').filter(Boolean));
        var sug = (it.getAttribute('data-sug') || '').split('|').filter(Boolean);
        sugList.innerHTML = '';
        sug.forEach(function (t) {
          var bt = document.createElement('button'); bt.type = 'button'; bt.className = 'chip-btn'; bt.textContent = '+ ' + t;
          bt.addEventListener('click', function () { window.SCH_TAGEDIT.add(box, t); bt.remove(); if (!sugList.children.length) sugBox.hidden = true; });
          sugList.appendChild(bt);
        });
        sugBox.hidden = !sug.length;
        if (dlg.showModal) dlg.showModal(); else dlg.setAttribute('open', '');
        var inp = box.querySelector('[data-te-in]'); if (inp) setTimeout(function () { inp.focus(); }, 50);
      });
      dlg.addEventListener('click', function (e) {
        if (e.target.closest('[data-dlg-close]') || e.target === dlg) { if (dlg.close) dlg.close(); else dlg.removeAttribute('open'); }
      });
    }
  }
})();


/* Wskazówka na telefonie: nie blokuje edycji, można ją zamknąć (zapamiętane w tej przeglądarce). */
(function () {
  var el = document.querySelector('[data-phone-hint]');
  if (!el) return;
  try { if (localStorage.getItem('sch-panel-phone-hint-ok')) { el.hidden = true; return; } } catch (e) {}
  var btn = el.querySelector('button');
  if (btn) btn.addEventListener('click', function () {
    el.hidden = true;
    try { localStorage.setItem('sch-panel-phone-hint-ok', '1'); } catch (e) {}
  });
})();

/* Układ edycji: przesuwany rozdzielacz, przełącznik podglądu i zakładki na wąskim ekranie. */
(function () {
  var box = document.querySelector('[data-podglad]');
  if (!box) return;
  var gutter = box.querySelector('[data-pv-gutter]');
  var toggle = box.querySelector('[data-pv-toggle]');
  var tabs = box.querySelectorAll('[data-pv-tab]');
  var KEY_W = 'panel-pv-szerokosc', KEY_ON = 'panel-pv-wlaczony';
  var GUT = 14, MIN_FORM = 340, MIN_PREV = 300, DEF = 0.55;
  var mq = window.matchMedia ? window.matchMedia('(min-width: 900px)') : { matches: true };
  var frac = DEF;
  function ls(k, v) { try { if (v === undefined) return localStorage.getItem(k); localStorage.setItem(k, v); } catch (e) {} return null; }
  function wide() { return mq.matches; }
  function on() { return !box.classList.contains('pv-off'); }
  function avail() { return Math.max(0, box.clientWidth - GUT); }
  function bounds() {
    var a = avail(), lo = MIN_FORM, hi = a - MIN_PREV;
    if (hi < lo) { lo = hi = Math.max(0, Math.round(a / 2)); }
    return [lo, hi];
  }
  function apply(save) {
    if (!wide()) { box.style.removeProperty('--pv-cols'); updateVisible(); return; }
    var b = bounds(), a = avail();
    var w = Math.round(Math.min(b[1], Math.max(b[0], frac * a)));
    box.style.setProperty('--pv-cols', w + 'px ' + GUT + 'px minmax(0, 1fr)');
    if (gutter) {
      gutter.setAttribute('aria-valuemin', String(Math.round(b[0] / a * 100)));
      gutter.setAttribute('aria-valuemax', String(Math.round(b[1] / a * 100)));
      gutter.setAttribute('aria-valuenow', String(Math.round(w / a * 100)));
      gutter.setAttribute('aria-valuetext', 'Formularz ' + Math.round(w / a * 100) + '% szerokości');
    }
    if (save) ls(KEY_W, String(Math.round(w / a * 1000) / 1000));
    updateVisible();
  }
  function setWidth(px, save) { var a = avail(); if (a > 0) { frac = px / a; apply(save); } }
  function curW() { return Math.round(Math.min(bounds()[1], Math.max(bounds()[0], frac * avail()))); }
  function updateVisible() {
    var vis = on() && (wide() || box.classList.contains('tab-prev'));
    box.classList.toggle('pv-hidden', !vis);
  }
  function refresh() { updateVisible(); box.dispatchEvent(new CustomEvent('pv-refresh')); }
  function setOn(v, save) {
    box.classList.toggle('pv-off', !v);
    if (toggle) {
      toggle.setAttribute('aria-pressed', v ? 'true' : 'false');
      var l = toggle.querySelector('.lbl'); if (l) l.textContent = v ? 'Podgląd: włączony' : 'Podgląd: wyłączony';
    }
    if (!v) setTab('form', false);
    if (save) ls(KEY_ON, v ? '1' : '0');
    apply(false);
    if (v) refresh();
  }
  function setTab(name, render) {
    box.classList.toggle('tab-form', name === 'form');
    box.classList.toggle('tab-prev', name === 'prev');
    tabs.forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-pv-tab') === name ? 'true' : 'false'); });
    updateVisible();
    if (render && name === 'prev') refresh();
    if (render && name === 'form') window.scrollTo(0, 0);
  }

  var saved = parseFloat(ls(KEY_W));
  if (isFinite(saved) && saved > 0.1 && saved < 0.9) frac = saved;
  setOn(ls(KEY_ON) !== '0', false);
  if (toggle) toggle.addEventListener('click', function () { setOn(!on(), true); });
  tabs.forEach(function (b) { b.addEventListener('click', function () { setTab(b.getAttribute('data-pv-tab'), true); }); });
  if (mq.addEventListener) mq.addEventListener('change', function () { apply(false); refresh(); });
  window.addEventListener('resize', function () { apply(false); });

  if (gutter) {
    var drag = null;
    gutter.addEventListener('pointerdown', function (e) {
      if (e.button != null && e.button > 0) return;
      drag = { x: e.clientX, w: curW(), id: e.pointerId };
      try { gutter.setPointerCapture(e.pointerId); } catch (x) {}
      box.classList.add('ed-drag');
      e.preventDefault();
    });
    gutter.addEventListener('pointermove', function (e) {
      if (!drag) return;
      var b = bounds();
      setWidth(Math.min(b[1], Math.max(b[0], drag.w + (e.clientX - drag.x))), false);
    });
    function end(e) {
      if (!drag) return;
      drag = null; box.classList.remove('ed-drag');
      try { gutter.releasePointerCapture(e.pointerId); } catch (x) {}
      apply(true);
    }
    gutter.addEventListener('pointerup', end);
    gutter.addEventListener('pointercancel', end);
    gutter.addEventListener('lostpointercapture', function () { if (drag) { drag = null; box.classList.remove('ed-drag'); apply(true); } });
    gutter.addEventListener('dblclick', function () { frac = DEF; apply(false); ls(KEY_W, String(DEF)); });
    gutter.addEventListener('keydown', function (e) {
      var step = e.shiftKey ? 96 : 24, b = bounds(), w = curW(), n = null;
      if (e.key === 'ArrowLeft') n = w - step;
      else if (e.key === 'ArrowRight') n = w + step;
      else if (e.key === 'Home') n = b[0];
      else if (e.key === 'End') n = b[1];
      else if (e.key === 'Enter' || e.key === ' ' || e.key === 'Escape') { frac = DEF; apply(false); ls(KEY_W, String(DEF)); e.preventDefault(); return; }
      if (n == null) return;
      e.preventDefault();
      setWidth(Math.min(b[1], Math.max(b[0], n)), true);
    });
  }
})();

/* Podgląd na żywo: co 500 ms z niezapisanych pól formularza, bez zapisu na stronę. */
(function () {
  var box = document.querySelector('[data-podglad]');
  var form = box && box.querySelector('form.form');
  if (!box || !form) return;
  var frame = box.querySelector('.ed-prev-frame');
  var status = box.querySelector('[data-pv-status]');
  var url = (document.querySelector('.brand') && document.querySelector('.brand').getAttribute('href') || '/panel').replace(/\/$/, '') + '/podglad';
  var token = (document.currentScript && document.currentScript.getAttribute('data-token')) || (form.querySelector('input[name="_t"]') || {}).value || '';
  var widok = 'artykul';
  var t = null, last = '', localUrl = '';
  var typ = box.getAttribute('data-pv-typ') || '';

  function setStatus(s) { if (status) status.textContent = s || ''; }

  function applyLocalImage(doc) {
    if (!doc) return;
    var usun = form.querySelector('input[name="usun_zdjecie"]');
    var inp = form.querySelector('input[name="zdjecie"]');
    var slots = doc.querySelectorAll('[data-pv-slot="zdjecie"], .news-im img, .page-hero-img');
    if (usun && usun.checked) {
      slots.forEach(function (img) { img.removeAttribute('src'); img.hidden = true; });
      return;
    }
    if (inp && inp.files && inp.files[0]) {
      if (localUrl) try { URL.revokeObjectURL(localUrl); } catch (e) {}
      localUrl = URL.createObjectURL(inp.files[0]);
      slots.forEach(function (img) { img.src = localUrl; img.hidden = false; img.style.display = ''; });
      var hero = doc.querySelector('.hero');
      if (hero) hero.style.setProperty('--hero-img', 'url(' + localUrl + ')');
    }
  }

  var localBg = '';
  function applyLocalBg(doc) {
    if (!doc) return;
    var band = doc.querySelector('.feat-band');
    if (!band) return;
    var r = form.querySelector('input[name="wyroznienie_rozmycie"]');
    if (r && r.value !== '') band.style.setProperty('--fb-blur', parseInt(r.value, 10) + 'px');
    var inp = form.querySelector('input[name="tlo_grafika"]');
    var t = form.querySelector('input[name="wyroznienie_tlo"]:checked');
    if (inp && inp.files && inp.files[0] && t && t.value === 'grafika') {
      if (localBg) try { URL.revokeObjectURL(localBg); } catch (e) {}
      localBg = URL.createObjectURL(inp.files[0]);
      band.style.setProperty('--fb-img', 'url(' + localBg + ')');
      if (!band.querySelector('.feat-bg')) {
        band.classList.remove('feat-kolor'); band.classList.add('feat-grafika');
        var bg = doc.createElement('span'); bg.className = 'feat-bg'; bg.setAttribute('aria-hidden', 'true');
        var ov = doc.createElement('span'); ov.className = 'feat-ov'; ov.setAttribute('aria-hidden', 'true');
        band.insertBefore(ov, band.firstChild); band.insertBefore(bg, band.firstChild);
      }
    }
  }

  function collect() {
    if (window.tinymce) try { window.tinymce.triggerSave(); } catch (e) {}
    var fd = new FormData(form);
    fd.set('typ', typ);
    fd.set('widok', widok);
    fd.set('_t', token);
    form.querySelectorAll('input[type="checkbox"]').forEach(function (c) { if (c.name && !c.checked && !fd.has(c.name)) fd.set(c.name, ''); });
    var slug = box.getAttribute('data-pv-slug'); if (slug) fd.set('slug', slug);
    var rel = box.getAttribute('data-pv-rel'); if (rel) fd.set('rel', rel);
    var loc = box.getAttribute('data-pv-loc'); if (loc) fd.set('loc', loc);
    // nowego pliku nie wysyłamy – podgląd wstawia go lokalnie, nic nie zapisuje na serwerze
    fd.delete('zdjecie');
    return fd;
  }

  function render() {
    if (box.classList.contains('pv-hidden')) return;
    var fd = collect();
    var sig = '';
    fd.forEach(function (v, k) { if (typeof v === 'string') sig += k + '=' + v + '\n'; });
    var inp = form.querySelector('input[name="zdjecie"]');
    sig += inp && inp.files && inp.files[0] ? 'file:' + inp.files[0].name + inp.files[0].size : '';
    var tb = form.querySelector('input[name="tlo_grafika"]');
    sig += tb && tb.files && tb.files[0] ? 'tlo:' + tb.files[0].name + tb.files[0].size : '';
    ['naglowek_plik', 'naglowek_film_plik'].forEach(function (n) { var x = form.querySelector('input[name="' + n + '"]'); sig += x && x.files && x.files[0] ? n + ':' + x.files[0].name + x.files[0].size : ''; }); // t537u
    if (sig === last) return;
    last = sig;
    setStatus('Odświeżam podgląd…');
    fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) throw new Error('http'); return r.text(); })
      .then(function (html) {
        frame.onload = function () { applyLocalImage(frame.contentDocument); applyLocalBg(frame.contentDocument); };
        frame.srcdoc = html;
        setStatus('');
      })
      .catch(function () { setStatus('Nie udało się odświeżyć podglądu. Sprawdź połączenie i spróbuj jeszcze raz.'); });
  }

  function sched() { clearTimeout(t); t = setTimeout(render, 500); }
  form.addEventListener('input', sched);
  form.addEventListener('change', sched);
  if (window.tinymce) {
    var attachEd = function (ed) {
      if (!ed || !ed.on || ed._pvHooked) return;
      ed._pvHooked = true;
      ed.on('keyup change undo redo SetContent ExecCommand ObjectResized', sched);
    };
    var hookAll = function () {
      var eds = typeof window.tinymce.get === 'function' ? window.tinymce.get() : (window.tinymce.editors || []);
      (Array.isArray(eds) ? eds : Object.values(eds || {})).forEach(attachEd);
    };
    hookAll();
    if (typeof window.tinymce.on === 'function') {
      window.tinymce.on('AddEditor', function (e) { attachEd(e && e.editor); });
    }
    setTimeout(hookAll, 400);
  }
  box.querySelectorAll('[data-pv-widok]').forEach(function (b) {
    b.addEventListener('click', function () {
      widok = b.getAttribute('data-pv-widok');
      var wr = box.querySelector('[data-pv-warianty]'); if (wr) wr.hidden = widok !== 'karta';
      box.querySelectorAll('[data-pv-widok]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      last = ''; render();
    });
  });

  /* t506u: szybkie porównanie wariantów tła w podglądzie strony głównej – zmienia tylko pole formularza (bez zapisu) */
  box.querySelectorAll('[data-pv-wariant]').forEach(function (b) {
    b.addEventListener('click', function () {
      var v = b.getAttribute('data-pv-wariant'), r = form.querySelector('input[name="wyroznienie_tlo"][value="' + v + '"]');
      if (!r) return; r.checked = true; r.dispatchEvent(new Event('change', { bubbles: true }));
      box.querySelectorAll('[data-pv-wariant]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      setStatus('Wariant „' + b.textContent + '” – tylko w podglądzie. Zapisz zmiany, jeśli Ci odpowiada.');
    });
  });

  /* Urządzenie w podglądzie: ramka ma prawdziwą szerokość (390 / 820 / 1366 px) i jest skalowana do kolumny. */
  (function () {
    var stage = box.querySelector('[data-pv-stage]');
    var btns = box.querySelectorAll('[data-pv-dev]');
    var KEY = 'panel-pv-urzadzenie', W = 1366;
    if (!stage || !btns.length) return;
    try { var sv = parseInt(localStorage.getItem(KEY), 10); if (sv === 390 || sv === 820 || sv === 1366) W = sv; } catch (e) {}
    function fit() {
      var sw = stage.clientWidth, sh = stage.clientHeight;
      if (!sw || !sh) return;
      var sc = Math.min(1, sw / W);
      frame.style.width = W + 'px';
      frame.style.height = Math.ceil(sh / sc) + 'px';
      frame.style.transform = 'scale(' + sc + ')';
      frame.style.left = Math.max(0, Math.round((sw - W * sc) / 2)) + 'px';
      box.setAttribute('data-pv-dev-now', String(W));
      box.setAttribute('data-pv-scale', sc.toFixed(3));
    }
    function pick(w, save) {
      W = w;
      btns.forEach(function (b) { b.setAttribute('aria-pressed', parseInt(b.getAttribute('data-pv-dev'), 10) === W ? 'true' : 'false'); });
      if (save) try { localStorage.setItem(KEY, String(W)); } catch (e) {}
      fit();
    }
    btns.forEach(function (b) { b.addEventListener('click', function () { pick(parseInt(b.getAttribute('data-pv-dev'), 10), true); }); });
    if (window.ResizeObserver) new ResizeObserver(fit).observe(stage); else window.addEventListener('resize', fit);
    box.addEventListener('pv-refresh', fit);
    pick(W, false);
  })();
  box.addEventListener('pv-refresh', function () { last = ''; render(); });
  setTimeout(render, 200);
})();

/* ---- Aktualności: okno potwierdzenia usunięcia ---- */
(function () {
  var dlg = document.getElementById('del-dlg');
  if (!dlg) return;
  var form = dlg.querySelector('form'), nm = dlg.querySelector('[data-del-name]');
  document.addEventListener('click', function (e) {
    var open = e.target.closest('[data-del-open]');
    if (open) {
      e.preventDefault();
      form.setAttribute('action', open.getAttribute('data-del-url')); nm.textContent = '„' + open.getAttribute('data-del-title') + '”';
      if (dlg.showModal) dlg.showModal(); else window.location.href = open.getAttribute('data-del-url');
      return;
    }
    if (e.target.closest('[data-del-cancel]')) { dlg.close(); return; }
    if (e.target === dlg) dlg.close();
  });
})();

/* ---- Zegar (Europe/Warsaw) + kalendarz w górnej belce ---- */
(function () {
  var root = document.querySelector('[data-clk]');
  if (!root) return;
  var TZ = 'Europe/Warsaw';
  var btn = root.querySelector('.clk-btn'), pop = root.querySelector('.clk-pop');
  var elDate = root.querySelector('[data-clk-date]'), elTime = root.querySelector('[data-clk-time]');
  var title = root.querySelector('[data-clk-title]'), grid = root.querySelector('[data-clk-grid]'), selEl = root.querySelector('[data-clk-sel]');
  var MIES = ['styczeń', 'luty', 'marzec', 'kwiecień', 'maj', 'czerwiec', 'lipiec', 'sierpień', 'wrzesień', 'październik', 'listopad', 'grudzień'];
  var MIES_D = ['stycznia', 'lutego', 'marca', 'kwietnia', 'maja', 'czerwca', 'lipca', 'sierpnia', 'września', 'października', 'listopada', 'grudnia'];
  var DNI = ['poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota', 'niedziela'];
  var DN3 = ['pn', 'wt', 'śr', 'cz', 'pt', 'sb', 'nd'];
  var fmtParts = null, fmtTime = null;
  try {
    fmtParts = new Intl.DateTimeFormat('en-GB', { timeZone: TZ, year: 'numeric', month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
  } catch (e) {}
  function nowWarsaw() {
    var d = new Date();
    if (!fmtParts) return { y: d.getFullYear(), m: d.getMonth(), d: d.getDate(), hh: d.getHours(), mm: d.getMinutes() };
    var o = {}; fmtParts.formatToParts(d).forEach(function (p) { o[p.type] = p.value; });
    return { y: +o.year, m: +o.month - 1, d: +o.day, hh: +o.hour, mm: +o.minute };
  }
  function wd(y, m, d) { return (new Date(Date.UTC(y, m, d)).getUTCDay() + 6) % 7; } // 0 = poniedziałek
  function pad(n) { return (n < 10 ? '0' : '') + n; }
  function longDate(y, m, d) { return DNI[wd(y, m, d)] + ', ' + d + ' ' + MIES_D[m] + ' ' + y; }

  // Wielkanoc (algorytm Gaussa/Meeusa) i święta państwowe w Polsce
  function easter(y) {
    var a = y % 19, b = Math.floor(y / 100), c = y % 100, d = Math.floor(b / 4), e = b % 4, f = Math.floor((b + 8) / 25), g = Math.floor((b - f + 1) / 3);
    var h = (19 * a + b - d - g + 15) % 30, i = Math.floor(c / 4), k = c % 4, l = (32 + 2 * e + 2 * i - h - k) % 7, mm = Math.floor((a + 11 * h + 22 * l) / 451);
    var month = Math.floor((h + l - 7 * mm + 114) / 31), day = ((h + l - 7 * mm + 114) % 31) + 1;
    return { m: month - 1, d: day };
  }
  var holCache = {};
  function holidays(y) {
    if (holCache[y]) return holCache[y];
    var H = {};
    function add(m, d, n) { H[m + '-' + d] = n; }
    add(0, 1, 'Nowy Rok'); add(0, 6, 'Trzech Króli'); add(4, 1, 'Święto Pracy'); add(4, 3, 'Święto Konstytucji 3 Maja'); add(7, 15, 'Wniebowzięcie NMP (Święto Wojska Polskiego)');
    add(10, 1, 'Wszystkich Świętych'); add(10, 11, 'Narodowe Święto Niepodległości'); add(11, 25, 'Boże Narodzenie'); add(11, 26, 'Drugi dzień Bożego Narodzenia');
    if (y >= 2025) add(11, 24, 'Wigilia (dzień wolny od 2025)');
    var e = easter(y), base = Date.UTC(y, e.m, e.d);
    function off(n, name) { var t = new Date(base + n * 86400000); add(t.getUTCMonth(), t.getUTCDate(), name); }
    off(0, 'Wielkanoc'); off(1, 'Poniedziałek Wielkanocny'); off(49, 'Zielone Świątki'); off(60, 'Boże Ciało');
    return holCache[y] = H;
  }

  var view = null, today = nowWarsaw(), selected = null;
  function tick() {
    today = nowWarsaw();
    var dt = DNI[wd(today.y, today.m, today.d)] + ', ' + today.d + ' ' + MIES_D[today.m] + ' ' + today.y;
    var tm = pad(today.hh) + ':' + pad(today.mm);
    if (elDate.textContent !== dt) elDate.textContent = dt;
    if (elTime.textContent !== tm) elTime.textContent = tm;
    btn.setAttribute('aria-label', 'Teraz ' + dt + ', ' + tm + '. Otwórz kalendarz');
  }
  function render() {
    title.textContent = MIES[view.m] + ' ' + view.y;
    var H = holidays(view.y), html = '';
    DN3.forEach(function (n, i) { html += '<span class="dn' + (i >= 5 ? ' we' : '') + '" aria-hidden="true">' + n + '</span>'; });
    var lead = wd(view.y, view.m, 1), start = Date.UTC(view.y, view.m, 1 - lead);
    for (var i = 0; i < 42; i++) {
      var t = new Date(start + i * 86400000), y = t.getUTCFullYear(), m = t.getUTCMonth(), d = t.getUTCDate();
      if (i >= 35 && m !== view.m) break;
      var h = holidays(y)[m + '-' + d], cls = [];
      if (m !== view.m) cls.push('out');
      if (h) cls.push('hol'); else if (i % 7 === 6) cls.push('sun');
      if (y === today.y && m === today.m && d === today.d) cls.push('today');
      if (selected && selected.y === y && selected.m === m && selected.d === d) cls.push('sel');
      html += '<button type="button" class="' + cls.join(' ') + '" data-y="' + y + '" data-m="' + m + '" data-d="' + d + '" aria-label="' + longDate(y, m, d) + (h ? ', ' + h : '') + '"' + (h ? ' title="' + h + '"' : '') + '>' + d + '</button>';
    }
    grid.innerHTML = html;
    var s = selected || today, hs = holidays(s.y)[s.m + '-' + s.d];
    selEl.textContent = longDate(s.y, s.m, s.d) + (hs ? ' · ' + hs : '');
  }
  function open() {
    today = nowWarsaw(); view = { y: today.y, m: today.m }; selected = null;
    render(); pop.hidden = false; btn.setAttribute('aria-expanded', 'true');
    var f = grid.querySelector('button.today') || grid.querySelector('button'); if (f) f.focus({ preventScroll: true });
  }
  function close(refocus) { if (pop.hidden) return; pop.hidden = true; btn.setAttribute('aria-expanded', 'false'); if (refocus) btn.focus(); }
  btn.addEventListener('click', function () { if (pop.hidden) open(); else close(false); });
  root.querySelector('[data-clk-prev]').addEventListener('click', function () { view.m--; if (view.m < 0) { view.m = 11; view.y--; } render(); });
  root.querySelector('[data-clk-next]').addEventListener('click', function () { view.m++; if (view.m > 11) { view.m = 0; view.y++; } render(); });
  root.querySelector('[data-clk-today]').addEventListener('click', function () { today = nowWarsaw(); view = { y: today.y, m: today.m }; selected = null; render(); });
  grid.addEventListener('click', function (e) {
    var b = e.target.closest('button[data-d]'); if (!b) return;
    selected = { y: +b.getAttribute('data-y'), m: +b.getAttribute('data-m'), d: +b.getAttribute('data-d') };
    if (selected.m !== view.m) view = { y: selected.y, m: selected.m };
    render();
    var again = grid.querySelector('button.sel'); if (again) again.focus({ preventScroll: true });
  });
  document.addEventListener('pointerdown', function (e) { if (!pop.hidden && !root.contains(e.target)) close(false); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !pop.hidden) { e.preventDefault(); close(true); } });
  root.addEventListener('focusout', function (e) { if (!pop.hidden && e.relatedTarget && !root.contains(e.relatedTarget)) close(false); });
  tick();
  setInterval(tick, 1000);
})();

/* Karty formularza: zwijanie z pamięcią, spis treści, zapis bez opuszczania strony, przeciąganie bloków, podgląd zegara, slajdy tła. */
(function () {
  function toast(msg) {
    var old = document.querySelector('.toast[data-toast]');
    if (old) old.remove();
    var el = document.createElement('div');
    el.className = 'toast';
    el.setAttribute('data-toast', '');
    el.setAttribute('role', 'status');
    el.textContent = msg;
    document.body.appendChild(el);
    window.setTimeout(function () { if (el.parentNode) el.remove(); }, 4500);
  }
  document.querySelectorAll('.toast[data-toast]').forEach(function (el) {
    window.setTimeout(function () { if (el.parentNode) el.remove(); }, 4500);
  });

  document.querySelectorAll('[data-fcard]').forEach(function (card) {
    var id = card.getAttribute('data-fcard') || '';
    var key = 'sch-panel-fcard:' + location.pathname + ':' + id;
    var btn = card.querySelector('[data-fcard-toggle]');
    if (!btn) return;
    try {
      if (localStorage.getItem(key) === '0') {
        card.classList.add('is-off');
        btn.setAttribute('aria-expanded', 'false');
      }
    } catch (e) {}
    btn.addEventListener('click', function () {
      var off = card.classList.toggle('is-off');
      btn.setAttribute('aria-expanded', off ? 'false' : 'true');
      try { localStorage.setItem(key, off ? '0' : '1'); } catch (e) {}
    });
  });

  var toc = document.querySelector('[data-ftoc]');
  if (toc) {
    var links = Array.prototype.slice.call(toc.querySelectorAll('a[href^="#"]'));
    links.forEach(function (a) {
      a.addEventListener('click', function (e) {
        var id = a.getAttribute('href').slice(1);
        var card = document.getElementById(id);
        if (!card) return;
        if (card.classList.contains('is-off')) {
          var t = card.querySelector('[data-fcard-toggle]');
          if (t) t.click();
        }
        e.preventDefault();
        card.scrollIntoView({ behavior: 'smooth', block: 'start' });
        try { history.replaceState(null, '', '#' + id); } catch (err) {}
      });
    });
    if ('IntersectionObserver' in window) {
      var io = new IntersectionObserver(function (ents) {
        ents.forEach(function (ent) {
          if (!ent.isIntersecting) return;
          var id = ent.target.id;
          links.forEach(function (a) { a.classList.toggle('on', a.getAttribute('href') === '#' + id); });
        });
      }, { rootMargin: '-20% 0px -60% 0px', threshold: 0.1 });
      links.forEach(function (a) {
        var el = document.getElementById((a.getAttribute('href') || '').slice(1));
        if (el) io.observe(el);
      });
    }
  }

  var form = document.querySelector('form.form');
  if (form && form.querySelector('[data-save-stay]')) {
    function zapiszNaStronie(e) {
      if (e) e.preventDefault();
      if (window.tinymce) {
        try { window.tinymce.triggerSave(); } catch (err) {}
      }
      var fd = new FormData(form);
      fd.set('_ajax', '1');
      /* t359u: po zapisie z nowymi zdjęciami (plik albo wybór z galerii) przeładuj formularz, żeby lista zdjęć pokazała zapisane pliki i nic nie wgrało się drugi raz */
      var hadFiles = [].some.call(form.querySelectorAll('input[type="file"]'), function (i) { return i.files && i.files.length; })
        || !!form.querySelector('.gal-pick input:checked');
      var stay = form.querySelector('[data-save-stay]');
      var barBtns = form.querySelectorAll('[data-savebar] button');
      var labels = [];
      barBtns.forEach(function (b, i) { labels[i] = b.textContent; b.disabled = true; });
      if (stay) stay.textContent = 'Zapisuję…';
      var y = window.scrollY;
      fetch(form.getAttribute('action') || location.href, {
        method: 'POST',
        body: fd,
        credentials: 'same-origin',
        headers: { 'Accept': 'application/json' }
      }).then(function (r) {
        return r.text().then(function (txt) {
          var j = null;
          try { j = JSON.parse(txt); } catch (err) {}
          return { ok: r.ok, j: j, status: r.status };
        });
      }).then(function (res) {
        var j = res.j;
        if (!j || !j.ok) {
          var errs = (j && j.errors) ? j.errors : ['Nie udało się zapisać. Spróbuj jeszcze raz.'];
          var box = form.querySelector('.msg.err');
          if (!box) {
            box = document.createElement('div');
            box.className = 'msg err';
            box.setAttribute('role', 'alert');
            form.insertBefore(box, form.firstChild.nextSibling);
          }
          box.innerHTML = '<b>Nie zapisano. Popraw, proszę:</b><ul><li>' + errs.map(function (x) {
            return String(x).replace(/[&<>]/g, function (c) { return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;' })[c]; });
          }).join('</li><li>') + '</li></ul>';
          box.scrollIntoView({ behavior: 'smooth', block: 'center' });
          return;
        }
        var oldErr = form.querySelector('.msg.err');
        if (oldErr) oldErr.remove();
        if (window.schPanelDirty) window.schPanelDirty(false);
        toast(j.toast || 'Zapisano');
        if (j.url) {
          try {
            var now = location.pathname + location.search;
            var u = document.createElement('a');
            u.href = j.url;
            var next = u.pathname + u.search;
            if (next !== now) {
              history.replaceState(null, '', j.url);
              form.setAttribute('action', j.url);
            }
          } catch (err) {}
        }
        if (j.reload) { window.location.href = j.url || location.href; return; }
        if (hadFiles) {
          try { sessionStorage.setItem('sch-scroll-y', String(y)); } catch (err) {}
          window.location.href = j.url || location.href;
          return;
        }
        var pv = document.querySelector('[data-podglad]');
        if (pv) pv.dispatchEvent(new CustomEvent('pv-refresh'));
        window.scrollTo(0, y);
      }).catch(function () {
        toast('Nie udało się zapisać. Sprawdź połączenie i spróbuj jeszcze raz.');
      }).finally(function () {
        barBtns.forEach(function (b, i) { b.disabled = false; if (labels[i]) b.textContent = labels[i]; });
      });
    }
    try { var sy = sessionStorage.getItem('sch-scroll-y'); if (sy !== null) { sessionStorage.removeItem('sch-scroll-y'); window.addEventListener('load', function () { window.scrollTo(0, +sy || 0); }); } } catch (err) {}
    var stayBtn = form.querySelector('[data-save-stay]');
    if (stayBtn) stayBtn.addEventListener('click', zapiszNaStronie);
    document.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey || e.metaKey) || (e.key !== 's' && e.key !== 'S')) return;
      e.preventDefault();
      if (e.stopImmediatePropagation) e.stopImmediatePropagation();
      var b = form.querySelector('[data-save-stay]');
      if (b && !b.disabled) b.click();
    }, true);
  }

  function markDirty() {
    var f = document.querySelector('form.form');
    if (f) f.dispatchEvent(new Event('input', { bubbles: true }));
  }

  document.querySelectorAll('[data-blok-list]').forEach(function (list) {
    function move(li, dir) {
      if (dir < 0 && li.previousElementSibling) list.insertBefore(li, li.previousElementSibling);
      if (dir > 0 && li.nextElementSibling) list.insertBefore(li.nextElementSibling, li);
      markDirty();
    }
    list.addEventListener('click', function (e) {
      var up = e.target.closest('[data-blok-up]');
      var down = e.target.closest('[data-blok-down]');
      var li = e.target.closest('li');
      if (up && li) move(li, -1);
      if (down && li) move(li, 1);
    });
    var drag = null;
    list.addEventListener('dragstart', function (e) {
      var li = e.target.closest('li');
      if (!li) return;
      drag = li;
      li.classList.add('drag');
      try { e.dataTransfer.setData('text/plain', li.getAttribute('data-blok-id') || ''); e.dataTransfer.effectAllowed = 'move'; } catch (err) {}
    });
    list.addEventListener('dragend', function () {
      if (drag) drag.classList.remove('drag');
      drag = null;
    });
    list.addEventListener('dragover', function (e) {
      e.preventDefault();
      var li = e.target.closest('li');
      if (!drag || !li || li === drag) return;
      var mid = li.getBoundingClientRect().top + li.offsetHeight / 2;
      if (e.clientY < mid) list.insertBefore(drag, li);
      else list.insertBefore(drag, li.nextElementSibling);
    });
    list.addEventListener('drop', function (e) { e.preventDefault(); markDirty(); });
    /* touch: przesuwanie uchwytem */
    var touchLi = null, startY = 0;
    list.addEventListener('pointerdown', function (e) {
      if (!e.target.closest('[data-blok-handle]')) return;
      if (e.pointerType === 'mouse') return;
      touchLi = e.target.closest('li');
      startY = e.clientY;
      if (touchLi) touchLi.classList.add('drag');
    });
    list.addEventListener('pointermove', function (e) {
      if (!touchLi) return;
      var over = document.elementFromPoint(e.clientX, e.clientY);
      var li = over && over.closest && over.closest('[data-blok-list] li');
      if (li && li !== touchLi && list.contains(li)) {
        var mid = li.getBoundingClientRect().top + li.offsetHeight / 2;
        if (e.clientY < mid) list.insertBefore(touchLi, li);
        else list.insertBefore(touchLi, li.nextElementSibling);
      }
    });
    list.addEventListener('pointerup', function () {
      if (touchLi) { touchLi.classList.remove('drag'); markDirty(); }
      touchLi = null;
    });
  });

  /* t360u: ustawienia pokazu slajdów galerii strony widoczne tylko dla układu „Pokaz slajdów” */
  var gsUk = document.getElementById('galeria_uklad');
  if (gsUk) gsUk.addEventListener('change', function () { document.querySelectorAll('[data-gs-slajdy]').forEach(function (el) { el.hidden = gsUk.value === 'siatka'; }); });

  document.querySelectorAll('[data-hero-ed]').forEach(function (box) {
    box.addEventListener('click', function (e) {
      var del = e.target.closest('[data-tlo-del], [data-slide-del]');
      var up = e.target.closest('[data-tlo-up], [data-slide-up]');
      var down = e.target.closest('[data-tlo-down], [data-slide-down]');
      var row = e.target.closest('.hero-slide-ed');
      if (del && row) { row.remove(); markDirty(); }
      if (up && row && row.previousElementSibling) { box.insertBefore(row, row.previousElementSibling); markDirty(); }
      if (down && row && row.nextElementSibling) { box.insertBefore(row.nextElementSibling, row); markDirty(); }
    });
    box.addEventListener('click', function (e) {
      var focal = e.target.closest('.focal, [data-focal]');
      if (!focal || !box.contains(focal)) return;
      var r = focal.getBoundingClientRect();
      var x = Math.round(((e.clientX - r.left) / r.width) * 100);
      var y = Math.round(((e.clientY - r.top) / r.height) * 100);
      x = Math.max(0, Math.min(100, x));
      y = Math.max(0, Math.min(100, y));
      var val = x + '% ' + y + '%';
      focal.style.setProperty('--pos', val);
      var inp = focal.parentNode.querySelector('input[name="tlo_punkt[]"]') || (e.target.closest('.hero-slide-ed') && e.target.closest('.hero-slide-ed').querySelector('input[name="tlo_punkt[]"]'));
      if (inp) inp.value = val;
      markDirty();
    });
  });

  function syncTyp() {
    var typ = (document.querySelector('input[name="tr_typ"]:checked') || {}).value || 'tygodniowy';
    document.querySelectorAll('[data-tr-tydz]').forEach(function (el) { el.hidden = typ === 'jednorazowy'; });
    document.querySelectorAll('[data-tr-jedn]').forEach(function (el) { el.hidden = typ !== 'jednorazowy'; });
  }
  document.querySelectorAll('input[name="tr_typ"]').forEach(function (r) { r.addEventListener('change', syncTyp); });
  if (document.querySelector('input[name="tr_typ"]')) syncTyp();

  var demo = document.querySelector('[data-clk-demo]');
  if (demo) {
    demo.hidden = false;
    function units() {
      var u = [];
      [['tr_pokaz_dni', 'd', 'dni'], ['tr_pokaz_godziny', 'h', 'godz.'], ['tr_pokaz_minuty', 'm', 'min'], ['tr_pokaz_sekundy', 's', 'sek.']].forEach(function (x) {
        var el = document.getElementById(x[0]) || document.querySelector('input[name="' + x[0] + '"]');
        if (!el || el.checked) u.push({ k: x[1], lab: x[2] });
      });
      return u.length ? u : [{ k: 'h', lab: 'godz.' }, { k: 'm', lab: 'min' }, { k: 's', lab: 'sek.' }];
    }
    function styl() {
      var r = document.querySelector('input[name="tr_styl"]:checked');
      return (r && r.value) || 'minimalny';
    }
    function render() {
      var st = styl();
      demo.setAttribute('data-styl', st);
      demo.className = 'clk-demo styl-' + st;
      var html = '<div class="count" data-count>';
      units().forEach(function (u) {
        html += '<div class="count-unit" data-u="' + u.k + '"><div class="count-digits" data-demo="' + u.k + '">00</div><span>' + u.lab + '</span></div>';
      });
      html += '</div><p class="hint" style="color:#d4cdc4;margin:0">Podgląd stylu zegara (przykładowe cyfry).</p>';
      demo.innerHTML = html;
      tick();
    }
    function tick() {
      var now = new Date();
      var map = { d: String((7 - now.getDay()) % 7), h: String(now.getHours()).padStart(2, '0'), m: String(now.getMinutes()).padStart(2, '0'), s: String(now.getSeconds()).padStart(2, '0') };
      demo.querySelectorAll('[data-demo]').forEach(function (el) {
        var v = map[el.getAttribute('data-demo')] || '00';
        if (styl() === 'klapkowy') {
          if (el.getAttribute('data-val') === v) return;
          el.innerHTML = v.split('').map(function (ch) {
            return '<span class="flap-ch"><span class="flap-half flap-top">' + ch + '</span><span class="flap-half flap-bot"><i>' + ch + '</i></span></span>';
          }).join('');
          el.setAttribute('data-val', v);
        } else if (el.textContent !== v) el.textContent = v;
      });
    }
    document.querySelectorAll('input[name="tr_styl"], input[name="tr_pokaz_dni"], input[name="tr_pokaz_godziny"], input[name="tr_pokaz_minuty"], input[name="tr_pokaz_sekundy"]').forEach(function (el) {
      el.addEventListener('change', render);
    });
    render();
    setInterval(tick, 1000);
  }
})();


/* Zbiorcze tagi na listach wpisów: zaznacz widoczne, pasek Dodaj/Usuń tag. */
(function () {
  document.querySelectorAll('[data-bulk]').forEach(function (sec) {
    function visible(el) {
      if (!(el.offsetWidth || el.offsetHeight || el.getClientRects().length)) return false;
      var d = el.closest('details');
      while (d) {
        if (!d.open) return false;
        d = d.parentElement ? d.parentElement.closest('details') : null;
      }
      return true;
    }
    function items() { return Array.prototype.slice.call(sec.querySelectorAll('[data-bulk-item]')); }
    function visItems() { return items().filter(visible); }
    var bar = sec.querySelector('[data-bulk-bar]');
    var cnt = sec.querySelector('[data-bulk-cnt]');
    var all = sec.querySelector('[data-bulk-all]');
    function upd() {
      var list = items();
      var vis = visItems();
      var checked = list.filter(function (c) { return c.checked; });
      if (cnt) cnt.textContent = 'Zaznaczono: ' + checked.length;
      if (bar) bar.hidden = checked.length === 0;
      sec.querySelectorAll('[data-bulk-label]').forEach(function (btn) {
        btn.textContent = btn.getAttribute('data-bulk-label') + (checked.length ? ' (' + checked.length + ')' : '');
        btn.disabled = checked.length === 0;
      });
      if (all) {
        var allOn = vis.length > 0 && vis.every(function (c) { return c.checked; });
        all.checked = allOn;
        all.indeterminate = !allOn && vis.some(function (c) { return c.checked; });
      }
    }
    sec.addEventListener('change', function (e) {
      if (e.target.matches('[data-bulk-all]')) {
        var on = e.target.checked;
        visItems().forEach(function (c) { c.checked = on; });
      }
      upd();
    });
    if (bar) bar.addEventListener('submit', function (e) {
      var btn = e.submitter;
      if (!btn || !btn.hasAttribute('data-bulk-usun')) return;
      var n = items().filter(function (c) { return c.checked; }).length;
      if (!n) { e.preventDefault(); return; }
      var ile = n === 1 ? '1 aktualność' : n + ' ' + (n % 10 >= 2 && n % 10 <= 4 && (n % 100 < 12 || n % 100 > 14) ? 'aktualności' : 'aktualności');
      if (!confirm('Czy na pewno usunąć ' + ile + '? Wpisy znikną ze strony. Trafią do kosza i będzie można je przywrócić.')) e.preventDefault();
    });
    sec.addEventListener('toggle', upd, true);
    upd();
  });
})();

/* ---- „Wyróżnij kolorem”: próbnik, próbki, podgląd z automatycznym kontrastem (te same wzory co na serwerze: WCAG) ---- */
(function () {
  function rgb(h) { return [1, 3, 5].map(function (i) { return parseInt(h.substr(i, 2), 16); }); }
  function lum(h) { var c = rgb(h).map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); }); return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2]; }
  function ratio(a, b) { var x = lum(a), y = lum(b); if (x < y) { var t = x; x = y; y = t; } return (x + 0.05) / (y + 0.05); }
  function mix(a, b, t) { var p = rgb(a), q = rgb(b); return '#' + [0, 1, 2].map(function (i) { var v = Math.round(p[i] + (q[i] - p[i]) * t); return ('0' + Math.max(0, Math.min(255, v)).toString(16)).slice(-2); }).join(''); }
  function pal(bg) {
    var dark = '#2b2623', fg = ratio(bg, '#ffffff') >= ratio(bg, dark) ? '#ffffff' : dark;
    var meta = mix(fg, bg, 0.18); if (ratio(meta, bg) < 4.5) meta = fg;
    return { bg: bg, fg: fg, meta: meta, line: mix(fg, bg, 0.55), ratio: ratio(fg, bg) };
  }
  document.querySelectorAll('[data-kolor-box]').forEach(function (box) {
    var pick = box.querySelector('[data-kolor-pick]'), hex = box.querySelector('[data-kolor-hex]'), none = box.querySelector('[data-kolor-none]'), prev = box.querySelector('[data-kolor-prev]');
    var def = box.getAttribute('data-kolor-def') || '';
    function paint() {
      var useDef = none && none.checked, c = useDef ? (def || '') : pick.value.toLowerCase();
      pick.disabled = false; hex.disabled = false;
      if (!c) { prev.style.cssText = ''; prev.classList.add('klr-off'); prev.querySelector('small').textContent = 'Bez wyróżnienia – wydarzenie ma zwykły wygląd.'; return; }
      var p = pal(c); prev.classList.remove('klr-off');
      prev.style.cssText = 'background:' + p.bg + ';color:' + p.fg + ';border-color:' + p.line;
      var sm = prev.querySelector('small'); sm.style.color = p.meta;
      sm.textContent = 'Data, godzina i miejsce · tekst ' + (p.fg === '#ffffff' ? 'biały' : 'ciemny') + ' (kontrast ' + p.ratio.toFixed(1).replace('.', ',') + ':1' + (ktImg() ? ', liczony z koloru – przy grafice zależy też od niej' : '') + ')';
      ktPaint();
    }
    // t529u: grafika tła pod kolorem – podgląd na żywo (warstwa z kryciem z suwaka)
    var kt = box.querySelector('[data-kt]'), ktOp = kt && kt.querySelector('[data-kt-op]'), ktOut = kt && kt.querySelector('[data-kt-op-out]'), ktDel = kt && kt.querySelector('[data-kt-del]');
    function ktImg() { if (!kt || (ktDel && ktDel.checked)) return ''; var im = kt.querySelector('[data-img-preview] img'); return im ? im.src : ''; }
    function ktPaint() {
      if (!kt) return;
      var src = ktImg(), op = ktOp ? (+ktOp.value || 0) / 100 : .35;
      if (ktOut) ktOut.textContent = Math.round(op * 100) + '%';
      prev.classList.toggle('klr-img', !!src && !prev.classList.contains('klr-off'));
      prev.style.setProperty('--ki', src ? 'url("' + src.replace(/"/g, '%22') + '")' : 'none');
      prev.style.setProperty('--kio', String(op));
    }
    if (kt) {
      if (ktOp) ktOp.addEventListener('input', function () { paint(); if (typeof markDirty === 'function') markDirty(); });
      if (ktDel) ktDel.addEventListener('change', paint);
      var pvEl = kt.querySelector('[data-img-preview]');
      if (pvEl && window.MutationObserver) new MutationObserver(function () { paint(); }).observe(pvEl, { childList: true, subtree: true, attributes: true, attributeFilter: ['src'] });
    }
    function set(v) { v = (v || '').toLowerCase(); if (!/^#[0-9a-f]{6}$/.test(v)) return false; pick.value = v; hex.value = v; if (none) none.checked = false; paint(); if (typeof markDirty === 'function') markDirty(); return true; }
    pick.addEventListener('input', function () { set(pick.value); });
    hex.addEventListener('input', function () { var v = hex.value.trim(); if (v && v[0] !== '#') v = '#' + v; if (/^#[0-9a-fA-F]{6}$/.test(v)) set(v); });
    hex.addEventListener('blur', function () { hex.value = pick.value; });
    box.querySelectorAll('[data-kolor-sw]').forEach(function (b) { b.addEventListener('click', function () { set(b.getAttribute('data-kolor-sw')); }); });
    if (none) none.addEventListener('change', function () { if (none.checked && def) { pick.value = def; hex.value = def; } paint(); });
    paint();
  });
})();

/* ---- „Tło wyróżnienia” w edycji aktualności: pola zależne od trybu, suwak rozmycia, kolor grafiki, podgląd nowej grafiki tła ---- */
(function () {
  var box = document.querySelector('[data-wyr]');
  if (box) {
    var form = box.closest('form');
    var blurIn = box.querySelector('[data-wyr-blur-in]');
    var blurOut = box.querySelector('[data-wyr-blur-out]');
    var blurTouched = false;
    function tryb() { var c = box.querySelector('input[name="wyroznienie_tlo"]:checked'); return c ? c.value : 'kolor'; }
    function upd() {
      var t = tryb();
      var k = box.querySelector('[data-wyr-kolor]'); if (k) k.hidden = t !== 'kolor';
      var g = box.querySelector('[data-wyr-grafika]'); if (g) g.hidden = t !== 'grafika';
      var b = box.querySelector('[data-wyr-blur]'); if (b) b.hidden = t === 'kolor' || t === 'brak';
      ostrz();
    }
    /* t508u: znacznik „kolor wybrany świadomie” */
    var wybEl = box.querySelector('[data-wyr-wybrany]');
    function wybrany() { return !!wybEl && wybEl.value === '1'; }
    function oznacz() { if (wybEl) wybEl.value = tryb() === 'kolor' ? '1' : '0'; }
    /* t501u: ostrzeżenie przy tle innym niż domyślne (na żywo i przy zapisanym stanie) */
    function ostrz() {
      var o = box.querySelector('[data-wyr-ostrz]'); if (!o) return;
      var t = tryb(), au = box.querySelector('[data-wyr-auto]'), hx = box.querySelector('input[name="wyroznienie_kolor_hex"]');
      var autoK = au ? au.getAttribute('data-wyr-auto').toLowerCase() : '', k = hx ? hx.value.trim().toLowerCase() : autoK;
      var txt = '';
      if (t === 'brak') txt = '';
      else if (t === 'rozmyte') txt = 'Rozmyta grafika wpisu zastąpi domyślne tło pasa (kolor grafiki).';
      else if (t === 'grafika') txt = 'Własna grafika zastąpi domyślne tło pasa (kolor grafiki).';
      else if (k && autoK && (k !== autoK || wybrany())) txt = k === autoK ? 'Kolor ' + k + ' (kolor grafiki) dostanie cały pas jako tło.' : 'Kolor ' + k + ' zastąpi domyślny kolor grafiki (' + autoK + ').';
      if (txt) txt += ' To tło dostanie cały pas Aktualności na stronie głównej (z listą wydarzeń), jeśli ten wpis jest pierwszym wyróżnionym z własnym tłem. Może gryźć się z grafikami kart. Sprawdź podgląd „Strona główna (na żywo)” przed zapisem.';
      o.hidden = !txt; var s = o.querySelector('[data-wyr-ostrz-txt]'); if (s) s.textContent = txt;
    }
    box.addEventListener('input', ostrz);
    box.addEventListener('change', ostrz);
    /* t505u: konflikt teł – wyróżnione są w jednym pasie, widać tylko jedno tło */
    var inneEl = box.querySelector('[data-wyr-inne]'), konf = box.querySelector('[data-wyr-konflikt]'), kop = box.querySelector('[data-wyr-kopiuj]');
    var inne = { lista: [] }; try { inne = JSON.parse(inneEl ? inneEl.textContent : '{}') || inne; } catch (e) {}
    function mojSig() {
      var t = tryb(), usun = box.querySelector('input[name="usun_tlo_grafika"]'), nowa = box.querySelector('input[name="tlo_grafika"]');
      var au = box.querySelector('[data-wyr-auto]'), hx = box.querySelector('input[name="wyroznienie_kolor_hex"]');
      var autoK = au ? au.getAttribute('data-wyr-auto').toLowerCase() : '', k = hx ? hx.value.trim().toLowerCase() : '';
      if (kop && kop.value) return 'kopia:' + kop.value;
      if (t === 'brak') return '';
      if (t === 'grafika' && !(usun && usun.checked)) { if (nowa && nowa.files && nowa.files[0]) return 'g:nowa'; var me = (inne.lista || []).filter(function (x) { return x.id === inne.slug; })[0]; return me && me.tryb === 'grafika' ? me.sig : 'g:?'; }
      if (t === 'rozmyte') { var m2 = (inne.lista || []).filter(function (x) { return x.id === inne.slug; })[0]; return m2 && m2.tryb === 'rozmyte' ? m2.sig : 'r:' + inne.slug; }
      return (k && (k !== autoK || wybrany())) ? 'k:' + k : '';
    }
    function konflikt() {
      if (!konf) return;
      var sw = document.querySelector('input[name="wyroznij"]');
      var moj = mojSig(), inni = (inne.lista || []).filter(function (x) { return x.id !== inne.slug && x.wlasne; });
      var roznica = (sw && !sw.checked) || !moj ? [] : inni.filter(function (x) { if (moj.indexOf('kopia:') === 0) return moj.slice(6) !== x.id && true; return x.sig !== moj; });
      if (kop && kop.value) roznica = roznica.filter(function (x) { var src = inni.filter(function (y) { return y.id === kop.value; })[0]; return !src || x.sig !== src.sig; });
      if (!roznica.length) { konf.hidden = true; konf.innerHTML = ''; return; }
      var x = roznica[0], lista = inne.lista || [], ix = -1, jx = inne.ja;
      lista.forEach(function (y, n) { if (y.id === x.id) ix = n; });
      if (jx === null || jx === undefined) jx = lista.length;
      var wyzej = ix < jx ? x.tytul : 'ten wpis';
      var esc = function (s) { return String(s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); };
      konf.innerHTML = '<b>⚠ Uwaga: wyróżniony jest też wpis „' + esc(x.tytul) + '” z innym tłem.</b> Na stronie głównej oba są w jednym pasie, więc widać tylko jedno tło: wpisu wyżej w kolejności (' + (ix < jx ? '„' + esc(x.tytul) + '”' : 'tego wpisu') + '). <b>Wygrywa: ' + esc(wyzej === 'ten wpis' ? 'tło tego wpisu' : 'tło wpisu „' + x.tytul + '”') + '.</b> Ujednolić tło? '
        + '<button type="button" class="btn small" data-wyr-uzyj="' + esc(x.id) + '">Użyj tego samego tła co „' + esc(x.tytul) + '”</button>';
      konf.hidden = false;
    }
    if (konf) konf.addEventListener('click', function (e) {
      var b = e.target.closest('[data-wyr-uzyj]'); if (!b) return;
      var x = (inne.lista || []).filter(function (y) { return y.id === b.getAttribute('data-wyr-uzyj'); })[0]; if (!x) return;
      if (x.tryb === 'kolor') {
        if (kop) kop.value = '';
        var r = box.querySelector('input[name="wyroznienie_tlo"][value="kolor"]'); if (r) r.checked = true;
        if (pick && hex) { pick.value = x.kolor; hex.value = x.kolor; } oznacz();
      } else {
        if (kop) kop.value = x.id;
        var r2 = box.querySelector('input[name="wyroznienie_tlo"][value="grafika"]'); if (r2) r2.checked = true;
      }
      var info = document.createElement('p'); info.className = 'hint'; info.textContent = 'Ustawiono tło jak we wpisie „' + x.tytul + '”. Zapisz zmiany, żeby je zachować.';
      konf.hidden = true; konf.after(info);
      upd(); box.dispatchEvent(new Event('change', { bubbles: true }));
    });
    box.addEventListener('change', konflikt); box.addEventListener('input', konflikt);
    var swW = document.querySelector('input[name="wyroznij"]'); if (swW) swW.addEventListener('change', konflikt);
    setTimeout(konflikt, 0);
    /* t514u: ponowne kliknięcie już zaznaczonego „Wybrany kolor” (bez zdarzenia change) też oznacza kolor jako wybrany ręcznie */
    box.addEventListener('click', function (e) {
      var r = e.target;
      if (r && r.matches && r.matches('[data-wyr-tryb]') && r.checked && r.value === 'kolor' && !wybrany()) {
        oznacz(); r.dispatchEvent(new Event('change', { bubbles: true }));
      }
    });
    var hexW = box.querySelector('input[name="wyroznienie_kolor_hex"]');
    if (hexW) hexW.addEventListener('input', function () { oznacz(); });
    box.addEventListener('change', function (e) {
      if (e.target.matches('[data-wyr-tryb]')) {
        oznacz();
        if (!blurTouched && blurIn && !blurIn.dataset.zapisane) { blurIn.value = tryb() === 'rozmyte' ? 24 : 0; }
        upd();
      }
    });
    if (blurIn) {
      if (blurIn.value !== '' ) blurIn.dataset.zapisane = '1';
      blurIn.addEventListener('input', function () { blurTouched = true; if (blurOut) blurOut.textContent = blurIn.value; blurIn.dispatchEvent(new Event('change', { bubbles: true })); });
    }
    var pick = box.querySelector('#k-wyroznienie_kolor');
    var hex = box.querySelector('input[name="wyroznienie_kolor_hex"]');
    if (pick && hex) {
      pick.addEventListener('input', function () { oznacz(); hex.value = pick.value; hex.dispatchEvent(new Event('change', { bubbles: true })); });
      hex.addEventListener('input', function () { oznacz(); if (/^#[0-9a-fA-F]{6}$/.test(hex.value.trim())) pick.value = hex.value.trim(); });
    }
    var auto = box.querySelector('[data-wyr-auto]');
    if (auto && pick && hex) auto.addEventListener('click', function () {
      oznacz(); pick.value = auto.getAttribute('data-wyr-auto'); hex.value = pick.value;
      hex.dispatchEvent(new Event('change', { bubbles: true }));
    });
    upd();
  }
  /* t502u: „Kolejność wśród wyróżnionych” tylko przy włączonym „Wyróżnij” */
  var sw = document.querySelector('input[name="wyroznij"]'), kol = document.querySelector('[data-wyr-kol]');
  if (sw && kol) { var f = function () { kol.hidden = !sw.checked; }; sw.addEventListener('change', f); f(); }
})();

/* t536u: przy „Stałej inicjatywie” przełącznik „Pokaż datę na karcie” jest ukryty (data nigdzie się nie pokazuje) */
(function () {
  var rs = document.querySelectorAll('input[name="rodzaj"]'), pd = document.querySelector('[data-pd-akt]'), note = document.querySelector('[data-pd-dzial]');
  if (!rs.length || !pd) return;
  var f = function () { var c = document.querySelector('input[name="rodzaj"]:checked'), dz = !!c && c.value === 'dzialanie'; pd.hidden = dz; if (note) note.hidden = !dz; };
  rs.forEach(function (r) { r.addEventListener('change', f); }); f();
})();

/* t320: × przy odwołanych terminach i zawieszeniach – usuwa wpis z listy; zapis razem z formularzem */
document.addEventListener('click', function (e) {
  var b = e.target.closest && e.target.closest('[data-wyj-usun]');
  if (!b) return;
  e.preventDefault();
  var li = b.closest('li');
  if (!li) return;
  li.querySelectorAll('input[type=hidden]').forEach(function (i) { i.disabled = true; });
  li.classList.add('is-off');
  b.remove();
  var n = document.createElement('small');
  n.textContent = 'przywrócone po zapisaniu';
  li.appendChild(n);
});

/* t322: podgląd strony tytułowej – niewgrane jeszcze zdjęcia tła i suwaki położenia */
(function () {
  var box = document.querySelector('[data-podglad][data-pv-typ="portal"]');
  if (!box) return;
  var form = box.querySelector('form.form');
  var frame = box.querySelector('.ed-prev-frame');
  var urls = {};
  function apply() {
    var doc = frame && frame.contentDocument;
    if (!doc) return;
    ['mokotow', 'ursynow'].forEach(function (k) {
      var ph = doc.querySelector('[data-portal-loc="' + k + '"] .loc-photo');
      if (!ph) return;
      var inp = form.querySelector('input[data-portal-foto="' + k + '"]');
      if (inp && inp.files && inp.files[0]) {
        if (urls[k]) try { URL.revokeObjectURL(urls[k].u); } catch (e) {}
        if (!urls[k] || urls[k].f !== inp.files[0]) urls[k] = { f: inp.files[0], u: URL.createObjectURL(inp.files[0]) };
        ph.style.backgroundImage = 'url(' + urls[k].u + ')';
      }
      var x = form.querySelector('[name="' + k + '_poz_x"]'), y = form.querySelector('[name="' + k + '_poz_y"]');
      var d = form.querySelector('[name="' + k + '_poz_domyslne"]');
      if (x && y && !(d && d.checked) && (x.dataset.zmienione || y.dataset.zmienione)) ph.style.backgroundPosition = x.value + '% ' + y.value + '%';
    });
  }
  form.addEventListener('input', function (e) {
    if (e.target.type === 'range') {
      e.target.dataset.zmienione = '1';
      var o = form.querySelector('[data-poz-out="' + e.target.name + '"]');
      if (o) o.textContent = e.target.value;
    }
    setTimeout(apply, 700);
  });
  form.addEventListener('change', function () { setTimeout(apply, 700); });
  if (frame) frame.addEventListener('load', function () { setTimeout(apply, 50); });
})();


/* t353u: kliknięcie w sekcję na podglądzie przenosi edytor do tej sekcji / strony / fragmentu treści */
(function () {
  function openAndFocusCard(cardId) {
    var card = document.getElementById('karta-' + cardId) || document.querySelector('[data-fcard="' + cardId + '"]');
    if (!card) return null;
    var box = document.querySelector('[data-podglad]');
    if (box && box.classList.contains('tab-prev')) {
      var tabBtn = box.querySelector('[data-pv-tab="form"]');
      if (tabBtn) tabBtn.click();
    }
    var toggle = card.querySelector('[data-fcard-toggle]');
    if (toggle && toggle.getAttribute('aria-expanded') === 'false') toggle.click();
    card.classList.remove('fcard-flash');
    void card.offsetWidth;
    card.classList.add('fcard-flash');
    card.scrollIntoView({ behavior: 'smooth', block: 'start' });
    return card;
  }

  function jumpToEditorText(tag, text) {
    var card = openAndFocusCard('tresc');
    var norm = function (s) { return (s || '').replace(/\s+/g, ' ').trim().toLowerCase(); };
    var needle = norm(text);
    if (!needle) return;
    var ed = window.tinymce && (window.tinymce.get('tresc') || (window.tinymce.editors && window.tinymce.editors[0]));
    if (ed && ed.getBody) {
      var body = ed.getBody();
      var q = tag && /^(h[1-6]|p|li|blockquote|div)$/.test(tag) ? tag + ',h2,h3,h4,p,li,blockquote,div' : 'h2,h3,h4,p,li,blockquote,div';
      var els = body.querySelectorAll(q);
      var hit = null;
      for (var i = 0; i < els.length; i++) {
        var t = norm(els[i].textContent);
        if (t && (t === needle || t.indexOf(needle.slice(0, 36)) !== -1 || needle.indexOf(t.slice(0, 36)) !== -1)) { hit = els[i]; break; }
      }
      if (hit) {
        try {
          ed.focus();
          ed.selection.select(hit, true);
          ed.selection.collapse(true);
          hit.scrollIntoView({ behavior: 'smooth', block: 'center' });
          var prevOut = hit.style.outline;
          hit.style.outline = '3px solid #7a9bb5';
          setTimeout(function () { hit.style.outline = prevOut; }, 1600);
        } catch (e) {}
        return;
      }
    }
    var ta = document.getElementById('tresc');
    if (ta && ta.value) {
      var idx = ta.value.toLowerCase().indexOf(needle.slice(0, 28));
      if (idx !== -1) { ta.focus(); ta.setSelectionRange(idx, idx + Math.min(needle.length, 40)); }
    } else if (card) {
      var inp = card.querySelector('input:not([type=hidden]),textarea,select');
      if (inp) inp.focus();
    }
  }

  window.addEventListener('message', function (e) {
    var pvFr = document.querySelector('.ed-prev-frame');
    if (e.origin !== window.location.origin && !(pvFr && e.source === pvFr.contentWindow)) return;
    var d = e.data;
    if (!d || typeof d !== 'object') return;
    if (d.type === 'sch-pv-nav' && typeof d.url === 'string' && (d.url.indexOf('/') === 0 || d.url.indexOf(window.location.origin + '/') === 0)) {
      window.location.href = d.url;
    } else if (d.type === 'sch-pv-card' && typeof d.card === 'string') {
      var c = openAndFocusCard(d.card);
      if (c) {
        var inp = c.querySelector('input:not([type=hidden]),textarea,select');
        if (inp) try { inp.focus({ preventScroll: true }); } catch (err) {}
      }
    } else if (d.type === 'sch-pv-text') {
      jumpToEditorText(d.tag || '', d.text || '');
    }
  });

  if (window.location.hash && window.location.hash.indexOf('#karta-') === 0) {
    var id = window.location.hash.slice(7);
    window.addEventListener('load', function () { setTimeout(function () { openAndFocusCard(id); }, 150); });
  }
})();

/* t371u: pobieranie opisu pojedynczego kazania z YouTube / Spotify w formularzu nauczania */
(function () {
  var btn = document.querySelector('[data-fetch-opis]');
  if (!btn) return;
  btn.addEventListener('click', function () {
    var form = btn.closest('form');
    var st = form ? form.querySelector('[data-fetch-status]') : null;
    var url = btn.getAttribute('data-fetch-opis');
    var fd = new FormData();
    var csrf = form ? form.querySelector('input[name="_t"]') : null;
    if (csrf) fd.append('_t', csrf.value);
    var link = document.getElementById('link'); if (link) fd.append('link', link.value);
    var tytul = document.getElementById('tytul'); if (tytul) fd.append('tytul', tytul.value);
    var seria = document.getElementById('seria'); if (seria) fd.append('seria', seria.value);
    btn.disabled = true;
    if (st) st.textContent = 'Pobieranie opisu z YouTube / Spotify…';
    fetch(url, { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return window.schPanelJson(r).then(function (x) { return x.j; }); })
      .then(function (j) {
        btn.disabled = false;
        if (!j || !j.ok) { if (st) st.textContent = (j && j.blad) || 'Nie udało się pobrać opisu.'; return; }
        if (j.opis) {
          var ta = document.getElementById('opis');
          if (ta) { ta.value = j.opis; ta.dispatchEvent(new Event('input', { bubbles: true })); }
          if (st) st.textContent = 'Pobrano opis z ' + (j.zrodlo === 'spotify' ? 'Spotify' : 'YouTube') + '.';
        } else {
          if (st) st.textContent = 'Nie znaleziono opisu na YouTube ani Spotify (albo na YT jest tylko tytuł z „Zaprasza…”).';
        }
      })
      .catch(function (err) { btn.disabled = false; if (st) st.textContent = (err && err.schPanel && err.message) || 'Błąd połączenia przy pobieraniu opisu.'; });
  });
})();


/* audyt 12/2026: edytowana karta/pole podświetla odpowiedni element na podglądzie (strona lokalizacji) */
(function () {
  var box = document.querySelector('[data-podglad][data-pv-typ="glowna"], [data-podglad][data-pv-typ="portal"]'); // t426u: także strona tytułowa
  if (!box) return;
  var frame = box.querySelector('.ed-prev-frame');
  var last = null;
  function send(card, field, instant) {
    last = { type: 'sch-pv-focus', card: card, field: field || '', instant: !!instant };
    try { if (frame && frame.contentWindow) frame.contentWindow.postMessage(last, '*'); } catch (e) {}
  }
  box.addEventListener('focusin', function (e) {
    var c = e.target.closest('[data-pv-card]');
    if (!c) return;
    send(c.getAttribute('data-pv-card'), e.target.name || '');
  });
  box.addEventListener('click', function (e) {
    var t = e.target.closest('[data-fcard-toggle]');
    if (!t) return;
    var c = t.closest('[data-pv-card]');
    if (c) send(c.getAttribute('data-pv-card'), '');
  });
  // t429u: „Pokaż w podglądzie jak w trakcie transmisji” – stan trzymany w panelu i wysyłany po każdym odświeżeniu podglądu
  var pvLive = false;
  function sendLive() { try { if (frame && frame.contentWindow) frame.contentWindow.postMessage({ type: 'sch-pv-live', on: pvLive }, '*'); } catch (e) {} }
  box.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pv-live]'); if (!b) return;
    e.preventDefault(); pvLive = !pvLive; b.setAttribute('aria-pressed', pvLive ? 'true' : 'false');
    b.textContent = pvLive ? 'Wróć do zwykłego podglądu' : 'Pokaż w podglądzie jak w trakcie transmisji';
    sendLive(); send('haslo', 'hero_ogladaj_puls');
  });
  if (frame) frame.addEventListener('load', function () { if (pvLive) setTimeout(sendLive, 60); });
  if (frame) frame.addEventListener('load', function () {
    if (!last) return;
    var l = last; setTimeout(function () { send(l.card, l.field, true); }, 120);
  });
})();


/* audyt 12/2026: „Podgląd” zestawu napisów – pokazuje wybrany zestaw w podglądzie bez zapisu */
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-zs-podglad]');
  if (!b) return;
  var f = b.closest('form'); var h = f && f.querySelector('[data-pv-zestaw]');
  if (!h) return;
  h.value = b.getAttribute('data-zs-podglad');
  document.querySelectorAll('[data-zs-podglad]').forEach(function (x) { x.classList.toggle('is-on', x === b); });
  h.dispatchEvent(new Event('input', { bubbles: true }));
  h.dispatchEvent(new Event('change', { bubbles: true }));
});

/* audyt 12/2026: zdjęcia z telefonu – zmniejszanie w przeglądarce przed wysłaniem (orientacja EXIF, max 2560 px),
   stan i błędy przy samym polu wyboru pliku; ogólny komunikat o zdjęciu przenoszony do pola. Wszystkie pola uploadu obrazów. */
(function () {
  var sc = document.querySelector('script[data-upload-max]');
  var LIMIT = parseInt(sc && sc.getAttribute('data-upload-max'), 10) || 2 * 1048576;
  var MAXPX = 2560;
  function mb(n) { return (n / 1048576).toFixed(1).replace('.', ',') + ' MB'; }
  function stan(inp) {
    var anchor = inp.closest('.img-pick') || inp;
    var s = anchor.parentNode && anchor.parentNode.querySelector(':scope > .up-stan');
    if (!s) { s = document.createElement('p'); s.className = 'up-stan'; s.setAttribute('aria-live', 'polite'); anchor.insertAdjacentElement('afterend', s); }
    return s;
  }
  function pokaz(inp, txt, typ) { var s = stan(inp); s.textContent = txt; s.className = 'up-stan ' + (typ || ''); }
  function totalSize(form) {
    var t = 0; form.querySelectorAll('input[type=file]').forEach(function (i) { for (var k = 0; k < i.files.length; k++) t += i.files[k].size; }); return t;
  }
  function jestHeic(f) { return /\.(heic|heif)$/i.test(f.name) || /hei[cf]/i.test(f.type); }
  function zmniejsz(file) {
    if (!window.createImageBitmap) return Promise.reject(new Error('brak'));
    return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) {
      var s = Math.min(1, MAXPX / Math.max(bmp.width, bmp.height));
      var w = Math.round(bmp.width * s), h = Math.round(bmp.height * s);
      var c = document.createElement('canvas'); c.width = w; c.height = h; // eslint-disable-line
      c.getContext('2d').drawImage(bmp, 0, 0, w, h);
      if (bmp.close) bmp.close();
      var png = /png$/i.test(file.type);
      var q = 0.85;
      function enc() {
        return new Promise(function (res) { c.toBlob(res, png ? 'image/png' : 'image/jpeg', png ? undefined : q); }).then(function (b) {
          if (b && !png && b.size > LIMIT * 0.9 && q > 0.55) { q -= 0.1; return enc(); }
          if (b && b.size > LIMIT * 0.9 && c.width > 800) {
            var c2 = document.createElement('canvas'); c2.width = Math.round(c.width * 0.75); c2.height = Math.round(c.height * 0.75);
            c2.getContext('2d').drawImage(c, 0, 0, c2.width, c2.height); c = c2; q = 0.8; return enc();
          }
          return b;
        });
      }
      return enc().then(function (b) {
        if (!b) throw new Error('enc');
        var nm = file.name.replace(/\.(heic|heif|jpe?g|webp|png)$/i, '') + (png ? '.png' : '.jpg');
        return new File([b], nm, { type: b.type, lastModified: Date.now() });
      });
    });
  }
  var pending = new WeakMap();
  // SZC-52: ta sama obróbka dla wgrywania AJAX w oknie galerii (wcześniej pomijane, więc szły oryginały z telefonu).
  window.schPanelZmniejszPliki = function (files) {
    return Promise.all(files.map(function (f) {
      if (!/^image\//.test(f.type) && !jestHeic(f)) return Promise.resolve(f);
      if (/gif$/i.test(f.type) || (f.size < 600 * 1024 && !jestHeic(f))) return Promise.resolve(f);
      return zmniejsz(f).then(function (n) { return n.size < f.size || jestHeic(f) ? n : f; }, function () { return f; });
    }));
  };
  document.addEventListener('change', function (e) {
    var inp = e.target;
    if (!inp.matches || !inp.matches('input[type=file]') || !inp.files || !inp.files.length) return;
    if (inp.hasAttribute('data-gal-file') || inp.hasAttribute('data-tgal-file')) return;
    if (inp.accept && !/image/.test(inp.accept)) return;
    var files = Array.prototype.slice.call(inp.files);
    if (files.some(function (f) { return f._schZm; })) return;
    pokaz(inp, files.length > 1 ? 'Zmniejszam zdjęcia (' + files.length + ')…' : 'Zmniejszam zdjęcie…', 'praca');
    var p = Promise.all(files.map(function (f) {
      if (!/^image\//.test(f.type) && !jestHeic(f)) return Promise.resolve(f);
      if (/gif$/i.test(f.type) || (f.size < 600 * 1024 && !jestHeic(f))) return Promise.resolve(f);
      return zmniejsz(f).then(function (n) { n._schZm = true; return n.size < f.size || jestHeic(f) ? n : f; }, function () {
        if (jestHeic(f)) throw new Error('heic');
        return f;
      });
    })).then(function (out) {
      try { var dt = new DataTransfer(); out.forEach(function (f) { dt.items.add(f); }); inp.files = dt.files; } catch (err) {}
      var suma = out.reduce(function (a, f) { return a + f.size; }, 0);
      var form = inp.form;
      if (form && totalSize(form) > LIMIT) pokaz(inp, 'Za duże nawet po zmniejszeniu (' + mb(suma) + ', limit serwera ok. ' + mb(LIMIT) + '). Wybierz mniej zdjęć naraz.', 'blad');
      else pokaz(inp, 'Gotowe: ' + (out.length > 1 ? out.length + ' zdjęć, ' : '') + mb(suma) + '. Zapisz zmiany, żeby wgrać.', 'ok');
    }).catch(function (err) {
      pokaz(inp, err && err.message === 'heic' ? 'Ta przeglądarka nie otworzy zdjęcia HEIC z iPhone\'a. Wybierz je w Safari albo ustaw w iPhonie: Ustawienia → Aparat → Formaty → „Najbardziej zgodne”.' : 'Nie udało się przygotować zdjęcia. Spróbuj wybrać je jeszcze raz.', 'blad');
      try { inp.value = ''; } catch (e2) {}
    });
    pending.set(inp, p);
  }, true);
  // przycisk wysyłający z name (np. _wroc) – gdy nie da się go przekazać do requestSubmit, dopisz jego name/value jako ukryte pole
  function dopiszPrzycisk(form, sub) {
    if (!sub || !sub.name) return;
    var jest = Array.prototype.some.call(form.querySelectorAll('input[type=hidden]'), function (h) { return h.name === sub.name; });
    if (jest) return;
    var hv = document.createElement('input'); hv.type = 'hidden'; hv.name = sub.name; hv.value = sub.value;
    form.appendChild(hv);
  }
  // nie wysyłaj formularza, póki zdjęcia się zmniejszają; blokuj, jeśli przekracza limit
  document.addEventListener('submit', function (e) {
    var form = e.target, wait = [];
    form.querySelectorAll('input[type=file]').forEach(function (i) { var p = pending.get(i); if (p) wait.push(p); });
    var big = totalSize(form) > LIMIT;
    // SZC-54: plik jeszcze nie zmniejszony (klik „Zapisz” zaraz po wybraniu) – nie odrzucaj od razu, poczekaj na zmniejszenie i sprawdź limit ponownie.
    if (big && !wait.length) {
      e.preventDefault(); e.stopImmediatePropagation();
      var inp = Array.prototype.find.call(form.querySelectorAll('input[type=file]'), function (i) { return i.files && i.files.length; });
      if (inp) { pokaz(inp, 'Razem ' + mb(totalSize(form)) + ' – to więcej niż limit serwera (ok. ' + mb(LIMIT) + '). Wybierz mniej zdjęć naraz.', 'blad'); inp.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
      return;
    }
    // SZC-54: póki czekamy na zmniejszenie (albo na ponowne wysłanie), kolejne kliknięcia „Zapisz” pomijamy – bez podwójnego zapisu.
    if (form._schCzeka) { e.preventDefault(); e.stopImmediatePropagation(); return; }
    if (wait.length) {
      e.preventDefault(); e.stopImmediatePropagation(); form._schCzeka = true;
      var sub = e.submitter;
      Promise.all(wait).catch(function () {}).then(function () {
        form.querySelectorAll('input[type=file]').forEach(function (i) { pending.delete(i); });
        /* Ponowne wysłanie dopiero w następnym zadaniu (setTimeout), nie w mikrozadaniu: gdy zdjęcie jest już
           przygotowane, Promise.all kończy się od razu, a przeglądarka (Chrome) po cichu pomija requestSubmit()
           wywołane tuż po anulowanym zdarzeniu submit – formularz nigdy nie był wysyłany.
           Przycisk przekazujemy dalej, żeby zachować jego name/value (np. „Zapisz i wróć” = _wroc). */
        setTimeout(function () {
          form._schCzeka = false;
          if (!form.isConnected) return;
          if (totalSize(form) > LIMIT) {
            var bi = Array.prototype.find.call(form.querySelectorAll('input[type=file]'), function (i) { return i.files && i.files.length; });
            if (bi) { pokaz(bi, 'Razem ' + mb(totalSize(form)) + ' – to więcej niż limit serwera (ok. ' + mb(LIMIT) + '). Wybierz mniej zdjęć naraz.', 'blad'); bi.scrollIntoView({ block: 'center', behavior: 'smooth' }); }
            return;
          }
          if (!form.requestSubmit) { dopiszPrzycisk(form, sub); form.submit(); return; }
          var uzyc = sub && sub.isConnected && !sub.disabled && sub.form === form;
          if (uzyc) {
            try { form.requestSubmit(sub); return; } catch (err) { uzyc = false; }
          }
          dopiszPrzycisk(form, sub);
          try { form.requestSubmit(); } catch (err2) { form.submit(); }
        }, 0);
      });
    }
  }, true);
  // komunikat serwera o zdjęciu: pokaż go przy polu pliku w odpowiedniej karcie
  document.addEventListener('DOMContentLoaded', function () {
    var box = document.querySelector('.msg.err, .flash.err, [role=alert]');
    if (!box || !/zdj|plik|HEIC|grafik/i.test(box.textContent)) return;
    var inp = document.querySelector('input[type=file][name="hero_tla[]"]') || document.querySelector('input[type=file]');
    if (!inp) return;
    var card = inp.closest('.fcard'); var t = card && card.querySelector('[data-fcard-toggle]');
    if (t && t.getAttribute('aria-expanded') === 'false') t.click();
    pokaz(inp, box.textContent.replace(/^\s*Nie zapisano\.?\s*Popraw, proszę:\s*/i, '').trim(), 'blad');
    var a = document.createElement('a'); a.href = '#'; a.textContent = ' Przejdź do pola zdjęcia ↓';
    a.addEventListener('click', function (ev) { ev.preventDefault(); inp.scrollIntoView({ block: 'center', behavior: 'smooth' }); });
    box.appendChild(a);
    setTimeout(function () { inp.scrollIntoView({ block: 'center' }); }, 300);
  });
})();

/* t423u: tekst linii hero – textarea z auto-wysokością; Enter/Shift+Enter = nowy wiersz w tej samej linii */
(function () {
  function fit(t) { t.style.height = 'auto'; t.style.height = (t.scrollHeight + 2) + 'px'; }
  document.addEventListener('input', function (e) { if (e.target.classList && e.target.classList.contains('zs-tekst')) fit(e.target); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Enter' && e.target.classList && e.target.classList.contains('zs-tekst')) e.stopPropagation(); }, true);
  function all() { document.querySelectorAll('textarea.zs-tekst').forEach(fit); }
  document.addEventListener('DOMContentLoaded', all); document.addEventListener('toggle', function (e) { if (e.target.tagName === 'DETAILS') all(); }, true);
})();

/* t431u: „Filtr zdjęcia” – gotowy filtr ustawia suwaki, suwaki pokazują wartość */
(function () {
  document.addEventListener('input', function (e) {
    var r = e.target; if (!r.matches || !r.matches('[data-filtr] input[type=range]')) return;
    var o = document.querySelector('output[data-out="' + r.id + '"]'); if (o) o.textContent = r.value + (r.getAttribute('data-u') || '');
  });
  document.addEventListener('change', function (e) {
    var s = e.target; if (!s.matches || !s.matches('[data-filtr] select[name=filtr_preset]')) return;
    var box = s.closest('[data-filtr]'), d = {}; try { d = JSON.parse(box.getAttribute('data-filtr'))[s.value] || {}; } catch (x) {}
    Object.keys(d).forEach(function (k) { var r = document.getElementById('filtr_' + k); if (!r) return; r.value = d[k]; r.dispatchEvent(new Event('input', { bubbles: true })); });
  });
})();

/* t463u: Kalendarz miesiąca w panelu – popover (desktop), dolny panel (telefon), akcje AJAX + Cofnij */
(function () {
  var wrap = document.querySelector('[data-pk-cal]');
  if (!wrap) return;
  var base = wrap.getAttribute('data-pk-base') || '/panel';
  var csrf = wrap.getAttribute('data-pk-csrf') || '';
  var pop = document.getElementById('pk-pop');
  var dim = document.getElementById('pk-dim');
  var sheet = document.getElementById('pk-sheet');
  var toast = document.getElementById('pk-toast');
  var activeBtn = null;
  var toastTimer = null;

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function isMobile() { return window.matchMedia('(max-width: 700px)').matches; }

  function closeAll() {
    if (pop) pop.hidden = true;
    if (dim) dim.hidden = true;
    if (sheet) sheet.hidden = true;
    if (activeBtn) { activeBtn.classList.remove('is-sel'); activeBtn = null; }
  }

  function showBox(html, anchor) {
    closeAll();
    if (anchor) { activeBtn = anchor; anchor.classList.add('is-sel'); }
    if (isMobile()) {
      sheet.innerHTML = '<button type="button" class="pk-x" data-pk-close aria-label="Zamknij">×</button>' + html;
      dim.hidden = false; sheet.hidden = false;
      return;
    }
    pop.innerHTML = '<button type="button" class="pk-x" data-pk-close aria-label="Zamknij">×</button>' + html;
    pop.hidden = false;
    var wr = wrap.getBoundingClientRect();
    var ar = anchor.getBoundingClientRect();
    var pw = pop.offsetWidth || 300;
    var left = ar.left - wr.left;
    if (left + pw > wr.width - 10) left = Math.max(8, wr.width - pw - 10);
    var ph = pop.offsetHeight || 220;
    var top = (ar.bottom + ph + 12 > window.innerHeight && ar.top - wr.top > ph + 12) ? (ar.top - wr.top - ph - 6) : (ar.bottom - wr.top + 6);
    pop.style.left = Math.max(8, Math.round(left)) + 'px';
    pop.style.top = Math.max(8, Math.round(top)) + 'px';
  }

  function showToast(msg, undo) {
    if (toastTimer) clearTimeout(toastTimer);
    toast.innerHTML = '<span>' + esc(msg) + '</span>' + (undo ? '<button type="button" data-pk-undo>Cofnij</button>' : '');
    toast.hidden = false;
    if (undo) {
      var ub = toast.querySelector('[data-pk-undo]');
      if (ub) ub.addEventListener('click', function () { runAction(undo, true); });
    }
    toastTimer = setTimeout(function () { toast.hidden = true; }, 9000);
  }

  function syncDom(slugs, date, status) {
    slugs.forEach(function (slug) {
      wrap.querySelectorAll('.pk-oc[data-pk-slug="' + CSS.escape(slug) + '"][data-pk-date="' + CSS.escape(date) + '"]').forEach(function (b) {
        b.setAttribute('data-pk-status', status);
        b.classList.toggle('off', status !== '');
        try {
          var ev = JSON.parse(b.getAttribute('data-pk-ev') || '{}');
          ev.status = status;
          b.setAttribute('data-pk-ev', JSON.stringify(ev));
        } catch (e) {}
      });
    });
    // przelicz licznik aktywnych cyklicznych dla tego dnia
    var dayBtns = wrap.querySelectorAll('.pk-grid .pk-day[data-pk-k="' + CSS.escape(date) + '"] .pk-oc');
    var n = 0;
    dayBtns.forEach(function (b) {
      try { var ev = JSON.parse(b.getAttribute('data-pk-ev') || '{}'); if (ev.repeat !== 'nie' && !ev.status) n++; } catch (e) {}
    });
    wrap.querySelectorAll('.pk-more[data-pk-day="' + CSS.escape(date) + '"]').forEach(function (m) { m.setAttribute('data-pk-cyk', String(n)); });
  }

  function runAction(payload, isUndo) {
    var fd = new FormData();
    fd.append('_t', csrf);
    Object.keys(payload).forEach(function (k) { fd.append(k, payload[k]); });
    fetch(base + '/kalendarz/akcja', { method: 'POST', body: fd, credentials: 'same-origin' })
      .then(function (r) { return window.schPanelJson(r).then(function (x) { return x.j; }); })
      .then(function (res) {
        if (!res || !res.ok) { showToast((res && res.err) || 'Nie udało się zapisać zmiany.', null); return; }
        closeAll();
        if (res.slugs && res.slugs.length) syncDom(res.slugs, res.data, res.status || '');
        showToast(res.msg || 'Zapisano.', isUndo ? null : res.undo);
      })
      .catch(function (err) { showToast((err && err.schPanel && err.message) || 'Błąd połączenia przy zapisie.', null); });
  }

  wrap.addEventListener('click', function (e) {
    if (e.target.closest('[data-pk-close]')) { closeAll(); return; }
    var oc = e.target.closest('.pk-oc');
    if (oc) {
      var ev = {};
      try { ev = JSON.parse(oc.getAttribute('data-pk-ev') || '{}'); } catch (err) {}
      var isCyk = ev.repeat && ev.repeat !== 'nie';
      var st = ev.status || '';
      var meta = [ev.datePl, ev.place, ev.scopeLbl].filter(Boolean).join(' · ');
      var html = '<h4>' + esc(ev.title) + ' · ' + esc(ev.start) + '–' + esc(ev.end) + '</h4>'
        + '<p>' + esc(meta) + (isCyk ? '<br>cykliczne: ' + esc(ev.rytm || 'powtarzane') : '<br>wydarzenie jednorazowe') + '</p>';
      if (isCyk) {
        if (st === '') {
          html += '<button type="button" class="pk-act pr" data-pk-op="odwolaj" data-slug="' + esc(ev.slug) + '" data-date="' + esc(ev.date) + '">✕ Odwołaj tylko ten termin</button>';
          html += '<button type="button" class="pk-act" disabled>↺ Przywróć (termin jest aktywny)</button>';
        } else if (st === 'pomin') {
          html += '<button type="button" class="pk-act pr" data-pk-op="przywroc" data-slug="' + esc(ev.slug) + '" data-date="' + esc(ev.date) + '">↺ Przywróć ten termin</button>';
        } else {
          html += '<p><b>Ten termin jest w okresie zawieszenia.</b> Zmień zakres zawieszenia w edycji wydarzenia.</p>';
        }
      }
      html += '<a class="pk-act" href="' + esc(base + '/edytuj/wydarzenie/' + encodeURIComponent(ev.slug)) + '">✎ Edytuj całe wydarzenie</a>';
      showBox(html, oc);
      return;
    }
    var more = e.target.closest('.pk-more');
    if (more) {
      var d = more.getAttribute('data-pk-day');
      var lbl = more.getAttribute('data-pk-day-lbl') || d;
      var cyk = parseInt(more.getAttribute('data-pk-cyk') || '0', 10);
      var html = '<h4>' + esc(lbl) + '</h4>'
        + '<a class="pk-act pr" href="' + esc(base + '/dodaj/wydarzenie?data=' + encodeURIComponent(d)) + '">+ Dodaj wydarzenie tego dnia</a>';
      if (cyk > 0) {
        html += '<button type="button" class="pk-act" data-pk-op="odwolaj_dzien" data-date="' + esc(d) + '" data-cyk="' + cyk + '">✕ Odwołaj wszystkie cykliczne tego dnia (' + cyk + ')</button>';
      } else {
        html += '<button type="button" class="pk-act" disabled>Brak aktywnych wydarzeń cyklicznych tego dnia</button>';
      }
      showBox(html, more);
      return;
    }
    var act = e.target.closest('[data-pk-op]');
    if (act) {
      var op = act.getAttribute('data-pk-op');
      var date = act.getAttribute('data-date');
      if (op === 'odwolaj_dzien') {
        var n = act.getAttribute('data-cyk') || '';
        if (!window.confirm('Odwołać wszystkie wydarzenia cykliczne tego dnia (' + n + ')? Możesz to od razu cofnąć.')) return;
        runAction({ op: op, data: date }, false);
      } else {
        runAction({ op: op, slug: act.getAttribute('data-slug'), data: date }, false);
      }
    }
  });

  if (dim) dim.addEventListener('click', closeAll);
  document.addEventListener('click', function (e) {
    if (!pop || pop.hidden) return;
    if (e.target.closest('#pk-pop') || e.target.closest('.pk-oc') || e.target.closest('.pk-more')) return;
    closeAll();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeAll(); });
})();

/* t485u: Wspólny komponent „Wgraj z dysku” + modal „Wybierz z galerii” dla wszystkich pól zdjęć w panelu */
(function () {
  var picks = document.querySelectorAll('[data-img-pick]');
  if (!picks.length) return;

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }
  function panelBase() {
    var m = document.querySelector('meta[name="panel-base"]');
    if (m && m.content) return m.content.replace(/\/$/, '');
    var p = location.pathname;
    var i = p.indexOf('/panel');
    return i >= 0 ? p.slice(0, i + 6) : '/panel';
  }
  function findPreview(box) {
    var fld = box.closest('.fld') || box.parentNode;
    return fld ? fld.querySelector('[data-img-preview]') : null;
  }
  function uncheckRemove(box) {
    var fld = box.closest('.fld') || box.parentNode;
    if (!fld) return;
    fld.querySelectorAll('input[type="checkbox"][name*="usun"]').forEach(function (c) { c.checked = false; });
  }
  function saveInitialPreview(box) {
    var pv = findPreview(box);
    if (pv && pv.dataset.origHtml === undefined) pv.dataset.origHtml = pv.innerHTML;
  }
  function restorePreview(box) {
    var pv = findPreview(box);
    if (pv && pv.dataset.origHtml !== undefined) pv.innerHTML = pv.dataset.origHtml;
  }
  function setSinglePreview(box, src, label, isGallery) {
    var pv = findPreview(box);
    if (!pv) return;
    saveInitialPreview(box);
    pv.innerHTML = '';
    var img = document.createElement('img');
    img.src = src;
    img.alt = isGallery ? 'Wybrane zdjęcie z galerii' : 'Podgląd wybranego zdjęcia';
    pv.appendChild(img);
    var p = document.createElement('p');
    p.className = 'hint';
    p.innerHTML = (isGallery ? 'Wybrane z galerii: <b>' + esc(label) + '</b>. ' : 'Nowe zdjęcie: <b>' + esc(label) + '</b>. ') + 'Zapisz formularz, aby zastosować.';
    pv.appendChild(p);
  }
  function notifyChange(el) {
    if (!el) return;
    el.dispatchEvent(new Event('change', { bubbles: true }));
    el.dispatchEvent(new Event('input', { bubbles: true }));
  }

  // Obsługa pojedynczych i wielokrotnych kontrolek [data-img-pick]
  picks.forEach(function (box) {
    saveInitialPreview(box);
    var fileInp = box.querySelector('input[type="file"]');
    var galHidden = box.querySelector('[data-gal-val]');
    var nameEl = box.querySelector('[data-file-name]');
    var clearBtn = box.querySelector('[data-gal-clear]');
    var multiBox = box.querySelector('[data-gal-multi-list]');
    var isMulti = box.getAttribute('data-gal-multiple') === '1';

    function updateStatus() {
      var hasFile = fileInp && fileInp.files && fileInp.files.length > 0;
      var hasGalSingle = galHidden && galHidden.value !== '';
      var hasGalMulti = multiBox && multiBox.querySelectorAll('input[type="hidden"]').length > 0;
      if (hasFile) {
        var n = fileInp.files.length;
        nameEl.textContent = n === 1 ? fileInp.files[0].name : 'Wybrano plików z dysku: ' + n;
        nameEl.classList.add('has-val');
        if (clearBtn) clearBtn.hidden = false;
      } else if (hasGalSingle) {
        nameEl.textContent = 'Z galerii: ' + (galHidden.dataset.galLabel || galHidden.value);
        nameEl.classList.add('has-val');
        if (clearBtn) clearBtn.hidden = false;
      } else if (hasGalMulti) {
        var cnt = multiBox.querySelectorAll('input[type="hidden"]').length;
        nameEl.textContent = 'Wybrano z galerii: ' + cnt;
        nameEl.classList.add('has-val');
        if (clearBtn) clearBtn.hidden = false;
      } else {
        nameEl.textContent = 'Nie wybrano pliku';
        nameEl.classList.remove('has-val');
        if (clearBtn) clearBtn.hidden = true;
      }
    }

    if (fileInp) {
      fileInp.addEventListener('change', function () {
        if (fileInp.files && fileInp.files.length) {
          if (galHidden) { galHidden.value = ''; delete galHidden.dataset.galLabel; }
          uncheckRemove(box);
          if (!isMulti && fileInp.files[0]) {
            var f = fileInp.files[0];
            if (/^image\/(jpeg|png|webp|gif)$/.test(f.type) && f.size <= 12 * 1048576) {
              var r = new FileReader();
              r.onload = function () { setSinglePreview(box, r.result, f.name, false); };
              r.readAsDataURL(f);
            }
          }
        }
        updateStatus();
      });
    }

    if (clearBtn) {
      clearBtn.addEventListener('click', function () {
        if (fileInp) fileInp.value = '';
        if (galHidden) { galHidden.value = ''; delete galHidden.dataset.galLabel; notifyChange(galHidden); }
        if (multiBox) { multiBox.innerHTML = ''; multiBox.hidden = true; }
        restorePreview(box);
        updateStatus();
      });
    }

    box._galApply = function (items) {
      if (!items || !items.length) return;
      uncheckRemove(box);
      if (isMulti && multiBox) {
        var name = box.getAttribute('data-gal-name') || 'galeria[]';
        items.forEach(function (it) {
          if (multiBox.querySelector('input[value="' + CSS.escape(it.id) + '"]')) return;
          var chip = document.createElement('span');
          chip.className = 'img-pick-chip';
          chip.innerHTML = '<input type="hidden" name="' + esc(name) + '" value="' + esc(it.id) + '">'
            + '<img src="' + esc(it.mini) + '" alt="">'
            + '<span>' + esc(it.nazwa) + '</span>'
            + '<button type="button" aria-label="Usuń z wyboru">×</button>';
          chip.querySelector('button').addEventListener('click', function () {
            chip.remove();
            if (!multiBox.children.length) multiBox.hidden = true;
            updateStatus();
          });
          multiBox.appendChild(chip);
        });
        multiBox.hidden = !multiBox.children.length;
        notifyChange(multiBox.querySelector('input[type="hidden"]'));
      } else if (galHidden) {
        var it = items[0];
        if (fileInp) fileInp.value = '';
        galHidden.value = it.id;
        galHidden.dataset.galLabel = it.nazwa;
        setSinglePreview(box, it.mini || it.pelny, it.nazwa, true);
        if (it.pelny && it.pelny !== it.mini) {
          var hi = new Image();
          hi.onload = function () {
            var pv = findPreview(box);
            var im = pv && pv.querySelector('img');
            if (im && galHidden.value === it.id) im.src = it.pelny;
          };
          hi.src = it.pelny;
        }
        notifyChange(galHidden);
      }
      updateStatus();
    };
  });

  // Jeden wspólny modal <dialog class="gal-dlg"> dla całej strony panelu
  var dlg = null;
  var activeBox = null;
  var allItems = [];
  var selectedIds = new Set();

  function ensureDialog() {
    if (dlg) return dlg;
    dlg = document.createElement('dialog');
    dlg.className = 'gal-dlg';
    dlg.setAttribute('aria-labelledby', 'gal-dlg-title');
    dlg.innerHTML = '<div class="gal-dlg-in">'
      + '<div class="gal-dlg-head"><h2 id="gal-dlg-title">Wybierz zdjęcie z galerii</h2><button type="button" class="gal-dlg-x" data-gal-close aria-label="Zamknij">×</button></div>'
      + '<div class="gal-dlg-tools">'
      + '  <div class="gal-up-row">'
      + '    <div class="tgal-tabs" role="group" aria-label="Podział galerii" data-gal-tabs></div>'
      + '    <button type="button" class="gal-up-btn" data-gal-up>＋ Wgraj nową grafikę z dysku</button>'
      + '    <input type="file" accept="image/jpeg,image/png,image/webp,image/gif" multiple hidden data-gal-file>'
      + '  </div>'
      + '  <p class="gal-up-msg" data-gal-up-msg hidden></p>'
      + '  <input type="search" class="gal-dlg-q" placeholder="Szukaj po nazwie lub tagu…" aria-label="Szukaj w galerii" data-gal-q>'
      + '  <div class="gal-dlg-tags" data-gal-tags hidden></div>'
      + '</div>'
      + '<div class="gal-dlg-body" data-gal-body><p class="hint">Wczytuję galerię…</p></div>'
      + '<div class="gal-dlg-foot">'
      + '  <span class="gal-dlg-selinfo" data-gal-selinfo>Kliknij miniaturę, aby wybrać.</span>'
      + '  <div class="gal-dlg-acts">'
      + '    <button type="button" class="btn small ghost" data-gal-close>Anuluj</button>'
      + '    <button type="button" class="btn small" data-gal-confirm disabled>Użyj tego zdjęcia</button>'
      + '  </div>'
      + '</div>'
      + '</div>';
    document.body.appendChild(dlg);

    dlg.querySelectorAll('[data-gal-close]').forEach(function (b) {
      b.addEventListener('click', function () { dlg.close(); });
    });
    dlg.addEventListener('click', function (e) {
      if (e.target === dlg) dlg.close();
    });
    dlg.querySelector('[data-gal-confirm]').addEventListener('click', function () {
      if (!activeBox || !selectedIds.size) return;
      var chosen = allItems.filter(function (x) { return selectedIds.has(x.id); });
      activeBox._galApply(chosen);
      dlg.close();
    });
    return dlg;
  }

  function openGalleryModal(box) {
    activeBox = box;
    selectedIds = new Set();
    var isMulti = box.getAttribute('data-gal-multiple') === '1';
    var usedSet = new Set((box.getAttribute('data-gal-used') || '').split(',').filter(Boolean));
    var curVal = (box.querySelector('[data-gal-val]') || {}).value || '';
    if (!isMulti && curVal) selectedIds.add(curVal);

    var d = ensureDialog();
    var titleEl = d.querySelector('#gal-dlg-title');
    var tabsEl = d.querySelector('[data-gal-tabs]');
    var qEl = d.querySelector('[data-gal-q]');
    var tagsEl = d.querySelector('[data-gal-tags]');
    var bodyEl = d.querySelector('[data-gal-body]');
    var infoEl = d.querySelector('[data-gal-selinfo]');
    var okBtn = d.querySelector('[data-gal-confirm]');

    titleEl.textContent = isMulti ? 'Wybierz zdjęcia z galerii' : 'Wybierz zdjęcie z galerii';
    qEl.value = '';
    tabsEl.innerHTML = '';
    tagsEl.innerHTML = '';
    tagsEl.hidden = true;
    bodyEl.innerHTML = '<p class="hint">Wczytuję galerię…</p>';

    function updateFooter() {
      var n = selectedIds.size;
      okBtn.disabled = n === 0;
      if (isMulti) {
        okBtn.textContent = n ? 'Dodaj wybrane (' + n + ')' : 'Dodaj wybrane';
        infoEl.textContent = n ? 'Zaznaczono zdjęć: ' + n : 'Kliknij jedną lub kilka miniatur.';
      } else {
        okBtn.textContent = 'Użyj tego zdjęcia';
        if (n) {
          var id = Array.from(selectedIds)[0];
          var found = allItems.find(function (x) { return x.id === id; });
          infoEl.textContent = found ? 'Wybrane: ' + found.nazwa : 'Wybrano zdjęcie';
        } else {
          infoEl.textContent = 'Kliknij miniaturę, aby wybrać.';
        }
      }
    }
    updateFooter();

    if (typeof d.showModal === 'function') d.showModal();
    else d.setAttribute('open', 'open');

    var upBtn = d.querySelector('[data-gal-up]');
    var upInp = d.querySelector('[data-gal-file]');
    var upMsg = d.querySelector('[data-gal-up-msg]');
    if (upMsg) { upMsg.hidden = true; upMsg.textContent = ''; upMsg.className = 'gal-up-msg'; }
    if (upBtn && upInp) {
      upBtn.disabled = false;
      upBtn.textContent = '＋ Wgraj nową grafikę z dysku';
      upBtn.onclick = function () { upInp.value = ''; upInp.click(); };
      upInp.onchange = function () {
        if (!upInp.files || !upInp.files.length) return;
        var tok = (document.querySelector('script[data-token]') || {}).dataset && document.querySelector('script[data-token]').dataset.token || (document.querySelector('input[name="_t"]') || {}).value || '';
        upBtn.disabled = true; upBtn.textContent = 'Wgrywam do galerii…';
        var wybrane = Array.prototype.slice.call(upInp.files);
        window.schPanelPrzygotujPliki(wybrane).then(function (pliki) {
        var fd = new FormData();
        fd.append('_t', tok);
        for (var i = 0; i < pliki.length; i++) fd.append('pliki[]', pliki[i]);
        return fetch(panelBase() + '/galeria/wgraj', { method: 'POST', body: fd, credentials: 'same-origin' });
        })
          .then(function (r) { return window.schPanelJson(r); })
          .then(function (res) {
            upBtn.disabled = false; upBtn.textContent = '＋ Wgraj nową grafikę z dysku';
            if (!res.ok || !res.j || !res.j.ok) throw new Error((res.j && res.j.blad) || 'Nie udało się wgrać pliku.');
            var ids = (res.j.dodane || []).map(function (x) { return x.id; });
            if (ids.length) {
              if (!isMulti) selectedIds.clear();
              ids.forEach(function (id) { selectedIds.add(id); });
            }
            if (upMsg) { upMsg.hidden = false; upMsg.className = 'gal-up-msg'; upMsg.textContent = 'Dodano do galerii i zaznaczono — kliknij „' + (isMulti ? 'Dodaj wybrane' : 'Użyj tego zdjęcia') + '”.'; }
            loadModalList(ids);
          })
          .catch(function (err) {
            upBtn.disabled = false; upBtn.textContent = '＋ Wgraj nową grafikę z dysku';
            if (upMsg) { upMsg.hidden = false; upMsg.className = 'gal-up-msg err'; upMsg.textContent = (err && err.schPanel && err.message) || (err && err.message && !/JSON|token|fetch/i.test(err.message) ? err.message : '') || 'Nie udało się wgrać pliku. Sprawdź połączenie i spróbuj jeszcze raz.'; }
          });
      };
    }

    function loadModalList(newIds) {
      var hi = new Set(newIds || []);
      fetch(panelBase() + '/galeria/lista', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return window.schPanelJson(r); }).then(function (x) { if (!x.ok) throw new Error('HTTP ' + x.status); return x.j; })
        .then(function (j) {
          allItems = (j && j.zdjecia) || [];
          if (hi.size) {
            allItems = allItems.slice().sort(function (a, b) { return (hi.has(b.id) ? 1 : 0) - (hi.has(a.id) ? 1 : 0); });
          }
          var allTags = (j && j.tagi) || [];
          if (!allItems.length) {
            bodyEl.innerHTML = '<p class="hint">Galeria jest na razie pusta. Kliknij „Wgraj nową grafikę z dysku” powyżej albo otwórz <a href="' + esc(j.adres || (panelBase() + '/galeria')) + '" target="_blank">Narzędzia → Galeria</a>.</p>';
            return;
          }
        var nZ = 0, nG = 0;
        allItems.forEach(function (x) { if (x.kat === 'grafika') nG++; else nZ++; });
        tabsEl.innerHTML = '<button type="button" class="tgal-tab" data-kat="" aria-pressed="true">Wszystkie <small>' + allItems.length + '</small></button>'
          + '<button type="button" class="tgal-tab" data-kat="zdjecie" aria-pressed="false">Zdjęcia <small>' + nZ + '</small></button>'
          + '<button type="button" class="tgal-tab" data-kat="grafika" aria-pressed="false">Grafiki <small>' + nG + '</small></button>';

        if (allTags.length) {
          tagsEl.hidden = false;
          tagsEl.innerHTML = allTags.slice(0, 18).map(function (t) {
            return '<button type="button" class="gal-dlg-tag" data-tag="' + esc(t.nazwa) + '" aria-pressed="false">#' + esc(t.nazwa) + ' <small>' + t.ile + '</small></button>';
          }).join('');
        }

        bodyEl.innerHTML = '<div class="gal-dlg-grid">' + allItems.map(function (x) {
          var k = x.kat === 'grafika' ? 'grafika' : 'zdjecie';
          var sel = selectedIds.has(x.id) ? ' is-sel' : '';
          var used = usedSet.has(x.id) ? ' is-used' : '';
          var dims = (x.w && x.h) ? (x.w + '×' + x.h + (x.proporcje ? ' · ' + x.proporcje : '')) : (x.rozmiar || '');
          return '<button type="button" class="gal-dlg-it' + sel + used + '" data-id="' + esc(x.id) + '" data-kat="' + k + '" data-tags="' + esc((x.tagi || []).join('|')) + '" data-q="' + esc((x.q || x.nazwa).toLowerCase()) + '">'
            + '<img src="' + esc(x.mini) + '" alt="" loading="lazy" width="160" height="120">'
            + '<em class="tgal-kat ' + k + '">' + (k === 'grafika' ? 'Grafika' : 'Zdjęcie') + (used ? ' · już użyte' : '') + '</em>'
            + '<span class="gal-dlg-nm" title="' + esc(x.nazwa) + '">' + esc(x.nazwa) + '</span>'
            + (dims ? '<span class="gal-dlg-meta">' + esc(dims) + '</span>' : '')
            + '</button>';
        }).join('') + '</div><p class="hint" data-gal-empty hidden>Nic nie pasuje do tego wyszukiwania.</p>';

        var activeKat = '';
        var activeTag = '';
        function filterGrid() {
          var v = qEl.value.trim().toLowerCase();
          var shown = 0;
          bodyEl.querySelectorAll('.gal-dlg-it').forEach(function (b) {
            var okKat = !activeKat || b.getAttribute('data-kat') === activeKat;
            var okTag = !activeTag || ('|' + (b.getAttribute('data-tags') || '') + '|').indexOf('|' + activeTag + '|') >= 0;
            var okQ = !v || (b.getAttribute('data-q') || '').indexOf(v) >= 0;
            var ok = okKat && okTag && okQ;
            b.hidden = !ok;
            if (ok) shown++;
          });
          var emptyEl = bodyEl.querySelector('[data-gal-empty]');
          if (emptyEl) emptyEl.hidden = shown > 0;
        }

        tabsEl.onclick = function (ev) {
          var b = ev.target.closest('[data-kat]');
          if (!b) return;
          activeKat = b.getAttribute('data-kat') || '';
          tabsEl.querySelectorAll('[data-kat]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
          filterGrid();
        };
        tagsEl.onclick = function (ev) {
          var b = ev.target.closest('[data-tag]');
          if (!b) return;
          var t = b.getAttribute('data-tag') || '';
          activeTag = activeTag === t ? '' : t;
          tagsEl.querySelectorAll('[data-tag]').forEach(function (x) { x.setAttribute('aria-pressed', x.getAttribute('data-tag') === activeTag ? 'true' : 'false'); });
          filterGrid();
        };
        qEl.oninput = filterGrid;

        bodyEl.onclick = function (ev) {
          var b = ev.target.closest('.gal-dlg-it');
          if (!b) return;
          var id = b.getAttribute('data-id');
          if (isMulti) {
            if (selectedIds.has(id)) { selectedIds.delete(id); b.classList.remove('is-sel'); }
            else { selectedIds.add(id); b.classList.add('is-sel'); }
          } else {
            selectedIds.clear();
            selectedIds.add(id);
            bodyEl.querySelectorAll('.gal-dlg-it.is-sel').forEach(function (x) { x.classList.remove('is-sel'); });
            b.classList.add('is-sel');
          }
          updateFooter();
        };
        bodyEl.ondblclick = function (ev) {
          if (isMulti) return;
          var b = ev.target.closest('.gal-dlg-it');
          if (!b) return;
          var id = b.getAttribute('data-id');
          var found = allItems.find(function (x) { return x.id === id; });
          if (found && activeBox) { activeBox._galApply([found]); dlg.close(); }
        };

        updateFooter();
        qEl.focus();
      })
        .catch(function () {
          bodyEl.innerHTML = '<p class="msg err">Nie udało się wczytać galerii. Odśwież stronę i spróbuj jeszcze raz.</p>';
        });
    }
    loadModalList([]);
  }

  document.addEventListener('click', function (e) {
    var btn = e.target.closest('[data-gal-open]');
    if (!btn) return;
    var box = btn.closest('[data-img-pick]');
    if (box) openGalleryModal(box);
  });
})();

/* t497u: podgląd wyglądu cytatu biblijnego w „9. Wygląd całej strony” */
(function () {
  var pv = document.querySelector('[data-cyt-pv]'); if (!pv) return;
  var box = pv.closest('.fsub') || pv.parentNode;
  var KR = { serif: "'Libre Baskerville', Georgia, 'Times New Roman', serif", sans: "'Lato', system-ui, sans-serif", display: "'Montserrat', 'Lato', system-ui, sans-serif" };
  function v(n) { var e = box.querySelector('[name="' + n + '"]'); return e ? (e.type === 'checkbox' ? e.checked : e.value) : ''; }
  function upd() {
    var b = pv.querySelector('blockquote'), st = b.style;
    st.setProperty('--cyt-serif', KR[v('cyt_kroj')] || KR.serif);
    st.setProperty('--cyt-styl', v('cyt_kursywa') ? 'italic' : 'normal');
    st.setProperty('--cyt-rozm', (Math.max(80, Math.min(160, +v('cyt_rozmiar') || 100)) / 100) + 'rem');
    st.setProperty('--cyt-kolor', v('cyt_kolor_wl') ? v('cyt_kolor') : '#2b2b2b');
    st.setProperty('--cyt-pasek', v('cyt_pasek_wl') ? v('cyt_pasek') : '#0a5ca3');
    st.setProperty('--cyt-pasek-gr', Math.max(0, Math.min(12, +v('cyt_pasek_gr'))) + 'px');
    st.setProperty('--cyt-tlo', v('cyt_tlo_wl') ? v('cyt_tlo') : 'transparent');
    st.setProperty('--cyt-pad', v('cyt_tlo_wl') ? '.9rem 1.2rem .9rem 1.6rem' : '.2rem 0 .2rem 1.6rem');
    st.setProperty('--cyt-wyr', v('cyt_wyrownanie') || 'left');
    st.setProperty('--cyt-gold', v('cyt_ref_kolor_wl') ? v('cyt_ref_kolor') : '#0a5ca3');
    st.setProperty('--cyt-ref-tt', v('cyt_ref_wersaliki') ? 'uppercase' : 'none');
    st.setProperty('--cyt-ref-styl', v('cyt_ref_kursywa') ? 'italic' : 'normal');
  }
  box.addEventListener('input', upd); box.addEventListener('change', upd); upd();
})();

/* t499u: delikatne animowane tło świąteczne (śnieg + światełka; od t556u płatki zamiast kropek); pauza w ukrytej karcie; statyczne przy prefers-reduced-motion */
(function(){
  if (!document.body || !document.body.hasAttribute('data-swieta')) return;
  var c = document.createElement('canvas'); c.id = 'pn-swieta'; c.setAttribute('aria-hidden', 'true');
  document.body.insertBefore(c, document.body.firstChild);
  var x = c.getContext('2d'), W = 0, H = 0, dpr = Math.min(window.devicePixelRatio || 1, 2), raf = 0, last = 0;
  var dark = document.body.classList.contains('pulpit') || getComputedStyle(document.body).backgroundColor.replace(/[^\d,]/g,'').split(',').slice(0,3).reduce(function(a,b){return a+ +b;},0) < 300;
  var snow = dark ? '255,255,255' : '120,140,165';
  var cols = ['#f6d6c4','#cfe5d3','#ddd5f0','#f3d3dd','#cfe0ec','#f1e2b8'];
  var S = { flakes: [], lights: [] }; window.__swieta = S;
  function size(){ W = innerWidth; H = innerHeight; c.width = W*dpr; c.height = H*dpr; x.setTransform(dpr,0,0,dpr,0,0);
    var n = Math.round(Math.min(90, W*H/16000)); S.flakes = [];
    for (var i=0;i<n;i++) S.flakes.push({x:Math.random()*W,y:Math.random()*H,r:2.6+Math.random()*4.4,v:12+Math.random()*28,d:Math.random()*6.28,a:.3+Math.random()*.45,o:Math.random()*1.05,w:(Math.random()-.5)*.8});
    S.lights = []; var k = Math.max(8, Math.round(W/70));
    for (var j=0;j<k;j++) S.lights.push({x:(j+.5)*W/k, y:10+Math.sin(j*.9)*7+10, c:cols[j%cols.length], p:Math.random()*6.28}); }
  function draw(t, dt){ x.clearRect(0,0,W,H);
    x.strokeStyle = dark ? 'rgba(255,255,255,.12)' : 'rgba(0,0,0,.08)'; x.lineWidth = 1; x.beginPath();
    S.lights.forEach(function(l,i){ i ? x.lineTo(l.x,l.y-4) : x.moveTo(l.x,l.y-4); }); x.stroke();
    S.lights.forEach(function(l){ var g = .45 + .35*Math.sin(t/900 + l.p); x.globalAlpha = g; x.fillStyle = l.c;
      x.beginPath(); x.arc(l.x,l.y,3.2,0,6.28); x.fill(); x.globalAlpha = g*.25; x.beginPath(); x.arc(l.x,l.y,8,0,6.28); x.fill(); });
    x.globalAlpha = 1;
    S.flakes.forEach(function(f){ f.y += f.v*dt; f.d += dt*.6; f.x += Math.sin(f.d)*.25;
      if (f.y > H+4) { f.y = -4; f.x = Math.random()*W; }
      f.o += f.w*dt; flake(f); }); }
  /* t556u: płatki śniegu (sześć ramion z gałązkami) zamiast kropek; każdy powoli się obraca */
  function flake(f){ var r = f.r, b = r*.42; x.save(); x.translate(f.x,f.y); x.rotate(f.o);
    x.strokeStyle = 'rgba(' + snow + ',' + f.a + ')'; x.lineWidth = r > 5 ? 1.1 : .9; x.lineCap = 'round'; x.beginPath();
    for (var k=0;k<6;k++){ x.moveTo(0,0); x.lineTo(0,-r);
      if (r > 3.4) { x.moveTo(0,-r*.55); x.lineTo(-b,-r*.55-b*.8); x.moveTo(0,-r*.55); x.lineTo(b,-r*.55-b*.8); }
      x.rotate(1.0472); }
    x.stroke(); x.restore(); }
  var still = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  function loop(t){ var dt = last ? Math.min(.05,(t-last)/1000) : 0; last = t; draw(t, dt); raf = requestAnimationFrame(loop); }
  size(); addEventListener('resize', function(){ size(); if (still) draw(0,0); });
  if (still) { draw(0,0); return; }
  raf = requestAnimationFrame(loop);
  document.addEventListener('visibilitychange', function(){ if (document.hidden) { cancelAnimationFrame(raf); raf = 0; } else if (!raf) { last = 0; raf = requestAnimationFrame(loop); } });
})();

/* t537u: karta „Nagłówek wpisu” – pokazywanie pól zależnie od tła i koloru, opisy suwaków. */
(function () {
  var form = document.querySelector('form.form input[name="naglowek_form"]');
  form = form && form.form;
  if (!form) return;
  function tlo() { var r = form.querySelector('input[name="naglowek_tlo"]:checked'); return r ? r.value : 'brak'; }
  function sync() {
    var t = tlo();
    form.querySelectorAll('[data-nh-graf]').forEach(function (e) { e.hidden = t === 'brak'; });
    form.querySelectorAll('[data-nh-film]').forEach(function (e) { e.hidden = t !== 'film'; });
    form.querySelectorAll('[data-nh-ust]').forEach(function (e) { e.hidden = t === 'brak'; });
    form.querySelectorAll('[data-nh-lbl-g]').forEach(function (e) { e.hidden = t === 'film'; });
    form.querySelectorAll('[data-nh-lbl-f]').forEach(function (e) { e.hidden = t !== 'film'; });
    var k = form.querySelector('input[name="naglowek_kolor"]:checked');
    form.querySelectorAll('[data-nh-hex]').forEach(function (e) { e.hidden = !k || k.value !== 'wlasny'; });
  }
  function opis(inp) {
    var out = inp.parentNode.querySelector('output'); if (!out) return;
    var v = parseInt(inp.value, 10) || 0;
    out.textContent = inp.getAttribute('data-nh-out') === 'px' ? v + ' px' : (v > 0 ? 'przyciemnienie ' + v + '%' : (v < 0 ? 'rozjaśnienie ' + (-v) + '%' : 'bez zmian'));
  }
  form.querySelectorAll('[data-nh-out]').forEach(function (i) { i.addEventListener('input', function () { opis(i); }); opis(i); });
  form.addEventListener('change', sync);
  sync();
})();

/* t537u/t538u: podgląd na żywo – nowa grafika/film nagłówka z dysku (blob) oraz ukryte zdjęcie wpisu przy wyłączonym „Pokaż to zdjęcie też na górze wpisu”. */
(function () {
  var box = document.querySelector('[data-podglad]');
  var form = box && box.querySelector('form.form');
  if (!box || !form || !form.querySelector('input[name="naglowek_form"]')) return;
  var frame = box.querySelector('.ed-prev-frame');
  var imgUrl = '', vidUrl = '', imgF = null, vidF = null;
  function blob(inp, cur, url) {
    if (cur === inp.files[0] && url) return url;
    if (url) try { URL.revokeObjectURL(url); } catch (e) {}
    return URL.createObjectURL(inp.files[0]);
  }
  function apply() {
    var doc = frame && frame.contentDocument;
    if (!doc) return;
    var ong = form.querySelector('input[name="obraz_na_gorze"]');
    if (ong && !ong.checked) doc.querySelectorAll('[data-pv-slot="zdjecie"]').forEach(function (i) { i.hidden = true; });
    var hd = doc.querySelector('[data-pv-slot="naglowek"]');
    if (!hd) return;
    var media = hd.querySelector('.art-nh-media');
    var gi = form.querySelector('input[name="naglowek_plik"]');
    if (gi && gi.files && gi.files[0] && media) {
      imgUrl = blob(gi, imgF, imgUrl); imgF = gi.files[0];
      var im = hd.querySelector('.art-nh-img');
      if (!im) { im = doc.createElement('img'); im.className = 'art-nh-img'; im.alt = ''; media.insertBefore(im, media.firstChild); }
      im.src = imgUrl;
      var v0 = hd.querySelector('video.art-nh-video'); if (v0) v0.setAttribute('poster', imgUrl);
    }
    var vi = form.querySelector('input[name="naglowek_film_plik"]');
    var t = form.querySelector('input[name="naglowek_tlo"]:checked');
    if (vi && vi.files && vi.files[0] && media && t && t.value === 'film') {
      vidUrl = blob(vi, vidF, vidUrl); vidF = vi.files[0];
      media.querySelectorAll('iframe.art-nh-yt').forEach(function (f) { f.remove(); });
      var v = hd.querySelector('video.art-nh-video');
      if (!v) {
        v = doc.createElement('video'); v.className = 'art-nh-video';
        v.muted = true; v.loop = true; v.autoplay = true; v.setAttribute('playsinline', ''); v.setAttribute('muted', '');
        media.insertBefore(v, media.querySelector('.art-nh-ov'));
      } else { v.innerHTML = ''; }
      v.src = vidUrl;
      try { v.play(); } catch (e) {}
    }
  }
  if (frame) frame.addEventListener('load', function () { setTimeout(apply, 0); });
})();

/* SZC-53: „← Wróć” wraca do działu, z którego użytkownik przyszedł, a nie zawsze do pulpitu.
   Stos odwiedzonych stron panelu w sessionStorage (osobny dla każdej karty przeglądarki).
   - przeładowanie / zapis z przekierowaniem na tę samą stronę nie dopisuje jej drugi raz;
   - cofnięcie przeglądarką (poprzednia strona = wpis sprzed ostatniego) zdejmuje wpis zamiast dopisywać;
   - kliknięcie „← Wróć” przycina stos do strony docelowej, więc kolejne „Wróć” nie zapętla się;
   - bez historii w tej karcie: strona odsyłająca z panelu, a potem adres zapasowy z serwera (dział nadrzędny albo pulpit). */
(function () {
  var meta = document.querySelector('meta[name="panel-base"]');
  if (!meta || window.top !== window.self) return;
  var base;
  try { base = new URL(meta.getAttribute('content'), location.origin).pathname.replace(/\/+$/, ''); } catch (e) { return; }
  var KEY = 'sch-panel-stos';
  function wPanelu(u) {
    try { var x = new URL(u, location.origin); if (x.origin !== location.origin) return false; var p = x.pathname.replace(/\/+$/, ''); return p === base || p.indexOf(base + '/') === 0; } catch (e) { return false; }
  }
  function klucz(u) { var x = new URL(u, location.origin); return x.pathname.replace(/\/+$/, '') + x.search + x.hash; }
  function bezHash(k) { return k.split('#')[0]; }
  function czytaj() { try { var a = JSON.parse(sessionStorage.getItem(KEY) || '[]'); return Array.isArray(a) ? a.filter(function (v) { return typeof v === 'string'; }) : []; } catch (e) { return []; } }
  function zapisz(a) { try { sessionStorage.setItem(KEY, JSON.stringify(a.slice(-60))); } catch (e) {} }
  if (!wPanelu(location.href)) return;
  var cur = klucz(location.href);
  var stos = czytaj();
  var ost = stos.length ? stos[stos.length - 1] : null;
  if (ost !== null && bezHash(ost) === bezHash(cur)) {
    stos[stos.length - 1] = cur; // ta sama strona (odświeżenie, zapis, zmiana kotwicy)
  } else if (stos.length >= 2 && bezHash(stos[stos.length - 2]) === bezHash(cur)) {
    stos.pop(); // powrót na poprzednią stronę (np. przycisk Wstecz przeglądarki)
    stos[stos.length - 1] = cur;
  } else {
    stos.push(cur);
  }
  zapisz(stos);

  var link = document.querySelector('a.home[data-wroc]');
  if (!link) return;
  var cel = '';
  for (var i = stos.length - 2; i >= 0; i--) {
    if (bezHash(stos[i]) !== bezHash(cur)) { cel = stos[i]; break; }
  }
  if (!cel && document.referrer && wPanelu(document.referrer)) {
    var ref = klucz(document.referrer);
    if (bezHash(ref) !== bezHash(cur)) cel = ref;
  }
  if (cel) {
    link.setAttribute('href', cel);
    link.setAttribute('data-wroc-zrodlo', 'historia');
  }
  link.addEventListener('click', function () {
    var dest = klucz(link.getAttribute('href'));
    var st = czytaj();
    var idx = -1;
    for (var j = st.length - 1; j >= 0; j--) { if (bezHash(st[j]) === bezHash(dest)) { idx = j; break; } }
    if (idx >= 0) st = st.slice(0, idx + 1);
    else { while (st.length && bezHash(st[st.length - 1]) === bezHash(cur)) st.pop(); st.push(dest); }
    zapisz(st);
  });
})();

/* SZC-54: Co robimy – „Jak pokazać zdjęcie w kafelku”. Po wybraniu nowego zdjęcia (z dysku lub z galerii)
   ustawiamy „Wypełnij cały kafelek”, żeby zdjęcie nie odziedziczyło „Pokaż całe” po dawnym logo.
   Znacznik dopasuj_zmienione = 1 dopiero, gdy redaktor sam kliknie wybór (także po zmianie zdjęcia). */
(function () {
  document.querySelectorAll('[data-cr-fit]').forEach(function (fs) {
    var form = fs.closest('form');
    if (!form) return;
    var flag = fs.querySelector('[data-cr-fit-flag]');
    var cover = fs.querySelector('input[name="dopasuj"][value="cover"]');
    var radios = fs.querySelectorAll('input[name="dopasuj"]');
    radios.forEach(function (r) {
      r.addEventListener('click', function () { if (flag) flag.value = '1'; });
      r.addEventListener('keydown', function (e) { if (e.key === ' ' || e.key.indexOf('Arrow') === 0) { if (flag) flag.value = '1'; } });
    });
    function noweZdjecie() {
      if (cover) cover.checked = true;
      if (flag) flag.value = '0';
      podglad();
    }
    function podglad() {
      var pv = form.querySelector('[data-img-preview] img');
      if (!pv) return;
      var sel = fs.querySelector('input[name="dopasuj"]:checked');
      var contain = sel && sel.value === 'contain';
      pv.style.objectFit = contain ? 'contain' : 'cover';
      pv.style.background = contain ? '#f3f5f8' : '';
    }
    radios.forEach(function (r) { r.addEventListener('change', podglad); });
    form.addEventListener('change', function (e) {
      var el = e.target;
      if (!el || !el.matches) return;
      if (el.matches('.img-pick input[type="file"]') && el.files && el.files.length) noweZdjecie();
      else if (el.matches('[data-gal-val]') && el.value !== '') noweZdjecie();
      else if (el.matches('[data-img-preview]')) podglad();
    });
    // podgląd zdjęcia bywa podmieniany bez zdarzenia change – obserwuj
    var pvBox = form.querySelector('[data-img-preview]');
    if (pvBox && window.MutationObserver) new MutationObserver(podglad).observe(pvBox, { childList: true, subtree: true });
    podglad();
  });
})();
