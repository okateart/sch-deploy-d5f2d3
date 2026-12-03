# Raport roundtripu: Markdown → edytor WYSIWYG → zapis

Wygenerowano 2026-12-03 20:27 (Europe/Warsaw), lokalny Grav 2.2.36 na kopii treści Mokotowa (`http://127.0.0.1:8130`).

## Metoda

Każda strona i każdy wpis przechodzi przez **prawdziwy `/panel` i prawdziwy TinyMCE** (Playwright/Chromium): otwarcie formularza → czekanie na edytor → odczyt treści edytora → „Zapisz” **bez żadnej zmiany** → ponowne otwarcie i odczyt. Potem porównujemy publiczny wygląd strony przed i po (HTML elementu `.prose`):

- tekst (bez różnic białych znaków),
- adresy linków (po zdekodowaniu %),
- zdjęcia (nazwy plików, a po zapisie każdy obraz musi się faktycznie ładować: HTTP 200),
- osadzenia `iframe`,
- liczba znaczników: h2 h3 h4 p ul ol li a img strong em table iframe blockquote br hr.

Dodatkowo: **idempotencja** (treść edytora po zapisie = treść edytora przed zapisem) oraz porównanie kanałów JSON `/api-feed/{aktualnosci,kazania,wydarzenia}.json` dla Mokotowa i Ursynowa przed i po.

## Wynik

| Rodzaj | Elementów | Zapisano bez błędu | Publiczny wygląd identyczny (tekst, linki, zdjęcia, iframe, znaczniki) | Idempotentne |
|---|---|---|---|---|
| Strony (Mokotów) | 36 | 36 / 36 | 36 / 36 | 36 / 36 |
| Aktualności | 65 | 65 / 65 | 65 / 65 | 65 / 65 |
| Wydarzenia (opis) | 17 | 17 / 17 | przez kanał JSON (niżej) | – |
| Serie kazań (opis) | 47 | 47 / 47 | przez kanał JSON (niżej) | – |

Niezgodności publicznego wyglądu: **0**. Ostrzeżenia w konsoli przeglądarki podczas przebiegu: 2 wpisy – wszystkie z żywego podglądu osadzonego filmu YouTube / środowiska headless Chromium („Permissions policy violation: compute-pressure”, „No available adapters”), żadnego błędu JavaScript naszego kodu i żadnego naruszenia CSP.

### Kanały JSON przed/po

| Kanał | Pozycji przed/po | Różnice |
|---|---|---|
| aktualnosci/mokotow | 65 / 65 | 8 |
| aktualnosci/ursynow | 64 / 64 | 7 |
| kazania/mokotow | 47 / 47 | 0 |
| kazania/ursynow | 47 / 47 | 0 |
| wydarzenia/mokotow | 77 / 77 | 0 |
| wydarzenia/ursynow | 52 / 52 | 0 |

Różnice w kanałach to wyłącznie pole `tresc_html` (zapis HTML z edytora zamiast Markdownu): zmieniają się nieistotne szczegóły składni, a nie treść. Konkretnie: `<img alt="" src=…/>` ↔ `<img src=… alt="">`, `<hr />` ↔ `<hr>`, rozbicie „twardych” znaków nowej linii wewnątrz akapitu na spacje (przeglądarka i tak je pokazuje jako spację) oraz układ list. Po normalizacji białych znaków i kodowania adresów teksty, linki i adresy zdjęć w tych polach są takie same (zostają tylko różnice składni HTML wymienione wyżej).

Pola z różnicami: `tresc_html` ×15.

## Znane różnice i ich ocena

