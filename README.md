# sch-deploy-d5f2d3

Pliki wdrożeniowe testowej strony Grava (Społeczność Chrześcijańska Puławska) dla hostingu OVH.
Wdrożenie Git kopiuje je do katalogu `www`, na którym stoi już zainstalowany Grav 2.x z panelem Admin.

- `user/themes/schpulawska/` – motyw portalu (strona wyboru lokalizacji Mokotów / Ursynów).
- `user/pages/01.home/default.md` – strona główna; treści (kafle, godziny, linki do mediów, stopka) są w nagłówku strony (`header.portal`) i edytuje się je w panelu Admin.
- `user/pages/02.typography/default.md` – ukrywa przykładową stronę z instalacji Grava.
- `user/config/system.yaml` – minimalna konfiguracja: `pages.theme: schpulawska`.
- `.htaccess` – reguły Grava + HTTP Basic auth na czas testów (poza `/admin` i `/api`).
- `.htpasswd` – hash hasła Basic auth (bcrypt; jawne hasło nie jest w repozytorium).
- `robots.txt` – `Disallow: /` na czas testów.

Repozytorium nie zawiera haseł ani danych kont (`user/accounts`, `user/data`, `user/config/security.yaml` nie są śledzone).
