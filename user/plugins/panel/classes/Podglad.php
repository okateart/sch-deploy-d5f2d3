<?php
namespace Grav\Plugin\Panel;

use Grav\Common\Grav;
use Grav\Plugin\Panel\Sanitizer;
use Grav\Theme\Schpulawska\Tresci;
use Grav\Theme\Schpulawska\Wybor;
use Grav\Theme\Schpulawska\Ikony;

/**
 * Podgląd niezapisanej edycji: składa HTML z prawdziwych szablonów motywu, nic nie zapisuje na dysku.
 */
class Podglad
{
    private const MIES = [1=>'stycznia',2=>'lutego',3=>'marca',4=>'kwietnia',5=>'maja',6=>'czerwca',7=>'lipca',8=>'sierpnia',9=>'września',10=>'października',11=>'listopada',12=>'grudnia'];
    private const DNI = ['niedziela','poniedziałek','wtorek','środa','czwartek','piątek','sobota'];
    private const DNI_KROTKO = [1=>'pon.',2=>'wt.',3=>'śr.',4=>'czw.',5=>'pt.',6=>'sob.',7=>'niedz.'];

    public function __construct(private Grav $grav, private array $ctx) {}

    public function render(array $post): string
    {
        $typ = (string)($post['typ'] ?? $post['_typ'] ?? '');
        $widok = (string)($post['widok'] ?? 'artykul');
        try {
            return match ($typ) {
                'aktualnosc' => $widok === 'karta' ? $this->aktualnoscNaGlownej($post) : $this->twig('podglad.html.twig', ['typ' => 'aktualnosc', 'widok' => $widok, 'one' => $this->aktualnosc($post)]),
                'wydarzenie' => $this->twig('podglad.html.twig', ['typ' => 'wydarzenie', 'ev' => $this->wydarzenie($post)]),
                'seria' => $this->twig('podglad.html.twig', ['typ' => 'seria', 'seria' => $this->seria($post)]),
                'strona' => $this->strona($post),
                'glowna' => $this->glowna($post),
                'portal' => $this->portal($post),
                default => $this->blad('Nie wiem, którego wpisu dotyczy podgląd.'),
            };
        } catch (\Throwable $e) {
            $this->grav['log']->error('panel-podglad: ' . $e->getMessage());
            return $this->blad('Nie udało się złożyć podglądu. Sprawdź, czy wszystkie wymagane pola są wypełnione, i spróbuj jeszcze raz.');
        }
    }

    /* ---------------- typy ---------------- */

    private function aktualnosc(array $p): array
    {
        $slug = trim((string)($p['slug'] ?? ''));
        $title = trim((string)($p['tytul'] ?? '')) ?: 'Bez tytułu';
        $gdzie = in_array($p['gdzie'] ?? '', ['razem', 'mokotow', 'ursynow'], true) ? $p['gdzie'] : 'razem';
        $data = (string)($p['data'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data)) $data = date('Y-m-d');
        $termD = (string)($p['termin_dzien'] ?? ''); $termT = (string)($p['termin_godz'] ?? '');
        $term = ($termD && $termT) ? $termD . ' ' . $termT : '';
        $file = $slug !== '' ? ($this->ctx['itemFile'])('aktualnosc', $slug) : null;
        $dir = $file ? dirname($file) : null;
        $html = ($this->ctx['saveHtml'])((string)($p['tresc'] ?? ''), $dir);
        $html = $this->sciezkiObrazow($html, $dir);
        $img = $this->obraz($p, $file, 'obraz');
        $etykiety = ['razem' => 'Mokotów + Ursynów', 'mokotow' => 'Tylko Mokotów', 'ursynow' => 'Tylko Ursynów'];
        return [
            'id' => $slug ?: 'podglad',
            'tytul' => $title,
            'data' => $data,
            'data_tekst' => $this->dataPl($data),
            'termin' => $term ? @strtotime($term) : null,
            'wstep' => trim((string)($p['wstep'] ?? '')),
            'obraz' => $img, 'obraz_duzy' => $img, 'obraz_w' => 0, 'obraz_h' => 0,
            'wyroznij' => !empty($p['wyroznij']),
            'na_glownej' => !isset($p['na_glownej']) || $p['na_glownej'] !== '',
            'pokaz_date' => !isset($p['pokaz_date']) || $p['pokaz_date'] !== '',
            'gdzie' => $gdzie,
            'etykieta' => $etykiety[$gdzie] ?? $gdzie,
            'przycisk_tekst' => trim((string)($p['przycisk_tekst'] ?? '')),
            'przycisk_link' => trim((string)($p['przycisk_link'] ?? '')),
            'przyklad' => false,
            'tresc_html' => $html,
            'wyr' => $this->wyroznienie($p, $file),
            'wyr_kolejnosc' => (isset($p['wyroznij_kolejnosc']) && ctype_digit((string)$p['wyroznij_kolejnosc']) && (int)$p['wyroznij_kolejnosc'] > 0) ? (int)$p['wyroznij_kolejnosc'] : null,
            'archiwum' => !empty($p['archiwum']),
            'rodzaj' => (($p['rodzaj'] ?? '') === 'dzialanie') ? 'dzialanie' : 'aktualnosc',
            // t537u / t538u
            'nh' => $this->naglowekWpisu($p, $file),
            'obraz_na_gorze' => !isset($p['obraz_na_gorze_form']) || (isset($p['obraz_na_gorze']) && $p['obraz_na_gorze'] !== ''),
        ];
    }

