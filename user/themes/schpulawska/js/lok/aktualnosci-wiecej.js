/* Lista aktualności: pierwsze 12 kart, „Pokaż więcej” odsłania kolejne 12 (wszystkie wpisy są już w HTML). */
(function () {
  var grid = document.getElementById('akt-siatka');
  var btn = document.getElementById('akt-wiecej');
  var wrap = document.getElementById('akt-wiecej-wrap');
  var licznik = document.getElementById('akt-licznik');
  if (!grid || !btn || !wrap) return;
  var krok = parseInt(grid.getAttribute('data-krok'), 10) || 12;
  function ukryte() { return Array.prototype.slice.call(grid.querySelectorAll('.akt-card[data-akt-ukryta]')); }
  function stan() {
    var wszystkie = grid.querySelectorAll('.akt-card').length;
    var zostalo = ukryte().length;
    if (licznik) licznik.textContent = 'Pokazano ' + (wszystkie - zostalo) + ' z ' + wszystkie;
    wrap.hidden = zostalo === 0;
  }
  btn.addEventListener('click', function () {
    var next = ukryte().slice(0, krok);
    next.forEach(function (c) { c.removeAttribute('data-akt-ukryta'); });
    stan();
    if (next[0]) { var a = next[0].querySelector('a'); if (a) a.focus({ preventScroll: true }); }
  });
  stan();
})();
