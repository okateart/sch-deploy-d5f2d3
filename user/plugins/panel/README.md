# Panel redaktora (/panel)

Prosty panel dla osób bez wiedzy technicznej: dodawanie kazań/serii, aktualności, wydarzeń i edycja podstron lokalizacji. Zapisuje do tych samych plików stron co Admin2.

Pełny opis, bezpieczeństwo i zakładanie konta redaktora: `user/themes/schpulawska/README-lokalizacje.md`, rozdział 6.

Ustawienia: `panel.yaml` (adres, lokalizacje, limity zdjęć, blokada logowania). Uprawnienia (`permissions.yaml`): `panel.edytor` (dostęp do panelu) oraz `panel.historia` (dział „Historia zmian”: kto, co i kiedy zmieniał, porównanie wersji i przywracanie). Historii nie widać bez tego uprawnienia — nawet administrator z `admin.super` jej nie dostaje automatycznie. W Admin2: Użytkownicy → wybrane konto → uprawnienie „Historia zmian w panelu”. Dziennik jest w `user/data/panel-historia/` (poza Gitem, wdrożenie go nie kasuje).
