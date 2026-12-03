// Panel redaktora: podgląd zdjęcia, prosty pasek formatowania, ostrzeżenie przed utratą zmian.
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
  document.querySelectorAll('.tb').forEach(function (tb) {
    var ta = document.getElementById(tb.dataset.for);
    tb.addEventListener('click', function (e) {
      var b = e.target.closest('button'); if (!b || !ta) return;
      var s = ta.selectionStart, en = ta.selectionEnd, v = ta.value, sel = v.slice(s, en), ins;
      switch (b.dataset.md) {
        case 'b': ins = '**' + (sel || 'pogrubiony tekst') + '**'; break;
        case 'i': ins = '*' + (sel || 'tekst') + '*'; break;
        case 'h': ins = '\n\n## ' + (sel || 'Śródtytuł') + '\n\n'; break;
        case 'ul': ins = '\n' + (sel || 'pierwszy punkt\ndrugi punkt').split('\n').map(function (l) { return '- ' + l; }).join('\n') + '\n'; break;
        case 'a': var u = prompt('Wklej adres strony (zaczyna się od https://)', 'https://'); if (!u || u === 'https://') return; ins = '[' + (sel || 'tekst linku') + '](' + u + ')'; break;
      }
      ta.value = v.slice(0, s) + ins + v.slice(en); ta.focus(); ta.selectionStart = ta.selectionEnd = s + ins.length; dirty = true;
    });
  });
  var dirty = false, form = document.querySelector('form.form');
  if (form) {
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; var b = form.querySelector('button[type=submit]'); if (b) { b.disabled = true; b.textContent = 'Zapisuję…'; } });
    window.addEventListener('beforeunload', function (e) { if (dirty) { e.preventDefault(); e.returnValue = ''; } });
  }
})();
// Sortowanie list: zmiana wyboru od razu odświeża listę.
document.querySelectorAll('select[data-auto]').forEach(function (s) { s.addEventListener('change', function () { s.form.submit(); }); });
