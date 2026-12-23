<?php
namespace Grav\Theme\Schpulawska;

/**
 * Kolory w kalendarzu: walidacja #rrggbb, automatyczny kontrast tekstu (WCAG), domyślne zielenie
 * dla niedziel oraz świąt (Boże Narodzenie, Wielkanoc liczona dla każdego roku) i ustawienia z panelu.
 */
class KolorKal
{
    /** Domyślny stonowany zielony (niedziele) i bardziej świąteczny, głębszy zielony (święta). */
    public const DOMYSLNE = ['niedziela' => '#e8eef5', 'swieta' => '#2f6f4e'];
    public const CIEMNY = '#2b2623';
    public const PLIK = '90.wspolne/kalendarz-kolory.yaml';

    /** Gotowe próbki w palecie strony (panel: „Wyróżnij kolorem”). */
    public const PROBKI = [
        '#dfe8d6' => 'Szałwia', '#2f6f4e' => 'Zieleń świąteczna', '#e8cd96' => 'Jasne złoto', '#b8924a' => 'Złoto',
        '#f1d9cf' => 'Terakota (jasna)', '#b2462e' => 'Terakota', '#d5e4e6' => 'Błękit (jasny)', '#2f5d62' => 'Morski', '#38322d' => 'Grafit',
    ];

    /** Szeroka paleta w panelu (sekcje kolorów kalendarza i „Wyróżnij kolorem”), pogrupowana odcieniami. */
    public const PALETA = [
        'Pastelowe tła' => ['#e8eef5' => 'Błękit mglisty', '#d5e4e6' => 'Błękit (jasny)', '#dfe8d6' => 'Szałwia', '#e3f0e6' => 'Mięta', '#f4ecd2' => 'Wanilia', '#f8e3c8' => 'Brzoskwinia', '#f1d9cf' => 'Terakota (jasna)', '#f6dbe3' => 'Róż pudrowy'],
        'Fiolety i purpury liturgiczne' => ['#efe8f5' => 'Lawenda (bardzo jasna)', '#e6dcef' => 'Fiolet delikatny', '#d9c8e8' => 'Lila', '#c3a9dc' => 'Wrzos', '#8e6bb3' => 'Fiolet adwentowy', '#6a3f8f' => 'Purpura', '#4b2a6b' => 'Fiolet głęboki', '#7a2e5c' => 'Śliwka'],
        'Nasycone' => ['#2f6f4e' => 'Zieleń świąteczna', '#3f8f5a' => 'Zieleń', '#2f5d62' => 'Morski', '#2e6da4' => 'Niebieski', '#b8924a' => 'Złoto', '#e8cd96' => 'Jasne złoto', '#d98a2b' => 'Pomarańcz', '#b2462e' => 'Terakota', '#b3263b' => 'Czerwień', '#c2507a' => 'Malina'],
        'Ciemne' => ['#1f3b5a' => 'Granat', '#1e4a3a' => 'Butelkowa zieleń', '#5a1f2b' => 'Bordo', '#4a3a2a' => 'Brąz', '#38322d' => 'Grafit'],
        'Neutralne' => ['#ffffff' => 'Biel', '#f3f0ea' => 'Kość słoniowa', '#e2ddd5' => 'Piasek', '#c9c3ba' => 'Szarość ciepła', '#8a837a' => 'Szarość'],
    ];

    /** Domyślny delikatny fiolet okresów (Adwent, Post, nowe okresy). */
    public const OKR_DOMYSLNY = '#e6dcef';
    public const OKR_POST = '#ddd3e6';

    /** Zwraca „#rrggbb” (małe litery) albo '' gdy wartość jest niepoprawna. Akceptuje też #rgb. */
    public static function norm($v): string
    {
        if (!is_string($v)) return '';
        $v = trim($v);
        if (preg_match('/^#([0-9a-fA-F]{3})$/', $v, $m)) { $c = $m[1]; $v = '#' . $c[0] . $c[0] . $c[1] . $c[1] . $c[2] . $c[2]; }
        return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : '';
    }

