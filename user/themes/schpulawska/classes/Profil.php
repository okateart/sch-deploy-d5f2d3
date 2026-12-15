<?php
namespace Grav\Theme\Schpulawska;

/**
 * Strona osoby z zespołu (karta „C”): rola, kontakt, biogram w akapitach i kolejność „Inne osoby z zespołu”.
 * Rola i kontakt nie muszą być wpisane na samej stronie osoby – szukamy ich w treści strony „Rada Starszych”
 * (tytuł funkcji nad nazwiskiem) i „Zespół” (pogrubiona funkcja + telefon / e-mail pod zdjęciem).
 * Pola nagłówka strony osoby (rola, telefon, email) mają pierwszeństwo, jeśli ktoś je kiedyś wpisze.
 */
class Profil
{
    private static function norm(string $s): string
    {
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', $s)), 'UTF-8');
    }

    /** „PASTOR PRZEŁOŻONY” → „Pastor przełożony”; zwykły zapis zostaje (poza wielką literą na początku). */
    public static function rolaPl(string $r): string
    {
        $r = trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($r), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $r = rtrim($r, " .");
        if ($r === '') return '';
        $r = (string)preg_replace_callback('/\b[\p{Lu}]{2,}\b/u', fn($m) => mb_strtolower($m[0], 'UTF-8'), $r);
        return mb_strtoupper(mb_substr($r, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($r, 1, null, 'UTF-8');
    }

    private static function strona($page, string $slug)
    {
        $kor = $page && $page->parent() ? $page->parent()->parent() : null;
        if (!$kor) return null;
        foreach ($kor->children() as $c) if ($c->slug() === $slug) return $c;
        return null;
    }

    /** Rola i kontakt osoby: ['rola' => str, 'telefon' => str, 'email' => str]. */
    public static function dane($page, string $tytul): array
    {
        $h = $page->header();
        $r = ['rola' => trim((string)($h->rola ?? '')), 'telefon' => trim((string)($h->telefon ?? '')), 'email' => trim((string)($h->email ?? ''))];
        $klucz = self::norm($tytul);
        if ($r['rola'] === '') {
            $rada = self::strona($page, 'rada-starszych');
            if ($rada && preg_match_all('~<h4[^>]*>(.*?)</h4>\s*<h3[^>]*>(.*?)</h3>~isu', (string)$rada->content(), $mm, PREG_SET_ORDER)) {
                foreach ($mm as $m) if (self::norm($m[2]) === $klucz) { $r['rola'] = self::rolaPl($m[1]); break; }
            }
        }
        if ($r['rola'] === '' || ($r['telefon'] === '' && $r['email'] === '')) {
            $zesp = self::strona($page, 'zespol');
            if ($zesp) {
                $d = Poznaj::podziel((string)$zesp->content(), 'zespol');
                foreach ($d['elementy'] as $e) {
                    if (self::norm((string)$e['tytul']) !== $klucz) continue;
                    if ($r['rola'] === '') $r['rola'] = self::rolaPl((string)$e['rola']);
                    $k = (string)$e['kontakt'];
                    if ($r['telefon'] === '' && preg_match('/(?:^|[>\s])(?:T|Tel)\s*[:.]?\s*(\+?[\d][\d\s\-]{6,})/iu', strip_tags($k), $t)) $r['telefon'] = trim($t[1]);
                    if ($r['email'] === '' && preg_match('/mailto:([^"\'\s>]+)/i', $k, $t)) $r['email'] = trim($t[1]);
                    break;
                }
            }
        }
        return $r;
    }

    /** Slugi osób z Rady Starszych – z odsyłaczy w treści strony „Rada Starszych” (np. ../zespol/zbyszek-tarkowski). */
    public static function starsi($page): array
    {
        $rada = self::strona($page, 'rada-starszych');
        if (!$rada) return [];
        return preg_match_all('~href="[^"]*/zespol/([^"/#?]+)"~u', (string)$rada->content(), $mm) ? array_values(array_unique($mm[1])) : [];
    }

    /**
     * t331: grupa osoby – 'starsi', gdy osoba jest na stronie „Rada Starszych”, inaczej 'zespol'.
     * Pole nagłówka `grupa` (starsi|zespol) ma pierwszeństwo, jeśli ktoś je kiedyś wpisze.
     */
    public static function grupa($page): string
    {
        $g = strtolower(trim((string)($page->header()->grupa ?? '')));
        if (in_array($g, ['starsi', 'zespol'], true)) return $g;
        return in_array($page->slug(), self::starsi($page), true) ? 'starsi' : 'zespol';
    }

    /** Pozostałe osoby z zespołu: najpierw w kolejności Rady Starszych, potem reszta (alfabetycznie jak w katalogu). */
    public static function inni($page): array
    {
        $rodzic = $page->parent();
        if (!$rodzic) return [];
        $wszyscy = [];
        $grupa = self::grupa($page);
        foreach ($rodzic->children()->published() as $c) if ($c->slug() !== $page->slug() && self::grupa($c) === $grupa) $wszyscy[$c->slug()] = $c;
        $kol = [];
        $rada = self::strona($page, 'rada-starszych');
        if ($rada && preg_match_all('~href="[^"]*/zespol/([^"/#?]+)"~u', (string)$rada->content(), $mm)) $kol = $mm[1];
        $wynik = [];
        foreach ($kol as $s) if (isset($wszyscy[$s])) { $wynik[] = $wszyscy[$s]; unset($wszyscy[$s]); }
        foreach ($wszyscy as $c) $wynik[] = $c;
        return $wynik;
    }

    private static function zdania(string $t): array
    {
        $cz = preg_split('/(?<=[.!?…]|[.!?…][”"])\s+(?=[\p{Lu}„"])/u', $t) ?: [$t];
        $out = [];
        foreach ($cz as $z) {
            if ($out && preg_match('/(?:^|\s)(?:dr|ks|im|ul|np|tzw|św|prof|mgr|inż|godz|ok|r|[\p{Lu}])\.$/u', end($out))) { $out[count($out) - 1] .= ' ' . $z; continue; }
            $out[] = $z;
        }
        return $out;
    }

    /**
     * Biogram jako lista akapitów (HTML). Akapity ze źródła zostają; zbyt długie dzielimy na końcu zdań
     * (do ok. 300 znaków). Akapit z własnym formatowaniem (pogrubienie, odsyłacz) zostaje bez zmian.
     */
    public static function akapity(string $html, int $max = 300): array
    {
        $html = (string)preg_replace('~<img\b[^>]*>~iu', '', $html);
        $html = (string)preg_replace('~<br\s*/?>~iu', "\n", $html);
        $html = (string)preg_replace('~</p>\s*<p[^>]*>~iu', "\n\n", $html);
        $html = (string)preg_replace('~</?p[^>]*>~iu', "\n\n", $html);
        $wynik = [];
        foreach (preg_split('/\n+/u', $html) ?: [] as $linia) {
            $linia = trim((string)preg_replace('/[ \t]+/u', ' ', $linia));
            if (trim(strip_tags($linia)) === '') continue;
            if ($linia !== strip_tags($linia) || mb_strlen($linia, 'UTF-8') <= $max + 60) { $wynik[] = $linia; continue; }
            $cur = '';
            foreach (self::zdania(html_entity_decode($linia, ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $z) {
                if ($cur !== '' && mb_strlen($cur . ' ' . $z, 'UTF-8') > $max) { $wynik[] = htmlspecialchars($cur, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); $cur = $z; }
                else $cur = $cur === '' ? $z : $cur . ' ' . $z;
            }
            if ($cur !== '') $wynik[] = htmlspecialchars($cur, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        return $wynik;
    }
}
