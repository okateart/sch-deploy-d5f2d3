/* t534u: linki prowadzące poza stronę otwierają się w nowej karcie. Serwer (motyw, onOutputGenerated) dopisuje
   target="_blank" rel="noopener" już w HTML-u; ten skrypt jest zapasem dla linków dopisywanych później przez skrypty
   (kalendarz, listy kazań, wyszukiwarka transkrypcji). Wewnętrzne: ten sam host, schpulawska.pl i poddomeny,
   *.hosting.ovh.net, localhost. mailto:, tel:, kotwice i pobieranie plików zostają bez zmian. */
(function () {
  'use strict';
  function wewn(h) {
    h = String(h || '').toLowerCase().replace(/\.$/, '');
    var cur = location.hostname.toLowerCase();
    return !h || h === cur || h === 'schpulawska.pl' || /\.schpulawska\.pl$/.test(h) || h === 'hosting.ovh.net' || /\.hosting\.ovh\.net$/.test(h) || h === 'localhost' || h === '127.0.0.1';
  }
  function zewn(a) {
    var href = (a.getAttribute('href') || '').trim();
    if (!href || /^(mailto:|tel:|sms:|javascript:|#)/i.test(href) || a.hasAttribute('download')) return false;
    var u; try { u = new URL(href, location.href); } catch (e) { return false; }
    if (u.protocol !== 'http:' && u.protocol !== 'https:') return false;
    return !wewn(u.hostname);
  }
  function popraw(a) {
    if (!a || a.nodeType !== 1 || !a.hasAttribute('href') || a.getAttribute('target') || !zewn(a)) return;
    a.setAttribute('target', '_blank');
    var rel = (a.getAttribute('rel') || '').split(/\s+/).filter(Boolean);
    if (rel.map(function (t) { return t.toLowerCase(); }).indexOf('noopener') < 0) rel.push('noopener');
    a.setAttribute('rel', rel.join(' '));
  }
  function wszystkie(root) {
    if (!root || !root.querySelectorAll) return;
    [].forEach.call(root.querySelectorAll('a[href]'), popraw);
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', function () { wszystkie(document); });
  else wszystkie(document);
  // linki dodane później: przed kliknięciem (także środkowym przyciskiem i menu kontekstowym)
  ['click', 'auxclick', 'contextmenu', 'keydown'].forEach(function (typ) {
    document.addEventListener(typ, function (e) {
      var t = e.target;
      if (t && t.nodeType !== 1) t = t.parentElement;
      var a = t && t.closest ? t.closest('a[href]') : null;
      if (a) popraw(a);
    }, true);
  });
  // oraz od razu po wstawieniu do strony
  if (window.MutationObserver) {
    new MutationObserver(function (list) {
      list.forEach(function (m) {
        [].forEach.call(m.addedNodes, function (n) {
          if (n.nodeType !== 1) return;
          if (n.matches && n.matches('a[href]')) popraw(n);
          wszystkie(n);
        });
      });
    }).observe(document.documentElement, { childList: true, subtree: true });
  }
  window.SCHLinkiZewnetrzne = { popraw: popraw, wszystkie: wszystkie };
})();
