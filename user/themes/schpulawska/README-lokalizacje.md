# Strony lokalizacji (Mokotów, później Ursynów) – motyw `schpulawska`

Ten dokument opisuje stronę **mokotow.schpulawska.pl** zbudowaną w Gravie 2.2 (panel Admin2) na podstawie zatwierdzonej makiety `mockups-v5/mokotow`.
Portal (`01.home`, szablon `portal`) działa jak dotąd. Nowe pliki są w osobnych katalogach i nie nadpisują plików, które istnieją tylko na serwerze.

## 1. Jak to jest zbudowane

| Co | Gdzie | Uwagi |
|---|---|---|
| Strona lokalizacji (główna Mokotowa) | `user/pages/10.mokotow/lokalizacja.md` | Wszystkie ustawienia tej lokalizacji: adresy, godziny, transmisja, Poradnia, pastorzy, media społecznościowe, **całe menu**. Admin2 → Strony → Mokotów (zakładki). |
| Podstrony Mokotowa | `user/pages/10.mokotow/NN.nazwa/tresc.md` | 36 stron przeniesionych ze starej witryny (szablon „Treść”). Ukryte w menu Grava; menu strony buduje się z ustawień „Menu”. |
| Nauczanie, Seria, Aktualności, Kalendarz | `10.mokotow/01.nauczanie`, `…/seria`, `02.aktualnosci`, `03.kalendarz` | Widoki. Treść pochodzi ze wspólnej bazy. |
| **Wspólna baza treści** | `user/pages/90.wspolne/` (niewidoczna, bez własnego adresu) | `01.kazania` (serie kazań), `02.aktualnosci`, `03.wydarzenia`. Każdy wpis ma pole **„Gdzie pokazać”**: *razem* (domyślnie) / *tylko Mokotów* / *tylko Ursynów*. |
| Logika | `classes/Tresci.php`, `schpulawska.php` | Filtrowanie po lokalizacji, rozwijanie wydarzeń powtarzanych, pobieranie playlist YouTube, kanał JSON, `noindex`. |
| Szablony | `templates/lokalizacja|nauczanie|seria|aktualnosci|kalendarz|tresc.html.twig`, `templates/partials/lok/*` | `partials/lok/base.html.twig` – nagłówek, menu, stopka. |
| Wygląd | `css/lok.css`, `css/lok-teaching.css` (z makiety), `css/lok-strony.css` (podstrony), `js/lok/*.js` | Wersjonowanie plików `?v=` (asset_ver) – po zmianie pliku przeglądarki pobiorą nową wersję. |
| Formularze w Admin2 | `blueprints/*.yaml` | Wszystkie etykiety i podpowiedzi po polsku. |
| Prosty panel redaktora | `user/plugins/panel/` → adres **/panel** | Patrz rozdział 6. |

Zasady:
- Nic, co zależy od lokalizacji, nie jest wpisane w szablonach – wszystko jest w `lokalizacja.md` (Admin2: Strony → Mokotów).
- Stopka „Website: okate.art” jest wpisana na stałe w `partials/lok/base.html.twig` i **nie da się jej zmienić w panelu**.
- `noindex`: jeden przełącznik `noindex: true` w `schpulawska.yaml` (Admin2 → Motywy → schpulawska). Włącza meta `robots noindex,nofollow`, nagłówek `X-Robots-Tag` i pasek „Wersja testowa”. Wyłączyć dopiero przy publicznym starcie.
- Aktualności na stronie głównej: **wyróżniona** (przełącznik „Wyróżnij”) jest pokazana osobno u góry sekcji, pod nią **karuzela** małych kart (patrz „Strona główna lokalizacji”). „Pokaż na stronie głównej” decyduje, czy wpis trafia do karuzeli.
- **Minione wydarzenia** (ustawienie lokalizacji: /panel → Kalendarz → „Ustawienia kalendarza na stronie” → „Pokaż minione wydarzenia w kalendarzu”; także Admin2 → Strony → Mokotów → zakładka „Lokalizacja”. Gdy nigdy nie ustawiono: **Mokotów włączone** od 25.12.2026, inne lokalizacje wyłączone):
  - wyłączone: lista „Najbliższe wydarzenia”, siatka kalendarza (zaczyna się od bieżącego miesiąca, nie da się cofnąć) i kanał `wydarzenia.json` zawierają tylko wydarzenia, które trwają lub dopiero będą; porównanie z bieżącą godziną serwera (Europe/Warsaw), więc wydarzenie z dzisiejszego ranka znika po jego zakończeniu; dane minionych wydarzeń nie trafiają nawet do kodu strony;
  - włączone: siatka pozwala przejść do poprzednich miesięcy (2 miesiące wstecz), a minione terminy są **przygaszone do 50% krycia** (paski na komputerze, kropki na telefonie); lista „Najbliższe” nadal pokazuje tylko przyszłe;
  - wydarzenie powtarzane bez daty końca nigdy nie „mija”; z datą „powtarzaj do” mija po tym dniu;
  - w `/panel` minione wydarzenia są w osobnej, zwiniętej sekcji „Minione wydarzenia (N)” pod listą wydarzeń (można je poprawić lub – własne – usunąć).
  - Do 3.12.2026 (wersja wcześniejsza) lista „Najbliższe” pomijała minione dopiero w przeglądarce, siatka pokazywała 2 miesiące wstecz bez wyszarzenia, a kanał JSON liczył od północy i przyjmował dowolne `od`.
- Kalendarz (osobna strona `/kalendarz`): siatka miesiąca **bez zdjęć** (kolorowe paski z godziną i tytułem, na telefonie kropki) + karty najbliższych wydarzeń; zdjęcie, godzina, miejsce i opis dnia pokazują się w dymku (patrz „Kalendarz: dymek dnia i filtr lokalizacji”). Wydarzenie może się powtarzać (co tydzień / 2 tygodnie / miesiąc), mieć datę końca i listę dni pominiętych (np. święta).
- Poradnia: pełna podstrona `/mokotow/poradnia` i pozycja w menu (bloku Poradni na stronie głównej już nie ma).

## 2. Edycja – krótko dla redaktora

- **Najprościej:** `/panel` (rozdział 6) – kafelki „Dodaj kazanie/serię”, „Dodaj aktualność”, „Dodaj wydarzenie”, „Edytuj strony”.
- **Pełny panel (opiekun strony):** `/admin` → Strony.
  - *Wspólne → Aktualności / Wydarzenia / Kazania* – dodawanie wpisów („+” w danym folderze, szablon dobiera się sam).
  - *Mokotów* – zakładki: Strona główna – góra, Transmisja, Nagłówki sekcji, Wygląd, O nas i kontakt, Media społecznościowe, **Menu**, Lokalizacja.
  - *Mokotów → podstrony* – teksty stron (O nas, Nabożeństwa, Małe grupy…).
- Seria kazań: wystarczy nazwa, okładka i **link do playlisty YouTube**. Tytuły, daty i miniatury kazań strona pobiera sama (rozdział 5). Ręcznie można dopisać kaznodzieję, tekst biblijny, opis do dymka albo nagranie spoza playlisty – wpis ręczny z tym samym filmem ma pierwszeństwo.
- Wpisy z przełącznikiem **„Przykład”** (zakładka Opcje) to dane przykładowe – na stronie mają plakietkę „PRZYKŁAD”. Usuń lub zamień przed startem.

## 3. Dane startowe – co jest prawdziwe, a co przykładowe

Prawdziwe (ze starej witryny / makiety):
- 36 podstron z pełnymi tekstami, nagłówkami, linkami i zdjęciami (mapa niżej);
- 64 aktualności/projekty (58 projektów + 6 wpisów), 6 z nich na stronie głównej z tytułami i zdjęciami z makiety;
- 47 serii kazań z makiety (opisy, okładki, lata), 169 linków mp3 dopasowanych z archiwum schpulawska.pl;
- wydarzenia cykliczne z makiety – prawdziwe terminy do ok. 10–13.12.2026;
- dane lokalizacji: adresy, godziny, biuro, telefony Poradni, pastorzy (Zbyszek Tarkowski, Lesław Jakubowski), media społecznościowe, menu jak w makiecie.