    private static function rgb(string $hex): array
    {
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    private static function hex(array $c): string
    {
        return sprintf('#%02x%02x%02x', max(0, min(255, (int)round($c[0]))), max(0, min(255, (int)round($c[1]))), max(0, min(255, (int)round($c[2]))));
    }

    /** Luminancja względna WCAG (0 = czerń, 1 = biel). */
    public static function luminancja(string $hex): float
    {
        $l = array_map(function ($v) {
            $v /= 255;
            return $v <= 0.03928 ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
        }, self::rgb($hex));
        return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
    }

    public static function kontrast(string $a, string $b): float
    {
        $x = self::luminancja($a); $y = self::luminancja($b);
        if ($x < $y) { [$x, $y] = [$y, $x]; }
        return ($x + 0.05) / ($y + 0.05);
    }

    private static function mieszaj(string $a, string $b, float $t): string
    {
        $p = self::rgb($a); $q = self::rgb($b);
        return self::hex([$p[0] + ($q[0] - $p[0]) * $t, $p[1] + ($q[1] - $p[1]) * $t, $p[2] + ($q[2] - $p[2]) * $t]);
    }

    /**
     * Paleta do tła: fg = tekst główny, meta = data/godzina/miejsce, line = obramowania i etykiety.
     * Ciemny tekst na jasnym tle, biały na ciemnym (wybór wg większego kontrastu WCAG).
     */
    public static function paleta(string $bg): ?array
    {
        $bg = self::norm($bg);
        if ($bg === '') return null;
        $fg = self::kontrast($bg, '#ffffff') >= self::kontrast($bg, self::CIEMNY) ? '#ffffff' : self::CIEMNY;
        $meta = self::mieszaj($fg, $bg, 0.18);
        if (self::kontrast($meta, $bg) < 4.5) $meta = $fg;
        $line = self::mieszaj($fg, $bg, 0.55);
        return ['bg' => $bg, 'fg' => $fg, 'meta' => $meta, 'line' => $line, 'ciemne' => $fg === '#ffffff'];
    }

    /** Niedziela Wielkanocna (algorytm gregoriański Meeusa/Jonesa/Butchera) – bez rozszerzenia „calendar”. */
    public static function wielkanoc(int $rok): \DateTimeImmutable
    {
        $a = $rok % 19; $b = intdiv($rok, 100); $c = $rok % 100;
        $d = intdiv($b, 4); $e = $b % 4; $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4); $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $miesiac = intdiv($h + $l - 7 * $m + 114, 31);
        $dzien = (($h + $l - 7 * $m + 114) % 31) + 1;
        return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $rok, $miesiac, $dzien), new \DateTimeZone('Europe/Warsaw'));
    }

    /** Daty świąt wyróżnianych zielenią: 24–26 grudnia oraz Wielki Piątek, Niedziela i Poniedziałek Wielkanocny. */
    public static function swieta(int $odRoku, int $doRoku): array
    {
        $out = [];
        for ($r = $odRoku; $r <= $doRoku; $r++) {
            foreach ([24, 25, 26] as $d) $out[] = sprintf('%04d-12-%02d', $r, $d);
            $w = self::wielkanoc($r);
            foreach (['-2 days', '+0 days', '+1 day'] as $x) $out[] = $w->modify($x)->format('Y-m-d');
        }
        sort($out);
        return $out;
    }

    public static function plik($grav): string
    {
        $root = (string)$grav['locator']->findResource('page://', true);
        return $root . '/' . self::PLIK;
    }

    /** Data „RRRR-MM-DD” (poprawna) albo ''. */
    public static function data($v): string
    {
        $v = trim((string)$v);
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? $v : '';
    }

    /** Wbudowane okresy: Adwent i Post – bez dat (nieaktywne, dopóki redakcja nie wpisze dat). */
    public static function okresyWbudowane(): array
    {
        return [
            ['id' => 'adwent', 'typ' => 'adwent', 'nazwa' => 'Adwent', 'od' => '', 'do' => '', 'kolor' => self::OKR_DOMYSLNY, 'co_roku' => true, 'wl' => true],
            ['id' => 'post', 'typ' => 'post', 'nazwa' => 'Post', 'od' => '', 'do' => '', 'kolor' => self::OKR_POST, 'co_roku' => true, 'wl' => true],
        ];
    }

    /** Jeden okres z YAML → poprawna struktura (albo null). */
    public static function normOkres($o): ?array
    {
        if (!is_array($o)) return null;
        $typ = in_array($o['typ'] ?? '', ['adwent', 'post'], true) ? $o['typ'] : 'wlasny';
        $id = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($o['id'] ?? ''))) ?: ($typ !== 'wlasny' ? $typ : 'o' . substr(md5(json_encode($o)), 0, 8));
        $nazwa = trim(mb_substr(strip_tags((string)($o['nazwa'] ?? '')), 0, 60));
        if ($typ === 'adwent') $nazwa = 'Adwent';
        if ($typ === 'post') $nazwa = 'Post';
        return ['id' => $id, 'typ' => $typ, 'nazwa' => $nazwa !== '' ? $nazwa : 'Okres', 'od' => self::data($o['od'] ?? ''), 'do' => self::data($o['do'] ?? ''),
            'kolor' => self::norm($o['kolor'] ?? '') ?: self::OKR_DOMYSLNY, 'co_roku' => !empty($o['co_roku']), 'wl' => !array_key_exists('wl', $o) || !empty($o['wl']),
            'tlo' => self::normTlo($o['tlo'] ?? null)];
    }

    /** Lista okresów: Adwent i Post zawsze obecne (na początku), potem własne – w kolejności z panelu. */
    public static function okresy(array $y): array
    {
        $wb = []; foreach (self::okresyWbudowane() as $o) $wb[$o['typ']] = $o;
        $wl = [];
        foreach ((array)($y['okresy'] ?? []) as $o) {
            $n = self::normOkres($o); if (!$n) continue;
            if ($n['typ'] !== 'wlasny') $wb[$n['typ']] = $n; else $wl[] = $n;
        }
        return array_merge(array_values($wb), $wl);
    }

    /** Przedziały [od, do] (DateTimeImmutable) okresu w latach $r1…$r2. */
    public static function przedzialy(array $o, int $r1, int $r2): array
    {
        if (empty($o['wl']) || $o['od'] === '' || $o['do'] === '') return [];
        $out = [];
        if (empty($o['co_roku'])) {
            $a = new \DateTimeImmutable($o['od']); $b = new \DateTimeImmutable($o['do']);
            if ($b >= $a) $out[] = [$a, $b];
            return $out;
        }
        $md = function (string $d, int $r): \DateTimeImmutable {
            $m = (int)substr($d, 5, 2); $dd = (int)substr($d, 8, 2);
            if (!checkdate($m, $dd, $r)) $dd = 28; // 29 lutego w zwykłym roku
            return new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $r, $m, $dd));
        };
        for ($r = $r1 - 1; $r <= $r2; $r++) {
            $a = $md($o['od'], $r); $b = $md($o['do'], $r);
            if ($b < $a) $b = $md($o['do'], $r + 1); // np. 20 XII – 6 I
            $out[] = [$a, $b];
        }
        return $out;
    }

    /**
     * Dni okresów → indeks okresu. Kolejność ważności: własne okresy > Adwent/Post; przy nakładaniu się w tej samej grupie
     * wygrywa krótszy okres, a przy równej długości – niższy na liście.
     */
    public static function dniOkresow(array $okresy, int $r1, int $r2): array
    {
        $kand = [];
        foreach ($okresy as $i => $o) foreach (self::przedzialy($o, $r1, $r2) as $p) {
            $len = (int)$p[0]->diff($p[1])->days;
            if ($len > 400) continue;
            $kand[] = [$o['typ'] === 'wlasny' ? 2 : 1, -$len, $i, $p[0], $p[1]];
        }
        usort($kand, fn($x, $y) => [$x[0], $x[1], $x[2]] <=> [$y[0], $y[1], $y[2]]);
        $dni = [];
        foreach ($kand as $k) {
            for ($d = $k[3]; $d <= $k[4]; $d = $d->modify('+1 day')) {
                $y = (int)$d->format('Y'); if ($y < $r1 || $y > $r2) continue;
                $dni[$d->format('Y-m-d')] = $k[2];
            }
        }
        return $dni;
    }

    /** Ustawienia z panelu: ['niedziela' => '#…', 'swieta' => '#…'] (brak lub błędna wartość = domyślny kolor). */
    public static function ustawienia($grav): array
    {
        $o = self::DOMYSLNE;
        $o['niedziela_tlo'] = $o['swieta_tlo'] = null;
        $o['okresy'] = self::okresy([]);
        try {
            $f = self::plik($grav);
            if (is_file($f)) {
                $y = \Grav\Common\Yaml::parse((string)file_get_contents($f));
                if (is_array($y)) {
                    foreach (['niedziela', 'swieta'] as $k) { $c = self::norm($y[$k] ?? ''); if ($c !== '') $o[$k] = $c; $o[$k . '_tlo'] = self::normTlo($y[$k . '_tlo'] ?? null); }
                    $o['okresy'] = self::okresy($y);
                }
            }
        } catch (\Throwable $e) {}
        return $o;
    }

    /** t529u: grafika tła koloru: ['plik' => nazwa pliku, 'op' => 0–100 (krycie grafiki)] albo null (brak = jak dotąd). */
    public static function normTlo($t): ?array
    {
        if (!is_array($t)) return null;
        $p = basename(str_replace("\\", '/', (string)($t['plik'] ?? '')));
        if ($p === '' || !preg_match('/^[A-Za-z0-9._-]+\.(jpe?g|png|webp|gif)$/i', $p)) return null;
        $op = isset($t['op']) ? (int)$t['op'] : 35;
        return ['plik' => $p, 'op' => max(0, min(100, $op))];
    }

    /** Katalog i adres URL grafik tła dni (obok pliku kolorów: 90.wspolne/). */
    public static function tloDir($grav): string { return dirname(self::plik($grav)); }
    public static function tloUrl($grav, ?array $t): string
    {
        if (!$t) return '';
        $rel = trim((string)$grav['locator']->findResource('page://', false), '/');
        $base = rtrim((string)$grav['uri']->rootUrl(false), '/');
        return $base . '/' . ($rel !== '' ? $rel : 'user/pages') . '/' . dirname(self::PLIK) . '/' . rawurlencode($t['plik']);
    }

    /** Paleta + grafika tła (img = URL, op = krycie 0–1). Bez grafiki = sama paleta (wstecznie zgodne). */
    public static function zTlem(?array $pal, string $url, ?array $t): ?array
    {
        if (!$pal || !$t || $url === '') return $pal;
        $pal['img'] = $url; $pal['op'] = round($t['op'] / 100, 2);
        return $pal;
    }

    /** Dane dla JS kalendarza: palety domyślne i lista dat świąt (rok poprzedni … +3 lata). */
    public static function dlaKalendarza($grav): array
    {
        $u = self::ustawienia($grav);
        $r = (int)date('Y');
        $okr = [];
        foreach ($u['okresy'] as $i => $o) $okr[$i] = ['nazwa' => $o['nazwa'], 'pal' => self::zTlem(self::paleta($o['kolor']), self::tloUrl($grav, $o['tlo'] ?? null), $o['tlo'] ?? null)];
        $dni = self::dniOkresow($u['okresy'], $r - 1, $r + 3);
        $uzyte = array_flip(array_values(array_unique($dni)));
        // do JS tylko okresy, które mają jakieś dni (indeksy zachowane jako klucze obiektu)
        $okr = array_intersect_key($okr, $uzyte);
        return ['nd' => self::zTlem(self::paleta($u['niedziela']), self::tloUrl($grav, $u['niedziela_tlo']), $u['niedziela_tlo']),
            'sw' => self::zTlem(self::paleta($u['swieta']), self::tloUrl($grav, $u['swieta_tlo']), $u['swieta_tlo']), 'swieta' => self::swieta($r - 1, $r + 3),
            'okr' => (object)$okr, 'okd' => (object)$dni];
    }
}