- **Mapy Google (Kontakt, Dojazd, Odwiedź nas) i film YouTube (aktualność „Miracle of Marriage”)**: przed tą zmianą **nie działały w ogóle** – Markdown Grava 2.x zamienia `<iframe>` na zwykły tekst (`&lt;iframe…`), więc na stronie widać było kod zamiast mapy. Motyw przywraca teraz tylko `<div class="embed"><iframe …></iframe></div>` po oczyszczeniu białą listą hostów (Google Maps, YouTube, Vimeo), dzięki czemu mapy i filmy się wyświetlają i przechodzą przez edytor bez strat.
- **Linki z polskimi znakami w adresie** (np. mapy Google): edytor zapisuje je zakodowane (`%C3%B3`) – to ten sam adres.
- **Numeracja list zaczynająca się od 2** (`<ol start="2">`, aktualność „Projekt Odnowa”): sanityzator zachowuje atrybut `start`.
- **Tekst z „twardymi” podziałami linii w akapicie** (np. psalm w aktualności „Wieczór uwielbienia”): w HTML podział staje się spacją – wygląd na stronie bez zmian.

## Test sanityzatora (wektory XSS)

`Sanitizer::clean()` na typowych próbach ataku (wejście ⇒ wyjście):

```
<script>alert(1)</script><p>ok</p>                                       => <p>ok</p>
<img src=x onerror=alert(1)>                                             => <p><img src="x" alt=""></p>
<a href="javascript:alert(1)">x</a>                                      => <p>x</p>
<a href="JaVa&#x0A;script:alert(1)">x</a>                                => <p>x</p>
<a href=" data:text/html;base64,PHNjcmlwdD4=">x</a>                      => <p>x</p>
<svg onload=alert(1)><circle/></svg><p>a</p>                             => <p>a</p>
<p style="background:url(javascript:alert(1))">a</p>                     => <p>a</p>
<span style="color:red;position:fixed;top:0;left:0;width:100vw">a</spa   => <p><span style="color: red;">a</span></p>
<span style="color:expression(alert(1))">a</span>                        => <p>a</p>
<iframe src="https://evil.example/x"></iframe>                           => 
<div class="embed"><iframe src="https://evil.example/x"></iframe></div   => 
<div class="embed"><iframe src="javascript:alert(1)"></iframe></div>     => 
<div class="embed"><iframe src="https://www.google.com.evil.example/ma   => 
<div class="embed"><iframe src="https://www.youtube.com/embed/abcdefgh   => <div class="embed"><iframe src="https://www.youtube.com/embed/abcdefghijk" loading="lazy"></iframe></div>
<form action="/x"><input name=a><button>go</button></form>               => 
<style>body{display:none}</style><p>b</p>                                => <p>b</p>
<object data="x"></object><embed src="x"><meta http-equiv="refresh" co   => 
<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>          => 
<a href="https://ok.example" target="_blank" onclick="x()">link</a>      => <p><a href="https://ok.example" target="_blank" rel="noopener noreferrer">link</a></p>
<img src="//evil.example/p.png">                                         => 
<img src="data:image/svg+xml;base64,AAAA">                               => 
<p onmouseover="alert(1)">hover</p>                                      => <p>hover</p>
<base href="//evil.example/"><p>x</p>                                    => <p>x</p>
<h1>Tytuł</h1><h5>x</h5>                                                => <h2>Tytuł</h2>⏎⏎<h4>x</h4>
```

## Czego ten test nie obejmuje

- Przeglądarek innych niż Chromium (Safari/iOS, Firefox) – edytor TinyMCE je wspiera, ale nie uruchamiałem ich.
- Prawdziwego serwera OVH (PHP 8.4, cache Grava) – wszystko lokalnie na tej samej wersji Grava.
- Wgrywania zdjęć: sprawdzone przez API edytora (wstawienie obrazu i `uploadImages()` → `POST /panel/obraz/…` → plik w katalogu strony → zapis jako sama nazwa → publiczny adres działa) oraz testy negatywne (zły token CSRF 403, plik nie-obraz 400, cudzy katalog/traversal 404, GET 405, bez logowania – strona logowania). Nie klikałem okna „Wstaw obraz” z wyborem pliku, wklejania ze schowka ani aparatu telefonu.
- Edycji ręcznej HTML w Adminie po zapisie z edytora (Admin pokaże HTML w polu treści).