Przykładowe (do sprawdzenia/zamiany):
- 10 serii oznaczonych „Przykład” (`przyklad-2022-…`, `przyklad-2023-…`, `przyklad-2024-…`, `przyklad-2025-…`, `kazdy-potrzebuje-chrystusa`, `dotknieci-swietoscia`) oraz przykładowe kazania w serii „Kwestia życia” (tytuły, czasy, cytaty z makiety);
- 45 serii ma opis z makiety oznaczony `opis_przyklad` (makieta nie miała prawdziwych opisów);
- aktualność „Świąteczna Pomocna Torba” (wyróżniona, tekst przykładowy);
- wydarzenia: Wieczór kolęd 19.12, Nabożeństwo świąteczne 25.12, Modlitwa na koniec roku 31.12, Dzień wspólnoty 17.01.2027, Nabożeństwo niedzielne Ursynów; powtórzenia wydarzeń cyklicznych po ok. 13.12.2026 (do 25.02.2027) są przedłużeniem z makiety;
- playlista serii „Kwestia życia” (`PLMkbKq-E9SMU`) ma krótki identyfikator, ale działa (sprawdzone 3.12.2026 – RSS zwraca kazania). Pozostałe serie z makiety nie mają playlist – można je dopisać.

## 4. Kanał JSON dla aplikacji (Bot Edi)

Adresy (GET, bez logowania, CORS `*`, cache 5 min, UTF-8):

```
/api-feed/aktualnosci.json?lokalizacja=mokotow|ursynow
/api-feed/kazania.json?lokalizacja=mokotow|ursynow
/api-feed/wydarzenia.json?lokalizacja=mokotow|ursynow[&od=RRRR-MM-DD][&do=RRRR-MM-DD]
```

- Wspólne pola odpowiedzi: `lokalizacja`, `nazwa`, `wygenerowano` (ISO 8601, strefa Europe/Warsaw), `typ`.
- `aktualnosci` → `wpisy[]`: `id, tytul, data, wstep, tresc_html, obraz (pełna grafika, oryginalne proporcje), miniatura (kwadrat 800×800, przycięcie bez rozciągania), wyroznij, na_glownej, gdzie, link (adres na stronie lokalizacji), przycisk, przyklad`.
- `kazania` → `serie[]` (format makiety, klucze angielskie jak w `teaching-data.js`): `id, title, year, cover, coverThumb, desc, playlist, current, count, speakers, passages, sermons[] {title, preacher, date, passage, dur, url, thumb, mp3, opis}`; kolejność: aktualna seria, potem najnowsze.
- `wydarzenia` → `wydarzenia[]` – każde wystąpienie osobno: `id (slug@data), wydarzenie, tytul, poczatek, koniec, miejsce, opis, obraz, gdzie, przyklad, link`. Domyślnie od TERAZ na 3 miesiące (trwające i przyszłe; zakończone dziś wydarzenia już się nie pojawiają); maksymalnie 18 miesięcy. Parametr `od` z datą z przeszłości jest ignorowany (zakres zawsze zaczyna się od teraz) – ustawienie „Pokaż minione wydarzenia w kalendarzu” dotyczy tylko siatki na stronie.
- Filtr lokalizacji: wpisy „razem” + wpisy danej lokalizacji (+ wydarzenia innej lokalizacji, jeśli w ustawieniach lokalizacji włączono „Pokazuj też wydarzenia z…”).
- Gdy noindex jest włączony, odpowiedź ma `X-Robots-Tag: noindex`. Nagłówek `X-Feed-Warning` oznacza, że część danych miała błędne znaki i została poprawiona.

## 5. YouTube – jak działa i ograniczenia

- Serwer pobiera publiczny kanał RSS playlisty `https://www.youtube.com/feeds/videos.xml?playlist_id=…` (curl, limit 4 s).
- Wynik jest zapisywany w `user/data/youtube-cache/` na 1 godzinę (`youtube.cache_godziny` w ustawieniach motywu). Gdy RSS YouTube nie odpowiada, lista jest pobierana ze strony playlisty; po błędzie kolejna próba za 15 min, a strona pokazuje ostatnią zapisaną wersję (albo tylko wpisy ręczne).
- Ograniczenia RSS YouTube: **tylko 15 najnowszych filmów** playlisty, **brak czasu trwania i kaznodziei**, opis = opis filmu. Starsze kazania i kaznodzieję trzeba dopisać ręcznie (pole „Kazania” w serii).
- Transmisja na żywo: odtwarzacz osadzony z kanału (`UCYvnBTwMHCd87F-2RoGn81w`) w ustalonym oknie czasowym (niedziela 10:00–12:00) – bez pobierania danych przez serwer.
- Wyłączenie pobierania: `youtube.wlaczone: false` (motyw) albo „Pobieraj z YouTube” = nie w danej serii.

## 6. Panel redaktora `/panel`

Osobna, prosta strona do wprowadzania treści – wtyczka `user/plugins/panel` (PHP, bez Node, bez SSH). Zapisuje do tych samych plików `.md` co Admin2, więc oba panele widzą te same wpisy.

Co ma redaktor:
- kafelki: **Dodaj kazanie lub serię** (nowa seria z playlistą albo kazanie do istniejącej serii), **Dodaj aktualność**, **Dodaj wydarzenie**, **Edytuj strony** (podstrony Mokotowa, np. Poradnia);
- listę **swoich wpisów** z „Edytuj” i „Usuń” oraz listę pozostałych wpisów (tylko edycja);
- **sortowanie** list (lista rozwijana „Sortuj”, działa na telefonie, wybór zapamiętany w sesji i w adresie `?sort=`): domyślnie / ostatnio edytowane (najnowsze, najstarsze) / nazwa A–Z, Z–A; przy stronach i wpisach widać datę ostatniej edycji; minione wydarzenia są w osobnej sekcji „Minione wydarzenia”;
- formularze po polsku z podpowiedziami: „Gdzie pokazać” (duże pola wyboru, domyślnie „razem”), „Wyróżnij”, kalendarz do wyboru daty, godziny, wgrywanie zdjęcia z podglądem (JPG/PNG/WEBP do 12 MB, duże zdjęcia zmniejszane do 2000 px), prosty pasek formatowania, komunikat „Zapisano”, zrozumiałe błędy, ostrzeżenie przed wyjściem bez zapisu; działa na telefonie.

Bezpieczeństwo:
- logowanie kontem Grava; wpuszcza tylko konta z uprawnieniem **`panel.edytor`** (albo administratora);
- token CSRF w każdym formularzu, nowa sesja po zalogowaniu, wylogowanie tylko przyciskiem (POST);
- 5 nieudanych logowań z jednego IP → blokada na 15 minut (`user/data/panel/`);
- nagłówki: `X-Frame-Options: DENY`, `Content-Security-Policy`, `Cache-Control: no-store`, `X-Robots-Tag: noindex`;
- brak linków do `/admin`; redaktor nie zmienia ustawień, wtyczek, menu, stopki ani strony głównej lokalizacji;
- edytuje wyłącznie wpisy w `90.wspolne` i strony z szablonem „Treść” w `/mokotow` (lista w `panel.yaml` → `lokalizacje`);
- usuwać może tylko własne wpisy; usunięty wpis trafia do `user/data/panel-kosz/` (opiekun może go przywrócić, przenosząc katalog z powrotem).

