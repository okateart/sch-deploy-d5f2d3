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
  var CONTENT_CSS = 'body{font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;font-size:17px;line-height:1.7;color:#1a1a1a;margin:12px 14px}' +
    'h2{font-size:1.5em;margin:1.4em 0 .5em}h3{font-size:1.2em;margin:1.2em 0 .4em}h4{font-size:.85em;letter-spacing:.1em;text-transform:uppercase;color:#b10e0e;margin:1.2em 0 .3em}' +
    'a{color:#b10e0e}a.btn{display:inline-block;padding:.45em 1.1em;border-radius:999px;text-decoration:none;font-weight:700;border:2px solid #e31b1b;color:#e31b1b}a.btn-primary{background:#e31b1b;color:#fff}' +
    'img{max-width:100%;height:auto;border-radius:10px}blockquote{margin:1em 0;padding:.6em 1em;border-left:4px solid #e31b1b;background:#fce9e7}' +
    'table{border-collapse:collapse;width:100%}td,th{border:1px solid #d9d1c7;padding:.4em .6em}.embed{margin:1em 0}.embed iframe{width:100%;height:300px;border:0;background:#ddd}';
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
        content_css: ASSETS + '/tinymce/skins/content/default/content.min.css', content_style: CONTENT_CSS,
        menubar: false, branding: false, promotion: false, statusbar: true, elementpath: false, resize: true,
        height: full ? (small ? 420 : 520) : (small ? 260 : 300), min_height: 200,
        toolbar_mode: small ? 'wrap' : 'sliding', browser_spellcheck: true, text_patterns: false, contextmenu: false,
        plugins: 'lists link autolink emoticons' + (full ? ' table' : '') + (full && up ? ' image' : ''),
        toolbar: full
          ? 'undo redo | blocks | bold italic underline strikethrough | forecolor backcolor | emoticons | alignleft aligncenter alignright | bullist numlist | link przycisk ' + (up ? 'image ' : '') + 'osadz table | blockquote hr | removeformat'
          : 'bold italic underline | forecolor backcolor | emoticons | bullist numlist | link | removeformat',
        block_formats: 'Akapit=p; Śródtytuł=h2; Podtytuł=h3; Mały podtytuł=h4',
        color_map: COLORS, color_cols: 6, custom_colors: true,
        valid_styles: { '*': 'color,background-color,text-align,text-decoration' },
        extended_valid_elements: 'div[class],iframe[src|title|loading|allowfullscreen|width|height],a[href|target|rel|class]',
        convert_urls: false, entity_encoding: 'raw', link_title: false, link_default_target: '', link_list: links,
        link_target_list: [{ title: 'Ta sama karta', value: '' }, { title: 'Nowa karta', value: '_blank' }],
        link_assume_external_targets: 'https',
        table_default_attributes: {}, table_default_styles: {}, table_appearance_options: false, table_advtab: false, table_cell_advtab: false, table_row_advtab: false, table_resize_bars: false,
        image_advtab: false, image_dimensions: false, image_caption: false, image_description: true, image_uploadtab: !!up, paste_data_images: !!up, automatic_uploads: !!up,
        images_upload_handler: function (blob) {
          return new Promise(function (resolve, reject) {
            var fd = new FormData(); fd.append('_t', TOKEN); fd.append('file', blob.blob(), blob.filename());
            fetch(up, { method: 'POST', body: fd, credentials: 'same-origin' })
              .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
              .then(function (x) { if (x.ok && x.j.location) resolve(x.j.location); else reject({ message: x.j.error || 'Nie udało się wgrać zdjęcia.', remove: true }); })
              .catch(function () { reject({ message: 'Brak połączenia. Spróbuj jeszcze raz.', remove: true }); });
          });
        },
        setup: function (ed) {
          ed.on('dirty', markDirty);
          ed.ui.registry.addToggleButton('przycisk', {
            text: 'Przycisk', tooltip: 'Zamień zaznaczony link w duży przycisk',
            onAction: function () {
              var a = ed.dom.getParent(ed.selection.getNode(), 'a');
              if (!a) { ed.notificationManager.open({ text: 'Najpierw zaznacz tekst i dodaj link (przycisk „Link”), potem kliknij „Przycisk”.', type: 'info', timeout: 5000 }); return; }
              ed.undoManager.transact(function () { ed.dom.setAttrib(a, 'class', ed.dom.hasClass(a, 'btn') ? null : 'btn btn-primary'); });
              ed.nodeChanged();
            },
            onSetup: function (api) { var h = function () { api.setActive(!!ed.dom.getParent(ed.selection.getNode(), 'a.btn')); }; ed.on('NodeChange', h); return function () { ed.off('NodeChange', h); }; }
          });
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
  if (form) {
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; var b = form.querySelector('button[type=submit]'); if (b) { b.disabled = true; b.textContent = 'Zapisuję…'; } });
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

