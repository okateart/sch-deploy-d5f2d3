<?php
namespace Grav\Theme;

use Grav\Common\Theme;
use Grav\Common\Page\Interfaces\PageInterface;
use Grav\Theme\Schpulawska\Tresci;
use Grav\Theme\Schpulawska\Ics;
use Grav\Theme\Schpulawska\Statystyki;
use Grav\Theme\Schpulawska\Ikony;
use RocketTheme\Toolbox\Event\Event;

require_once __DIR__ . '/classes/Tresci.php';
require_once __DIR__ . '/classes/Ics.php';
require_once __DIR__ . '/classes/Statystyki.php';
require_once __DIR__ . '/classes/Wybor.php';
require_once __DIR__ . '/classes/Cytat.php';
require_once __DIR__ . '/classes/Wyroznienie.php';
require_once __DIR__ . '/classes/Ikony.php';
require_once __DIR__ . '/classes/Poznaj.php';
require_once __DIR__ . '/classes/Profil.php';
require_once __DIR__ . '/classes/KolorKal.php';
require_once __DIR__ . '/classes/HeroZestawy.php';
require_once __DIR__ . '/classes/PortalOdliczanie.php';
require_once __DIR__ . '/classes/CoRobimy.php';
require_once __DIR__ . '/classes/NaglowekWpisu.php';
require_once __DIR__ . '/classes/PostPrzewodnik.php';

/**
 * Motyw Społeczności Chrześcijańskiej Puławska: portal (strona wyboru lokalizacji) oraz strony lokalizacji
 * (Mokotów, później Ursynów) ze wspólną bazą treści (user/pages/90.wspolne).
 *
 * - asset_ver(uri): czas modyfikacji pliku motywu, doklejany do CSS/JS jako ?v=... (cache-busting).
 * - sch_*(): funkcje Twig dla stron lokalizacji (patrz classes/Tresci.php).
 * - /api-feed/{aktualnosci,kazania,wydarzenia}.json?lokalizacja=mokotow|ursynow – kanał JSON dla aplikacji.
 * - /{lokalizacja}/kalendarz/ics?id=…&d=…&typ=… – plik .ics (albo ?dest=google – przekierowanie do Google Kalendarza).
 */
class Schpulawska extends Theme
{
    public static function getSubscribedEvents(): array
    {
        return [
            'onTwigInitialized' => ['onTwigInitialized', 0],
            'onPagesInitialized' => ['onPagesInitialized', 100],
            'onPageContentProcessed' => ['onPageContentProcessed', 0],
            'onOutputGenerated' => ['onOutputGenerated', -10],
        ];
    }

    /**
     * t534u: linki prowadzące poza stronę (formularze, mapy, YouTube, Facebook, Spotify…) otwierają się w nowej karcie.
     * Działa na gotowym HTML-u strony, więc obejmuje treści z edytora, szablony, karty kontaktu, stopkę i ikony social.
     * Za wewnętrzne uznajemy: host bieżącego żądania, schpulawska.pl i jego poddomeny oraz hosty testowe *.hosting.ovh.net.
     * Linki wewnętrzne, mailto:, tel:, kotwice i pobieranie własnych plików zostają bez zmian.
     */
    public static function hostWewnetrzny(string $host, string $biezacy = ''): bool
    {
        $host = strtolower(rtrim($host, '.'));
        $biezacy = strtolower(preg_replace('/:\d+$/', '', $biezacy));
        if ($host === '') return true;
        if ($biezacy !== '' && $host === $biezacy) return true;
        if ($host === 'schpulawska.pl' || str_ends_with($host, '.schpulawska.pl')) return true;
        if ($host === 'hosting.ovh.net' || str_ends_with($host, '.hosting.ovh.net')) return true;
        if (in_array($host, ['localhost', '127.0.0.1'], true)) return true;
        return false;
    }