**Jak założyć konto redaktora** (opiekun strony, w `/admin`):
1. Użytkownicy → „+ Dodaj”: nazwa użytkownika (małe litery), e-mail, imię i nazwisko, hasło (min. 8 znaków, w tym cyfra, mała i wielka litera).
2. W uprawnieniach (Access) zaznacz tylko **Panel redaktora → Redaktor** (`panel.edytor`) oraz *Site → Login*. **Nie** zaznaczaj `admin.*` ani `api.*` – wtedy konto nie wejdzie do `/admin`.
3. Status: Enabled → Zapisz. Przekaż redaktorowi adres `https://…/panel`, login i hasło (osobnym kanałem).

Ręcznie (plik `user/accounts/<login>.yaml`):
```yaml
state: enabled
email: redaktor@example.pl
fullname: 'Imię Nazwisko'
hashed_password: '<wynik password_hash() w PHP>'
access:
  site: { login: true }
  panel: { edytor: true }
```

### Kalendarz: dymek dnia i filtr lokalizacji (`/kalendarz`)

- **Siatka bez zdjęć.** Dzień z wydarzeniami ma biały kafelek i paski (desktop: do 2 pasków + „+N więcej”) albo kolorowe kropki (telefon). Zdjęcie wydarzenia jest tylko w dymku.
- **Dymek dnia** (zdjęcie 16:9, tytuł, godzina–godzina, miejsce, etykieta wspólne/tylko, opis skrócony do ~150 znaków, przycisk „Szczegóły →” otwierający pełne okno):
  - desktop: po **najechaniu myszą** na dzień (po ~0,1 s), po **fokusie z klawiatury** (Tab na dzień), kliknięcie przypina dymek; zamknięcie: zjechanie myszą, kliknięcie obok lub **Esc**. Dymek ma pozycję `fixed` i jest przestawiany tak, by nie wychodził poza ekran (z prawej, a jak brak miejsca – z lewej, a gdy i tego brak – pod/nad dniem); przy przewijaniu podąża za dniem, przy wielu wydarzeniach ma własne przewijanie;
  - **telefon / ekran dotykowy** (szerokość < 720 px lub brak hovera): dotknięcie dnia pokazuje **panel pod siatką** (zdjęcie obok tekstu), bez dymku – nic nie wychodzi poza ekran; dotknięcie tego samego dnia zamyka panel;
  - dostępność: każdy dzień z wydarzeniami to przycisk z `aria-label` („czwartek, 17 grudnia 2026: 2 wydarzenia: …”), `aria-expanded`, panel ma `aria-live`; legenda kolorów pod siatką.
- **Oznaczenie wspólne / osobne:** czerwony pasek/kropka = wspólne (Mokotów + Ursynów), szary = tylko ta lokalizacja, niebieski = tylko druga lokalizacja (legenda pod siatką; w dymku i na liście dodatkowo etykieta „Mokotów + Ursynów” / „Tylko Ursynów”).
- **Filtr „Wszystkie / Mokotów / Ursynów”** (przyciski w stylu motywu – trzy rogi zaokrąglone, jeden ostry; `aria-pressed`) filtruje po stronie przeglądarki **jednocześnie** siatkę, listę „Najbliższe wydarzenia” i dymki. „Mokotów” = wspólne + tylko Mokotów, „Ursynów” = wspólne + tylko Ursynów, „Wszystkie” = wszystko, co strona dostała. Domyślnie „Wszystkie” (czyli dokładnie to, na co pozwala ustawienie lokalizacji).
- **Kiedy filtr jest widoczny:** serwer wysyła do przeglądarki tylko wydarzenia „wspólne” i własne, a wydarzenia **drugiej** lokalizacji tylko wtedy, gdy w `lokalizacja.md` (Admin2: „Pokazuj też wydarzenia z innej lokalizacji”) jest `pokazuj_wydarzenia_z: ursynow` (na Mokotowie) / `mokotow` (na Ursynowie). Skrypt pokazuje filtr tylko wtedy, gdy w danych **są** wydarzenia drugiej lokalizacji. Gdy ustawienie jest wyłączone (domyślnie) albo drugiej lokalizacji nie ma żadnych wydarzeń, filtr jest ukryty – nie ma czego filtrować, a dane innej lokalizacji **nie opuszczają serwera** (nie ma ich w kodzie strony ani w `wydarzenia.json` danej lokalizacji). Filtr tego nie obchodzi – nie da się nim „odsłonić” ukrytych wydarzeń.
- Zmiany w kodzie: `js/lok/site.js` (logika), `templates/partials/lok/kalendarz.html.twig` (filtr, legenda, dymek, panel), style „dzień z wydarzeniami… dymek” w `css/lok.css`. Kanał `wydarzenia.json` i formularz wydarzeń w panelu bez zmian.

### Strona główna lokalizacji (`/mokotow`)

Układ od góry: hero (zdjęcie + hasło, paralaksa) → transmisja → kazania (najnowsze + karuzela ostatnich) → aktualności (wyróżniona + karuzela) → pas ze zdjęciem „Małe grupy” (paralaksa) → pas „Dla rodziny / Wesprzyj” (tło ze zdjęciem, paralaksa) → O nas i kontakt → media społecznościowe. **Poradni nie ma już na stronie głównej** (zob. niżej).

- **Hero**: hasło jest wyraźnie mniejsze niż dawniej (`clamp(1.75rem, 4.2vw, 3rem)`), obraz niższy (`min-height` 30–40 rem); plakietka → hasło (część wyróżniona w kolorze akcentu) → opis → przyciski → kafelki.
- **Karuzele (aktualności i ostatnie kazania)** – wspólny kod `js/lok/carousel.js`:
  - **pętla**: gdy kart jest więcej niż mieści się w rzędzie, lista jest powielana (kopie mają `aria-hidden`, linki `tabindex=-1`); po ostatniej karcie wraca pierwsza, a po zatrzymaniu przewijania pozycja jest po cichu przenoszona z kopii do oryginału (bez widocznego skoku). Strzałka „wstecz” z pierwszej karty prowadzi do ostatniej. Kropek jest tyle, ile kart.
  - **karty małe**: szerokość ok. **224 px** na desktopie (`min(14rem, 70%)`), na telefonie ok. 1,4 karty (widać następną); mniejsza typografia (tytuł 0,9 rem, opis 0,78 rem, 2 linie).
  - ręcznie: palec / trackpad (scroll-snap), strzałki, kropki, klawiatura (Tab po kartach przewija do aktywnej karty); `role="region"`, `aria-roledescription="karuzela"`, etykiety po polsku.
  - **automatycznie** (aktualności: domyślnie włączone, co **3 s** (od końca animacji; ustawienie `aktualnosci_interwal`, 2–30, domyślnie 3)): zawsze, gdy kart jest więcej niż widocznych; gdy wszystkie mieszczą się w rzędzie, nie ma czego przesuwać i strzałki/kropki są ukryte. Pauza: najechanie myszą, fokus z klawiatury (tylko `:focus-visible` – kliknięcie strzałki nie zatrzymuje przesuwania na stałe), dotknięcie, karuzela poza ekranem, karta przeglądarki w tle; po ręcznym przesunięciu przerwa ok. 2 interwałów. Przycisk **„Wstrzymaj / Odtwórz”** z napisem jest zawsze widoczny (WCAG 2.2.2).
  - **`prefers-reduced-motion`**: karuzela **nie jest wyłączana**, tylko uproszczona – karty zmieniają się **skokiem, bez animacji przewijania**, wolniej (min. 8 s), a przycisk „Wstrzymaj” jest widoczny. Dawny kod całkiem wyłączał wtedy przesuwanie (zob. diagnoza w raporcie z 3.12.2026: to najprawdopodobniejsza przyczyna, że u właściciela „karuzela stała”). Kto nie chce żadnego ruchu, wyłącza „Aktualności – przesuwaj same”.
  - ustawienia w `lokalizacja.md` → `sekcje`: `aktualnosci_liczba` (1–20, domyślnie 10; wyróżniona nie wlicza się), `aktualnosci_przesuwanie`, `aktualnosci_interwal` (3–30 s), `kazania_liczba` (1–16, **domyślnie 8**; najnowsze kazanie jest osobno i nie wlicza się), `kazania_przesuwanie` (domyślnie włączone – kazania przesuwają się same w pętli, jak aktualności). Admin2: zakładka „Nagłówki sekcji”; panel: `/panel/strona-glowna`.