/* ---- Galeria: filtr (wyszukiwarka + tagi), zaznaczanie, okno tagów ---- */
(function () {
  function lower(s) { return (s || '').toLowerCase(); }
  document.querySelectorAll('[data-galfilter]').forEach(function (root) {
    var q = root.querySelector('[data-gf-q]'), items = [].slice.call(root.querySelectorAll('[data-gi]'));
    var cnt = root.querySelector('[data-gf-count]'), empty = root.querySelector('[data-gf-empty]');
    function active(attr) { return [].map.call(root.querySelectorAll('[' + attr + '][aria-pressed=true]'), function (b) { return b.getAttribute(attr); }); }
    function apply() {
      var words = lower(q ? q.value : '').split(/\s+/).filter(Boolean), tags = active('data-gf-tag'), src = active('data-gf-src'), shown = 0;
      items.forEach(function (it) {
        var itags = (it.getAttribute('data-tags') || '').split('|').filter(Boolean), hay = it.getAttribute('data-q') || '';
        var ok = words.every(function (w) { return hay.indexOf(w) >= 0; }) &&
          tags.every(function (t) { return t === '__brak' ? itags.length === 0 : itags.indexOf(t) >= 0; }) &&
          (!src.length || src.indexOf(it.getAttribute('data-src')) >= 0);
        it.hidden = !ok; if (ok) shown++;
      });
      if (cnt) cnt.textContent = (words.length || tags.length || src.length) ? 'Pokazano ' + shown + ' z ' + items.length + '.' : '';
      if (empty) empty.hidden = shown > 0;
    }
    if (q) q.addEventListener('input', apply);
    root.addEventListener('click', function (e) {
      var b = e.target.closest('[data-gf-tag],[data-gf-src]'); if (!b || !root.contains(b)) return;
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
    var fd = collect();
    var sig = '';
    fd.forEach(function (v, k) { if (typeof v === 'string') sig += k + '=' + v + '\n'; });
    var inp = form.querySelector('input[name="zdjecie"]');
    sig += inp && inp.files && inp.files[0] ? 'file:' + inp.files[0].name + inp.files[0].size : '';
    if (sig === last) return;
    last = sig;
    setStatus('Odświeżam podgląd…');
    fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'fetch' } })
      .then(function (r) { if (!r.ok) throw new Error('http'); return r.text(); })
      .then(function (html) {
        frame.srcdoc = html;
        frame.addEventListener('load', function once() { frame.removeEventListener('load', once); applyLocalImage(frame.contentDocument); }, { once: true });
        setStatus('');
      })
      .catch(function () { setStatus('Nie udało się odświeżyć podglądu. Sprawdź połączenie i spróbuj jeszcze raz.'); });
  }

  function sched() { clearTimeout(t); t = setTimeout(render, 500); }
  form.addEventListener('input', sched);
  form.addEventListener('change', sched);
  if (window.tinymce) {
    var hook = function () {
      var eds = window.tinymce.editors || [];
      (eds.forEach ? eds : Object.values(eds)).forEach(function (ed) {
        if (ed && ed.on) ed.on('keyup change undo redo SetContent', sched);
      });
    };
    if (window.tinymce.editors && window.tinymce.editors.length) hook();
    else document.addEventListener('DOMContentLoaded', function () { setTimeout(hook, 400); });
  }
  box.querySelectorAll('[data-pv-widok]').forEach(function (b) {
    b.addEventListener('click', function () {
      widok = b.getAttribute('data-pv-widok');
      box.querySelectorAll('[data-pv-widok]').forEach(function (x) { x.setAttribute('aria-pressed', x === b ? 'true' : 'false'); });
      last = ''; render();
    });
  });
  var open = box.querySelector('[data-pv-open]');
  var close = box.querySelector('[data-pv-close]');
  if (open) open.addEventListener('click', function () { box.classList.add('is-prev'); document.body.classList.add('ed-prev-on'); last = ''; render(); });
  if (close) close.addEventListener('click', function () { box.classList.remove('is-prev'); document.body.classList.remove('ed-prev-on'); });
  window.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && box.classList.contains('is-prev')) { box.classList.remove('is-prev'); document.body.classList.remove('ed-prev-on'); }
  });
  if (window.matchMedia && window.matchMedia('(min-width: 1100px)').matches) setTimeout(render, 200);
})();
