/* Filtry listy małych grup: cztery rozwijane listy (obszar, dzień, miejsce, dla kogo).
   Przy każdej opcji liczba grup pasujących do pozostałych wybranych filtrów; opcje z 0 są wyłączone. */
(function () {
  var root = document.querySelector("[data-grupy]");
  if (!root) return;
  var cards = Array.prototype.slice.call(root.querySelectorAll(".gcard"));
  var empty = root.querySelector(".grupy-empty");
  var countEl = root.querySelector(".g-count");
  var clearBtn = root.querySelector(".g-clear");
  var sels = Array.prototype.slice.call(root.querySelectorAll("[data-filter-sel]"));
  var total = cards.length;
  var KEYS = ["obszar", "dzien", "miejsce", "typ"];
  var state = { obszar: "", dzien: "", miejsce: "", typ: "" };

  sels.forEach(function (s) {
    Array.prototype.forEach.call(s.options, function (o) { o.setAttribute("data-label", o.textContent); });
  });

  function match(card, key, val) {
    if (!val) return true;
    return (card.getAttribute("data-" + key) || "").split("|").indexOf(val) !== -1;
  }
  function matchAll(card, skip) {
    for (var i = 0; i < KEYS.length; i++) if (KEYS[i] !== skip && !match(card, KEYS[i], state[KEYS[i]])) return false;
    return true;
  }
  function active() { return KEYS.some(function (k) { return !!state[k]; }); }

  function updateOptions() {
    sels.forEach(function (s) {
      var key = s.getAttribute("data-filter-sel");
      var pool = cards.filter(function (c) { return matchAll(c, key); });
      Array.prototype.forEach.call(s.options, function (o) {
        var n = o.value ? pool.filter(function (c) { return match(c, key, o.value); }).length : pool.length;
        o.textContent = o.getAttribute("data-label") + " (" + n + ")";
        o.disabled = !!o.value && n === 0 && s.value !== o.value;
      });
      s.classList.toggle("is-set", !!s.value);
    });
  }

  function apply() {
    cards.forEach(function (c) { c.hidden = !matchAll(c, null); });
    var n = cards.filter(function (c) { return !c.hidden; }).length;
    if (countEl) {
      countEl.textContent = !active() ? (n === 1 ? "1 grupa na liście" : n + " grup na liście")
        : (n === 1 ? "1 grupa" : n + " grup") + " z " + total + " na liście";
    }
    if (empty) empty.hidden = n !== 0;
    if (clearBtn) clearBtn.hidden = !active();
    updateOptions();
  }

  sels.forEach(function (s) {
    s.addEventListener("change", function () { state[s.getAttribute("data-filter-sel")] = s.value; apply(); });
  });
  if (clearBtn) clearBtn.addEventListener("click", function () {
    KEYS.forEach(function (k) { state[k] = ""; });
    sels.forEach(function (s) { s.value = ""; });
    apply();
    if (sels[0]) sels[0].focus();
  });
  // przeglądarka może przywrócić wybór po „Wstecz”
  sels.forEach(function (s) { state[s.getAttribute("data-filter-sel")] = s.value; });
  apply();
})();