- **Kazania**: blok „Najnowsze kazanie” jest wyraźnie mniejszy (miniatura ok. 20 rem, mniejszy tytuł i przyciski, mniejszy przycisk „play”), karty „Ostatnie kazania” to kompaktowa karuzela w pętli (8 kart domyślnie; na desktopie pasek kart, na telefonie przewijana lista). Dymki z opisem (`data-tip`) usunięto w 12/2026; przyciski mają jeden ostry róg.
- **Poradnia**: blok „Poradnia” (z opcjonalnymi przyciskami) został **usunięty ze strony głównej**. Poradnia ma własną podstronę `/mokotow/poradnia` i pozycję w menu głównym („Poradnia” → `poradnia`, link sprawdzony – działa). Dane `poradnia:` w `lokalizacja.md` **zostają w pliku bez zmian** (nic nie skasowano; zapis w panelu i w Admin2 ich nie rusza), ale nie są nigdzie wyświetlane; usunięto zakładkę „Poradnia” z Admin2 i sekcję „Poradnia” z formularza „Strona główna”. Treść podstrony Poradni edytuje się w `/panel` → „Edytuj strony”.
- **Paralaksa** (oryginalna strona miała LayerSlider z paralaksą 3D i dwa pasy `background-attachment: fixed`: baner „Poznawaj lepiej Boga… Znajdź grupę” ze zdjęciem IMG_4943 oraz pas „Kościół może być miejscem dla całej rodziny / Wesprzyj nas” ze zdjęciem ARW00789-2): odtworzona na **hero**, na pasie **„Małe grupy”** (`pas_grupy`, zdjęcie `pas-grupy.jpg`) i na pasie **„Dla rodziny / Wesprzyj”** (`rodzina.zdjecie`, `pas-rodzina.jpg`; zdjęcia z archiwum, 1920 px, JPEG q78). Technika: `js/lok/parallax.js` – bez bibliotek, `transform: translate3d` (GPU), tło jest większe od sekcji o dokładnie tyle, ile może się przesunąć; `IntersectionObserver` wybiera widoczne elementy, `requestAnimationFrame` je uaktualnia (współczynniki 0,2 / 0,22 / 0,18). **Wyłączona** (zdjęcie stoi, tło równe sekcji): `prefers-reduced-motion`, ekrany dotykowe (`pointer: coarse`, `hover: none`), ekrany węższe niż 900 px (iOS ignoruje `background-attachment: fixed`, a paralaksa na telefonach się szarpie), oraz gdy w ustawieniu „Efekt paralaksy” (`wyglad.paralaksa`, domyślnie tak; Admin2 → „Wygląd”, panel → „Strona główna” → „Wygląd”) wybrano „Nie”. Czytelność: na zdjęciach leży ciemna nakładka w kolorze palety (72–80 %), a tekst na pasie „Dla rodziny” leży na białych/ciemnych kartach.
- **Paleta akcentu** (`wyglad.paleta`, Admin2 „Wygląd” i panel „Strona główna”): czerwień Mokotowa zostaje **tylko** jako kolor lokalizacji – logo, główny przycisk w hero („Oglądaj online”, klasa `btn-brand`), plakietka lokalizacji, aktywny przełącznik Mokotów/Ursynów, kropka „na żywo” i ikona YouTube. Wszystkie pozostałe akcenty (linki, nagłówki sekcji, ikony, obramowania, hover, kropki karuzeli, filtry i chipy kalendarza, przyciski, tła gradientowe, nauczanie) używają zmiennych `--c`, `--c-dark`, `--c-soft`, `--c-night`, `--c2`, `--c-hi` ustawianych w `html[data-paleta="…"]` (`css/lok.css`). Warianty: **a** – ciepły grafit + piaskowe złoto (`#4A433D` / złoto `#B8924A`) – **zalecana i domyślna**, bo neutralny, ciepły grafit nie konkuruje z czerwienią logo, a złoto daje drobny, szlachetny akcent; **b** – głęboki granat/teal (`#1F5668` / `#3AA39A`); **c** – stonowana oliwka/szałwia (`#56674A` / `#A3B58D`); **czerwona** – dawny wygląd (wszystko czerwone). Podgląd bez zmiany ustawienia: `?paleta=a|b|c|czerwona` w adresie (np. `/mokotow/kalendarz?paleta=b`) – **tylko na wersji testowej** (włączony `noindex`) lub na localhost; na stronie docelowej parametr jest ignorowany. Kontrast (policzony): biały tekst na przycisku w kolorze akcentu 9,7:1 (A), 8,1:1 (B), 6,1:1 (C); tekst `--c-dark` na tle strony 11,5:1 (A), 10,3:1 (B), 7,9:1 (C); jasny akcent `--c-hi` na ciemnym tle > 11:1.
- **Kalendarz usunięty ze strony głównej** (siatka miesiąca i „Najbliższe wydarzenia”). Jest na osobnej stronie `/mokotow/kalendarz` i w menu („Kalendarz”). W motywie i treści nie było linków z kotwicą `#kalendarz` (menu i przyciski prowadziły od początku na `/kalendarz`); mimo to strona główna przekierowuje stary adres `/mokotow#kalendarz` na `/mokotow/kalendarz`. Kanał `wydarzenia.json` i formularz wydarzeń w panelu działają bez zmian. Strona główna nie ładuje już skryptu kalendarza (`site.js`) ani danych wydarzeń. Ustawienia `sekcje.kalendarz_tytul/opis` zostały usunięte (nagłówek strony kalendarza jest w jej własnym pliku).
- **Edycja w `/panel` → kafelek „Strona główna”** (`/panel/strona-glowna`): hasło (2 części), plakietka, opis, przycisk dojazdu, 3 kafelki z faktami, zdjęcie w tle + opis, nagłówki i opisy sekcji Kazania i Aktualności, liczba kart i przesuwanie karuzel, **Wygląd** (paleta akcentu, efekt paralaksy, pas „Małe grupy”: włącz/napis/nagłówek/przycisk), pas „Dla rodziny / Wesprzyj” (napisy), O nas (napisy). Zdjęcia pasów (`pas-grupy.jpg`, `pas-rodzina.jpg`) i link przycisku „Znajdź grupę” zmienia się w Admin2 („Wygląd”). Walidacja: wymagane hasło, liczba aktualności 1–20, liczba kazań 1–16, sekundy 3–30, paleta z listy, limity długości, znaczniki HTML są usuwane z pól zwykłych. Pozostałe ustawienia (menu, transmisja, linki przycisków, pastorzy, media społecznościowe, dane Poradni) zostają w Admin2 i **nie są ruszane** przy zapisie (sprawdzone na kopii: zapis zmienia w `lokalizacja.md` tylko klucze `sekcje` i `wyglad`, `poradnia` bez zmian).
- Stary tekst Poradni był Markdownem, po zapisie w panelu mógł być HTML-em; ponieważ blok jest już ukryty, nie ma to wpływu na stronę (szablon nadal ma funkcje `sch_is_html`, `sch_rich` do innych pól).


### Logo, galeria, karuzela i aktualności (uzupełnienie)

