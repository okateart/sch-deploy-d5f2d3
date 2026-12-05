# Panel redaktora (/panel)

Prosty panel dla osób bez wiedzy technicznej: dodawanie kazań/serii, aktualności, wydarzeń i edycja podstron lokalizacji. Zapisuje do tych samych plików stron co Admin2.

Pełny opis, bezpieczeństwo i zakładanie konta redaktora: `user/themes/schpulawska/README-lokalizacje.md`, rozdział 6.

Ustawienia: `panel.yaml` (adres, lokalizacje, limity zdjęć, blokada logowania). Uprawnienia (`permissions.yaml`): `panel.edytor` (dostęp do panelu) oraz `panel.historia` (dział „Historia zmian”: kto, co i kiedy zmieniał, porównanie wersji i przywracanie). Historii nie widać bez tego uprawnienia — nawet administrator z `admin.super` jej nie dostaje automatycznie. W Admin2: Użytkownicy → wybrane konto → uprawnienie „Historia zmian w panelu”. Dziennik jest w `user/data/panel-historia/` (poza Gitem, wdrożenie go nie kasuje).

## Układ edycji, archiwum, zegar, galeria
- **Układ:** panel jest na całą szerokość okna. Na ekranie ≥ 900 px formularz i podgląd dzieli przesuwany rozdzielacz (mysz, dotyk, strzałki/Home/End, dwuklik lub Enter = domyślnie); szerokość i przełącznik „Podgląd: włączony/wyłączony” są pamiętane w przeglądarce (`panel-pv-szerokosc`, `panel-pv-wlaczony`). Poniżej 900 px są zakładki „Formularz / Podgląd”. Podgląd ma przełącznik urządzenia (Telefon 390 / Tablet 820 / Komputer 1366 px; `panel-pv-urzadzenie`) – ramka ma prawdziwą szerokość i jest skalowana CSS-em. W podglądzie nie ma paska audio (flaga `SCH_PREVIEW`, brak Media Session i wznawiania z localStorage).
- **Aktualności – status:** pole nagłówka `archiwum: true` = „Archiwum”. Takiego wpisu nie ma na stronie (karuzela, lista, kanały JSON, ICS); adres `?w=<wpis>` daje 404 i `noindex`. W panelu zakładki „Aktualne / Archiwum / Kosz” z licznikami; „Do archiwum / Przywróć z archiwum” jednym kliknięciem; „Usuń” pyta w oknie dialogowym i przenosi wpis do `user/data/panel-kosz/` (zakładka „Kosz”, „Przywróć” odkłada go do archiwum). Zmiany trafiają do Historii zmian. Uwaga: w repozytorium nie ma mapy witryny (sitemap) – gdy powstanie, ma korzystać z `Tresci::aktualnosci()`.
- **Zegar:** górna belka pokazuje czas Europe/Warsaw (liczony w przeglądarce) i rozwija miesięczny kalendarz (poniedziałek pierwszy, święta państwowe, Wigilia od 2025).
- **Galeria:** karty pokazują wymiary, proporcje i rozmiar pliku (`Galeria::proporcje()`), filtr poziome/pionowe/kwadratowe; po najechaniu myszą (po ~250 ms) pełny, nieprzycięty podgląd (`/panel/galeria/pelny/<id>`), na dotyku ikona oka lub długie przytrzymanie.
