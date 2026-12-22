<?php
namespace Grav\Theme\Schpulawska;

/**
 * Hero lokalizacji: zestawy napisów na okazje (Zwykła niedziela, Adwent, Boże Narodzenie…).
 * Zestaw = linie napisu (typografia, kolor/gradient, efekt) + wyrównanie, Ken Burns, opcjonalna grafika, zakres dat.
 * Wspólne dla szablonu (Twig), zapisu w panelu i podglądu. Migracja w locie ze starego hero.napis.l1/l2.
 */
class HeroZestawy
{
    public const ROZMIARY = ['S' => 'clamp(1.1rem, 3vw, 1.8rem)', 'M' => 'clamp(1.3rem, 4.2vw, 2.5rem)', 'L' => 'clamp(1.25rem, 5.4vw, 3.4rem)', 'XL' => 'clamp(1.5rem, 6.4vw, 4.6rem)', 'XXL' => 'clamp(1.8rem, 8.2vw, 6.2rem)', 'XXXL' => 'clamp(2.1rem, 10.5vw, 8rem)'];
    public const KROJE = ['montserrat' => ['Montserrat (nagłówki strony)', 'var(--display)', null], 'lato' => ['Lato (tekst strony)', 'var(--sans)', null],
        'playfair' => ['Playfair Display (elegancki szeryf)', '"Playfair Display", Georgia, serif', 'Playfair+Display:ital,wght@0,400;0,600;0,700;0,800;1,400;1,700'],
        'cormorant' => ['Cormorant Garamond (klasyczny szeryf)', '"Cormorant Garamond", Georgia, serif', 'Cormorant+Garamond:ital,wght@0,400;0,600;0,700;1,400;1,600'],
        'oswald' => ['Oswald (wąski, plakatowy)', 'Oswald, "Arial Narrow", sans-serif', 'Oswald:wght@400;600;700'],
        'georgia' => ['Georgia (systemowy szeryf)', 'Georgia, "Times New Roman", serif', null], 'system' => ['Systemowy', 'system-ui, -apple-system, "Segoe UI", sans-serif', null]];
    public const EFEKTY = ['brak' => 'Bez efektu', 'wejscie' => 'Płynne wejście z dołu', 'litery' => 'Litera po literze', 'maszyna' => 'Pisanie na maszynie', 'polysk' => 'Przesuwający się połysk', 'kometa' => 'Kometa (świetlny ślad)'];
    /** t431u: filtr zdjęć w tle (CSS filter + nakładki, bez przetwarzania plików). p = przyciemnienie %, j/k/n = jasność/kontrast/nasycenie %, c = ciepło -50..50 */
    public const FILTRY = ['naturalny' => ['Naturalny', 25, 100, 100, 100, 0], 'jasniejszy' => ['Jaśniejszy', 12, 115, 100, 105, 0], 'cieply' => ['Ciepły', 25, 103, 102, 110, 30],
        'chlodny' => ['Chłodny', 25, 100, 104, 92, -30], 'cb' => ['Czarno-biały', 25, 105, 112, 0, 0], 'sepia' => ['Sepia', 25, 102, 100, 55, 50], 'kontrast' => ['Kontrastowy', 30, 100, 130, 115, 0]];

    /** Normalizacja ustawień filtra; brak zapisu = „Naturalny” (przyciemnienie 25 %, połowa dawnego 55). */
    public static function filtr(array $F): array
    {
        $pr = isset(self::FILTRY[$F['preset'] ?? '']) ? (string)$F['preset'] : 'naturalny';
        $d = self::FILTRY[$pr];
        $o = ['preset' => $pr];
        foreach (['p' => [1, 0, 80], 'j' => [2, 50, 150], 'k' => [3, 50, 160], 'n' => [4, 0, 200], 'c' => [5, -50, 50]] as $k => [$i, $min, $max])
            $o[$k] = max($min, min($max, (int)(isset($F[$k]) && $F[$k] !== '' ? $F[$k] : $d[$i])));
        return $o;
    }