- **Logo Mokotowa** jest w nagłówku i w stopce (`theme/img/logo-mokotow.png`, alt „Puławska Mokotów”), link do strony głównej lokalizacji. Logo Ursynowa (`logo-ursynow.png`) jest zapisane w motywie i w galerii na później (gdy powstanie kopia lokalizacji). Favicon i `og:image` biorą się z logo.
- **Wspólna galeria** (`/panel/galeria`, pliki w `user/pages/90.wspolne/00.galeria/`): wgrywanie i usuwanie zdjęć; przy edycji aktualności, wydarzenia i serii jest „Wybierz z galerii” (plik jest kopiowany do folderu wpisu).
- **Karuzela** jedzie w czystej pętli (animacja `easeInOutCubic` ~700 ms, `requestAnimationFrame`; scroll-snap wyłączany na czas ruchu – dawne natywne `smooth` + snap zostawiało lukę i zatrzymywało na ostatniej karcie). Przerwa **3 s od końca animacji**. Przy `prefers-reduced-motion`: skok bez animacji, interwał min. 8 s. Po „Odtwórz” rusza w ciągu jednego cyklu.
- **Ostatnie kazania:** lista bierze wideo i nagrania audio (mp3) z datą; wcześniej tylko wideo YouTube, więc na głównej były tylko 4 odcinki „Kwestii życia” (1 wyróżnione + 3 w karuzeli). Domyślnie 8 pozycji, na desktopie widać **5** kart naraz, reszta przez przewijanie.
- **Aktualności:** pole „Widoczna do” przy wpisie i przełącznik „Ukrywaj na stronie głównej aktualności po terminie” (domyślnie tak). Wpisy bez daty terminu zostają. Podstrona Aktualności pokazuje wszystkie. Karty są ok. 280 px (4 w rzędzie na szerokim ekranie); zdjęcia mają `object-fit: cover` (bez rozciągania) w kadrze 4:3. Mniejszy górny odstęp sekcji.
- **Paralaksa** zostaje tylko na hero (subtelniejszy współczynnik 0,12). Pasy „Małe grupy” i „Dla rodziny” mają statyczne zdjęcie w tle – dwa sąsiadujące pasy z ruchem dawały „poszatkowane” zdjęcie z ostrą krawędzią.
- **Transmisja online** jest wyraźnie niższa (mniejszy padding, nagłówek, odliczacz i player max. 36 rem).
- Hasło hero jest mniejsze (`clamp(1.5rem, 3.4vw, 2.3rem)`). Akapit pod hasłem (`hero.opis`) jest pusty i nie jest renderowany, gdy nie ma treści; pole zostaje w panelu.

### Edytor tekstu (WYSIWYG) w panelu

Pola długich tekstów w `/panel` to prawdziwy edytor „jak w Wordzie” (TinyMCE 6.8.5, licencja MIT/GPL, **zainstalowany lokalnie** w `user/plugins/panel/assets/tinymce/` – bez CDN i bez zewnętrznych skryptów; zob. `LICENSE-NOTE.txt`). Przyciski są po polsku (`langs/pl.js`).

Gdzie jest edytor:
| Pole | Edytor | Uwagi |
|---|---|---|
| Treść strony (Edytuj strony) | pełny | zdjęcia, tabele, przyciski, mapa/film |
| Pełna treść aktualności | pełny | zdjęcia tylko przy edycji istniejącego wpisu (nowy: po pierwszym zapisie) |
| Opis wydarzenia, opis serii | skrócony | pogrubienie, kolory, emoji, listy, link |
| Wstęp strony, krótki opis na kartę, opis do dymka, opis kazania | zwykły tekst + przycisk „😊 Wstaw emoji” | te teksty czyta kod strony jako zwykły tekst (karty, dymki, wyszukiwarka, kanał JSON), więc bez kolorów |

Przyciski pełnego edytora: cofnij/ponów, styl akapitu (Akapit / Śródtytuł / Podtytuł / Mały podtytuł), pogrubienie, kursywa, podkreślenie, przekreślenie, **kolor tekstu**, **kolor tła (marker)**, **emoji**, wyrównanie, listy, link, „Przycisk” (zamienia zaznaczony link w przycisk), zdjęcie (wgrywanie z komputera/telefonu, wklejanie ze schowka), „Mapa / film” (wklej link z YouTube/Vimeo albo kod „Umieść mapę” z Google Maps), tabela, cytat, linia pozioma, usuń formatowanie. Paleta kolorów to kolory strony + kilka pastelowych teł; „Własny kolor” też działa.

Jak to jest zapisywane (zgodność wsteczna):
- Pliki zostają `.md`. Edytor otwiera treść **tak, jak Grav ją wyrenderował** (Markdown + HTML razem), a zapisuje czysty HTML. Stare strony i wpisy napisane w Markdownie otwierają się więc w edytorze poprawnie i po zapisie wyglądają tak samo (wynik testu: `user/plugins/panel/docs/roundtrip-raport.md`). Strony, których nikt nie otworzył w edytorze, zostają w Markdownie bez zmian.
- Zdjęcia strony w treści są zapisywane jako sama nazwa pliku (`<img src="foto.jpg">`), a motyw (`onPageContentProcessed` w `schpulawska.php`) zamienia ją na adres pliku z katalogu strony. Dzięki temu zdjęcia nie psują się przy przenoszeniu serwera.
- Opisy w nagłówku YAML (`opis` wydarzenia i serii) są jedną linią HTML; stare opisy (zwykły tekst) są czytane jak dawniej i zamieniane na akapity w edytorze. Do kanału JSON trafia `opis` (zwykły tekst) i `opis_html`; w danych serii/wydarzeń dochodzi `descHtml`.
- Linki wewnętrzne mają postać `/mokotow/…` (od korzenia domeny) – strona musi stać w katalogu głównym domeny (tak jest).

Bezpieczeństwo treści (po stronie serwera, `user/plugins/panel/classes/Sanitizer.php`): to, co przyjdzie z przeglądarki, jest **zawsze** oczyszczane białą listą – nie ufamy edytorowi.
- Dozwolone znaczniki: `p h2 h3 h4 br hr strong em u s sub sup ul ol li blockquote pre code table(thead tbody tfoot tr th td) a img span`, `div.embed` z `iframe`. `h1` → `h2`, `h5/h6` → `h4`, `b/i/strike` → `strong/em/s`; nieznane znaczniki są zdejmowane (tekst zostaje).
- Atrybuty: `a[href, target, rel, class=btn|btn-primary|btn-line]` (href tylko `http`, `https`, `mailto`, `tel` albo adres względny – `javascript:` i `data:` są usuwane; `target=_blank` dostaje `rel="noopener noreferrer"`), `img[src, alt, title, width, height]` (bez `data:`), `span[style]` z samymi `color`, `background-color`, `text-decoration` (wartości: kolor hex/rgb/nazwa), `p/h/li/td/th[style=text-align]`.
- `iframe` tylko w `div.embed` i tylko z hostów: Google Maps, YouTube (także nocookie), Vimeo; adres `http` jest podnoszony do `https`, dodawane `loading=lazy`. Wszystko inne (`script`, `style`, `form`, obce `iframe`, `svg`, atrybuty `on*`…) jest usuwane razem z zawartością.
- Panel ma CSP: skrypty i style tylko z własnego serwera (+ inline), `frame-src` tylko Google Maps/YouTube/Vimeo, `object-src 'none'`. Wgrywanie zdjęć z edytora (`POST /panel/obraz/…`) ma token CSRF, sprawdza typ pliku (JPG/PNG/WEBP/GIF) i działa tylko na stronach/wpisach, które redaktor może edytować.
- Strona publiczna dodatkowo oczyszcza opisy z nagłówków (`Tresci::richHtml`) przy każdym wyświetleniu, więc nawet ręcznie wpisany w Adminie HTML nie przepuści skryptu.

Ograniczenia:
- Bez JavaScriptu (lub gdy edytor się nie załaduje) pole pokazuje **kod HTML** w zwykłym polu – zapis działa, ale to nie jest wygodne.
- Kolory i tło są zapisywane na konkretnym tekście (`<span style>`); strona nie ma trybu ciemnego, więc nie ma konfliktu, ale jasny tekst na białej stronie będzie nieczytelny – to wybór redaktora.
- Mapy i filmy wstawia się przyciskiem „Mapa / film”; wklejony „ręcznie” `iframe` z innego serwisu zostanie usunięty.
- Emoji są zwykłymi znakami Unicode (wygląd zależy od systemu czytelnika).
- Poprawka przy okazji: Markdown w Gravie 2.x zamienia `<iframe>` na tekst, więc mapy na stronach Kontakt, Dojazd i Odwiedź nas wcześniej nie wyświetlały się wcale – teraz osadzenia przechodzą przez sanityzator w motywie i mapy działają.

