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
    ];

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
    private static function czystyTekst(string $t): string
    {
        $t = str_replace("\xc2\xa0", ' ', $t);
        $t = preg_replace('/(\d)(w|we)\b/u', '$1 $2', $t);
        $t = preg_replace('/\b(przy)(ul)\./iu', '$1 $2.', $t);
        $t = preg_replace('/(\d)\s*-\s*(\d)/u', '$1–$2', $t);
        return trim((string)preg_replace('/\s+/u', ' ', $t));
    }
}
