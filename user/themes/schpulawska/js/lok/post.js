/* Post 2027 – DROGOWSKAZ: blokada dat wg północy Europe/Warsaw, odhaczanie przeczytanych dni i lokalne notatki (localStorage). */
(function () {
  var root = document.querySelector('.post-page');
  if (!root) return;

  var KEY_READ = 'sch_post2027_read';
  var KEY_NOTES = 'sch_post2027_notes';
  var KEY_NAMES = 'sch_post2027_names';

  function loadJson(key, fallback) {
    try {
      var raw = localStorage.getItem(key);
      return raw ? JSON.parse(raw) : fallback;
    } catch (e) { return fallback; }
  }
  function saveJson(key, val) {
    try { localStorage.setItem(key, JSON.stringify(val)); return true; }
    catch (e) { return false; }
  }

  function warsawToday() {
    try {
      var parts = new Intl.DateTimeFormat('en-CA', {
        timeZone: 'Europe/Warsaw', year: 'numeric', month: '2-digit', day: '2-digit'
      }).formatToParts(new Date());
      var y = '', m = '', d = '';
      for (var i = 0; i < parts.length; i++) {
        if (parts[i].type === 'year') y = parts[i].value;
        else if (parts[i].type === 'month') m = parts[i].value;
        else if (parts[i].type === 'day') d = parts[i].value;
      }
      if (y && m && d) return y + '-' + m + '-' + d;
    } catch (e) {}
    return root.getAttribute('data-server-today') || '';
  }

  var unlockAll = root.getAttribute('data-unlock-all') === '1';
  var today = warsawToday();
  var readMap = loadJson(KEY_READ, {});
  var notesMap = loadJson(KEY_NOTES, {});

  /* ---------------- STRONA GŁÓWNA /post ---------------- */
  var tiles = root.querySelectorAll('[data-post-tile]');
  if (tiles.length) {
    var toast = root.querySelector('[data-post-toast]');
    var readCountEl = root.querySelector('[data-post-read-count]');
    var barEl = root.querySelector('[data-post-progress-bar]');
    var todayBtn = root.querySelector('[data-post-today-btn]');
    var todayUrl = null;
    var firstOpenUrl = null;
    var readCount = 0;

    tiles.forEach(function (tile) {
      var day = tile.getAttribute('data-day');
      var iso = tile.getAttribute('data-date') || '';
      var datePl = tile.getAttribute('data-date-pl') || iso;
      var open = unlockAll || tile.getAttribute('data-open-early') === '1' || !iso || iso <= today;
      var isToday = iso !== '' && iso === today;
      var isRead = !!readMap[day];
      if (isRead) readCount++;

      tile.classList.toggle('is-locked', !open);
      tile.classList.toggle('is-today', isToday);
      tile.classList.toggle('is-read', isRead);
      tile.setAttribute('aria-disabled', open ? 'false' : 'true');

      var badge = tile.querySelector('[data-tile-badge]');
      var go = tile.querySelector('[data-tile-go]');
      if (badge) {
        if (!open) badge.innerHTML = '<span class="post-lock-ic" aria-label="Zablokowany">🔒</span>';
        else if (isRead) badge.innerHTML = '<span class="post-read-pill">✓ Przeczytany</span>';
        else if (isToday) badge.innerHTML = '<span class="post-today-pill">Dziś</span>';
        else badge.innerHTML = '';
      }
      if (go) {
        go.textContent = open ? 'Otwórz dzień →' : ('Otwiera się ' + datePl + ' o 00:00');
      }

      if (isToday && open) todayUrl = tile.getAttribute('href');
      if (open && !firstOpenUrl) firstOpenUrl = tile.getAttribute('href');

      tile.addEventListener('click', function (ev) {
        if (tile.classList.contains('is-locked')) {
          ev.preventDefault();
          if (toast) {
            toast.textContent = 'Dzień ' + day + ' otworzy się automatycznie ' + datePl + ' o północy (czasu polskiego).';
            toast.hidden = false;
            toast.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          }
        }
      });
    });

    if (readCountEl) readCountEl.textContent = String(readCount);
    if (barEl) {
      var pct = Math.round((readCount / tiles.length) * 100);
      barEl.setAttribute('aria-valuenow', String(readCount));
      var span = barEl.querySelector('span');
      if (span) span.style.width = pct + '%';
    }
    if (todayBtn) {
      if (todayUrl) {
        todayBtn.setAttribute('href', todayUrl);
      } else if (firstOpenUrl) {
        todayBtn.setAttribute('href', firstOpenUrl);
        todayBtn.textContent = 'Otwórz Dzień 1 →';
      } else {
        todayBtn.addEventListener('click', function () {
          if (toast) {
            toast.textContent = 'Post zaczyna się 10 stycznia 2027 – wtedy odblokuje się Dzień 1. Zacznij od wstępu i wskazówek poniżej!';
            toast.hidden = false;
          }
        });
      }
    }
  }

  /* ---------------- PODSTRONA DNIA /post/dzien-N ---------------- */
  var dayNum = root.getAttribute('data-post-day');
  if (dayNum) {
    var isoDay = root.getAttribute('data-post-date') || '';
    var isOpen = unlockAll || !isoDay || isoDay <= today;
    var gate = root.querySelector('[data-post-locked-gate]');
    var body = root.querySelector('[data-post-day-body]');
    if (gate && body) {
      gate.hidden = isOpen;
      body.hidden = !isOpen;
    }

    // Oznacz jako przeczytany
    var doneBtn = root.querySelector('[data-post-read-toggle]');
    if (doneBtn) {
      function renderDone() {
        var done = !!readMap[dayNum];
        doneBtn.classList.toggle('is-done', done);
        doneBtn.setAttribute('aria-pressed', done ? 'true' : 'false');
        var lbl = doneBtn.querySelector('[data-done-label]');
        if (lbl) lbl.textContent = done ? ('Dzień ' + dayNum + ' oznaczony jako przeczytany') : ('Oznacz Dzień ' + dayNum + ' jako przeczytany');
      }
      renderDone();
      doneBtn.addEventListener('click', function () {
        readMap[dayNum] = !readMap[dayNum];
        if (!readMap[dayNum]) delete readMap[dayNum];
        saveJson(KEY_READ, readMap);
        renderDone();
      });
    }

    // Moje 3 osoby (Dzień 1 + przypomnienie w dniach 2–11)
    var names = loadJson(KEY_NAMES, ['', '', '']);
    if (!Array.isArray(names)) names = ['', '', ''];
    var nameInputs = root.querySelectorAll('[data-post-name-slot]');
    if (nameInputs.length) {
      var namesSaved = root.querySelector('[data-saved-for="names"]');
      nameInputs.forEach(function (inp) {
        var idx = parseInt(inp.getAttribute('data-post-name-slot') || '0', 10);
        inp.value = names[idx] || '';
        inp.addEventListener('input', function () {
          names[idx] = inp.value;
          if (saveJson(KEY_NAMES, names) && namesSaved) {
            namesSaved.textContent = '✓ Zapisano w tej przeglądarce';
          }
        });
      });
    }
    var remBox = root.querySelector('[data-post-names-reminder]');
    var remList = root.querySelector('[data-post-names-list]');
    if (remBox && remList) {
      var filled = names.map(function (s) { return (s || '').trim(); }).filter(Boolean);
      if (filled.length) {
        remList.textContent = filled.join(', ');
        remBox.hidden = false;
      }
    }
  }

  /* ---------------- PODMENU SEKCJI (pasek „Poznaj nas”, data-pn-nav) – t545u ----------------
     poznaj.js przewija do sekcji i podświetla ostatnią sekcję, której początek minął pasek.
     Tu poprawiamy dwie sytuacje tej strony: sekcje są POD kalendarzem, więc po powrocie do kalendarza
     (przycisk „Przejdź do kalendarza dni”) żadna pozycja nie powinna być podświetlona; a ostatnia sekcja
     („Podsumowanie”) bywa za krótka, by jej początek doszedł do paska – wtedy podświetlamy ją na dole strony. */
  var pnNav = root.querySelector('[data-pn-nav]');
  if (pnNav) {
    var reduceM = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var pnLinks = [].slice.call(pnNav.querySelectorAll('[data-pn-link]'));
    var pnSecs = [].slice.call(root.querySelectorAll('[data-pn-sec]'));
    var topBar = document.querySelector('.top');
    function pnMark(id) {
      pnLinks.forEach(function (l) {
        var on = l.getAttribute('data-pn-link') === id;
        l.classList.toggle('is-on', on);
        if (on) l.setAttribute('aria-current', 'location'); else l.removeAttribute('aria-current');
      });
    }
    function pnSync() {
      if (!pnSecs.length) return;
      var line = (topBar ? topBar.getBoundingClientRect().height : 0) + pnNav.getBoundingClientRect().height + 40;
      var first = pnSecs[0].getBoundingClientRect();
      var last = pnSecs[pnSecs.length - 1].getBoundingClientRect();
      var atBottom = window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4;
      if (first.top > line) { pnMark(''); return; }            // kalendarz / wydarzenia nad sekcjami
      if (atBottom && last.top < window.innerHeight) { pnMark(pnSecs[pnSecs.length - 1].id); return; }
      var id = '';
      pnSecs.forEach(function (s) { if (s.getBoundingClientRect().top <= line) id = s.id; });
      if (id) pnMark(id);
    }
    // po poznaj.js (ten sam scroll) – uruchamiamy w następnej klatce
    window.addEventListener('scroll', function () { window.requestAnimationFrame(pnSync); }, { passive: true });
    window.addEventListener('resize', function () { window.requestAnimationFrame(pnSync); });
    pnNav.addEventListener('click', function () { setTimeout(pnSync, reduceM ? 60 : 900); });
    window.addEventListener('load', pnSync);
    setTimeout(pnSync, 80);

    root.addEventListener('click', function (e) {
      var b = e.target.closest('a[href="#kalendarz-postu"]');
      if (!b) return;
      var cal = document.getElementById('kalendarz-postu');
      if (!cal) return;
      e.preventDefault();
      cal.scrollIntoView({ behavior: reduceM ? 'auto' : 'smooth', block: 'start' });
      if (history.replaceState) history.replaceState(null, '', '#kalendarz-postu');
      setTimeout(pnSync, reduceM ? 60 : 900);
    });
  }

  /* ---------------- NOTATKI (WSPÓLNE DLA /post i /post/dzien-N) ---------------- */
  var textareas = root.querySelectorAll('textarea[data-post-note]');
  textareas.forEach(function (ta) {
    var k = ta.getAttribute('data-post-note');
    if (!k) return;
    if (typeof notesMap[k] === 'string') ta.value = notesMap[k];
    var savedEl = root.querySelector('[data-saved-for="' + k + '"]');
    var timer = null;
    ta.addEventListener('input', function () {
      notesMap[k] = ta.value;
      clearTimeout(timer);
      timer = setTimeout(function () {
        if (saveJson(KEY_NOTES, notesMap) && savedEl) {
          savedEl.textContent = ta.value.trim() ? '✓ Zapisano lokalnie' : '';
        }
      }, 220);
    });
  });
})();