## 7. Ursynów (kopia z własnymi ustawieniami)

1. Skopiuj katalog `user/pages/10.mokotow` jako `user/pages/11.ursynow` (np. w Admin2: Strony → Mokotów → Kopiuj, potem zmień folder na `ursynow`).
2. W zakładce **Lokalizacja** ustaw: klucz `ursynow`, nazwę, adres, godziny; „Inna lokalizacja” = Mokotów; opcjonalnie „Pokazuj też wydarzenia z: Mokotów”.
3. Zmień hero, transmisję, pastorów, media społecznościowe i menu. Podstrony przejrzyj i usuń te, które dotyczą tylko Mokotowa.
4. Wspólne wpisy z „Gdzie pokazać = razem” pojawią się same. Wpisy „tylko Ursynów” – tylko tam.
5. Kanał JSON: `?lokalizacja=ursynow` działa od razu.

## 8. Uruchomienie lokalne (box)

```
cd /workspace/schpulawska/mokotow-grav
./sync.sh      # kopiuje motyw, strony 10.mokotow/90.wspolne i wtyczkę panel z repo do lokalnego Grava, czyści cache
./start.sh     # php -S 127.0.0.1:8130 system/router.php
# http://127.0.0.1:8130/mokotow   http://127.0.0.1:8130/panel   http://127.0.0.1:8130/admin
```
Narzędzia (poza repo): `tools/gen_content.py` (generuje strony ze starej witryny, makiety i archiwum kazań; nadpisuje `10.mokotow` i `90.wspolne`!), `tools/port_assets.py` (CSS/JS z makiety), `tools/shoot.py`, `tools/shoot_panel.py` (zrzuty).

## 9. Wdrożenie na OVH – ryzyka

- Nowe pliki nie kolidują z plikami istniejącymi tylko na serwerze (`01.home/default.md`, `user/config/system.yaml`, `.htaccess`, `robots.txt`) – **schemat _stage nie jest potrzebny**. Zmienione pliki motywu (`schpulawska.php`, `schpulawska.yaml`) są w repo od początku.
- Repo rośnie o ok. **33 MB** zdjęć (14 MB Mokotów, 19 MB wspólne) – pierwszy Deploy Git potrwa dłużej.
- **Wyjście do YouTube z hostingu**: jeśli OVH blokuje połączenia wychodzące albo YouTube odrzuca adres IP serwera (429/consent), serie pokażą tylko kazania wpisane ręcznie. Sprawdzić po wdrożeniu (`user/data/youtube-cache/` powinien się zapełnić; błędy w `logs/grav.log`).
- Pierwsze wejście bez cache czeka na YouTube maks. 4 s na playlistę – przy wielu playlistach pierwsze wyświetlenie może być wolne; potem 6 h cache.
- Linki mp3 prowadzą do starego hosta `schpulawska.pl/wp-content/…` – przy jego wyłączeniu przestaną działać.
- Zapis z `/panel` i Admin2 wymaga prawa zapisu PHP do `user/pages` i `user/data` (na OVH zwykle jest). **Uwaga:** kolejny Deploy Git może nadpisać lub zderzyć się z wpisami dodanymi na serwerze przez panel, jeśli te same pliki są w repo. Zalecenie: po starcie traktować `user/pages/90.wspolne` jako dane serwera (pobierać je przed zmianami w repo albo wyłączyć te katalogi z wdrożenia).
- Sesja Grava musi być włączona (`system.session.enabled: true`, domyślnie tak) – inaczej `/panel` nie zaloguje.
- `.htaccess` z Grava blokuje `user/data`, `user/accounts` i pliki `.md/.yaml` – sprawdzić, że wersja na serwerze ma te reguły.
- **Przełączenie domeny:** strona żyje pod `/mokotow`. Dla `mokotow.schpulawska.pl` potrzebny jest multisite Grava albo przekierowanie/rewrite subdomeny na `/mokotow`. Linki menu i treści są względne wobec lokalizacji, więc przeżyją przeniesienie.

## 10. Mapa: stara strona → nowa strona

| Stara strona (mokotow.schpulawska.pl) | Nowa strona w Gravie | Znaków treści |
|---|---|---|
| ?page_id=5026#onas (Poznaj nas → O nas) | `/mokotow/o-nas` | 1147 |
| ?page_id=5026#misja (Poznaj nas → Misja i cele) | `/mokotow/misja-i-cele` | 914 |
| ?page_id=5026#wyznanie (Poznaj nas → Wyznanie wiary) | `/mokotow/wyznanie-wiary` | 4793 |
| ?page_id=5026#wartosci (Poznaj nas → Wartości) | `/mokotow/wartosci` | 2373 |
| ?page_id=5026#rada (Poznaj nas → Rada Starszych) | `/mokotow/rada-starszych` | 3643 |
| ?page_id=5026#nabozenstwa (Poznaj nas → Nabożeństwa) | `/mokotow/nabozenstwa` | 841 |
| ?page_id=5026#zespol (Poznaj nas → Zespół) | `/mokotow/zespol` | 4173 |
| ?page_id=5026#dojazd (Poznaj nas → Dojazd) | `/mokotow/dojazd` | 520 |
| ?profile=leslaw-juszczyszyn | `/mokotow/zespol/leslaw-juszczyszyn` | 497 |
| ?profile=michal-sadowski | `/mokotow/zespol/michal-sadowski` | 440 |
| ?profile=grzegorz-piwowar | `/mokotow/zespol/grzegorz-piwowar` | 361 |
| ?profile=zdzislaw-miara | `/mokotow/zespol/zdzislaw-miara` | 232 |
| ?profile=krzysztof-dziekonski | `/mokotow/zespol/krzysztof-dziekonski` | 447 |
| ?profile=wladyslaw-dwulat | `/mokotow/zespol/wladyslaw-dwulat` | 695 |
| ?profile=kazimierz-barczuk | `/mokotow/zespol/kazimierz-barczuk` | 701 |
| ?profile=zbyszek-tarkowski | `/mokotow/zespol/zbyszek-tarkowski` | 714 |
| ?page_id=5685 (Małe grupy) | `/mokotow/male-grupy` | 4462 |
| ?page_id=6216 (Standardy Ochrony Dzieci) | `/mokotow/standardy-ochrony-dzieci` | 17929 |
| ?page_id=5153 (SZKOŁA NIEDZIELNA) | `/mokotow/szkola-niedzielna` | 5037 |
| ?page_id=6125 (NABOŻEŃSTWA RODZINNE) | `/mokotow/nabozenstwa-rodzinne` | 576 |
| ?page_id=5170 (Dla młodzieży) | `/mokotow/dla-mlodziezy` | 1143 |
| ?page_id=5181 (Dla rodzin) | `/mokotow/dla-rodzin` | 1462 |
| ?page_id=5188 (Dla seniorów) | `/mokotow/dla-seniorow` | 923 |
| ?page_id=5197 (Dla kobiet) | `/mokotow/wokol-kobiety` | 1230 |
| ?page_id=6144 (Śniadanie z przesłaniem) | `/mokotow/sniadanie-z-przeslaniem` | 558 |
| ?page_id=5205 (Dla mężczyzn) | `/mokotow/dla-mezczyzn` | 551 |
| ?page_id=5701 (Szabat w SCh Puławska) | `/mokotow/szabat` | 1234 |
| ?page_id=5479 (MODLITWA) | `/mokotow/modlitwa` | 1496 |
| ?page_id=5490 (Coffee House) | `/mokotow/coffee-house` | 1354 |
| ?page_id=5333 (Służba międzynarodowa) | `/mokotow/sluzba-miedzynarodowa` | 1582 |
| ?page_id=5486 (Kurs ALPHA) | `/mokotow/kurs-alpha` | 1899 |
| ?page_id=6202 (Poradnia) | `/mokotow/poradnia` | 8672 |
| ?page_id=3641 (Kontakt) | `/mokotow/kontakt` | 1798 |
| ?page_id=6330 (WESPRZYJ) | `/mokotow/wesprzyj` | 2484 |
| ?page_id=5626 (Odwiedź nas) | `/mokotow/odwiedz-nas` | 3215 |
| ?page_id=3 (Polityka Prywatności) | `/mokotow/polityka-prywatnosci` | 4410 |