    public static function linkiNowaKarta(string $html, string $biezacyHost = ''): string
    {
        if (stripos($html, '<a') === false) return $html;
        $czesci = preg_split('~(<(script|style|textarea)\b[^>]*>.*?</\2\s*>)~is', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($czesci === false) return $html;
        $out = '';
        for ($i = 0, $n = count($czesci); $i < $n; $i++) {
            // preg_split z DELIM_CAPTURE: [tekst, dopasowanie, grupa, tekst, ...]
            if ($i % 3 !== 0) { if ($i % 3 === 1) $out .= $czesci[$i]; continue; }
            $out .= preg_replace_callback('~<a\b([^>]*)>~i', function ($m) use ($biezacyHost) {
                $attrs = $m[1];
                if (!preg_match('~\shref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', ' ' . $attrs, $h)) return $m[0];
                $href = trim(html_entity_decode($h[1] !== '' ? $h[1] : (($h[2] ?? '') !== '' ? $h[2] : ($h[3] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                if (!preg_match('~^(?:https?:)?//([^/?#]+)~i', $href, $hm)) return $m[0];
                $host = preg_replace('~^.*@~', '', $hm[1]);
                $host = preg_replace('/:\d+$/', '', $host);
                if (self::hostWewnetrzny($host, $biezacyHost)) return $m[0];
                // target
                if (preg_match('~\starget\s*=~i', ' ' . $attrs)) {
                    $attrs = preg_replace('~(\s)target\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)~i', '$1target="_blank"', $attrs, 1);
                } else {
                    $attrs = rtrim($attrs) . ' target="_blank"';
                    if (str_ends_with(rtrim($m[1]), '/')) $attrs = rtrim(substr(rtrim($m[1]), 0, -1)) . ' target="_blank"';
                }
                // rel: dopisz noopener
                if (preg_match('~\srel\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+))~i', ' ' . $attrs, $r)) {
                    $rel = $r[1] !== '' ? $r[1] : (($r[2] ?? '') !== '' ? $r[2] : ($r[3] ?? ''));
                    $tok = preg_split('/\s+/', strtolower(trim($rel)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    if (!in_array('noopener', $tok, true)) {
                        $attrs = preg_replace_callback('~(\srel\s*=\s*)(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+)~i', fn($x) => $x[1] . '"' . trim($rel . ' noopener') . '"', $attrs, 1);
                    }
                } else {
                    $attrs .= ' rel="noopener"';
                }
                return '<a' . $attrs . '>';
            }, $czesci[$i]) ?? $czesci[$i];
        }
        return $out;
    }

    /** t477u: nazwa kościoła zawsze bez cudzysłowu („Puławska” → Puławska) – także w treściach z user/data/redakcja na hostingu. */
    public static function bezCudzyslowu(string $html): string
    {
        return (string)preg_replace('/(?:["„“”«»]|&quot;|&bdquo;|&rdquo;|&#8222;|&#8221;)(Puławska|PUŁAWSKA|Pulawska)(?:["„“”«»]|&quot;|&rdquo;|&#8221;)/u', '$1', $html);
    }

    public function onOutputGenerated(): void
    {
        $path = (string)$this->grav['uri']->path();
        if (str_starts_with($path, '/admin') || str_starts_with($path, '/panel')) return;
        $out = $this->grav->output;
        if (is_string($out) && $out !== '') {
            $out = self::bezCudzyslowu($out);
            // t534u: linki zewnętrzne w nowej karcie (także bez JavaScriptu)
            if (stripos($out, '<html') !== false) $out = self::linkiNowaKarta($out, (string)($_SERVER['HTTP_HOST'] ?? ''));
            $this->grav->output = $out;
        }
    }

    /**
     * Treść zapisana w edytorze WYSIWYG (/panel) jest czystym HTML-em, w którym zdjęcia strony mają samą nazwę pliku
     * (<img src="foto.jpg">). Markdown Grava takich adresów nie przelicza, więc robimy to tutaj: nazwa pliku → adres
     * pliku z katalogu tej strony. Wynik trafia do cache treści strony.
     */
    public function onPageContentProcessed(Event $event): void
    {
        $page = $event['page'] ?? null;
        if (!$page) return;
        $html = (string)$page->getRawContent();
        $orig = $html;
        // Markdown Grava 2.x zamienia <iframe> na tekst (filtr znaczników GFM), więc osadzenia (mapa, film) w treści
        // nigdy się nie wyświetlały. Przywracamy tylko <div class="embed"><iframe …></iframe></div> i tylko po
        // oczyszczeniu białą listą hostów (Google Maps, YouTube, Vimeo) – inne iframe znikają.
        if (stripos($html, '&lt;iframe') !== false) {
            $html = preg_replace_callback('~<div class="embed">\s*&lt;iframe\b([^>]*)>\s*&lt;/iframe>\s*</div>~i', function ($m) {
                return trim(Tresci::cleanHtml('<div class="embed"><iframe' . html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') . '></iframe></div>'));
            }, $html) ?? $html;
        }
        if (stripos($html, '<img') === false) { if ($html !== $orig) $page->setRawContent($html); return; }
        $new = preg_replace_callback('~(<img\b[^>]*?\bsrc=")([^"/:?#][^":]*)(")~i', function ($m) use ($page) {
            $name = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $url = Tresci::img($page, rawurldecode($name));
            return $url !== '' ? $m[1] . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . $m[3] : $m[0];
        }, $html);
        if ($new !== null) $html = $new;
        if ($html !== $orig) $page->setRawContent($html);
    }

    public function onTwigInitialized(): void
    {
        // Strefa czasowa dla dat wydarzeń i kanału JSON (gdy w konfiguracji systemu jej nie ustawiono).
        if (!$this->config->get('system.timezone')) date_default_timezone_set((string)$this->config->get('themes.schpulawska.strefa_czasowa', 'Europe/Warsaw'));
        $twig = $this->grav['twig']->twig();
        $f = function (string $name, callable $c) use ($twig) { $twig->addFunction(new \Twig\TwigFunction($name, $c)); };
        $f('asset_ver', [$this, 'assetVersion']);
        $f('sch_loc', function ($page = null) {
            $page = $page ?? $this->grav['page'];
            return Tresci::locPage($page) ?? Tresci::locByKey('mokotow');
        });
        $f('sch_key', fn($loc) => Tresci::locKey($loc));
        $f('sch_label', fn($g) => Tresci::scopeLabel((string)$g));
        $f('sch_aktualnosci', fn($key) => Tresci::aktualnosci((string)$key));
        // t547u: adres wpisu aktualności – przy fladze „prosto” adres z przycisku, inaczej strona wpisu ?w=<id>
        $f('sch_akt_href', function ($a, $base) {
            if (!is_array($a)) return (string)$base . '/aktualnosci';
            $p = Tresci::aktProsto($a, (string)$base);
            return $p !== '' ? $p : (string)$base . '/aktualnosci?w=' . rawurlencode((string)($a['id'] ?? ''));
        });
        // t547u: to samo dla „Nadchodzących wydarzeń”, gdzie znany jest tylko adres powiązanej aktualności
        $f('sch_akt_href_id', function ($key, $id, $base) {
            foreach (Tresci::aktualnosci((string)$key) as $a) { if ((string)$a['id'] === (string)$id) { $p = Tresci::aktProsto($a, (string)$base); if ($p !== '') return $p; } }
            return (string)$base . '/aktualnosci?w=' . rawurlencode((string)$id);
        });
        $f('sch_serie', fn($key) => Tresci::serie((string)$key));
        $f('sch_ostatnie_kazania', fn($key, $n = 4) => Tresci::ostatnieKazania((string)$key, (int)$n));
        $f('sch_odtwarzacz', fn($key) => Tresci::odtwarzacz((string)$key));
        // Statystyki w banerze Nauczania: liczone przy każdym renderowaniu z aktualnych stron (nic na stałe) + Spotify (RSS, cache 24 h)
        $f('sch_nauczanie_stats', function ($key, $podcasts = []) {
            $r = Statystyki::policz(Tresci::serie((string)$key));
            $cfg = (array)$this->config->get('themes.schpulawska.spotify', []);
            foreach ((array)$podcasts as $p) {
                $l = (string)($p['link'] ?? '');
                if (stripos($l, 'open.spotify.com/show/') !== false && empty($cfg['spotify_url'])) $cfg['spotify_url'] = $l;
                if (preg_match('~apple\.com/.*/id(\d+)~', $l, $m) && empty($cfg['apple_id'])) $cfg['apple_id'] = $m[1];
            }
            $dir = $this->grav['locator']->findResource('user://data', true) . '/spotify-cache';
            $sp = Statystyki::kafelekSpotify(Statystyki::spotify($cfg, $dir));
            if ($sp['kafelek']) $r['kafelki'][] = $sp['kafelek'];
            $r['info'] = $sp['info'];
            return $r;
        });
        // Slajdy z faktami: fakty z widocznych kazań wideo + losowe (przy każdym wczytaniu strony) okładki serii z kolorem dominującym.
        // Prawdziwe okładki mają pierwszeństwo przed wygenerowanymi (okladka_auto); okładki nie powtarzają się, dopóki starcza serii.
        $f('sch_baner_fakty', function ($key, $pomin = '') {
            // t448u: te same dane co reszta strony (z YouTube/Spotify i korektami z panelu), żeby slajdy zgadzały się z kartą najnowszego kazania
            $serie = Tresci::serie((string)$key);
            $fakty = Statystyki::fakty($serie, null, (string)$pomin ?: null);
            $byId = []; foreach ($serie as $s) $byId[$s['id']] = $s;
            $prawdziwe = []; $auto = [];
            foreach ($serie as $s) {
                if (empty($s['cover']) || empty($s['kolor'])) continue;
                if ($s['id'] === (string)$pomin) continue;
                if (!empty($s['coverAuto'])) $auto[] = $s; else $prawdziwe[] = $s;
            }
            shuffle($prawdziwe); shuffle($auto);
            $pula = array_merge($prawdziwe, $auto);
            // slajd o konkretnej serii: zawsze jej własna okładka (albo żadna), nigdy losowa z innej serii
            $wlasne = array_filter(array_map(fn($x) => (string)($x['seria'] ?? ''), $fakty));
            $pula = array_values(array_filter($pula, fn($c) => !in_array($c['id'], $wlasne, true)));
            foreach ($fakty as &$x) {
                if (!empty($x['seria'])) {
                    $c = $byId[$x['seria']] ?? null;
                    if ($c && !empty($c['cover'])) $x['okladka'] = ['id' => $c['id'], 'url' => $c['cover'], 'tytul' => $c['title'], 'kolor' => $c['kolor'] ?? null];
                    continue;
                }
                if ($pula) {
                    $c = array_shift($pula);
                    $x['okladka'] = ['id' => $c['id'], 'url' => $c['cover'], 'tytul' => $c['title'], 'kolor' => $c['kolor']];
                }
            }
            unset($x);
            return $fakty;
        });
        $f('sch_hero_zestaw', fn($H, $LOK) => \Grav\Theme\Schpulawska\HeroZestawy::biezacy((array)$H, (array)$LOK));
        $f('sch_hero_html', fn($z, $graf = '') => \Grav\Theme\Schpulawska\HeroZestawy::html((array)$z, (string)$graf));
        $f('sch_hero_filtr', fn($F, $z = '') => \Grav\Theme\Schpulawska\HeroZestawy::filtrCss((array)$F, (string)$z));
        $f('sch_hero_fonty', fn($z) => \Grav\Theme\Schpulawska\HeroZestawy::fonty((array)$z));
        $f('sch_portal_odliczanie', fn($s, $raw) => \Grav\Theme\Schpulawska\PortalOdliczanie::dane((array)$s, (array)$raw));
        $f('sch_find', fn($route) => $this->grav['pages']->find((string)$route, true));
        $f('sch_img', fn($page, $file, $w = null, $h = null) => $page ? Tresci::img($page, $file, $w ? [(int)$w, (int)$h] : null) : '');
        $f('sch_slide', fn($page, $file, $max = 1600) => $page ? Tresci::imgSlide($page, $file, (int)$max) : '');
        $f('sch_slide_dims', fn($page, $file, $max = 1600) => $page ? Tresci::imgSlideDims($page, $file, (int)$max) : null);
        $f('sch_is_html', fn($s) => ($c = Tresci::san()) ? $c::looksHtml((string)$s) : false);
        $f('sch_rich', fn($s) => Tresci::richHtml((string)$s));
        $f('sch_data_pl', fn($d) => Tresci::dataPl((string)$d));
        $f('sch_profil_dane', fn($page, $tytul = '') => \Grav\Theme\Schpulawska\Profil::dane($page, (string)$tytul));
        $f('sch_profil_inni', fn($page) => \Grav\Theme\Schpulawska\Profil::inni($page));
        $f('sch_profil_grupa', fn($page) => $page ? \Grav\Theme\Schpulawska\Profil::grupa($page) : 'zespol');
        $f('sch_profil_akapity', fn($html) => \Grav\Theme\Schpulawska\Profil::akapity((string)$html));
        $f('sch_sygnatura', fn($s) => Tresci::sygnatura($s));
        $f('sch_cytat', fn($s) => Tresci::cytat($s));
        $f('sch_bez_duplikatu_naglowka', fn($html, $tytul = '') => Tresci::bezDuplikatuNaglowka((string)$html, $tytul));
        $f('sch_bez_duplikatu_obrazu', fn($page, $html = '', $obraz = '') => Tresci::bezDuplikatuObrazu($page, (string)$html, $obraz));
        // t537u: „Nagłówek wpisu” (grafika/film w tle góry wpisu) dla strony wpisu; null = jak dotąd
        $f('sch_naglowek_wpisu', function ($page) {
            if (!$page || !is_object($page) || !method_exists($page, 'header')) return null;
            $dir = (string)$page->path();
            $root = rtrim((string)realpath((string)$this->grav['locator']->findResource('page://', true)), '/');
            $real = (string)realpath($dir);
            if ($dir === '' || $root === '' || !str_starts_with($real . '/', $root . '/')) return null;
            $rel = trim(substr($real, strlen($root)), '/');
            $url = rtrim((string)$this->grav['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
            return \Grav\Theme\Schpulawska\NaglowekWpisu::dane((array)$page->header(), $real, $url);
        });
        // t538u: czy zdjęcie wpisu („obraz”) pokazuje się też na górze wpisu (brak pola = tak)
        $f('sch_post_dni', fn($page) => \Grav\Theme\Schpulawska\PostPrzewodnik::dni($page));
        $f('sch_post_bible_url', fn($ref) => \Grav\Theme\Schpulawska\PostPrzewodnik::bibleUrl((string)$ref));
        $f('sch_post_refs', fn($raw) => \Grav\Theme\Schpulawska\PostPrzewodnik::parseRefs((string)$raw));
        $f('sch_post_dzis', fn() => \Grav\Theme\Schpulawska\PostPrzewodnik::dzisWarszawa());
        $f('sch_post_iso', fn($v) => \Grav\Theme\Schpulawska\PostPrzewodnik::normalizeDate($v));
        $f('sch_post_data_pl', fn($iso) => \Grav\Theme\Schpulawska\PostPrzewodnik::formatDatePl($iso));
        $f('sch_post_md', fn($md) => \Grav\Theme\Schpulawska\PostPrzewodnik::markdownHtml((string)$md));
        $f('sch_obraz_na_gorze', fn($page) => !$page || !is_object($page) || !method_exists($page, 'header') || \Grav\Theme\Schpulawska\NaglowekWpisu::obrazNaGorze((array)$page->header()));
        $f('sch_jako_lista', fn($v) => \Grav\Theme\Schpulawska\Wybor::jakoLista($v));
        $f('sch_lista_pl', fn($v, $male = false) => \Grav\Theme\Schpulawska\Wybor::złącz(\Grav\Theme\Schpulawska\Wybor::jakoLista($v), (bool)$male));
        $f('sch_dni', fn($v) => \Grav\Theme\Schpulawska\Wybor::dni($v));
        $f('sch_czestotliwosci', fn($v) => \Grav\Theme\Schpulawska\Wybor::czestotliwosci($v));
        $f('sch_dla_kogo', fn($v) => \Grav\Theme\Schpulawska\Wybor::dlaKogo($v));

        $f('sch_wydarzenia_js', [$this, 'eventsForJs']);
        $f('sch_nadchodzace', fn($loc, $n = 7) => Tresci::najblizszeWydarzenia(Tresci::locKey($loc), Tresci::extraFor($loc), (int)$n));
        $f('sch_paleta', [$this, 'paleta']);
        // t430u: styl przycisków z „Wygląd całej strony” (portal bierze ustawienie Mokotowa)
        // t438u: ustawienia „wyglad” – najpierw ze strony (w podglądzie panelu to nagłówek z formularza podglad_L), potem z lokalizacji
        $wg0 = function ($p) { if (!$p) return []; if (is_array($p)) return (array)($p['wyglad'] ?? []); $h = $p->header(); $w = $h instanceof \ArrayAccess ? ($h['wyglad'] ?? null) : (is_object($h) ? ($h->wyglad ?? null) : (((array)$h)['wyglad'] ?? null)); return (array)($w ?? []); };
        $wyglad = function ($loc, $page = null) use ($wg0) { $pw = ($page && $page !== $loc) ? $wg0($page) : []; return $pw ?: $wg0($loc); };
        $f('sch_przyciski', function ($loc = null, $page = null) use ($wyglad) { return ((string)($wyglad($loc, $page)['przyciski'] ?? '')) === 'stare' ? 'stare' : 'obrys'; });
        // t442u: dwa niezależne ustawienia: zdjęcie na górze (wyglad.zdjecie_szer: pelna|ogr, domyślnie pelna; boki rozmyte|kolor)
        // i zawartość menu (wyglad.menu_szer: 1280–1920 lub 'pelna', domyślnie 1600). Stary klucz szer_max (t438u) → szerokość menu/zdjęcia.
        $f('sch_szerokosc', function ($loc = null, $page = null) use ($wyglad) {
            $W = $wyglad($loc, $page);
            $num = fn($v) => max(1280, min(1920, (int)$v ?: 1600));
            $ms = $W['menu_szer'] ?? ($W['szer_max'] ?? 1600);
            $menuPelna = (string)$ms === 'pelna';
            $mx = $menuPelna ? 1600 : $num($ms);
            $zdj = (string)($W['zdjecie_szer'] ?? 'pelna') === 'ogr' ? 'ogr' : 'pelna';
            $kol = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($W['boki_kolor'] ?? '')) ? (string)$W['boki_kolor'] : '';
            $boki = (string)($W['boki'] ?? '') === 'kolor' ? 'kolor' : 'rozmyte';
            return ' data-szer="' . $zdj . '" data-boki="' . $boki . '" data-menu="' . ($menuPelna ? 'pelna' : 'kol') . '" style="--top-max:' . $mx . 'px;--menu-max:' . $mx . 'px' . ($kol ? ';--boki-kolor:' . $kol : '') . '"';
        });
        $f('sch_podziel', fn($html, $tryb = 'h3') => \Grav\Theme\Schpulawska\Poznaj::podziel((string)$html, (string)$tryb));
        $f('sch_nabozenstwa', fn($html) => \Grav\Theme\Schpulawska\Poznaj::nabozenstwa((string)$html));
        $f('sch_odtwarzacz_ust', function () {
            $file = \Grav\Common\Grav::instance()['locator']->findResource('user://data', true) . '/redakcja/odtwarzacz.json';
            $c = is_file($file) ? (json_decode((string)@file_get_contents($file), true) ?: []) : [];
            $t = (int)($c['tempo_przewijania'] ?? 5); if (!in_array($t, [3, 5, 8], true)) $t = 5;
            return ['dzwiek' => ($c['dzwiek_przewijania'] ?? true) !== false, 'glosnosc' => max(0, min(1, (float)($c['glosnosc_przewijania'] ?? 0.6))), 'tempo' => $t];
        });
        $f('sch_cytat_css', fn() => class_exists(\Grav\Theme\Schpulawska\Cytat::class) ? \Grav\Theme\Schpulawska\Cytat::css() : ''); // t497u
        $f('sch_co_robimy', fn() => \Grav\Theme\Schpulawska\CoRobimy::widoczne());
        $f('sch_co_robimy_adresy', fn() => \Grav\Theme\Schpulawska\CoRobimy::adresy());
        $f('sch_co_robimy_zdjecie', fn($slug) => \Grav\Theme\Schpulawska\CoRobimy::zdjecieDla((string)$slug));
        $f('sch_zbiorczy_adres', function ($adres, $key = 'mokotow') {
            $a = trim((string)$adres);
            $sl = trim($a, '/');
            $m = \Grav\Theme\Schpulawska\Poznaj::mapa(trim((string)$key, '/'));
            if ($sl !== '' && isset($m[$sl])) return $m[$sl][0] . '#' . $m[$sl][1];
            return $a;
        });
        $f('sch_zwin_menu', fn($sub, $key = 'mokotow') => \Grav\Theme\Schpulawska\Poznaj::zwinMenu((array)$sub, trim((string)$key, '/')));
        $f('sch_sekcje_zbiorcze', fn($key, $doc, $kol = []) => \Grav\Theme\Schpulawska\Poznaj::sekcjeStrony(trim((string)$key, '/'), (string)$doc, (array)$kol));
        $f('sch_obrazki_strony', fn($html, $sp) => \Grav\Theme\Schpulawska\Poznaj::sciezkiObrazow((string)$html, $sp));
        // t353u: tryb podglądu z panelu (wyłącznie gdy ?podglad jest w URL i użytkownik jest zalogowany w panelu)
        $f('sch_podglad_panel', function () {
            $u = $this->grav['uri'];
            if (!isset($_GET['podglad']) && ($u->query('podglad') === null || $u->query('podglad') === '')) return false;
            try {
                $sess = $this->grav['session'];
                if (!$sess->isStarted() && !empty($_COOKIE)) $sess->start();
                return !empty($sess->panel_user);
            } catch (\Throwable $e) { return false; }
        });
        $f('sch_panel_rel', function ($pg) {
            if (!$pg || !method_exists($pg, 'path')) return '';
            $root = rtrim((string)realpath((string)$this->grav['locator']->findResource('page://', true)), '/');
            $path = rtrim((string)realpath((string)$pg->path()), '/');
            if ($root !== '' && $path !== '' && str_starts_with($path, $root . '/')) return substr($path, strlen($root) + 1);
            return '';
        });
        $f('sch_bloki_glownej', fn($h = null) => Tresci::blokiGlownej($h ?? [], true));
        $twig->addFunction(new \Twig\TwigFunction('sch_fakt_ikona', fn($id, $class = '') => Ikony::svg((string)$id, (string)$class), ['is_safe' => ['html']]));
        $f('sch_status', function ($code) {
            // Grav ustawia kod odpowiedzi z nagłówka strony (http_response_code) po wyrenderowaniu szablonu.
            try { $pg = $this->grav['page']; $hd = $pg->header(); $hd->http_response_code = (int)$code; $pg->header($hd); } catch (\Throwable $e) {}
            if (!headers_sent()) http_response_code((int)$code);
            return '';
        });
        $f('sch_noindex', fn() => (bool)$this->config->get('themes.schpulawska.noindex', true));
    }

    /**
     * Paleta akcentu strony lokalizacji: a (neutralny grafit + niebieski z logo, domyślna), b (granat/teal), c (oliwka/szałwia)
     * albo czerwona (dawny wygląd). Ustawienie: nagłówek lokalizacji → wyglad.paleta. Podgląd: ?paleta=a|b|c|czerwona,
     * ale tylko na wersji testowej (noindex włączony) albo na localhost – na stronie docelowej parametr jest ignorowany.
     */
    public function paleta($loc = null): string
    {
        $ok = ['a', 'b', 'c', 'czerwona'];
        $h = $loc ? (array)$loc->header() : [];
        $p = (string)($h['wyglad']['paleta'] ?? 'a');
        if (!in_array($p, $ok, true)) $p = 'a';
        $q = (string)($_GET['paleta'] ?? '');
        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
        $local = $host === 'localhost' || str_starts_with($host, 'localhost:') || str_starts_with($host, '127.0.0.1');
        if ($q !== '' && in_array($q, $ok, true) && ((bool)$this->config->get('themes.schpulawska.noindex', true) || $local)) $p = $q;
        return $p;
    }

    /** Czas modyfikacji pliku (jako liczba) albo 0, gdy pliku nie ma. */
    public function assetVersion(string $uri): int
    {
        $path = $this->grav['locator']->findResource($uri, true);
        return ($path && is_file($path)) ? (int)filemtime($path) : 0;
    }

    /**
     * Wydarzenia dla kalendarza (JS): definicje + wystąpienia od początku poprzedniego miesiąca do +N miesięcy.
     * Zwraca ['defs' => [...], 'occ' => [[indeks, 'Y-m-d H:i:s', 'Y-m-d H:i:s'], ...]].
     */
    public function eventsForJs($loc, int $back = 1, int $fwd = 6): array
    {
        $key = Tresci::locKey($loc);
        $defs = Tresci::wydarzeniaDef($key, Tresci::extraFor($loc));
        $past = Tresci::pokazMinione($loc);
        // Domyślnie tylko wydarzenia, które trwają lub dopiero będą (czas serwera, strefa Europe/Warsaw).
        $from = $past ? strtotime(date('Y-m-01 00:00:00') . " -$back month") : time();
        $to = strtotime(date('Y-m-01 00:00:00') . ' +' . ($fwd + 1) . ' month') - 1;
        $occ = array_map(fn($o) => [$o[0], date('Y-m-d H:i:s', $o[1]), date('Y-m-d H:i:s', $o[2])], Tresci::wystapienia($defs, $from, $to));
        $used = array_flip(array_map(fn($o) => $o[0], $occ));
        $d = array_map(fn($x) => ['id' => $x['id'], 'title' => $x['title'], 'place' => $x['place'], 'desc' => $x['desc'], 'descHtml' => $x['descHtml'], 'img' => $x['img'], 'scope' => $x['scope'], 'sample' => $x['sample'], 'link' => $x['link'], 'kol' => $x['kol'] ?? null, 'rytm' => $x['rytm'] ?? ''], $defs);
        // definicje bez żadnego terminu w zakresie (np. całkiem minione wydarzenia) nie trafiają do kodu strony
        foreach (array_keys($d) as $i) if (!isset($used[$i])) $d[$i] = null;
        return ['defs' => $d, 'occ' => $occ, 'past' => $past, 'now' => date('Y-m-d H:i:s'), 'kolory' => \Grav\Theme\Schpulawska\KolorKal::dlaKalendarza($this->grav)];
    }

    /* ---------------- Transkrypcje: plik dla jednego nagrania i wyszukiwanie ---------------- */

    private function serveTranskrypcje(string $path): void
    {
        $send = function (int $code, string $json, int $maxAge) {
            while (ob_get_level() > 0) @ob_end_clean();
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
            header('Access-Control-Allow-Origin: *');
            header('Cache-Control: public, max-age=' . $maxAge);
            header('X-Robots-Tag: noindex, nofollow');
            echo $json;
            exit;
        };
        if ($path === '/api-feed/transkrypcja') {
            $f = \Grav\Theme\Schpulawska\Transkrypcje::plik((string)($_GET['v'] ?? ''), (string)($_GET['l'] ?? 'pl'));
            if (!$f) $send(404, '{"blad":"Brak transkrypcji"}', 300);
            $raw = (string)file_get_contents($f);
            $data = json_decode($raw, true);
            $sf = dirname($f) . '/audio-sync.json';
            if (is_array($data) && is_file($sf)) {
                $sync = json_decode((string)file_get_contents($sf), true);
                $vid = (string)($data['v'] ?? ($_GET['v'] ?? ''));
                $m = is_array($sync) ? ($sync[$vid] ?? null) : null;
                if (is_array($m) && isset($m['audio_offset'], $m['audio_skala']) && empty($m['blad'])) {
                    $data['audio_offset'] = (float)$m['audio_offset'];
                    $data['audio_skala'] = (float)$m['audio_skala'];
                    if (isset($m['audio_dlugosc'])) $data['audio_dlugosc'] = (float)$m['audio_dlugosc'];
                }
                $send(200, json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 3600);
            }
            $send(200, $raw, 86400);
        }
        $key = (string)($_GET['lokalizacja'] ?? 'mokotow');
        if (!isset(Tresci::NAZWY[$key])) $key = 'mokotow';
        $q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 120);
        $send(200, json_encode(['q' => $q, 'wyniki' => \Grav\Theme\Schpulawska\Transkrypcje::szukaj($key, $q)], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), 600);
    }

    /* ---------------- Kanał JSON dla aplikacji ---------------- */

    public function onPagesInitialized(): void
    {
        if (!$this->config->get('system.timezone')) date_default_timezone_set((string)$this->config->get('themes.schpulawska.strefa_czasowa', 'Europe/Warsaw'));
        $uri = $this->grav['uri'];
        $path = rtrim((string)$uri->path(), '/');
        $ext = (string)$uri->extension();
        if (preg_match('~^/(mokotow|ursynow)/kalendarz/ics$~', $path, $m)
            || (preg_match('~^/(mokotow|ursynow)/kalendarz$~', $path, $m) && $ext === 'ics')) {
            $this->serveIcs($m[1]);
            return;
        }
        // t547u: wpis aktualności z flagą „prosto” nie ma własnej strony – ?w=<id> przekierowuje (302) pod adres z przycisku
        if (preg_match('~^/(mokotow|ursynow)/aktualnosci$~', $path, $m) && isset($_GET['w']) && !isset($_GET['podglad'])) {
            $wid = trim((string)$_GET['w']);
            foreach (Tresci::aktualnosci($m[1]) as $a) {
                if ((string)$a['id'] !== $wid) continue;
                $cel = Tresci::aktProsto($a, (string)Tresci::locByKey($m[1])?->url(false));
                if ($cel !== '') { $this->grav->redirect($cel, 302); return; }
                break;
            }
        }
        // Dawne podstrony działów „Poznaj nas”, „Dzieci i młodzież” i „Dorośli i seniorzy” są sekcjami wspólnych stron: stare adresy kierują na kotwice.
        if (preg_match('~^/(mokotow|ursynow)/([a-z0-9-]+)$~', $path, $m)
            && !isset($_GET['podglad']) && ($uri->query('podglad') === null || $uri->query('podglad') === '')) {
            // t345u: przypisanie z panelu (sekcja_zbiorcza) albo domyślne; „brak” = strona działa osobno, bez przekierowania
            $mapa = \Grav\Theme\Schpulawska\Poznaj::mapa($m[1]);
            if (isset($mapa[$m[2]])) {
                [$docelowa, $kotwica] = $mapa[$m[2]];
                $this->grav->redirect('/' . $m[1] . '/' . $docelowa . '#' . $kotwica, 301);
                return;
            }
        }
        if ($path === '/api-feed/transkrypcja' || $path === '/api-feed/szukaj-transkrypcje') { $this->serveTranskrypcje($path); return; }
        if (!preg_match('~^/api-feed/(aktualnosci|kazania|wydarzenia)(\.json)?$~', $path . ($ext && !str_ends_with($path, '.' . $ext) ? '.' . $ext : ''), $m)) return;
        $type = $m[1];
        $key = (string)($_GET['lokalizacja'] ?? 'mokotow');
        if (!isset(Tresci::NAZWY[$key])) $key = 'mokotow';
        $loc = Tresci::locByKey($key);
        $base = rtrim($this->grav['uri']->rootUrl(true), '/');
        $abs = function ($u) use ($base) { return ($u === '' || preg_match('~^(https?:)?//~', $u)) ? $u : $base . '/' . ltrim(preg_replace('~^' . preg_quote($this->grav['uri']->rootUrl(false), '~') . '~', '', $u), '/'); };
        $locRoute = $loc ? $loc->url(true) : $base;
        $data = ['lokalizacja' => $key, 'nazwa' => Tresci::NAZWY[$key], 'wygenerowano' => date('c'), 'typ' => $type];

        if ($type === 'aktualnosci') {
            $items = [];
            foreach (Tresci::aktualnosci($key) as $a) {
                $p = $a['_page'];
                $items[] = [
                    'id' => $a['id'], 'tytul' => $a['tytul'], 'data' => $a['data'], 'wstep' => $a['wstep'],
                    'tresc_html' => (string)$p->content(), 'obraz' => $abs($a['obraz_duzy']), 'miniatura' => $abs($a['obraz']),
                    'wyroznij' => $a['wyroznij'], 'gdzie' => $a['gdzie'], 'przyklad' => $a['przyklad'],
                    'link' => Tresci::aktProsto($a, $locRoute, true) ?: $locRoute . '/aktualnosci?w=' . rawurlencode($a['id']),
                    'przycisk' => $a['przycisk_link'] !== '' ? ['tekst' => $a['przycisk_tekst'], 'link' => $abs($a['przycisk_link'])] : null,
                ];
            }
            $data['wpisy'] = $items;
        } elseif ($type === 'kazania') {
            $series = [];
            foreach (Tresci::serie($key) as $s) {
                $s['cover'] = $abs($s['cover']);
                $s['coverThumb'] = $abs($s['coverThumb']);
                foreach ($s['sermons'] as &$e) { $e['thumb'] = $abs($e['thumb']); }
                unset($e);
                $s['link'] = $locRoute . '/nauczanie/seria?s=' . rawurlencode($s['id']);
                $series[] = $s;
            }
            $data['serie'] = $series;
        } else {
            // Domyślnie od TERAZ (trwające i przyszłe). Wcześniejsze „od” działa tylko, gdy lokalizacja ma włączone
            // „Pokaż minione wydarzenia w kalendarzu”; inaczej zakres zaczyna się od teraz.
            $now = time();
            $from = isset($_GET['od']) ? strtotime((string)$_GET['od']) : $now;
            if (!$from) $from = $now;
            if ($from < $now && !Tresci::pokazMinione($loc)) $from = $now;
            $to = isset($_GET['do']) ? strtotime((string)$_GET['do'] . ' 23:59:59') : strtotime('+3 months', $from);
            if (!$to || $to < $from) $to = strtotime('+3 months', $from);
            $to = min($to, strtotime('+18 months', $from));
            $defs = Tresci::wydarzeniaDef($key, Tresci::extraFor($loc));
            $items = [];
            foreach (Tresci::wystapienia($defs, $from, $to) as $o) {
                $d = $defs[$o[0]];
                $items[] = ['id' => $d['id'] . '@' . date('Y-m-d', $o[1]), 'wydarzenie' => $d['id'], 'tytul' => $d['title'],
                    'poczatek' => date('c', $o[1]), 'koniec' => date('c', $o[2]), 'miejsce' => $d['place'], 'opis' => $d['desc'], 'opis_html' => $d['descHtml'],
                    'obraz' => $abs($d['img']), 'gdzie' => $d['scope'], 'przyklad' => $d['sample'], 'link' => $abs($d['link']), 'rytm' => $d['rytm'] ?? ''];
            }
            $data['od'] = date('Y-m-d', $from);
            $data['do'] = date('Y-m-d', $to);
            $data['wydarzenia'] = $items;
        }

        while (ob_get_level() > 0) @ob_end_clean();
        http_response_code(200);
        header('Content-Type: application/json; charset=utf-8');
        header('Access-Control-Allow-Origin: *');
        header('Cache-Control: public, max-age=300');
        if ($this->config->get('themes.schpulawska.noindex', true)) header('X-Robots-Tag: noindex, nofollow');
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (json_last_error()) header('X-Feed-Warning: ' . json_last_error_msg());
        echo $json;
        exit;
    }

    /** Plik .ics albo przekierowanie do Google Kalendarza: /{lokalizacja}/kalendarz/ics?id=&d=&typ=&dest=. */
    private function serveIcs(string $locKey): void
    {
        $id = (string)($_GET['id'] ?? '');
        $typ = (string)($_GET['typ'] ?? 'wydarzenie');
        if ($typ !== 'aktualnosc') $typ = 'wydarzenie';
        $day = (string)($_GET['d'] ?? '');
        if ($day !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) $day = '';
        $payload = Ics::resolve($locKey, $typ, $id, $day !== '' ? $day : null);
        $noindex = (bool)$this->config->get('themes.schpulawska.noindex', true);
        if (!$payload) {
            while (ob_get_level() > 0) @ob_end_clean();
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            if ($noindex) header('X-Robots-Tag: noindex, nofollow');
            echo 'Nie znaleziono wydarzenia albo brakuje daty i godziny.';
            exit;
        }
        if ((string)($_GET['dest'] ?? '') === 'google') {
            while (ob_get_level() > 0) @ob_end_clean();
            header('Location: ' . Ics::googleUrl($payload), true, 302);
            if ($noindex) header('X-Robots-Tag: noindex, nofollow');
            exit;
        }
        $ics = Ics::calendar($payload);
        $fn = preg_replace('~[^a-z0-9._-]+~', '-', strtolower($payload['filename'])) ?: 'wydarzenie.ics';
        while (ob_get_level() > 0) @ob_end_clean();
        http_response_code(200);
        header('Content-Type: text/calendar; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fn . '"; filename*=UTF-8\'\'' . rawurlencode($payload['filename']));
        header('Cache-Control: private, max-age=300');
        if ($noindex) header('X-Robots-Tag: noindex, nofollow');
        echo $ics;
        exit;
    }

}