    /** t537u: „Nagłówek wpisu” z niezapisanych pól. Nowe pliki z dysku wstawia panel.js lokalnie (blob:), galeria – adres z galerii. */
    private function naglowekWpisu(array $p, ?string $file): ?array
    {
        if (!isset($p['naglowek_form'])) return null;
        foreach (['Wyroznienie', 'NaglowekWpisu'] as $c) {
            $f = GRAV_ROOT . '/user/themes/schpulawska/classes/' . $c . '.php';
            if (!class_exists('\\Grav\\Theme\\Schpulawska\\' . $c) && is_file($f)) require_once $f;
        }
        $N = '\\Grav\\Theme\\Schpulawska\\NaglowekWpisu';
        $h = $file ? (($this->ctx['readMd'])($file))[0] : [];
        foreach (['naglowek_tlo', 'naglowek_wysokosc', 'naglowek_przyciemnienie', 'naglowek_kolor', 'naglowek_pozycja'] as $k) if (isset($p[$k])) $h[$k] = $p[$k];
        $hx = trim((string)($p['naglowek_kolor_hex'] ?? ''));
        if ($hx !== '') $h['naglowek_kolor_hex'] = $hx;
        $ov = [];
        $gal = trim((string)($p['naglowek_galeria'] ?? ''));
        if ($gal !== '') {
            $G = $this->ctx['galeria'];
            $z = $G->znajdz($gal) ?? $G->poNazwie(basename($gal));
            if ($z && (string)($z['rel'] ?? '') !== '') {
                $ov['plik_url'] = $this->ctx['pagesUrl'] . implode('/', array_map('rawurlencode', explode('/', (string)$z['rel'])));
                $ov['plik_path'] = $G->sciezka($z);
            }
        } elseif (!empty($p['naglowek_usun_plik'])) {
            $ov['bez_pliku'] = true;
        }
        if (!empty($p['naglowek_usun_film'])) $ov['film'] = '';
        elseif (isset($p['naglowek_film'])) {
            $yt = trim((string)$p['naglowek_film']);
            $zapisany = trim((string)($h['naglowek_film'] ?? ''));
            if ($yt !== '') $ov['film'] = $yt;
            elseif ($zapisany !== '' && !$N::jestPlikiemFilmu($zapisany)) $ov['film'] = '';
        }
        $dir = $file ? dirname($file) : '';
        $rel = $dir !== '' ? $this->relFromPages($dir) : null;
        $dirUrl = $rel !== null ? $this->ctx['pagesUrl'] . implode('/', array_map('rawurlencode', explode('/', $rel))) : '';
        try { return $N::dane($h, $dir, $dirUrl, $ov); } catch (\Throwable $e) { return null; }
    }

    /** Tło wyróżnienia z niezapisanych pól formularza (ta sama logika co na stronie głównej). */
    /**
     * t506u: prawdziwa strona główna lokalizacji (lokalizacja.html.twig) z niezapisanym wpisem w miejscu zapisanego.
     * Pozostałe wpisy – z zapisanych danych. Nic nie jest zapisywane; po załadowaniu przewija do „Aktualności”.
     */
    private function aktualnoscNaGlownej(array $post): string
    {
        $one = $this->aktualnosc($post);
        $key = in_array($one['gdzie'], ['mokotow', 'ursynow'], true) ? $one['gdzie'] : (in_array($post['loc'] ?? '', ['mokotow', 'ursynow'], true) ? $post['loc'] : 'mokotow');
        $loc = Tresci::locByKey($key);
        if (!$loc) return $this->blad('Nie znaleziono strony głównej lokalizacji.');
        Tresci::ustawPodglad($one);
        try { $html = $this->twig('lokalizacja.html.twig', ['page' => $loc], $loc); } finally { Tresci::ustawPodglad(null); }
        $js = '<script>(function(){function go(){var s=document.getElementById("aktualnosci");if(s)s.scrollIntoView({block:"start"});}'
            . 'if(document.readyState!=="loading")go();else document.addEventListener("DOMContentLoaded",go);addEventListener("load",go);})();</script>';
        return str_contains($html, '</body>') ? str_replace('</body>', $js . '</body>', $html) : $html . $js;
    }

    private function wyroznienie(array $p, ?string $file): array
    {
        foreach (['Wyroznienie', 'Tresci'] as $c) {
            $f = GRAV_ROOT . '/user/themes/schpulawska/classes/' . $c . '.php';
            if (!class_exists('\\Grav\\Theme\\Schpulawska\\' . $c) && is_file($f)) require_once $f;
        }
        $h = $file ? (($this->ctx['readMd'])($file))[0] : [];
        foreach (['wyroznienie_tlo', 'wyroznienie_rozmycie'] as $k) if (isset($p[$k])) $h[$k] = $p[$k];
        $kol = trim((string)($p['wyroznienie_kolor_hex'] ?? ''));
        if (\Grav\Theme\Schpulawska\Wyroznienie::hex($kol) === '') $kol = trim((string)($p['wyroznienie_kolor'] ?? ''));
        if ($kol !== '') $h['wyroznienie_kolor'] = $kol;
        if (isset($p['wyroznienie_kolor_wybrany'])) $h['wyroznienie_kolor_wybrany'] = $p['wyroznienie_kolor_wybrany'] === '1';
        if (!empty($p['usun_zdjecie'])) $h['obraz'] = '';
        if (!empty($p['usun_tlo_grafika'])) $h['wyroznienie_tlo_plik'] = '';
        $page = null;
        if ($file) { try { $page = $this->grav['pages']->get(dirname($file)); } catch (\Throwable $e) { $page = null; } }
        $img = $this->obraz($p, $file, 'obraz');
        try {
            return \Grav\Theme\Schpulawska\Tresci::wyroznienieTlo($page ?: null, $h, false, $file ? dirname($file) : null, $img !== '' ? $img : null);
        } catch (\Throwable $e) {
            return ['tryb' => 'kolor', 'style' => '', 'bg' => ''];
        }
    }