### Aktualności i projekty (64)

| Stary wpis | Nowy adres | Data | Na głównej |
|---|---|---|---|
| ?p=godziny-nabozenstw | `/mokotow/aktualnosci?w=godziny-nabozenstw` | 2023-08-28 |  |
| ?p=zebranie-z-rodzicami | `/mokotow/aktualnosci?w=zebranie-z-rodzicami` | 2023-08-28 |  |
| ?p=zapisy-do-szkoly-niedzielnej-i-mlodej-generacji | `/mokotow/aktualnosci?w=zapisy-do-szkoly-niedzielnej-i-mlodej-generacji` | 2023-08-28 |  |
| ?p=nabozenstwa-w-czasie-wakacji | `/mokotow/aktualnosci?w=nabozenstwa-w-czasie-wakacji` | 2023-08-04 |  |
| ?p=3pak-na-lato | `/mokotow/aktualnosci?w=3pak-na-lato` | 2023-08-04 |  |
| ?p=piknik-sch-pulawska-w-robercinie | `/mokotow/aktualnosci?w=piknik-sch-pulawska-w-robercinie` | 2023-08-04 |  |
| ?project=zolty-piaseczek | `/mokotow/aktualnosci?w=zolty-piaseczek` | 2026-10-14 |  |
| ?project=drogowskaz | `/mokotow/aktualnosci?w=drogowskaz` | 2026-09-02 | tak |
| ?project=zapisy-do-szkoly-niedzielnej | `/mokotow/aktualnosci?w=zapisy-do-szkoly-niedzielnej` | 2026-08-29 | tak |
| ?project=piknik-na-pozegnanie-lata | `/mokotow/aktualnosci?w=piknik-na-pozegnanie-lata` | 2026-08-24 |  |
| ?project=projekt-odnowa | `/mokotow/aktualnosci?w=projekt-odnowa` | 2026-07-06 | tak |
| ?project=konferencja-cud-malzenstwa | `/mokotow/aktualnosci?w=konferencja-cud-malzenstwa` | 2026-04-30 |  |
| ?project=przebaczyc-ale-jak | `/mokotow/aktualnosci?w=przebaczyc-ale-jak` | 2026-04-15 |  |
| ?project=psycho-forum | `/mokotow/aktualnosci?w=psycho-forum` | 2026-03-27 |  |
| ?project=spotkanie-czlonkowskie-2026 | `/mokotow/aktualnosci?w=spotkanie-czlonkowskie-2026` | 2026-03-27 |  |
| ?project=wielkanoc-2026 | `/mokotow/aktualnosci?w=wielkanoc-2026` | 2026-03-27 |  |
| ?project=miracle-of-marriage | `/mokotow/aktualnosci?w=miracle-of-marriage` | 2026-02-22 |  |
| ?project=chrzescijanska-grupa-wsparcia | `/mokotow/aktualnosci?w=chrzescijanska-grupa-wsparcia` | 2026-02-13 |  |
| ?project=meska-sprawa-2 | `/mokotow/aktualnosci?w=meska-sprawa-2` | 2026-02-03 |  |
| ?project=fundamenty-wiary | `/mokotow/aktualnosci?w=fundamenty-wiary` | 2026-01-30 |  |
| ?project=nastepny-krok-2 | `/mokotow/aktualnosci?w=nastepny-krok-2` | 2026-01-19 |  |
| ?project=przewodnik-po-dniach-postu-i-modlitwy | `/mokotow/aktualnosci?w=przewodnik-po-dniach-postu-i-modlitwy` | 2025-12-31 |  |
| ?project=dni-postu-i-modlitwy-2 | `/mokotow/aktualnosci?w=dni-postu-i-modlitwy-2` | 2025-12-29 |  |
| ?project=nabozenstwo-przedswiateczne | `/mokotow/aktualnosci?w=nabozenstwo-przedswiateczne` | 2025-12-12 |  |
| ?project=boze-narodzenie | `/mokotow/aktualnosci?w=boze-narodzenie` | 2025-12-12 |  |
| ?project=swiateczna-opowiesc | `/mokotow/aktualnosci?w=swiateczna-opowiesc` | 2025-12-12 |  |
| ?project=swiateczna-pomoc-2 | `/mokotow/aktualnosci?w=swiateczna-pomoc-2` | 2025-12-01 |  |
| ?project=meska-sprawa | `/mokotow/aktualnosci?w=meska-sprawa` | 2025-11-05 |  |
| ?project=a-nadzieja-nie-zawodzi | `/mokotow/aktualnosci?w=a-nadzieja-nie-zawodzi` | 2025-10-18 |  |
| ?project=zapraszamy-na-psycho-forum | `/mokotow/aktualnosci?w=zapraszamy-na-psycho-forum` | 2025-09-25 |  |
| ?project=meska-sprawa-zakopane | `/mokotow/aktualnosci?w=meska-sprawa-zakopane` | 2025-09-18 |  |
| ?project=niedziela-wdziecznosci | `/mokotow/aktualnosci?w=niedziela-wdziecznosci` | 2025-09-13 |  |
| ?project=szkola-niedzielna | `/mokotow/aktualnosci?w=szkola-niedzielna` | 2025-08-29 |  |
| ?project=kawiarnia-4kids-zaprasza | `/mokotow/aktualnosci?w=kawiarnia-4kids-zaprasza` | 2025-08-29 |  |
| ?project=zakonczenie-lata | `/mokotow/aktualnosci?w=zakonczenie-lata` | 2025-08-21 |  |
| ?project=temporary-title-7388 | `/mokotow/aktualnosci?w=temporary-title-7388` | 2025-06-18 |  |
| ?project=konferencja-jak-byc-uczniem-chrystusa-w-zabieganym-swiecie | `/mokotow/aktualnosci?w=konferencja-jak-byc-uczniem-chrystusa-w-zabieganym-swiecie` | 2025-05-04 |  |
| ?project=wielki-tydzien-2025 | `/mokotow/aktualnosci?w=wielki-tydzien-2025` | 2025-03-29 |  |
| ?project=otwarty-dom | `/mokotow/aktualnosci?w=otwarty-dom` | 2025-03-24 |  |
| ?project=join-us-in-one-of-our-english-conversation-groups | `/mokotow/aktualnosci?w=join-us-in-one-of-our-english-conversation-groups` | 2025-02-22 | tak |
| ?project=przekaz-1-5-na-dobro-czynic | `/mokotow/aktualnosci?w=przekaz-1-5-na-dobro-czynic` | 2025-02-19 | tak |
| ?project=xto-polska-akcja-w-nysie | `/mokotow/aktualnosci?w=xto-polska-akcja-w-nysie` | 2025-02-10 |  |
| ?project=wokol-kobiety | `/mokotow/aktualnosci?w=wokol-kobiety` | 2025-02-08 |  |
| ?project=psycho-forum-neuroroznorodnosc-w-rodzinie-i-kosciele | `/mokotow/aktualnosci?w=psycho-forum-neuroroznorodnosc-w-rodzinie-i-kosciele` | 2025-02-08 |  |
| ?project=temporary-title-7037 | `/mokotow/aktualnosci?w=temporary-title-7037` | 2025-01-19 |  |
| ?project=dni-postu-i-modlitwy | `/mokotow/aktualnosci?w=dni-postu-i-modlitwy` | 2025-01-06 |  |
| ?project=bozonarodzeniowy-poranek | `/mokotow/aktualnosci?w=bozonarodzeniowy-poranek` | 2024-12-04 |  |
| ?project=nabozenstwa-swiateczne-22-grudnia | `/mokotow/aktualnosci?w=nabozenstwa-swiateczne-22-grudnia` | 2024-12-04 |  |
| ?project=zawijamy-puszki | `/mokotow/aktualnosci?w=zawijamy-puszki` | 2024-11-30 |  |
| ?project=swiateczna-pomoc | `/mokotow/aktualnosci?w=swiateczna-pomoc` | 2024-11-30 |  |
| ?project=nastepny-krok | `/mokotow/aktualnosci?w=nastepny-krok` | 2024-11-07 |  |
| ?project=wieczor-uwielbienia | `/mokotow/aktualnosci?w=wieczor-uwielbienia` | 2024-11-07 |  |
| ?project=temporary-title-6686 | `/mokotow/aktualnosci?w=temporary-title-6686` | 2024-10-28 |  |
| ?project=spektakl-muzyczny-zolty-pasek | `/mokotow/aktualnosci?w=spektakl-muzyczny-zolty-pasek` | 2024-10-24 |  |
| ?project=konferencja-dla-kobiet-swiatlo-w-ciemnosci | `/mokotow/aktualnosci?w=konferencja-dla-kobiet-swiatlo-w-ciemnosci` | 2024-10-10 |  |
| ?project=nabozenstwo-rodzinne | `/mokotow/aktualnosci?w=nabozenstwo-rodzinne` | 2024-09-26 |  |
| ?project=chce-wiecej | `/mokotow/aktualnosci?w=chce-wiecej` | 2024-09-26 |  |
| ?project=sniadanie-z-przeslaniem | `/mokotow/aktualnosci?w=sniadanie-z-przeslaniem` | 2024-09-22 |  |
| ?project=dobro-czynic-powodzianom | `/mokotow/aktualnosci?w=dobro-czynic-powodzianom` | 2024-09-19 |  |
| ?project=przygotowania-do-chrztu | `/mokotow/aktualnosci?w=przygotowania-do-chrztu` | 2024-09-19 | tak |
| ?project=kultura-kosciola-w-malych-grupach | `/mokotow/aktualnosci?w=kultura-kosciola-w-malych-grupach` | 2024-09-08 |  |
| ?project=swieto-dziekczynienia | `/mokotow/aktualnosci?w=swieto-dziekczynienia` | 2023-09-09 |  |
| ?project=zapisy-do-szkoly-niedzielnej-i-mlodej-generacji | `/mokotow/aktualnosci?w=zapisy-do-szkoly-niedzielnej-i-mlodej-generacji-2023` | 2023-08-25 |  |
| ?project=powrot-do-trzech-niedzielnych-nabozenstw | `/mokotow/aktualnosci?w=powrot-do-trzech-niedzielnych-nabozenstw` | 2023-08-21 |  |

