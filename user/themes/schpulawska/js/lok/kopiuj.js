/* Przycisk „Kopiuj” przy numerze konta (strona Wesprzyj): kopiuje numer bez spacji i przez chwilę pokazuje „Skopiowano”. */
(function () {
  function fallback(text) {
    var ta = document.createElement('textarea');
    ta.value = text; ta.setAttribute('readonly', ''); ta.style.position = 'fixed'; ta.style.opacity = '0';
    document.body.appendChild(ta); ta.select();
    var ok = false;
    try { ok = document.execCommand('copy'); } catch (e) {}
    document.body.removeChild(ta);
    return ok;
  }
  function feedback(btn, ok) {
    if (!btn.getAttribute('data-etykieta')) btn.setAttribute('data-etykieta', btn.textContent);
    btn.textContent = ok ? 'Skopiowano' : 'Zaznacz i skopiuj';
    btn.classList.toggle('is-ok', ok);
    clearTimeout(btn._t);
    btn._t = setTimeout(function () { btn.textContent = btn.getAttribute('data-etykieta'); btn.classList.remove('is-ok'); }, 2000);
  }
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest ? ev.target.closest('[data-kopiuj]') : null;
    if (!btn) return;
    var box = btn.closest('.ws-nr');
    var v = box ? box.querySelector('.ws-nr-v') : null;
    if (!v) return;
    var text = v.textContent.replace(/\s+/g, '');
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(text).then(function () { feedback(btn, true); }, function () { feedback(btn, fallback(text)); });
    } else {
      feedback(btn, fallback(text));
    }
  });
})();
