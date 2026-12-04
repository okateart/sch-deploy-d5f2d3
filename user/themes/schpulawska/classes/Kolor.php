<?php
namespace Grav\Theme\Schpulawska;

/**
 * Kolor dominujący okładki serii i kolory tła slajdu dobrane tak, żeby biały tekst miał dobry kontrast.
 * Kolor dominujący jest liczony raz (narzędziem lub awaryjnie przy renderowaniu) i zapisywany w danych serii
 * (`okladka_kolor` w nagłówku seria-kazan.md); strona tylko go odczytuje.
 */
class Kolor
{
    public static function jestHex($v): bool { return is_string($v) && preg_match('/^#[0-9a-f]{6}$/i', $v) === 1; }

    public static function hexRgb(string $hex): array
    {
        $hex = ltrim($hex, '#');
        return [hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2))];
    }

    public static function rgbHex(int $r, int $g, int $b): string
    {
        return sprintf('#%02x%02x%02x', max(0, min(255, $r)), max(0, min(255, $g)), max(0, min(255, $b)));
    }

    public static function rgbHsl(int $r, int $g, int $b): array
    {
        $r /= 255; $g /= 255; $b /= 255;
        $mx = max($r, $g, $b); $mn = min($r, $g, $b); $l = ($mx + $mn) / 2;
        if ($mx === $mn) return [0.0, 0.0, $l];
        $d = $mx - $mn;
        $s = $l > 0.5 ? $d / (2 - $mx - $mn) : $d / ($mx + $mn);
        if ($mx === $r) $h = ($g - $b) / $d + ($g < $b ? 6 : 0);
        elseif ($mx === $g) $h = ($b - $r) / $d + 2;
        else $h = ($r - $g) / $d + 4;
        return [$h / 6, $s, $l];
    }

    private static function h2c(float $p, float $q, float $t): float
    {
        if ($t < 0) $t += 1; if ($t > 1) $t -= 1;
        if ($t < 1 / 6) return $p + ($q - $p) * 6 * $t;
        if ($t < 1 / 2) return $q;
        if ($t < 2 / 3) return $p + ($q - $p) * (2 / 3 - $t) * 6;
        return $p;
    }

    public static function hslHex(float $h, float $s, float $l): string
    {
        if ($s <= 0) { $v = (int)round($l * 255); return self::rgbHex($v, $v, $v); }
        $q = $l < 0.5 ? $l * (1 + $s) : $l + $s - $l * $s; $p = 2 * $l - $q;
        return self::rgbHex((int)round(self::h2c($p, $q, $h + 1 / 3) * 255), (int)round(self::h2c($p, $q, $h) * 255), (int)round(self::h2c($p, $q, $h - 1 / 3) * 255));
    }

    public static function luminancja(string $hex): float
    {
        [$r, $g, $b] = self::hexRgb($hex);
        $f = function ($c) { $c /= 255; return $c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4); };
        return 0.2126 * $f($r) + 0.7152 * $f($g) + 0.0722 * $f($b);
    }

    /** Współczynnik kontrastu WCAG (1–21). */
    public static function kontrast(string $a, string $b): float
    {
        $la = self::luminancja($a); $lb = self::luminancja($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /**
     * Kolor dominujący pliku graficznego (#rrggbb) albo null. Pomija prawie białe, prawie czarne i szare tło,
     * wybiera najliczniejszy „kubełek” barwy (ważony nasyceniem) i zwraca średnią jego pikseli.
     */
    public static function dominanta(string $plik): ?string
    {
        if (!function_exists('imagecreatefromstring') || !is_file($plik)) return null;
        $gi = @getimagesize($plik);
        $im = $gi ? @imagecreatefromstring((string)file_get_contents($plik)) : false;
        if (!$im) return null;
        $n = 64;
        $sm = imagecreatetruecolor($n, $n);
        imagealphablending($sm, true);
        imagefill($sm, 0, 0, imagecolorallocate($sm, 255, 255, 255));
        imagecopyresampled($sm, $im, 0, 0, 0, 0, $n, $n, $gi[0], $gi[1]);
        $b = []; $sumAll = [0, 0, 0]; $cnt = 0;
        for ($y = 0; $y < $n; $y++) for ($x = 0; $x < $n; $x++) {
            $c = imagecolorat($sm, $x, $y);
            $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $bl = $c & 255;
            $sumAll[0] += $r; $sumAll[1] += $g; $sumAll[2] += $bl; $cnt++;
            [$h, $s, $l] = self::rgbHsl($r, $g, $bl);
            if ($l > 0.93 || $l < 0.07 || $s < 0.18) continue;
            $k = (int)floor($h * 24) . ':' . ($s > 0.55 ? 1 : 0) . ':' . ($l > 0.5 ? 1 : 0);
            if (!isset($b[$k])) $b[$k] = ['w' => 0.0, 'r' => 0, 'g' => 0, 'b' => 0, 'n' => 0];
            $b[$k]['w'] += 0.4 + $s; $b[$k]['r'] += $r; $b[$k]['g'] += $g; $b[$k]['b'] += $bl; $b[$k]['n']++;
        }
        if ($b) {
            uasort($b, fn($a, $c) => $c['w'] <=> $a['w']);
            $t = reset($b);
            if ($t['n'] >= $cnt * 0.02) return self::rgbHex((int)round($t['r'] / $t['n']), (int)round($t['g'] / $t['n']), (int)round($t['b'] / $t['n']));
        }
        return $cnt ? self::rgbHex((int)round($sumAll[0] / $cnt), (int)round($sumAll[1] / $cnt), (int)round($sumAll[2] / $cnt)) : null;
    }

    /**
     * Kolory slajdu z koloru dominującego: tło (biały tekst ma kontrast ≥ 7:1 na całym gradiencie),
     * ciemniejszy skraj, akcent do nadtytułu (kontrast ≥ 4,5:1 na tle) i składowe RGB poświaty.
     */
    public static function tlo(string $dom): array
    {
        [$r, $g, $b] = self::hexRgb($dom);
        [$h, $s, $l] = self::rgbHsl($r, $g, $b);
        $s = max(0.28, min(0.8, $s));
        $L = min($l, 0.34);
        $bg = self::hslHex($h, $s, $L);
        for ($i = 0; $i < 30 && self::kontrast('#ffffff', $bg) < 7.0; $i++) { $L -= 0.015; $bg = self::hslHex($h, $s, max(0.05, $L)); }
        $bg2 = self::hslHex($h, min(0.9, $s + 0.05), max(0.04, $L * 0.5));
        $bg3 = self::hslHex(fmod($h + 0.02, 1.0), $s, max(0.06, $L * 0.78));
        $La = 0.8;
        $acc = self::hslHex($h, min(0.85, max(0.45, $s)), $La);
        for ($i = 0; $i < 12 && self::kontrast($acc, $bg) < 4.5; $i++) { $La = min(0.97, $La + 0.03); $acc = self::hslHex($h, 0.7, $La); }
        // poświata (jaśniejsza plama w rogu): na tyle jasna, by była widoczna, ale biały tekst dalej ma na niej kontrast ≥ 4,6:1
        $Lg = min(0.55, $L + 0.14); $glow = self::hslHex($h, min(0.85, $s + 0.05), $Lg);
        for ($i = 0; $i < 20 && self::kontrast('#ffffff', $glow) < 4.6; $i++) { $Lg -= 0.02; $glow = self::hslHex($h, min(0.85, $s + 0.05), max(0.05, $Lg)); }
        return ['dom' => strtolower($dom), 'bg' => $bg, 'bg2' => $bg2, 'bg3' => $bg3, 'acc' => $acc, 'glow' => $glow, 'rgb' => "$r $g $b",
                'kontrast' => round(self::kontrast('#ffffff', $bg), 1)];
    }
}