### Strony pominięte celowo

| ID strony | Dlaczego pominięta |
|---|---|
| 4984 | Moje konto (sklep WooCommerce – nieużywany) |
| 4983 | Zamówienie (sklep) |
| 4982 | Koszyk (sklep) |
| 4981 | Sklep (pusta) |
| 2114 | Shop (demo motywu) |
| 4960 | Wydarzenia (pusta, zastąpiona kalendarzem) |
| 5028 | Społeczność Chrześcijańska (pusta) |
| 5496 | Następny krok (pusta; menu prowadzi do Małych grup) |
| 3282 | Our Leadership (demo motywu, angielskie) |
| 2564 | Timetable (demo motywu) |
| 2465 | Home Music (demo motywu) |
| 4493 | WITA (stara wersja strony głównej) |
| 4889 | Ministries (demo motywu) |
| 3390 | Who We Are (demo motywu) |
| 3763 | Serie nauczań → nowa podstrona Nauczanie (dane serii z archiwum) |
| 5573 | Witamy (strona główna) → nowa strona główna Mokotowa (teksty przeniesione do sekcji) |

### Uwagi z migracji

- kazania: 47 serii, linki mp3 z archiwum dopasowane: 169
- wydarzenie „Wiecznie Młodzi”: prawdziwe terminy do 2026-12-10, dalej powtórzenia przykładowe (do 2027-02-25)
- wydarzenie „Białoruska Grupa Modlitewna”: prawdziwe terminy do 2026-12-10, dalej powtórzenia przykładowe (do 2027-02-25)
- wydarzenie „Spotkanie Szabatowe”: prawdziwe terminy do 2026-12-04, dalej powtórzenia przykładowe (do 2027-02-26)
- wydarzenie „Młoda Generacja”: prawdziwe terminy do 2026-12-05, dalej powtórzenia przykładowe (do 2027-02-27)
- wydarzenie „Grupa Modlitewna”: prawdziwe terminy do 2026-12-02, dalej powtórzenia przykładowe (do 2027-02-24)
- wydarzenie „Nabożeństwo Niedzielne”: prawdziwe terminy do 2026-12-13, dalej powtórzenia przykładowe (do 2027-02-28)

Brakujących obrazów: 0.

### Luki / do uzupełnienia
- Strona „Serie nauczań” i „Witamy” nie są przenoszone 1:1 – zastępują je „Nauczanie” i nowa strona główna.
- Teksty ze starej strony głównej: „Nasi pastorzy” → sekcja „O nas” na głównej; „Dla całej rodziny” i „Wesprzyj nas” → pas dwóch kart na głównej; werset 2 Tm 3,16-17 → strona „Nauczanie”.
- Formularze kontaktowe/zapisów ze starego WordPressa nie działają w Gravie – w treści zostały linki/adresy e-mail; formularze zewnętrzne (Google Forms itp.) działają przez link.
- Osadzone mapy/filmy (iframe) są zachowane jako `<div class="embed">`.

## Nauczanie: statystyki w banerze (liczone na bieżąco)

Liczby w pasku pod banerem (`.tb-stats`) nie są nigdzie wpisane: `classes/Statystyki.php` liczy je przy każdym renderowaniu
z aktualnych serii i kazań (liczba serii, kazań, mówców, godzin z pól `czas`, „lat nauczania” = bieżący rok − pierwszy rok z co najmniej 5 kazaniami,
kazania z bieżącego roku). Dodanie kazania w panelu zmienia je od razu, a nowy rok przelicza się sam. Filtr lat na liście serii też powstaje z danych.
Kafelek „odcinki podcastu” i ocena pochodzą z publicznego RSS podcastu (Apple lookup z linku „Apple Podcasts” w `nauczanie.md`) oraz publicznej strony
Spotify z linku „Spotify”; odświeżane co 24 h (`user/data/spotify-cache`), przy awarii pokazywane są ostatnie dane albo kafelek znika.
Opcjonalnie w `user/config/themes/schpulawska.yaml`: `spotify: {wlaczone: false, rss: https://…, cache_godziny: 24}`.
Odsłuchań ani słuchaczy Spotify nie da się pobrać publicznie (tylko Spotify for Creators), więc ich nie używamy.
Serie z nagłówkiem `opis_auto: true` mają opis złożony automatycznie z prawdziwych danych (liczba, daty, mówcy, tytuły); wpisz własny opis w panelu, a znacznik zniknie po zapisie.

## Okładki serii
Okładka serii (`okladka.jpg`) pochodzi z dedykowanej grafiki na stronie Mokotowa „Serie nauczań”
(https://mokotow.schpulawska.pl/?page_id=3763), tej samej co na Ursynowie (`/serie-nabozenstw/`).
To kwadratowe miniatury serii (często 1080×1080, nazwy w stylu „FB-Seria-…-square”, „Miniatura-…”),
a nie okładka pierwszego kazania z podcastu. Gdy grafiki serii nie ma, karta używa gradientu.