    /** Zmienne CSS dla .hero-wrap/.hero (zestaw może nadpisać preset). */
    public static function filtrCss(array $F, string $presetZestawu = ''): string
    {
        $f = $presetZestawu !== '' && isset(self::FILTRY[$presetZestawu]) ? self::filtr(['preset' => $presetZestawu]) : self::filtr($F);
        $c = $f['c'];
        $sep = round(max(0, 0.2 + ($c > 0 ? $c / 100 : $c / 250)), 3);
        $flt = 'brightness(' . round($f['j'] / 100 * 1.03, 3) . ') contrast(' . round($f['k'] / 100 * 1.05, 3) . ') saturate(' . round($f['n'] / 100 * 0.92, 3) . ') sepia(' . $sep . ')';
        $tint = $c < 0 ? 'rgba(70,130,255,' . round(-$c / 50 * 0.22, 3) . ')' : 'rgba(255,150,60,' . round($c / 50 * 0.12, 3) . ')';
        return '--hero-overlay:' . round($f['p'] / 100, 3) . ';--hero-filter:' . $flt . ';--hero-tint:' . $tint . ';--hd:' . round($f['p'] / 55, 3);
    }

    public const WAGI = ['300' => 'Cienka', '400' => 'Normalna', '600' => 'Półgruba', '700' => 'Gruba', '800' => 'Najgrubsza'];

