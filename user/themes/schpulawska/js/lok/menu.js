/* Menu: hamburger, mega-menu, akordeon, klawiatura, Esc, kliknięcie poza. Wspólne dla wszystkich stron. */
(function () {
  function $(id) { return document.getElementById(id); }
  // menu: hamburger, mega-menu, akordeon, klawiatura, Esc, kliknięcie poza
  var burger = document.querySelector('.burger'), menu = $('menu');
  var mq = window.matchMedia('(min-width: 1200px)');
  var hoverTimer;
  function closeSubs() {
    document.querySelectorAll('.has-sub.open').forEach(function (el) {
      el.classList.remove('open');
      var b = el.querySelector('.sub-btn');
      if (b) b.setAttribute('aria-expanded', 'false');
    });
  }
  function openSub(el) {
    document.querySelectorAll('.has-sub.open').forEach(function (other) {
      if (other !== el) { other.classList.remove('open'); other.querySelector('.sub-btn').setAttribute('aria-expanded', 'false'); }
    });
    el.classList.add('open');
    el.querySelector('.sub-btn').setAttribute('aria-expanded', 'true');
  }
  function placeMenu() {
    if (mq.matches) { menu.style.top = ''; menu.style.bottom = ''; return; }
    menu.style.top = document.getElementById('top').getBoundingClientRect().bottom + 'px';
    menu.style.bottom = '0px';
  }
  function closeBurger() {
    menu.classList.remove('open');
    burger.setAttribute('aria-expanded', 'false');
    document.body.classList.remove('menu-lock');
    closeSubs();
  }
  burger.addEventListener('click', function (e) {
    e.stopPropagation();
    if (menu.classList.contains('open')) closeBurger();
    else { placeMenu(); menu.classList.add('open'); burger.setAttribute('aria-expanded', 'true'); document.body.classList.add('menu-lock'); }
  });
  window.addEventListener('resize', function () { if (menu.classList.contains('open')) placeMenu(); });
  var openedAt = 0;
  var _openSub = openSub;
  openSub = function (el) { _openSub(el); openedAt = Date.now(); };
  document.querySelectorAll('.sub-btn').forEach(function (btn) {
    btn.addEventListener('click', function (e) {
      e.stopPropagation();
      var wrap = btn.closest('.has-sub');
      if (wrap.classList.contains('open')) {
        if (Date.now() - openedAt < 400) return; // klik zaraz po hover nie zamyka
        closeSubs();
      } else openSub(wrap);
    });
  });
  document.querySelectorAll('.has-sub').forEach(function (el) {
    el.addEventListener('mouseenter', function () {
      if (!mq.matches) return;
      clearTimeout(hoverTimer);
      openSub(el);
    });
    el.addEventListener('mouseleave', function () {
      if (!mq.matches) return;
      hoverTimer = setTimeout(function () { if (!el.contains(document.activeElement)) closeSubs(); }, 180);
    });
  });
  document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    var open = document.querySelector('.has-sub.open');
    if (open) { closeSubs(); open.querySelector('.sub-btn').focus(); return; }
    if (menu.classList.contains('open')) { closeBurger(); burger.focus(); }
  });
  document.addEventListener('click', function (e) {
    if (e.target.closest('.menu') || e.target.closest('.burger')) return;
    closeSubs();
    if (!mq.matches && menu.classList.contains('open')) closeBurger();
  });
  menu.addEventListener('click', function (e) {
    var a = e.target.closest('a');
    if (!a) return;
    var href = a.getAttribute('href') || '';
    if (href === '#') e.preventDefault();
    if (!mq.matches) closeBurger();
    else closeSubs();
  });

})();
