<?php
namespace Grav\Theme\Schpulawska;

/**
 * Strona „Poznaj nas”: jedna przewijana strona złożona z dotychczasowych podstron (O nas, Misja i cele, …).
 * Treść każdej sekcji nadal jest w osobnej podstronie (panel → Strony), tutaj tylko dzielimy gotowy HTML
 * na kafelki (np. punkty wyznania wiary, osoby z zespołu), żeby dało się je ładnie ułożyć.
 * Stare adresy podstron przekierowują na kotwice tej strony.
 */
class Poznaj
{
    /** slug podstrony => kotwica na stronie „Poznaj nas” (zachowuje stare adresy, np. /mokotow/zespol → /mokotow/poznaj-nas#zespol) */
    public const KOTWICE = [
        'o-nas' => 'o-nas', 'misja-i-cele' => 'misja', 'wyznanie-wiary' => 'wyznanie', 'wartosci' => 'wartosci',
        'rada-starszych' => 'rada', 'nabozenstwa' => 'nabozenstwa', 'zespol' => 'zespol', 'dojazd' => 'dojazd',
    ];

    /** t342u: slug podstrony => [slug strony zbiorczej, kotwica] dla „Poznaj nas”, „Dzieci i młodzież” i „Dorośli i seniorzy” */
    public const ZBIORCZE = [
        'o-nas' => ['poznaj-nas', 'o-nas'],
        'misja-i-cele' => ['poznaj-nas', 'misja'],
        'wyznanie-wiary' => ['poznaj-nas', 'wyznanie'],
        'wartosci' => ['poznaj-nas', 'wartosci'],
        'rada-starszych' => ['poznaj-nas', 'rada'],
        'nabozenstwa' => ['poznaj-nas', 'nabozenstwa'],
        'zespol' => ['poznaj-nas', 'zespol'],
        'dojazd' => ['poznaj-nas', 'dojazd'],
        'szkola-niedzielna' => ['dzieci-i-mlodziez', 'szkola-niedzielna'],
        'nabozenstwa-rodzinne' => ['dzieci-i-mlodziez', 'nabozenstwa-rodzinne'],
        'standardy-ochrony-dzieci' => ['dzieci-i-mlodziez', 'standardy-ochrony-dzieci'],
        'dla-mlodziezy' => ['dzieci-i-mlodziez', 'dla-mlodziezy'],
        'dla-rodzin' => ['dorosli-i-seniorzy', 'dla-rodzin'],
        'wokol-kobiety' => ['dorosli-i-seniorzy', 'wokol-kobiety'],
        'sniadanie-z-przeslaniem' => ['dorosli-i-seniorzy', 'sniadanie-z-przeslaniem'],
        'dla-mezczyzn' => ['dorosli-i-seniorzy', 'dla-mezczyzn'],
        'dla-seniorow' => ['dorosli-i-seniorzy', 'dla-seniorow'],
        'szabat' => ['modlitwa-i-pozostale', 'szabat'],
        'modlitwa' => ['modlitwa-i-pozostale', 'modlitwa'],
        'coffee-house' => ['modlitwa-i-pozostale', 'coffee-house'],
        'sluzba-miedzynarodowa' => ['modlitwa-i-pozostale', 'sluzba-miedzynarodowa'],
    ];

    /** t345u: strony zbiorcze (slug => nazwa); faktycznie dostępne są te, które mają w lokalizacji stronę poznaj.md */
    public const STRONY_ZBIORCZE = [
        'poznaj-nas' => 'Poznaj nas', 'dzieci-i-mlodziez' => 'Dzieci i młodzież',
        'dorosli-i-seniorzy' => 'Dorośli i seniorzy', 'modlitwa-i-pozostale' => 'Modlitwa i pozostałe',
    ];

    /**
     * t345u: przypisanie podstrony do strony zbiorczej. Pole `sekcja_zbiorcza` z panelu ma pierwszeństwo
     * („brak” = osobna strona, slug = wybrana strona zbiorcza); bez pola obowiązuje domyślne ZBIORCZE.
     * Zwraca [slug strony zbiorczej, kotwica] albo null.
     */
    public static function przypisanie(string $slug, array $h): ?array
    {
        $v = isset($h['sekcja_zbiorcza']) ? trim((string)$h['sekcja_zbiorcza']) : '';
        if ($v === 'brak') return null;
        if ($v !== '' && isset(self::STRONY_ZBIORCZE[$v])) {
            $dom = self::ZBIORCZE[$slug] ?? null;
            return [$v, ($dom && $dom[0] === $v) ? $dom[1] : $slug];
        }
        return self::ZBIORCZE[$slug] ?? null;
    }

