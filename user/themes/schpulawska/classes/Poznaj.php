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
                $wynik['elementy'][] = ['tytul' => $tryb === 'h3' ? $out($n) : '', 'tresc' => $tryb === 'osoba' ? $out($n) : ''];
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
}
