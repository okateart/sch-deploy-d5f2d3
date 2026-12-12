<?php
namespace Grav\Theme\Schpulawska;

/**
 * Kolory w kalendarzu: walidacja #rrggbb, automatyczny kontrast tekstu (WCAG), domyślne zielenie
 * dla niedziel oraz świąt (Boże Narodzenie, Wielkanoc liczona dla każdego roku) i ustawienia z panelu.
 */
class KolorKal
{
    /** Domyślny stonowany zielony (niedziele) i bardziej świąteczny, głębszy zielony (święta). */
    public const DOMYSLNE = ['niedziela' => '#dfe8d6', 'swieta' => '#2f6f4e'];
    public const CIEMNY = '#2b2623';
    public const PLIK = '90.wspolne/kalendarz-kolory.yaml';

    /** Gotowe próbki w palecie strony (panel: „Wyróżnij kolorem”). */
    public const PROBKI = [
        '#dfe8d6' => 'Szałwia', '#2f6f4e' => 'Zieleń świąteczna', '#e8cd96' => 'Jasne złoto', '#b8924a' => 'Złoto',
        '#f1d9cf' => 'Terakota (jasna)', '#b2462e' => 'Terakota', '#d5e4e6' => 'Błękit (jasny)', '#2f5d62' => 'Morski', '#38322d' => 'Grafit',
    ];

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

    /** Ustawienia z panelu: ['niedziela' => '#…', 'swieta' => '#…'] (brak lub błędna wartość = domyślny kolor). */
    public static function ustawienia($grav): array
    {
        $o = self::DOMYSLNE;
        try {
            $f = self::plik($grav);
            if (is_file($f)) {
                $y = \Grav\Common\Yaml::parse((string)file_get_contents($f));
                if (is_array($y)) foreach (['niedziela', 'swieta'] as $k) { $c = self::norm($y[$k] ?? ''); if ($c !== '') $o[$k] = $c; }
            }
        } catch (\Throwable $e) {}
        return $o;
    }

    /** Dane dla JS kalendarza: palety domyślne i lista dat świąt (rok poprzedni … +3 lata). */
    public static function dlaKalendarza($grav): array
    {
        $u = self::ustawienia($grav);
        $r = (int)date('Y');
        return ['nd' => self::paleta($u['niedziela']), 'sw' => self::paleta($u['swieta']), 'swieta' => self::swieta($r - 1, $r + 3)];
    }
}
