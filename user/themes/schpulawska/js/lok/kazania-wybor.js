/* Strona główna: kliknięcie kwadratowego kafelka kazania otwiera na nim wybór „Obejrzyj” / „Wysłuchaj”.
   Przyciski mają data-sch-play, więc uruchamia je dotychczasowy odtwarzacz (player.js) we właściwym trybie. */
(function () {
  if (!document.querySelector('[data-stile]')) return;
  var open = null; // aktualnie otwarty kafelek

  function esc(s) { return String(s == null ? '' : s).replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }

  function close(refocus) {
    if (!open) return;
    var t = open; open = null;
    var box = t.querySelector('.stile-pick');
    if (box) box.remove();
    t.classList.remove('is-pick');
    var a = t.querySelector('.stile-link');
    if (a) { a.removeAttribute('aria-expanded'); if (refocus) a.focus({ preventScroll: true }); }
    document.documentElement.classList.remove('stile-open');
  }

  function show(tile) {
    if (open === tile) { close(true); return; }
    close(false);
    var id = tile.getAttribute('data-id');
    var video = tile.getAttribute('data-video') === '1';
    var audio = tile.getAttribute('data-audio') === '1';
    var box = document.createElement('div');
    box.className = 'stile-pick';
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-label', 'Obejrzyj lub wysłuchaj: ' + (tile.getAttribute('data-title') || ''));
    var btns = '';
    if (video) btns += '<button type="button" class="stile-btn stile-watch" data-sch-play="watch" data-id="' + esc(id) + '"><span aria-hidden="true">▶</span> Obejrzyj</button>';
    if (audio) btns += '<button type="button" class="stile-btn stile-listen" data-sch-play="listen" data-id="' + esc(id) + '"><span aria-hidden="true">♪</span> Wysłuchaj</button>';
    if (!video && !audio) btns += '<a class="stile-btn" href="' + esc(tile.querySelector('.stile-link').getAttribute('href')) + '">Zobacz kazanie</a>';
    box.innerHTML = '<button type="button" class="stile-x" data-stile-close aria-label="Zamknij wybór">×</button>' +
      '<p class="stile-pick-t">' + esc(tile.getAttribute('data-title') || '') + '</p>' +
      '<div class="stile-pick-b">' + btns + '</div>' +
      (!audio && video ? '<p class="stile-note">To kazanie jest dostępne tylko jako wideo.</p>' : '') +
      (!video && audio ? '<p class="stile-note">To kazanie jest dostępne tylko jako nagranie audio.</p>' : '');
    tile.appendChild(box);
    tile.classList.add('is-pick');
    var a = tile.querySelector('.stile-link');
    if (a) a.setAttribute('aria-expanded', 'true');
    open = tile;
    document.documentElement.classList.add('stile-open');
    var first = box.querySelector('.stile-btn');
    if (first) first.focus({ preventScroll: true });
  }

  document.addEventListener('click', function (e) {
    var x = e.target.closest('[data-stile-close]');
    if (x) { e.preventDefault(); close(true); return; }
    var play = e.target.closest('.stile-pick [data-sch-play]');
    if (play) { close(false); return; } // player.js obsłuży uruchomienie
    var link = e.target.closest('.stile-link');
    if (link) {
      var tile = link.closest('[data-stile]');
      if (!tile) return;
      if (e.metaKey || e.ctrlKey || e.shiftKey || e.button !== 0) return;
      e.preventDefault();
      show(tile);
      return;
    }
    if (open && !e.target.closest('.stile-pick')) close(false);
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && open) { e.preventDefault(); close(true); } });
  // przewijanie karuzeli palcem/strzałką zamyka wybór
  document.addEventListener('sch:nav', function () { close(false); });
})();