    /** Domyślna strona zbiorcza podstrony (bez ustawienia z panelu) albo 'brak'. */
    public static function domyslna(string $slug): string
    {
        return self::ZBIORCZE[$slug][0] ?? 'brak';
    }

    private static array $mapy = [];

    /** slug podstrony => [strona zbiorcza, kotwica] dla lokalizacji; tylko gdy strona zbiorcza istnieje. Kolejność: jak foldery. */
    public static function mapa(string $key): array
    {
        if (isset(self::$mapy[$key])) return self::$mapy[$key];
        $out = [];
        try {
            $pages = \Grav\Common\Grav::instance()['pages'];
            $loc = $pages->find('/' . $key, true);
            if ($loc) {
                $istnieje = [];
                foreach (array_keys(self::STRONY_ZBIORCZE) as $z) $istnieje[$z] = (bool)$pages->find('/' . $key . '/' . $z, true);
                foreach ($loc->children() as $c) {
                    $sl = (string)$c->slug();
                    if (isset(self::STRONY_ZBIORCZE[$sl])) continue;
                    $hd = (array)$c->header();
                    // t348u: ukryta w panelu (published: false) – nie ma jej na stronie zbiorczej ani w przekierowaniach
                    if (array_key_exists('published', $hd) && !$hd['published']) continue;
                    if (method_exists($c, 'published') && !$c->published()) continue;
                    $p = self::przypisanie($sl, $hd);
                    if ($p && !empty($istnieje[$p[0]])) $out[$sl] = $p;
                }
            }
        } catch (\Throwable $e) {}
        return self::$mapy[$key] = $out;
    }

    /** Lista slugów sekcji strony zbiorczej: najpierw kolejność z nagłówka `sekcje`, potem strony dopięte w panelu. */
    public static function sekcjeStrony(string $key, string $doc, array $kolejnosc): array
    {
        $m = self::mapa($key);
        $out = [];
        foreach ($kolejnosc as $sl) { $sl = (string)$sl; if (isset($m[$sl]) && $m[$sl][0] === $doc) $out[$sl] = ['slug' => $sl, 'id' => $m[$sl][1]]; }
        foreach ($m as $sl => $p) if ($p[0] === $doc && !isset($out[$sl])) $out[$sl] = ['slug' => $sl, 'id' => $p[1]];
        return array_values($out);
    }

    /**
     * t344u: zwija podmenu „Co robimy”: pozycje należące do stron zbiorczych (poza „Poznaj nas”) i nagłówki grup
     * zastępuje klikalnymi pozycjami stron zbiorczych (druga kolumna). Działa też na starej kopii menu z user/data/redakcja.
     */
    public static function zwinMenu(array $sub, string $key): array
    {
        $pages = \Grav\Common\Grav::instance()['pages'];
        $docs = [];
        foreach (self::STRONY_ZBIORCZE as $z => $n) {
            if ($z === 'poznaj-nas') continue;
            $p = $pages->find('/' . $key . '/' . $z, true);
            if ($p) $docs[$z] = (string)$p->title();
        }
        if (!$docs) return $sub;
        $m = self::mapa($key);
        $zwykle = []; $grupy = [];
        foreach ($sub as $s) {
            $s = (array)$s;
            $a = trim((string)($s['adres'] ?? ''));
            $base = trim((string)strtok($a, '#'), '/');
            if (($s['wyglad'] ?? '') === 'naglowek' || $a === '') continue;
            $g = isset($docs[$base]) ? $base : ((isset($m[$base]) && isset($docs[$m[$base][0]])) ? $m[$base][0] : '');
            if ($g !== '') { $grupy[$g] = true; continue; }
            // t348u: strona ukryta w panelu (published: false) nie pokazuje się w podmenu
            if ($base !== '' && !preg_match('~^(https?:|mailto:|tel:|/)~', $a)) {
                $sp = $pages->find('/' . $key . '/' . $base, true);
                if ($sp) { $hd = (array)$sp->header(); if (array_key_exists('published', $hd) && !$hd['published']) continue; }
            }
            $zwykle[] = array_merge($s, ['kolumna' => '1', 'wyglad' => 'pogrubiony']);
        }
        foreach (array_keys($docs) as $z) $grupy[$z] = true;
        foreach (array_keys($grupy) as $z) $zwykle[] = ['nazwa' => $docs[$z], 'adres' => $z, 'kolumna' => '2', 'wyglad' => 'pogrubiony'];
        return $zwykle;
    }

