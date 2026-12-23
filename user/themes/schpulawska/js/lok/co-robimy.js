/* t467u: Strona „Co robimy” – rozwijanie podmenu na kafelkach grup (mysz + klawiatura, Esc/klik poza zamyka). */
(function () {
  var grid = document.querySelector('[data-cr-grid]');
  if (!grid) return;

  function closeAll(except) {
    grid.querySelectorAll('[data-cr-group].is-open').forEach(function (g) {
      if (g === except) return;
      g.classList.remove('is-open');
      var btn = g.querySelector('.cr-trigger');
      var sub = g.querySelector('.cr-sub');
      if (btn) btn.setAttribute('aria-expanded', 'false');
      if (sub) sub.hidden = true;
    });
  }

  function toggle(g, force) {
    var open = typeof force === 'boolean' ? force : !g.classList.contains('is-open');
    closeAll(open ? g : null);
    g.classList.toggle('is-open', open);
    var btn = g.querySelector('.cr-trigger');
    var sub = g.querySelector('.cr-sub');
    if (btn) btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (sub) sub.hidden = !open;
    return open;
  }

  grid.addEventListener('click', function (e) {
    var btn = e.target.closest('.cr-trigger');
    if (!btn) return;
    var g = btn.closest('[data-cr-group]');
    if (!g) return;
    e.preventDefault();
    toggle(g);
  });

  grid.addEventListener('keydown', function (e) {
    var g = e.target.closest('[data-cr-group]');
    if (!g) return;
    var btn = g.querySelector('.cr-trigger');
    var sub = g.querySelector('.cr-sub');
    var links = sub ? Array.prototype.slice.call(sub.querySelectorAll('a')) : [];

    if (e.key === 'Escape' && g.classList.contains('is-open')) {
      e.preventDefault();
      toggle(g, false);
      if (btn) btn.focus();
      return;
    }
    if (e.target === btn && e.key === 'ArrowDown') {
      e.preventDefault();
      if (!g.classList.contains('is-open')) toggle(g, true);
      if (links[0]) links[0].focus();
      return;
    }
    var idx = links.indexOf(e.target);
    if (idx !== -1) {
      if (e.key === 'ArrowDown') { e.preventDefault(); links[(idx + 1) % links.length].focus(); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); if (idx === 0 && btn) btn.focus(); else links[idx - 1].focus(); }
    }
  });

  document.addEventListener('click', function (e) {
    if (!e.target.closest('[data-cr-group]')) closeAll(null);
  });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeAll(null);
  });
})();
