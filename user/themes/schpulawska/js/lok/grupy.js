/* Filtry listy małych grup (dzień, miejsce, obszar, typ). */
(function () {
  var root = document.querySelector("[data-grupy]");
  if (!root) return;
  var cards = Array.prototype.slice.call(root.querySelectorAll(".gcard"));
  var empty = root.querySelector(".grupy-empty");
  var countEl = root.querySelector(".g-count");
  var total = cards.length;
  var state = { obszar: "", dzien: "", miejsce: "", typ: "" };

  function pressed(group, value) {
    root.querySelectorAll('[data-filter="' + group + '"]').forEach(function (btn) {
      var on = (btn.getAttribute("data-value") || "") === value;
      btn.setAttribute("aria-pressed", on ? "true" : "false");
    });
  }

  function visibleCount() {
    return cards.filter(function (c) { return !c.hidden; }).length;
  }

  function updateCount() {
    var n = visibleCount();
    if (countEl) {
      if (n === total && !state.obszar && !state.dzien && !state.miejsce && !state.typ) {
        countEl.textContent = n === 1 ? "1 grupa na liście" : n + " grup na liście";
      } else {
        countEl.textContent = (n === 1 ? "1 grupa" : n + " grup") + " z " + total + " na liście";
      }
    }
    if (empty) empty.hidden = n !== 0;
  }

  function match(card, key, val) {
    if (!val) return true;
    var raw = card.getAttribute("data-" + key) || "";
    if (key === "typ" || key === "obszar" || key === "dzien" || key === "miejsce") {
      return raw.split("|").indexOf(val) !== -1;
    }
    return raw === val;
  }

  function apply() {
    cards.forEach(function (c) {
      c.hidden = !(match(c, "obszar", state.obszar) && match(c, "dzien", state.dzien) && match(c, "miejsce", state.miejsce) && match(c, "typ", state.typ));
    });
    updateCount();
  }

  root.addEventListener("click", function (e) {
    var btn = e.target.closest("[data-filter]");
    if (!btn || !root.contains(btn)) return;
    var group = btn.getAttribute("data-filter");
    var value = btn.getAttribute("data-value") || "";
    if (state[group] === value) value = "";
    state[group] = value;
    pressed(group, value);
    apply();
  });

  var more = root.querySelector(".g-more-filters");
  function syncMore() {
    if (!more) return;
    if (window.matchMedia("(min-width: 800px)").matches) more.open = true;
  }
  syncMore();
  window.addEventListener("resize", syncMore);

  apply();
})();