    private function wydarzenie(array $p): array
    {
        $slug = trim((string)($p['slug'] ?? ''));
        $file = $slug !== '' ? ($this->ctx['itemFile'])('wydarzenie', $slug) : null;
        $d = (string)($p['data'] ?? date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $d = date('Y-m-d');
        $t0 = (string)($p['od'] ?? '18:00'); if (!preg_match('/^\d{1,2}:\d{2}$/', $t0)) $t0 = '18:00';
        $t1 = (string)($p['do'] ?? ''); if ($t1 !== '' && !preg_match('/^\d{1,2}:\d{2}$/', $t1)) $t1 = '';
        $miejsce = trim((string)($p['miejsce'] ?? ''));
        if ($miejsce === '__inne__') $miejsce = trim((string)($p['miejsce_inne'] ?? ''));
        $locs = $p['lokalizacje'] ?? [];
        if (!is_array($locs)) $locs = $locs === '' ? [] : [$locs];
        $locs = array_values(array_intersect($locs, ['mokotow', 'ursynow']));
        $gdzie = count($locs) >= 2 ? 'razem' : ($locs[0] ?? (string)($p['gdzie'] ?? 'razem'));
        $rep = (string)($p['powtarzaj'] ?? 'nie');
        $dni = class_exists(Wybor::class) ? Wybor::dni($p['dni'] ?? []) : [];
        $rytm = class_exists(Wybor::class) ? Wybor::rytm($rep, $dni) : '';
        $opis = ($this->ctx['inlineHtml'])((string)($p['opis'] ?? ''));
        $opis = $this->sciezkiObrazow($opis, $file ? dirname($file) : null);
        $ts = strtotime($d . ' ' . $t0) ?: time();
        $when = self::DNI[(int)date('w', $ts)] . ', ' . (int)date('j', $ts) . ' ' . self::MIES[(int)date('n', $ts)] . ' ' . date('Y', $ts);
        $godz = $t1 !== '' ? $t0 . '–' . $t1 : $t0;
        $etykiety = ['razem' => 'Mokotów + Ursynów', 'mokotow' => 'Tylko Mokotów', 'ursynow' => 'Tylko Ursynów'];
        return [
            'title' => trim((string)($p['tytul'] ?? '')) ?: 'Bez nazwy',
            'img' => $this->obraz($p, $file, 'obraz'),
            'place' => $miejsce,
            'when' => $when . ', ' . $godz . ($miejsce !== '' ? ' · ' . $miejsce : ''),
            'day' => (int)date('j', $ts),
            'mon' => mb_substr(self::MIES[(int)date('n', $ts)], 0, 3),
            'dow' => self::DNI[(int)date('w', $ts)],
            'time' => $godz,
            'rytm' => $rytm,
            'descHtml' => $opis,
            'scope' => $gdzie,
            'etykieta' => $etykiety[$gdzie] ?? $gdzie,
        ];
    }

    private function seria(array $p): array
    {
        $slug = trim((string)($p['slug'] ?? ''));
        $file = $slug !== '' ? ($this->ctx['itemFile'])('seria', $slug) : null;
        $h = []; $kazania = [];
        if ($file) { [$h] = ($this->ctx['readMd'])($file); $kazania = (array)($h['kazania'] ?? []); }
        $opis = ($this->ctx['inlineHtml'])((string)($p['opis'] ?? ''));
        $opis = $this->sciezkiObrazow($opis, $file ? dirname($file) : null);
        return [
            'title' => trim((string)($p['tytul'] ?? '')) ?: 'Bez tytułu',
            'year' => (int)($p['rok'] ?? ($h['rok'] ?? date('Y'))),
            'cover' => $this->obraz($p, $file, 'okladka'),
            'descHtml' => $opis,
            'playlista' => trim((string)($p['playlista'] ?? '')),
            'aktualna' => !empty($p['aktualna']),
            'kaznodzieja' => trim((string)($p['kaznodzieja'] ?? '')),
            'count' => count($kazania),
        ];
    }

    private function strona(array $p): string
    {
        $rel = rawurldecode(trim((string)($p['rel'] ?? '')));
        $pages = ($this->ctx['editablePages'])();
        if ($rel === '' || !isset($pages[$rel])) return $this->blad('Nie znaleziono tej strony.');
        $file = $this->ctx['pagesRoot'] . '/' . $rel . '/tresc.md';
        [$h] = ($this->ctx['readMd'])($file);
        $h['title'] = trim((string)($p['tytul'] ?? '')) ?: (string)($h['title'] ?? 'Strona');
        $h['nadtytul'] = trim((string)($p['nadtytul'] ?? ''));
        $w = trim((string)($p['wstep'] ?? ''));
        if ($w === '') unset($h['wstep']); else $h['wstep'] = $w;
        if (!empty($p['usun_zdjecie'])) unset($h['zdjecie']);
        // t353u: podgląd całej strony zbiorczej w ramce edytora podstrony
        if (($p['widok'] ?? '') === 'zbiorcza' && class_exists(\Grav\Theme\Schpulawska\Poznaj::class)) {
            $sl = preg_replace('/^\d+\./', '', basename($rel));
            $locSlug = preg_replace('/^\d+\./', '', explode('/', $rel)[0]);
            $zb = trim((string)($p['sekcja_zbiorcza'] ?? ''));
            if ($zb === '') $zb = \Grav\Theme\Schpulawska\Poznaj::domyslna($sl);
            if ($zb !== '' && $zb !== 'brak') {
                $zbPage = $this->grav['pages']->find('/' . $locSlug . '/' . $zb, true);
                if ($zbPage) return $this->twig('poznaj.html.twig', ['page' => $zbPage], $zbPage);
            }
        }
        $real = $this->grav['pages']->get(dirname($file));
        if (!$real) {
            // spróbuj po trasie z listy
            $route = (string)($pages[$rel]['route'] ?? '');
            $real = $route !== '' ? $this->grav['pages']->find($route) : null;
        }
        if (!$real) return $this->blad('Nie udało się wczytać strony do podglądu.');
        $html = ($this->ctx['saveHtml'])((string)($p['tresc'] ?? ''), dirname($file));
        $html = $this->sciezkiObrazow($html, dirname($file));
        $grupy = ($this->ctx['isGrupyPage'])($rel, $h);
        if ($grupy) $h = ($this->ctx['grupyFromPost'])($h);
        $tpl = $grupy ? 'grupy.html.twig' : 'tresc.html.twig';
        return $this->twig($tpl, [
            'page' => $real,
            'podglad_h' => $h,
            'podglad_title' => (string)$h['title'],
            'podglad_html' => $html,
        ], $real);
    }

    private function glowna(array $p): string
    {
        $name = trim((string)($p['loc'] ?? 'mokotow'));
        $files = ($this->ctx['homeFiles'])();
        if (!isset($files[$name])) $name = (string)array_key_first($files);
        if (!$name || !isset($files[$name])) return $this->blad('Nie znaleziono strony głównej.');
        $file = $files[$name];
        [$h] = ($this->ctx['readMd'])($file);
        $in = function (string $k, int $max = 200) use ($p) {
            return mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($p[$k] ?? '')))), 0, $max);
        };
        // t328: pola wielowierszowe – zachowaj złamania linii (Shift+Enter), tak jak przy zapisie
        $ml = function (string $k, int $max = 200) use ($p) {
            $v = strip_tags((string)($p[$k] ?? ''));
            $v = str_replace(["\r\n", "\r"], "\n", $v);
            $v = preg_replace('/[^\S\n]+/u', ' ', $v);
            $v = preg_replace('/ *\n */', "\n", $v);
            $v = preg_replace('/\n{3,}/', "\n\n", $v);
            return mb_substr(trim($v), 0, $max);
        };
        $H = (array)($h['hero'] ?? []);
        foreach (['plakietka' => 40, 'tytul' => 80, 'tytul_wyrozniony' => 60, 'opis' => 400, 'przycisk_dojazd' => 40, 'zdjecie_opis' => 160] as $k => $max) {
            if (isset($p['hero_' . $k])) $H[$k] = $k === 'opis' ? $ml('hero_' . $k, $max) : $in('hero_' . $k, $max);
        }
        foreach (array_keys((array)($H['fakty'] ?? [])) as $i) {
            if (isset($p['fakt_tytul_' . $i])) $H['fakty'][$i]['tytul'] = $in('fakt_tytul_' . $i, 80);
            if (isset($p['fakt_opis_' . $i])) $H['fakty'][$i]['opis'] = $in('fakt_opis_' . $i, 120);
            if (array_key_exists('fakt_ikona_' . $i, $p)) {
                $ik = strtolower(trim((string)$p['fakt_ikona_' . $i]));
                if ($ik === '' || $ik === '__brak') unset($H['fakty'][$i]['ikona']);
                elseif (class_exists(Ikony::class) && Ikony::czyZnana($ik)) $H['fakty'][$i]['ikona'] = $ik;
            }
            if (isset($p['fakt_link_strona_' . $i]) || isset($p['fakt_link_' . $i])) {
                $sel = (string)($p['fakt_link_strona_' . $i] ?? '');
                $wlasny = self::czystyLinkPodglad((string)($p['fakt_link_' . $i] ?? ''));
                if ($sel === '__inne__') $link = $wlasny;
                elseif ($sel !== '') $link = self::czystyLinkPodglad($sel);
                else $link = '';
                if ($link === '') unset($H['fakty'][$i]['link']);
                else $H['fakty'][$i]['link'] = $link;
            }
        }
        $HZ = '\\Grav\\Theme\\Schpulawska\\HeroZestawy';
        if (isset($p['zs']) && class_exists($HZ)) {
            [$zs, $akt, $pvz] = $HZ::zPost($p, $H, (array)($h['lokalizacja'] ?? []));
            $H['zestawy'] = $zs; $H['zestaw_aktywny'] = $akt; unset($H['napis']);
            if ($pvz !== '') $H['_pv_zestaw'] = $pvz;
        }
        // t427u: podgląd jak zapis – niezaznaczony przełącznik nie jest wysyłany, a napis/link/styl przycisków też muszą trafić do podglądu
        $heroForm = array_key_exists('hero_ogladaj_tekst', $p);
        foreach (['pokaz_plakietka', 'pokaz_opis', 'pokaz_ogladaj', 'pokaz_dojazd', 'pokaz_fakty'] as $pk) if ($heroForm || isset($p['hero_' . $pk])) $H[$pk] = !empty($p['hero_' . $pk]);
        if ($heroForm) {
            $H['ogladaj_tekst'] = $in('hero_ogladaj_tekst', 40);
            if (array_key_exists('hero_ogladaj_puls', $p)) $H['ogladaj_puls'] = !empty($p['hero_ogladaj_puls']);
            foreach (['ogladaj_link', 'dojazd_link'] as $lk) { $H[$lk] = $in('hero_' . $lk, 300); if (preg_match('/^\s*(javascript|data|vbscript):/i', $H[$lk])) $H[$lk] = ''; }
            foreach (['ogladaj_styl', 'dojazd_styl'] as $sk) { $sv = (string)($p['hero_' . $sk] ?? ''); $H[$sk] = in_array($sv, ['brand', 'ghost'], true) ? $sv : ''; }
            if (array_key_exists('hero_przycisk_dojazd', $p)) $H['przycisk_dojazd'] = $in('hero_przycisk_dojazd', 40);
        }
        $h['hero'] = $H;
        $S = (array)($h['sekcje'] ?? []);
        foreach (['kazania_tytul' => 60, 'kazania_opis' => 200, 'aktualnosci_tytul' => 60, 'aktualnosci_opis' => 200] as $k => $max) {
            if (isset($p['sekcje_' . $k])) $S[$k] = in_array($k, ['kazania_opis', 'aktualnosci_opis'], true) ? $ml('sekcje_' . $k, $max) : $in('sekcje_' . $k, $max);
        }
        if (isset($p['sekcje_aktualnosci_liczba'])) $S['aktualnosci_liczba'] = max(1, min(20, (int)$p['sekcje_aktualnosci_liczba']));
        if (isset($p['sekcje_kazania_liczba'])) $S['kazania_liczba'] = max(1, min(16, (int)$p['sekcje_kazania_liczba']));
        $h['sekcje'] = $S;
        $R = (array)($h['rodzina'] ?? []);
        if (array_key_exists('rodzina_tytul', $p) || array_key_exists('rodzina_opis', $p) || array_key_exists('rodzina_wesprzyj_tytul', $p)) {
            foreach (['tytul' => 120, 'opis' => 300, 'wesprzyj_tytul' => 80, 'wesprzyj_opis' => 400, 'wesprzyj_przycisk' => 30] as $k => $max) {
                if (isset($p['rodzina_' . $k])) $R[$k] = in_array($k, ['opis', 'wesprzyj_opis'], true) ? $ml('rodzina_' . $k, $max) : $in('rodzina_' . $k, $max);
            }
        }
        $h['rodzina'] = $R;
        $Gp = (array)($h['pas_grupy'] ?? []);
        if (array_key_exists('pas_grupy_tytul', $p) || array_key_exists('pas_grupy_nadtytul', $p) || array_key_exists('pas_grupy_przycisk', $p)) {
            foreach (['nadtytul' => 40, 'tytul' => 120, 'przycisk' => 30] as $k => $max) {
                if (isset($p['pas_grupy_' . $k])) $Gp[$k] = $in('pas_grupy_' . $k, $max);
            }
        }
        $h['pas_grupy'] = $Gp;
        $O = (array)($h['o_nas'] ?? []);
        foreach (['nadtytul' => 60, 'tytul' => 140, 'tekst' => 600] as $k => $max) {
            if (isset($p['o_nas_' . $k])) $O[$k] = $k === 'tekst' ? $ml('o_nas_' . $k, $max) : $in('o_nas_' . $k, $max);
        }
        $h['o_nas'] = $O;
        // t330: podgląd kolejności/usunięć zdjęć sekcji „O nas i kontakt” (nowe pliki widać dopiero po zapisaniu)
        if (!empty($p['o_nas_zdjecia_edytowane'])) {
            $lst = [];
            $op = $p['o_nas_opis_zdj'] ?? [];
            foreach ($p['o_nas_plik'] as $i => $plik) {
                $plik = basename(trim((string)$plik));
                if ($plik === '') continue;
                $opis = mb_substr(trim(strip_tags((string)(is_array($op) ? ($op[$i] ?? '') : ''))), 0, 160);
                $lst[] = $opis !== '' ? ['plik' => $plik, 'opis' => $opis] : ['plik' => $plik];
            }
            $O['zdjecia'] = $lst;
            if ($lst) $O['zdjecie'] = $lst[0]['plik']; else unset($O['zdjecie']);
            $h['o_nas'] = $O;
        }
        // t335: podgląd ustawień pokazu slajdów
        if (isset($p['o_nas_pokaz_efekt']) || isset($p['o_nas_pokaz_czas'])) {
            $ef = (string)($p['o_nas_pokaz_efekt'] ?? 'przenikanie');
            $zm = (string)($p['o_nas_pokaz_zoom'] ?? 'brak');
            $cz = str_replace(',', '.', (string)($p['o_nas_pokaz_czas'] ?? '5.5'));
            $pz = str_replace(',', '.', (string)($p['o_nas_pokaz_przejscie'] ?? '1'));
            $O['pokaz'] = [
                'efekt' => in_array($ef, ['przenikanie', 'przesuniecie', 'zoom', 'brak'], true) ? $ef : 'przenikanie',
                'czas' => round(max(3, min(15, is_numeric($cz) ? (float)$cz : 5.5)), 1),
                'przejscie' => round(max(0.3, min(3, is_numeric($pz) ? (float)$pz : 1)), 1),
                'zoom' => in_array($zm, ['brak', 'delikatny', 'mocny'], true) ? $zm : 'brak',
            ];
            $h['o_nas'] = $O;
        }
        $Wg = (array)($h['wyglad'] ?? []);
        if (isset($p['wyglad_paleta']) && in_array($p['wyglad_paleta'], ['a', 'b', 'c', 'czerwona'], true)) $Wg['paleta'] = $p['wyglad_paleta'];
        if (isset($p['wyglad_przyciski'])) $Wg['przyciski'] = $p['wyglad_przyciski'] === 'stare' ? 'stare' : 'obrys'; // t430u
        if (isset($p['wyglad_zdjecie_szer'])) { $Wg['zdjecie_szer'] = $p['wyglad_zdjecie_szer'] === 'ogr' ? 'ogr' : 'pelna'; $Wg['menu_szer'] = !empty($p['wyglad_menu_pelna']) ? 'pelna' : (int)($p['wyglad_menu_szer'] ?? 1600); $Wg['boki'] = ($p['wyglad_boki'] ?? '') === 'kolor' ? 'kolor' : 'rozmyte'; $Wg['boki_kolor'] = (string)($p['wyglad_boki_kolor'] ?? ''); unset($Wg['szerokosc'], $Wg['szer_max']); } // t442u
        if (array_key_exists('wyglad_paralaksa', $p)) $Wg['paralaksa'] = !empty($p['wyglad_paralaksa']);
        $h['wyglad'] = $Wg;
        if (array_key_exists('sekcje_kazania_przesuwanie', $p)) $S['kazania_przesuwanie'] = !empty($p['sekcje_kazania_przesuwanie']);
        if (array_key_exists('sekcje_aktualnosci_przesuwanie', $p)) $S['aktualnosci_przesuwanie'] = !empty($p['sekcje_aktualnosci_przesuwanie']);
        if (array_key_exists('sekcje_aktualnosci_ukrywaj_po_terminie', $p)) $S['aktualnosci_ukrywaj_po_terminie'] = !empty($p['sekcje_aktualnosci_ukrywaj_po_terminie']);
        if (isset($p['sekcje_aktualnosci_interwal'])) $S['aktualnosci_interwal'] = max(2, min(30, (int)$p['sekcje_aktualnosci_interwal']));
        $h['sekcje'] = $S;
        $TR = (array)($h['transmisja'] ?? []);
        if (isset($p['tr_typ']) || isset($p['tr_styl']) || isset($p['tr_od'])) {
            $TR['typ'] = (($p['tr_typ'] ?? '') === 'jednorazowy') ? 'jednorazowy' : 'tygodniowy';
            $dz = (string)($p['tr_dzien'] ?? ($TR['dzien'] ?? '0'));
            $TR['dzien'] = preg_match('/^[0-6]$/', $dz) ? $dz : '0';
            foreach (['od' => 5, 'do' => 5, 'nadtytul' => 60, 'tytul_czekanie' => 120, 'tytul_na_zywo' => 120, 'tekst_czekanie' => 400, 'tekst_na_zywo' => 400, 'przycisk_tekst' => 60, 'przycisk_link' => 200] as $k => $max) {
                if (isset($p['tr_' . $k])) $TR[$k] = in_array($k, ['tekst_czekanie', 'tekst_na_zywo'], true) ? $ml('tr_' . $k, $max) : $in('tr_' . $k, $max);
            }
            if (isset($p['tr_data'])) $TR['data'] = str_replace('T', ' ', $in('tr_data', 16));
            if (isset($p['tr_po'])) $TR['po_jednorazowym'] = (($p['tr_po'] ?? '') === 'ukryj') ? 'ukryj' : 'tygodniowy';
            foreach (['pokaz_dni', 'pokaz_godziny', 'pokaz_minuty', 'pokaz_sekundy'] as $k) {
                if (isset($p['tr_styl']) || array_key_exists('tr_' . $k, $p)) $TR[$k] = !empty($p['tr_' . $k]);
            }
            $st = (string)($p['tr_styl'] ?? ($TR['styl'] ?? 'minimalny'));
            $TR['styl'] = in_array($st, ['klapkowy', 'cyfrowy', 'minimalny', 'kafelki'], true) ? $st : 'minimalny';
            $h['transmisja'] = $TR;
        }
        if (!empty($p['blok_id']) && is_array($p['blok_id'])) {
            $pokaz = $p['blok_pokaz'] ?? [];
            $istniejace = [];
            if (class_exists(\Grav\Theme\Schpulawska\Tresci::class)) {
                foreach (\Grav\Theme\Schpulawska\Tresci::blokiGlownej($h, false) as $b) $istniejace[$b['id']] = !empty($b['pokaz']);
            }
            $out = [];
            $seen = [];
            foreach ($p['blok_id'] as $id) {
                $id = (string)$id;
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                if (is_array($pokaz) && array_key_exists($id, $pokaz)) {
                    $on = !empty($pokaz[$id]) && (string)$pokaz[$id] !== '0';
                } else {
                    $on = $istniejace[$id] ?? true;
                }
                $out[] = ['id' => $id, 'pokaz' => $on];
                if ($id === 'grupy') { if (!isset($h['pas_grupy']) || !is_array($h['pas_grupy'])) $h['pas_grupy'] = []; $h['pas_grupy']['pokaz'] = $on; }
                if ($id === 'rodzina') { if (!isset($h['rodzina']) || !is_array($h['rodzina'])) $h['rodzina'] = []; $h['rodzina']['pokaz'] = $on; }
            }
            if ($out) $h['kolejnosc_blokow'] = $out;
        }
        if (isset($p['tlo_efekt']) || isset($p['tlo_plik'])) {
            $ef = (string)($p['tlo_efekt'] ?? 'crossfade');
            $H['tlo_efekt'] = in_array($ef, ['crossfade', 'zoom', 'slide', 'none'], true) ? $ef : 'crossfade';
            if (isset($p['tlo_przejscie'])) $H['tlo_przejscie'] = max(0.2, min(5, (float)$p['tlo_przejscie']));
            if (isset($p['tlo_czas']) && !is_array($p['tlo_czas'])) $H['tlo_czas'] = max(2, min(30, (int)$p['tlo_czas']));
            if (isset($p['tlo_nakladka'])) $H['tlo_nakladka'] = max(0, min(90, (int)$p['tlo_nakladka']));
            if (isset($p['filtr_preset']) && class_exists('\\Grav\\Theme\\Schpulawska\\HeroZestawy')) { $F = ['preset' => (string)$p['filtr_preset']]; foreach (['p', 'j', 'k', 'n', 'c'] as $k) if (isset($p['filtr_' . $k])) $F[$k] = (int)$p['filtr_' . $k]; $H['filtr'] = \Grav\Theme\Schpulawska\HeroZestawy::filtr($F); }
            $pliki = $p['tlo_plik'] ?? [];
            $czasy = $p['tlo_slajd_czas'] ?? [];
            $punkty = $p['tlo_punkt'] ?? [];
            $opisy = $p['tlo_opis'] ?? [];
            if (is_array($pliki) && $pliki) {
                $tla = [];
                foreach ($pliki as $i => $plik) {
                    $plik = basename((string)$plik);
                    if ($plik === '') continue;
                    $tla[] = [
                        'plik' => $plik,
                        'czas' => max(2, min(30, (int)($czasy[$i] ?? ($H['tlo_czas'] ?? 8)))),
                        'punkt' => preg_match('/^\d{1,3}% \d{1,3}%$/', (string)($punkty[$i] ?? '')) ? (string)$punkty[$i] : '45% 40%',
                        'opis' => mb_substr(trim(strip_tags((string)($opisy[$i] ?? ''))), 0, 160),
                    ];
                }
                if ($tla) {
                    $H['tla'] = $tla;
                    $H['zdjecie'] = $tla[0]['plik'];
                }
            }
            $h['hero'] = $H;
        }
        $loc = class_exists(Tresci::class) ? Tresci::locByKey($name) : $this->grav['pages']->find('/' . $name);
        if (!$loc) return $this->blad('Nie znaleziono strony głównej lokalizacji.');
        return $this->twig('lokalizacja.html.twig', ['page' => $loc, 'podglad_L' => $h], $loc);
    }

    /* ---------------- pomocnicze ---------------- */

    private function obraz(array $p, ?string $file, string $headerKey): string
    {
        if (!empty($p['usun_zdjecie'])) return '';
        $gal = trim((string)($p['galeria_plik'] ?? ''));
        if ($gal !== '') {
            $G = $this->ctx['galeria'];
            $z = $G->znajdz($gal) ?? $G->poNazwie(basename($gal));
            if ($z) {
                $rel = (string)($z['rel'] ?? '');
                if ($rel !== '') return $this->ctx['pagesUrl'] . implode('/', array_map('rawurlencode', explode('/', $rel)));
            }
        }
        $cur = '';
        if ($file) {
            [$h] = ($this->ctx['readMd'])($file);
            $cur = (string)($h[$headerKey] ?? '');
        }
        if ($cur !== '' && $file && is_file(dirname($file) . '/' . $cur)) {
            $rel = $this->relFromPages(dirname($file));
            if ($rel !== null) return $this->ctx['pagesUrl'] . implode('/', array_map('rawurlencode', explode('/', $rel . '/' . $cur)));
        }
        return '';
    }

    private function relFromPages(string $dir): ?string
    {
        $root = rtrim((string)$this->ctx['pagesRoot'], '/');
        $d = rtrim($dir, '/');
        if (str_starts_with($d, $root . '/')) return substr($d, strlen($root) + 1);
        $rRoot = realpath($root);
        $rDir = realpath($d);
        if ($rRoot !== false && $rDir !== false && str_starts_with($rDir, $rRoot . '/')) {
            return substr($rDir, strlen($rRoot) + 1);
        }
        return null;
    }

    private function sciezkiObrazow(string $html, ?string $dir): string
    {
        if ($dir === null || $html === '') return $html;
        $rel = $this->relFromPages($dir);
        if ($rel === null) return $html;
        $prefix = $this->ctx['pagesUrl'] . implode('/', array_map('rawurlencode', explode('/', $rel))) . '/';
        return (string)preg_replace_callback('~(<img\b[^>]*?\bsrc=")([^"]+)(")~i', function ($m) use ($prefix) {
            $u = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if (str_starts_with($u, '/') || str_starts_with($u, 'http') || str_starts_with($u, 'data:') || str_starts_with($u, 'blob:')) return $m[0];
            if (str_contains($u, '/') || str_contains($u, '..')) return $m[0];
            return $m[1] . htmlspecialchars($prefix . rawurlencode($u), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . $m[3];
        }, $html);
    }

    private function dataPl(string $d): string
    {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $d, $m)) return $d;
        return ((int)$m[3]) . ' ' . (self::MIES[(int)$m[2]] ?? $m[2]) . ' ' . $m[1];
    }

    private function twig(string $tpl, array $vars, $page = null): string
    {
        $locKey = 'mokotow';
        if (isset($vars['one']['gdzie']) && in_array($vars['one']['gdzie'], ['mokotow', 'ursynow'], true)) $locKey = $vars['one']['gdzie'];
        if (isset($vars['ev']['scope']) && in_array($vars['ev']['scope'], ['mokotow', 'ursynow'], true)) $locKey = $vars['ev']['scope'];
        $loc = class_exists(Tresci::class) ? Tresci::locByKey($locKey) : $this->grav['pages']->find('/' . $locKey);
        if (!$page) {
            $host = $this->grav['pages']->find('/' . $locKey . '/aktualnosci') ?: $loc;
            $page = $host;
        }
        if (!$page) return $this->blad('Nie znaleziono strony lokalizacji do podglądu.');
        $this->grav['page'] = $page;
        $this->grav['twig']->init();
        $vars += [
            'page' => $page,
            'podglad' => true,
        ];
        return (string)$this->grav['twig']->processTemplate($tpl, $vars);
    }

    /** t322: podgląd strony tytułowej (/) z niezapisanych pól formularza „Strona tytułowa”. */
    private function portal(array $p): string
    {
        $file = $this->ctx['pagesRoot'] . '/01.home/default.md';
        if (!is_file($file)) return $this->blad('Nie znaleziono strony tytułowej.');
        [$h] = ($this->ctx['readMd'])($file);
        $page = $this->grav['pages']->get(dirname($file));
        if (!$page) return $this->blad('Nie znaleziono strony tytułowej.');
        $in = fn($k, int $max = 500) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($p[$k] ?? '')))), 0, $max);
        if (isset($p['tytul']) && $in('tytul') !== '') $h['title'] = $in('tytul', 120);
        $md = (array)($h['metadata'] ?? []);
        if (isset($p['opis_seo'])) $md['description'] = $in('opis_seo', 300);
        $h['metadata'] = $md;
        $P = (array)($h['portal'] ?? []);
        $W = (array)($P['welcome'] ?? []);
        foreach (['eyebrow', 'hello', 'line_a', 'line_b', 'lead'] as $f) if (isset($p['welcome_' . $f])) $W[$f] = $in('welcome_' . $f, 400);
        if (isset($p['welcome_wyrownanie'])) { $wy = (string)$p['welcome_wyrownanie']; $W['wyrownanie'] = in_array($wy, ['left', 'right'], true) ? $wy : 'center'; }
        $P['welcome'] = $W;
        if (class_exists(\Grav\Theme\Schpulawska\PortalOdliczanie::class)) $P['stream'] = \Grav\Theme\Schpulawska\PortalOdliczanie::zPost($p, (array)($P['stream'] ?? []));
        if (isset($p['hint'])) $P['hint'] = $in('hint', 300);
        $root = rtrim($this->grav['uri']->rootUrl(false), '/');
        $foto = [];
        $dir = dirname($file);
        foreach (['mokotow', 'ursynow'] as $k) {
            $L = (array)($P[$k] ?? []);
            foreach (['badge', 'title', 'day', 'hour', 'address', 'address_note', 'link1_label', 'link1_url', 'link2_label', 'link2_url', 'button_label', 'button_url', 'photo_label'] as $f) {
                if (isset($p[$k . '_' . $f])) $L[$f] = $in($k . '_' . $f);
            }
            if (isset($p[$k . '_kolor'])) {
                $c = trim((string)$p[$k . '_kolor']);
                if (!empty($p[$k . '_kolor_domyslny'])) unset($L['kolor']);
                elseif (preg_match('/^#[0-9a-fA-F]{6}$/', $c)) $L['kolor'] = $c;
            }
            if (isset($p[$k . '_poz_x']) || isset($p[$k . '_poz_y'])) {
                if (!empty($p[$k . '_poz_domyslne'])) unset($L['photo_pos']);
                else $L['photo_pos'] = max(0, min(100, (int)($p[$k . '_poz_x'] ?? 50))) . '% ' . max(0, min(100, (int)($p[$k . '_poz_y'] ?? 50))) . '%';
            }
            $ph = $L['photo'] ?? ''; $ph = is_array($ph) ? (string)reset($ph) : (string)$ph;
            if (!empty($p[$k . '_usun_zdjecie'])) { $L['photo'] = ''; $foto[$k] = ''; }
            $gid = trim((string)($p[$k . '_galeria'] ?? ''));
            if ($gid !== '' && !empty($this->ctx['galeria'])) {
                $G = $this->ctx['galeria'];
                $z = $G->znajdz($gid);
                if ($z) {
                    $rel = (string)$z['rel'];
                    $foto[$k] = $root . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $rel)));
                }
            }
            if (empty($foto[$k]) && empty($p[$k . '_usun_zdjecie']) && $ph !== '' && is_file($dir . '/' . $ph)) $foto[$k] = $root . '/user/pages/01.home/' . rawurlencode($ph);
            $P[$k] = $L;
        }
        $h['portal'] = $P;
        $page->header((object)$h);
        $this->grav['page'] = $page;
        $this->grav['twig']->init();
        $html = (string)$this->grav['twig']->processTemplate('portal.html.twig', ['page' => $page, 'podglad' => true]);
        // zdjęcia z galerii (jeszcze nie skopiowane) – podmieniamy tło w podglądzie
        foreach ($foto as $k => $u) {
            if ($u === '') continue;
            $html = preg_replace_callback('~(<article class="loc loc-[ab]"[^>]*data-portal-loc="' . $k . '">\s*<div class="loc-photo"[^>]*?)( style="([^"]*)")?>~', function ($m) use ($u) {
                $st = isset($m[3]) ? preg_replace('~background-image:[^;]*;?~', '', $m[3]) : '';
                return $m[1] . ' style="background-image: url(\'' . htmlspecialchars($u, ENT_QUOTES) . '\');' . ($st !== '' ? ' ' . ltrim($st, '; ') : '') . '">';
            }, $html, 1);
        }
        foreach (['mokotow', 'ursynow'] as $k) {
            if (array_key_exists($k, $foto) && $foto[$k] === '') {
                $html = preg_replace_callback('~(<article class="loc loc-[ab]"[^>]*data-portal-loc="' . $k . '">\s*<div class="loc-photo"[^>]*?) style="([^"]*)"~', function ($m) {
                    $st = trim(preg_replace('~background-image:[^;]*;?~', '', $m[2]), '; ');
                    return $m[1] . ($st !== '' ? ' style="' . $st . '"' : '');
                }, $html, 1);
            }
        }
        return $html;
    }

    private function blad(string $msg): string
    {
        $m = htmlspecialchars($msg, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="robots" content="noindex,nofollow"><title>Podgląd</title>'
            . '<style>body{font:1rem/1.45 system-ui,sans-serif;margin:2rem;color:#222}p{max-width:36rem}</style></head><body><p>' . $m . '</p></body></html>';
    }

    private static function czystyLinkPodglad(string $raw, int $max = 240): string
    {
        $s = trim(str_replace(["\r", "\n", "\0"], '', strip_tags($raw)));
        $s = mb_substr(preg_replace('/\s+/u', '', $s) ?? $s, 0, $max);
        if ($s === '') return '';
        if (preg_match('/^(javascript|data|vbscript|file):/i', $s)) return '';
        if (preg_match('/^(#|\/|\.\/|\.\.\/|https?:\/\/|mailto:|tel:)/i', $s)) return $s;
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._~\/?#&=%-]*$/', $s)) return $s;
        return '';
    }
}