    /**
     * Dzieli HTML na wstęp i elementy. Tryby:
     *  h3      – każdy <h3> otwiera element (wyznanie wiary, zespół);
     *  osoba   – element zaczyna akapit ze zdjęciem (rada starszych: zdjęcie, <h4> funkcja, <h3> imię i nazwisko);
     *  wartosc – akapit z pogrubionym początkiem to element (wartości); tekst przed pogrubieniem trafia do wstępu.
     * Zwraca ['wstep' => html, 'elementy' => [['tytul' => html, 'tresc' => html], …], 'ogon' => html].
     */
    public static function podziel(string $html, string $tryb): array
    {
        if ($tryb === 'zespol') {
            $d = self::podziel($html, 'h3');
            foreach ($d['elementy'] as &$e) $e = array_merge($e, self::rozbierzOsobe((string)$e['tresc']));
            unset($e);
            return $d;
        }
        $wynik = ['wstep' => '', 'elementy' => [], 'ogon' => ''];
        if (trim($html) === '') return $wynik;
        $d = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8"><div id="sch-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $root = $d->getElementById('sch-root');
        if (!$root) { $wynik['wstep'] = $html; return $wynik; }
        $out = fn(\DOMNode $n): string => (string)$d->saveHTML($n);
        $nodes = [];
        foreach ($root->childNodes as $n) $nodes[] = $n;
        $tekst = fn(\DOMNode $n): string => trim((string)preg_replace('/\s+/u', ' ', $n->textContent));

        $cur = null; // indeks bieżącego elementu
        foreach ($nodes as $n) {
            $nazwa = $n instanceof \DOMElement ? strtolower($n->nodeName) : '';
            $start = false;
            if ($tryb === 'h3') $start = $nazwa === 'h3';
            elseif ($tryb === 'osoba') $start = $nazwa === 'p' && $n->getElementsByTagName('img')->length > 0 && $tekst($n) === '';
            elseif ($tryb === 'rzymskie') $start = $nazwa === 'p' && preg_match('/^[IVXLCDM]+\s*[–-]\s*.+/u', $tekst($n)) === 1;
            if ($tryb === 'wartosc') {
                if ($nazwa === 'p' && $n instanceof \DOMElement) {
                    $strong = $n->getElementsByTagName('strong')->item(0);
                    if ($strong && $tekst($strong) !== '') {
                        // tekst przed pogrubieniem (np. zdanie wprowadzające) zostaje we wstępie
                        $przed = '';
                        $po = '';
                        $widzialo = false;
                        foreach ($n->childNodes as $c) {
                            if ($c === $strong) { $widzialo = true; continue; }
                            if (!$widzialo) $przed .= $out($c); else $po .= $out($c);
                        }
                        $tytul = $tekst($strong);
                        // „Wartości Kultury …: Kochamy Boga.” – część przed dwukropkiem to zdanie wprowadzające
                        if (preg_match('/^(.{12,}?):\s+(.+)$/u', $tytul, $mm)) { $przed .= htmlspecialchars($mm[1] . ':', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); $tytul = $mm[2]; }
                        if (trim(strip_tags($przed)) !== '') $wynik['wstep'] .= '<p>' . $przed . '</p>';
                        $po = trim((string)preg_replace('~^(\s|<br\s*/?>)+~i', '', $po));
                        $wynik['elementy'][] = ['tytul' => htmlspecialchars($tytul, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'tresc' => $po === '' ? '' : '<p>' . $po . '</p>'];
                        $cur = count($wynik['elementy']) - 1;
                        continue;
                    }
                }
                if ($cur === null) $wynik['wstep'] .= $out($n); else $wynik['ogon'] .= $out($n);
                continue;
            }
            if ($start) {
                $tyt = $tryb === 'h3' ? $out($n) : ($tryb === 'rzymskie' ? htmlspecialchars($tekst($n), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : '');
                $wynik['elementy'][] = ['tytul' => $tyt, 'tresc' => $tryb === 'osoba' ? $out($n) : ''];
                $cur = count($wynik['elementy']) - 1;
                continue;
            }
            if ($cur === null) { $wynik['wstep'] .= $out($n); continue; }
            $wynik['elementy'][$cur]['tresc'] .= $out($n);
        }
        // ostatni element „osoby” bywa po nim tekst (np. dopisek) – zostaje przy elemencie, jak w treści strony
        return $wynik;
    }

    /**
     * Rozbiera opis osoby z zespołu na: zdjęcie, rolę (akapit tylko z pogrubieniem), kontakt (telefon / e-mail) i biogram (reszta).
     * Dzięki temu karta jest zwarta, a biogram rozwija się po kliknięciu (u osób bez biogramu nie ma przycisku).
     */
    public static function rozbierzOsobe(string $html): array
    {
        $r = ['zdjecie' => '', 'rola' => '', 'kontakt' => '', 'bio' => ''];
        if (trim($html) === '') return $r;
        $d = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8"><div id="sch-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $root = $d->getElementById('sch-root');
        if (!$root) { $r['bio'] = $html; return $r; }
        foreach (iterator_to_array($root->childNodes) as $n) {
            $out = (string)$d->saveHTML($n);
            $txt = trim((string)preg_replace('/\s+/u', ' ', $n->textContent));
            if (!($n instanceof \DOMElement)) { if ($txt !== '') $r['bio'] .= '<p>' . $out . '</p>'; continue; }
            $el = strtolower($n->nodeName);
            if ($el === 'p' && $r['zdjecie'] === '' && $n->getElementsByTagName('img')->length > 0 && $txt === '') { $r['zdjecie'] = $out; continue; }
            if ($el === 'p') {
                $kids = [];
                foreach ($n->childNodes as $c) if (!($c instanceof \DOMText && trim($c->textContent) === '')) $kids[] = $c;
                $tylkoPogrubienie = count($kids) === 1 && $kids[0] instanceof \DOMElement && in_array(strtolower($kids[0]->nodeName), ['strong', 'b'], true);
                if ($tylkoPogrubienie && $r['rola'] === '') { $r['rola'] = trim((string)$kids[0]->textContent); continue; }
                $kontakt = stripos($out, 'mailto:') !== false || preg_match('/^\s*(T|Tel)\s*[:.]/iu', $txt) || preg_match('/^\s*e-?mail\s*:/iu', $txt);
                if ($kontakt && mb_strlen($txt) < 200) { $r['kontakt'] .= $out; continue; }
            }
            $r['bio'] .= $out;
        }
        $r['bio'] = trim($r['bio']);
        return $r;
    }

    /**
     * Sekcja „Nabożeństwa”: z akapitów treści wyciąga godziny i miejsca nabożeństw oraz pozostałe punkty,
     * żeby pokazać je jako karty. Tekst w panelu zostaje zwykłym tekstem; gdy układ treści jest inny niż oczekiwany
     * (np. brak godzin), zwraca null i sekcja pokazuje się jak dotąd.
     * Zwraca ['wstep' => string, 'nab' => [['nazwa','godzina','miejsce','adres','dopisek','mapa']], 'punkty' => [['typ','tytul','tresc']]]
     */
    public static function nabozenstwa(string $html): ?array
    {
        $d = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);
        $d->loadHTML('<?xml encoding="UTF-8"><div id="sch-nab">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors(); libxml_use_internal_errors($prev);
        $root = $d->getElementById('sch-nab');
        if (!$root) return null;
        $paras = [];
        foreach ($root->childNodes as $n) {
            $t = self::czystyTekst($n->textContent);
            if ($t !== '') $paras[] = $t;
        }
        if (!$paras) return null;
        $first = array_shift($paras);
        if (!preg_match_all('/\b(Mokot\w*|Ursynow\w*)\s+o\s+godz\.?\s*(\d{1,2})[.:](\d{2})/iu', $first, $mm, PREG_OFFSET_CAPTURE)) return null;
        $wstep = self::czystyTekst(substr($first, 0, $mm[0][0][1]));
        $nab = [];
        $cnt = count($mm[0]);
        for ($i = 0; $i < $cnt; $i++) {
            $start = $mm[0][$i][1];
            $end = $i + 1 < $cnt ? $mm[0][$i + 1][1] : strlen($first);
            $seg = self::czystyTekst(substr($first, $start, $end - $start));
            $nazwa = stripos($mm[1][$i][0], 'ursyn') === 0 ? 'Ursynów' : 'Mokotów';
            $godz = $mm[2][$i][0] . ':' . $mm[3][$i][0];
            $reszta = self::czystyTekst(preg_replace('/^\S+\s+o\s+godz\.?\s*\d{1,2}[.:]\d{2}\s*/iu', '', $seg));
            $reszta = preg_replace('/^[,;]?\s*(oraz\s+)?/iu', '', $reszta);
            $dopisek = '';
            if (preg_match('/\(([^)]*)\)/u', $reszta, $pm)) { $dopisek = trim($pm[1]); $reszta = self::czystyTekst(str_replace($pm[0], '', $reszta)); }
            $reszta = trim($reszta, " .,;");
            $reszta = preg_replace('/\s+(oraz\s+)?na\s*$/iu', '', $reszta);
            $miejsce = $reszta; $adres = '';
            if (preg_match('/^(.*?)\s+(przy\s+ul\..*)$/iu', $reszta, $am)) { $miejsce = trim($am[1]); $adres = trim($am[2]); }
            $adres = preg_replace('/^przy\s+/iu', '', $adres);
            $q = stripos($nazwa, 'ursyn') === 0 ? 'Nowoursynowska+154a%2C+02-797+Warszawa' : 'Pu%C5%82awska+114%2C+02-620+Warszawa';
            $nab[] = ['nazwa' => $nazwa, 'godzina' => $godz, 'miejsce' => $miejsce, 'adres' => $adres, 'dopisek' => $dopisek,
                      'mapa' => 'https://www.google.com/maps/search/?api=1&query=' . $q];
        }
        if (count($nab) < 1) return null;
        $punkty = [];
        foreach ($paras as $p) {
            $typ = 'inne'; $tytul = '';
            if (preg_match('/szko[łl]y? niedzieln/iu', $p)) { $typ = 'szkola'; $tytul = 'Szkoła Niedzielna'; }
            elseif (preg_match('/maluch|0\s*[–-]\s*3/iu', $p)) { $typ = 'maluchy'; $tytul = 'Rodzice z maluchami'; }
            elseif (preg_match('/kawiaren|kaw[ęe], herbat/iu', $p)) { $typ = 'kawa'; $tytul = 'Kawiarenka'; }
            $punkty[] = ['typ' => $typ, 'tytul' => $tytul, 'tresc' => $p];
        }
        $wstep = preg_replace('/\s+(na|w)$/iu', '', $wstep);
        if ($wstep !== '' && !preg_match('/[:.!?]$/u', $wstep)) $wstep .= ':';
        return ['wstep' => $wstep, 'nab' => $nab, 'punkty' => $punkty];
    }

    /** Porządkuje tekst: sklejone słowa („11.00w”, „przyul.”), podwójne spacje, zakresy wieku z półpauzą („3–12”). */
    /** t354u: zamienia względne nazwy plików w <img src="plik.jpg"> na pełną ścieżkę folderu podstrony, żeby działały na stronie zbiorczej. */
    public static function sciezkiObrazow(string $html, $page): string
    {
        if ($html === '' || !$page || !method_exists($page, 'path')) return $html;
        $root = rtrim((string)realpath((string)\Grav\Common\Grav::instance()['locator']->findResource('page://', true)), '/');
        $path = rtrim((string)realpath((string)$page->path()), '/');
        if ($root === '' || $path === '' || !str_starts_with($path, $root . '/')) return $html;
        $base = rtrim((string)\Grav\Common\Grav::instance()['uri']->rootUrl(false), '/');
        $prefix = $base . '/user/pages/' . substr($path, strlen($root) + 1) . '/';
        return (string)preg_replace_callback('~(<img\b[^>]*?\bsrc=")([^"]+)(")~i', function ($m) use ($prefix) {
            $u = trim($m[2]);
            if ($u === '' || preg_match('~^(https?:|/|data:)~i', $u)) return $m[0];
            return $m[1] . $prefix . ltrim($u, './') . $m[3];
        }, $html);
    }

    private static function czystyTekst(string $t): string
    {
        $t = str_replace("\xc2\xa0", ' ', $t);
        $t = preg_replace('/(\d)(w|we)\b/u', '$1 $2', $t);
        $t = preg_replace('/\b(przy)(ul)\./iu', '$1 $2.', $t);
        $t = preg_replace('/(\d)\s*-\s*(\d)/u', '$1–$2', $t);
        return trim((string)preg_replace('/\s+/u', ' ', $t));
    }
}