    public static function linia(array $l = []): array
    {
        $d = ['tekst' => '', 'kroj' => 'montserrat', 'rozmiar' => 'L', 'waga' => '700', 'kursywa' => false, 'wielkie' => false, 'odstep' => '0', 'wysokosc' => '1.05',
              'kolor' => '#FFFFFF', 'kolor2' => '', 'efekt' => 'wejscie', 'szybkosc' => '0.9', 'opoznienie' => '0', 'efekt_kolor' => '#FFFFFF', 'powtarzaj' => false];
        $o = array_merge($d, array_intersect_key($l, $d));
        // t423u: złamania wiersza w obrębie linii (Shift+Enter/Enter) – maks. 4 wiersze, każdy bez HTML
        $wiersze = array_values(array_filter(array_map(fn($w) => trim(strip_tags($w)), preg_split('/\r\n|\r|\n/', (string)$o['tekst'])), fn($w) => $w !== ''));
        $o['tekst'] = mb_substr(implode("\n", array_slice($wiersze, 0, 4)), 0, 160);
        if (!isset(self::KROJE[$o['kroj']])) $o['kroj'] = 'montserrat';
        if (!isset(self::ROZMIARY[$o['rozmiar']])) $o['rozmiar'] = 'L';
        if (!isset(self::WAGI[(string)$o['waga']])) $o['waga'] = '700';
        if (!isset(self::EFEKTY[$o['efekt']])) $o['efekt'] = 'brak';
        foreach (['kolor', 'efekt_kolor'] as $k) if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$o[$k])) $o[$k] = $d[$k];
        if (!preg_match('/^#[0-9a-fA-F]{6}$/', (string)$o['kolor2'])) $o['kolor2'] = '';
        $o['odstep'] = (string)max(-0.08, min(0.4, round((float)$o['odstep'], 3)));
        $o['wysokosc'] = (string)max(0.75, min(1.6, round((float)$o['wysokosc'], 2)));
        $o['szybkosc'] = (string)max(0.2, min(12, round((float)$o['szybkosc'], 2)));
        $o['opoznienie'] = (string)max(0, min(10, round((float)$o['opoznienie'], 2)));
        foreach (['kursywa', 'wielkie', 'powtarzaj'] as $k) $o[$k] = $o[$k] === true || $o[$k] === '1' || $o[$k] === 1;
        return $o;
    }

    public static function zestaw(array $z, int $i = 0): array
    {
        $o = ['id' => preg_replace('/[^a-z0-9-]/', '', (string)($z['id'] ?? '')) ?: ('z' . substr(md5(uniqid('', true)), 0, 6)),
              'nazwa' => mb_substr(trim(strip_tags((string)($z['nazwa'] ?? ''))), 0, 60) ?: ('Zestaw ' . ($i + 1)),
              'wyrownanie' => in_array($z['wyrownanie'] ?? '', ['center', 'right'], true) ? $z['wyrownanie'] : 'left',
              // t424u: pozycja napisu – siatka 3×3 (pion + poziom), wyrównanie tekstu w bloku, odsunięcie od krawędzi (%)
              'pion' => in_array($z['pion'] ?? '', ['top', 'middle'], true) ? $z['pion'] : 'bottom',
              'tekst_wyr' => in_array($z['tekst_wyr'] ?? '', ['left', 'center', 'right'], true) ? $z['tekst_wyr'] : '',
              'margines' => max(0, min(20, (int)($z['margines'] ?? 0))),
              'filtr' => isset(self::FILTRY[$z['filtr'] ?? '']) ? (string)$z['filtr'] : '',
              'kenburns' => !empty($z['kenburns']) && $z['kenburns'] !== '0',
              'grafika' => basename((string)($z['grafika'] ?? '')), 'grafika_wl' => !empty($z['grafika_wl']) && $z['grafika_wl'] !== '0',
              'grafika_alt' => mb_substr(trim(strip_tags((string)($z['grafika_alt'] ?? ''))), 0, 160), 'grafika_szer' => max(10, min(100, (int)($z['grafika_szer'] ?? 60))),
              'od' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($z['od'] ?? '')) ? $z['od'] : '', 'do' => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($z['do'] ?? '')) ? $z['do'] : '',
              'co_roku' => !empty($z['co_roku']) && $z['co_roku'] !== '0', 'linie' => []];
        if (preg_match('/^(top|middle|bottom)-(left|center|right)$/', (string)($z['pozycja'] ?? ''), $m)) { $o['pion'] = $m[1]; $o['wyrownanie'] = $m[2]; }
        foreach (array_values((array)($z['linie'] ?? [])) as $l) if (is_array($l)) $o['linie'][] = self::linia($l);
        $o['linie'] = array_slice($o['linie'], 0, 6);
        return $o;
    }

    /** Gotowe szablony okazji (godzina nabożeństwa z lokalizacji). */
    public static function szablony(string $godz = '10:00', string $dzien = 'Niedziela'): array
    {
        $ndz = mb_strtoupper($dzien) . ' GODZ. ' . $godz;
        $L = fn(array $a) => self::linia($a);
        return [
            'zwykla' => ['id' => 'zwykla', 'nazwa' => 'Zwykła niedziela', 'linie' => [
                $L(['tekst' => 'Zapraszamy na Nabożeństwo', 'rozmiar' => 'L', 'waga' => '700', 'efekt' => 'wejscie', 'szybkosc' => '0.9']),
                $L(['tekst' => $ndz, 'rozmiar' => 'XXL', 'waga' => '800', 'wielkie' => true, 'odstep' => '0.01', 'wysokosc' => '0.95', 'kolor' => '#7CC0F2', 'efekt' => 'wejscie', 'szybkosc' => '0.9', 'opoznienie' => '0.15'])]],
            'adwent' => ['id' => 'adwent', 'nazwa' => 'Adwent', 'linie' => [
                $L(['tekst' => 'Czekamy razem', 'kroj' => 'cormorant', 'rozmiar' => 'L', 'waga' => '600', 'kursywa' => true, 'kolor' => '#D9C8F0', 'efekt' => 'litery', 'szybkosc' => '1.2']),
                $L(['tekst' => 'ADWENT', 'kroj' => 'playfair', 'rozmiar' => 'XXXL', 'waga' => '700', 'wielkie' => true, 'odstep' => '0.06', 'wysokosc' => '0.9', 'kolor' => '#FFFFFF', 'kolor2' => '#B9A3E3', 'efekt' => 'polysk', 'szybkosc' => '6', 'efekt_kolor' => '#FFFFFF', 'powtarzaj' => true]),
                $L(['tekst' => $ndz, 'rozmiar' => 'M', 'waga' => '700', 'wielkie' => true, 'odstep' => '0.12', 'kolor' => '#FFFFFF', 'efekt' => 'wejscie', 'opoznienie' => '0.6'])]],
            'boze-narodzenie' => ['id' => 'boze-narodzenie', 'nazwa' => 'Boże Narodzenie', 'linie' => [
                $L(['tekst' => 'Boże Narodzenie', 'kroj' => 'playfair', 'rozmiar' => 'XXXL', 'waga' => '700', 'wielkie' => true, 'odstep' => '-0.01', 'wysokosc' => '0.9', 'kolor' => '#F6E7C1', 'kolor2' => '#D6B370', 'efekt' => 'kometa', 'szybkosc' => '3.2', 'efekt_kolor' => '#FFF4D6', 'powtarzaj' => true]),
                $L(['tekst' => 'świętuj z nami', 'kroj' => 'cormorant', 'rozmiar' => 'XL', 'waga' => '600', 'kursywa' => true, 'wysokosc' => '0.95', 'kolor' => '#F6E7C1', 'efekt' => 'wejscie', 'opoznienie' => '0.4']),
                $L(['tekst' => $ndz, 'rozmiar' => 'M', 'waga' => '700', 'wielkie' => true, 'odstep' => '0.14', 'kolor' => '#FFFFFF', 'efekt' => 'wejscie', 'opoznienie' => '0.7'])]],
            'wielki-post' => ['id' => 'wielki-post', 'nazwa' => 'Wielki Post', 'linie' => [
                $L(['tekst' => 'Czas powrotu', 'kroj' => 'cormorant', 'rozmiar' => 'XL', 'waga' => '400', 'kursywa' => true, 'kolor' => '#E7DCCB', 'efekt' => 'litery', 'szybkosc' => '1.6']),
                $L(['tekst' => 'WIELKI POST', 'kroj' => 'oswald', 'rozmiar' => 'XXL', 'waga' => '600', 'wielkie' => true, 'odstep' => '0.08', 'kolor' => '#FFFFFF', 'efekt' => 'wejscie', 'opoznienie' => '0.5', 'szybkosc' => '1.4']),
                $L(['tekst' => $ndz, 'rozmiar' => 'M', 'waga' => '600', 'wielkie' => true, 'odstep' => '0.14', 'kolor' => '#CFC6B8', 'efekt' => 'wejscie', 'opoznienie' => '0.9'])]],
            'wielkanoc' => ['id' => 'wielkanoc', 'nazwa' => 'Wielkanoc', 'linie' => [
                $L(['tekst' => 'On żyje!', 'kroj' => 'playfair', 'rozmiar' => 'XXXL', 'waga' => '800', 'kursywa' => true, 'wysokosc' => '0.92', 'kolor' => '#FFFFFF', 'kolor2' => '#FFE08A', 'efekt' => 'polysk', 'szybkosc' => '4', 'efekt_kolor' => '#FFFFFF', 'powtarzaj' => true]),
                $L(['tekst' => 'Wielkanoc razem z nami', 'rozmiar' => 'L', 'waga' => '700', 'kolor' => '#FFFFFF', 'efekt' => 'wejscie', 'opoznienie' => '0.3']),
                $L(['tekst' => $ndz, 'rozmiar' => 'M', 'waga' => '700', 'wielkie' => true, 'odstep' => '0.12', 'kolor' => '#7CC0F2', 'efekt' => 'wejscie', 'opoznienie' => '0.6'])]],
            'zeslanie' => ['id' => 'zeslanie', 'nazwa' => 'Zesłanie Ducha Świętego', 'linie' => [
                $L(['tekst' => 'Zesłanie Ducha Świętego', 'kroj' => 'playfair', 'rozmiar' => 'XL', 'waga' => '700', 'kolor' => '#FFFFFF', 'kolor2' => '#FF9A5A', 'efekt' => 'kometa', 'szybkosc' => '2.8', 'efekt_kolor' => '#FFC48A', 'powtarzaj' => true]),
                $L(['tekst' => 'Pięćdziesiątnica', 'kroj' => 'cormorant', 'rozmiar' => 'L', 'waga' => '600', 'kursywa' => true, 'kolor' => '#FFD9B8', 'efekt' => 'litery', 'opoznienie' => '0.4']),
                $L(['tekst' => $ndz, 'rozmiar' => 'M', 'waga' => '700', 'wielkie' => true, 'odstep' => '0.12', 'kolor' => '#FFFFFF', 'efekt' => 'wejscie', 'opoznienie' => '0.8'])]],
        ];
    }

    /** Zestawy z danych strony; stare hero.napis (l1/l2) albo brak danych => „Zwykła niedziela”. */
    public static function zestawy(array $H, array $LOK = []): array
    {
        $godz = (string)($LOK['godzina'] ?? '10:00'); $dzien = (string)($LOK['dzien'] ?? 'Niedziela');
        $out = [];
        foreach (array_values((array)($H['zestawy'] ?? [])) as $i => $z) if (is_array($z)) $out[] = self::zestaw($z, $i);
        if ($out) return $out;
        $z = self::szablony($godz, $dzien)['zwykla'];
        $NP = (array)($H['napis'] ?? []);
        foreach (['l1' => 0, 'l2' => 1] as $k => $j) {
            $L = (array)($NP[$k] ?? []);
            foreach (['tekst', 'kroj', 'waga', 'kolor'] as $f) if (($L[$f] ?? '') !== '') $z['linie'][$j][$f] = (string)$L[$f];
            if (($L['rozmiar'] ?? '') !== '') $z['linie'][$j]['rozmiar'] = (string)$L['rozmiar'];
            if (isset($L['wielkie'])) $z['linie'][$j]['wielkie'] = (string)$L['wielkie'] === '1' || $L['wielkie'] === true;
            if (($L['kroj'] ?? '') === 'serif') $z['linie'][$j]['kroj'] = 'georgia';
        }
        if (in_array($NP['wyrownanie'] ?? '', ['center', 'right'], true)) $z['wyrownanie'] = $NP['wyrownanie'];
        foreach (['grafika', 'grafika_wl', 'grafika_alt', 'grafika_szer'] as $k) if (isset($NP[$k])) $z[$k] = $NP[$k];
        return [self::zestaw($z)];
    }

    public static function wZakresie(array $z, string $dzis): bool
    {
        if ($z['od'] === '' || $z['do'] === '') return false;
        if (!$z['co_roku']) return $dzis >= $z['od'] && $dzis <= $z['do'];
        $d = substr($dzis, 5); $a = substr($z['od'], 5); $b = substr($z['do'], 5);
        return $a <= $b ? ($d >= $a && $d <= $b) : ($d >= $a || $d <= $b);
    }

    /** Zestaw na dziś: najpierw zestaw z pasującym zakresem dat, potem aktywny, potem pierwszy. Podgląd może wymusić id. */
    public static function biezacy(array $H, array $LOK = [], ?string $dzis = null): array
    {
        $zs = self::zestawy($H, $LOK);
        $wym = (string)($H['_pv_zestaw'] ?? '');
        if ($wym !== '') foreach ($zs as $i => $z) if ($z['id'] === $wym) return $z + ['_i' => $i];
        $dzis = $dzis ?: (new \DateTime('now', new \DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
        foreach ($zs as $i => $z) if (self::wZakresie($z, $dzis)) return $z + ['_i' => $i];
        $akt = (string)($H['zestaw_aktywny'] ?? '');
        foreach ($zs as $i => $z) if ($z['id'] === $akt) return $z + ['_i' => $i];
        return $zs[0] + ['_i' => 0];
    }

    private static function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

    /** Linki do fontów Google potrzebnych dla zestawu (tylko te, których używa). */
    public static function fonty(array $z): string
    {
        $f = [];
        foreach ($z['linie'] as $l) { $g = self::KROJE[$l['kroj']][2] ?? null; if ($g) $f[$g] = true; }
        if (!$f) return '';
        return '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=' . implode('&family=', array_keys($f)) . '&display=swap">';
    }

    /** HTML wnętrza nagłówka hero dla zestawu. */
    public static function html(array $z, string $grafUrl = ''): string
    {
        $si = (int)($z['_i'] ?? 0);
        if ($z['grafika_wl'] && $grafUrl !== '') {
            $alt = $z['grafika_alt'] !== '' ? $z['grafika_alt'] : implode(' – ', array_map(fn($l) => str_replace("\n", ' ', $l['tekst']), $z['linie']));
            return '<img class="hero-graf" data-sch-edit="zs[' . $si . '][grafika]" src="' . self::e($grafUrl) . '" alt="' . self::e($alt) . '" style="max-width:' . $z['grafika_szer'] . '%">';
        }
        $out = '';
        foreach ($z['linie'] as $j => $l) {
            if ($l['tekst'] === '') continue;
            $st = 'font-size:' . self::ROZMIARY[$l['rozmiar']] . ';font-family:' . self::KROJE[$l['kroj']][1] . ';font-weight:' . $l['waga']
                . ';font-style:' . ($l['kursywa'] ? 'italic' : 'normal') . ';text-transform:' . ($l['wielkie'] ? 'uppercase' : 'none')
                . ';letter-spacing:' . $l['odstep'] . 'em;line-height:' . $l['wysokosc'] . ';--hc:' . $l['kolor'] . ';--hc2:' . ($l['kolor2'] ?: $l['kolor'])
                . ';--fx:' . $l['efekt_kolor'] . ';--sp:' . $l['szybkosc'] . 's;--dl:' . $l['opoznienie'] . 's';
            $cls = 'hn fx-' . $l['efekt'] . ($l['kolor2'] !== '' ? ' hn-grad' : '') . ($l['powtarzaj'] ? ' fx-rep' : '');
            $txt = $l['tekst'];
            if (in_array($l['efekt'], ['litery', 'maszyna'], true)) {
                $chars = preg_split('//u', $txt, -1, PREG_SPLIT_NO_EMPTY); $n = count(array_filter($chars, fn($c) => $c !== "\n"));
                $in = '<span class="sr-only">' . self::e(str_replace("\n", ' ', $txt)) . '</span><span aria-hidden="true">';
                $k = 0;
                foreach ($chars as $c) {
                    if ($c === "\n") { $in .= '<br>'; continue; }
                    $in .= '<span class="ch" style="--k:' . $k . ';--n:' . $n . '">' . ($c === ' ' ? '&nbsp;' : self::e($c)) . '</span>'; $k++;
                }
                $in .= ($l['efekt'] === 'maszyna' ? '<span class="caret"></span>' : '') . '</span>';
            } else {
                $in = '<span class="hn-t">' . implode('<br>', array_map([self::class, 'e'], explode("\n", $txt))) . '</span>';
            }
            $out .= '<span class="' . $cls . '" data-sch-edit="zs[' . $si . '][l][' . $j . ']" style="' . self::e($st) . '">' . $in . '</span>';
        }
        return $out;
    }

    /** Odczyt z formularza (panel i podgląd). Zwraca [zestawy, aktywny, pv_zestaw]. */
    public static function zPost(array $p, array $H, array $LOK = []): array
    {
        $stare = self::zestawy($H, $LOK); $poId = [];
        foreach ($stare as $z) $poId[$z['id']] = $z;
        $zs = [];
        foreach ((array)($p['zs'] ?? []) as $i => $z) {
            if (!is_array($z) || !empty($z['usun'])) continue;
            $prev = $poId[(string)($z['id'] ?? '')] ?? [];
            $z['grafika'] = $prev['grafika'] ?? '';
            if (!empty($z['grafika_usun'])) { $z['grafika'] = ''; $z['grafika_wl'] = '0'; }
            $linie = [];
            foreach ((array)($z['l'] ?? []) as $l) if (is_array($l) && empty($l['usun'])) $linie[] = $l;
            $z['linie'] = $linie;
            $zs[] = self::zestaw($z, count($zs));
        }
        if (!$zs) $zs = $stare;
        $akt = (string)($p['zs_aktywny'] ?? ($H['zestaw_aktywny'] ?? ''));
        return [$zs, $akt, preg_replace('/[^a-z0-9-]/', '', (string)($p['pv_zestaw'] ?? ''))];
    }
}