/** Strona-widmo: nagłówek i treść z formularza, reszta (media, rodzic, trasa) z prawdziwej strony. */
class PodgladStrona
{
    public function __construct(private $page, private array $h, private string $html) {}
    public function title() { return (string)($this->h['title'] ?? $this->page->title()); }
    public function getTitle() { return $this->title(); }
    public function menu() { return $this->title(); }
    public function header($var = null, $default = null) {
        if ($var !== null) return $this->h[(string)$var] ?? $default;
        return new PodgladBag($this->h);
    }
    public function getHeader() { return $this->header(); }
    public function content($var = null) { return $this->html; }
    public function getRawContent() { return $this->html; }
    public function getContent() { return $this->html; }
    public function slug() { return $this->page->slug(); }
    public function folder() { return $this->page->folder(); }
    public function path() { return $this->page->path(); }
    public function route() { return $this->page->route(); }
    public function rawRoute() { return $this->page->rawRoute(); }
    public function template() { return (string)($this->h['template'] ?? $this->page->template()); }
    public function parent() { return $this->page->parent(); }
    public function children() { return $this->page->children(); }
    public function media() { return $this->page->media(); }
    public function url($absolute = false, $includeExtension = true) { return $this->page->url($absolute, $includeExtension); }
    public function published() { return true; }
    public function visible() { return true; }
    public function isPage() { return true; }
    public function __call(string $n, array $a) { return $this->page->$n(...$a); }
}

class PodgladBag implements \ArrayAccess, \IteratorAggregate, \JsonSerializable
{
    public function __construct(private array $d) {}
    public function __get(string $k): mixed { return $this->d[$k] ?? null; }
    public function __isset(string $k): bool { return isset($this->d[$k]); }
    public function offsetExists(mixed $o): bool { return isset($this->d[$o]); }
    public function offsetGet(mixed $o): mixed { return $this->d[$o] ?? null; }
    public function offsetSet(mixed $o, mixed $v): void { $this->d[$o] = $v; }
    public function offsetUnset(mixed $o): void { unset($this->d[$o]); }
    public function getIterator(): \Traversable { return new \ArrayIterator($this->d); }
    public function jsonSerialize(): mixed { return $this->d; }
    public function toArray(): array { return $this->d; }
}
