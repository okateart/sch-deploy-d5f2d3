<?php
namespace Grav\Theme\Schpulawska;

/**
 * Wyróżniona aktualność na stronie głównej jako pas na całą szerokość.
 * Ustawienia w nagłówku wpisu:
 *   wyroznienie_tlo:      rozmyte | kolor | grafika   (brak = kolor)
 *   wyroznienie_kolor:    #rrggbb (brak = kolor dominujący grafiki wpisu)
 *   wyroznienie_tlo_plik: tlo-*.jpg w katalogu wpisu (tryb „grafika”)
 *   wyroznienie_rozmycie: 0–40 px (brak = 24 dla „rozmyte”, 0 dla „grafika”)
 */
class Wyroznienie
{
    public const TRYBY = ['rozmyte', 'kolor', 'grafika', 'brak'];
    public const MAX_BLUR = 40;

    public static function tryb($v): string
    {
        $v = strtolower(trim((string)$v));
        return in_array($v, self::TRYBY, true) ? $v : 'kolor';
    }

    public static function hex($v): string
    {
        $v = strtolower(trim((string)$v));
        if (preg_match('/^#?([0-9a-f]{6})$/', $v, $m)) return '#' . $m[1];
        if (preg_match('/^#?([0-9a-f]{3})$/', $v, $m)) return '#' . $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2];
        return '';
    }

    public static function rozmycie($v, string $tryb): int
    {
        $def = $tryb === 'rozmyte' ? 24 : 0;
        if ($v === null || $v === '' || !is_numeric($v)) return $def;
        return max(0, min(self::MAX_BLUR, (int)round((float)$v)));
    }

    private static function cacheDir(): string
    {
        $d = rtrim((string)\Grav\Common\Grav::instance()['locator']->findResource('cache://', true), '/') . '/wyroznienie';
        if (!is_dir($d)) @mkdir($d, 0755, true);
        return $d;
    }

    private static function load(string $src)
    {
        if (!function_exists('imagecreatefromstring') || !is_file($src)) return null;
        $im = @imagecreatefromstring((string)file_get_contents($src));
        if (!$im) return null;
        if (function_exists('imagepalettetotruecolor')) @imagepalettetotruecolor($im);
        return $im;
    }

    /** Kolor dominujący obrazka (#rrggbb), liczony raz i zapisany w cache. */
    public static function dominujacy(string $src, string $fallback = '#eaeaea'): string
    {
        if (!is_file($src)) return $fallback;
        $cf = self::cacheDir() . '/' . sha1('dom|' . $src . '|' . filemtime($src) . '|' . filesize($src)) . '.txt';
        if (is_file($cf)) { $c = self::hex(trim((string)file_get_contents($cf))); if ($c !== '') return $c; }
        $im = self::load($src);
        if (!$im) return $fallback;
        $w = imagesx($im); $h = imagesy($im);
        $s = imagecreatetruecolor(48, 48);
        imagecopyresampled($s, $im, 0, 0, 0, 0, 48, 48, $w, $h);
        $buckets = [];
        for ($y = 0; $y < 48; $y++) for ($x = 0; $x < 48; $x++) {
            $c = imagecolorat($s, $x, $y);
            $r = ($c >> 16) & 255; $g = ($c >> 8) & 255; $b = $c & 255;
            $k = (($r >> 4) << 8) | (($g >> 4) << 4) | ($b >> 4);
            if (!isset($buckets[$k])) $buckets[$k] = [0, 0, 0, 0];
            $buckets[$k][0]++; $buckets[$k][1] += $r; $buckets[$k][2] += $g; $buckets[$k][3] += $b;
        }
        uasort($buckets, fn($a, $b) => $b[0] <=> $a[0]);
        $top = reset($buckets);
        $hex = sprintf('#%02x%02x%02x', (int)round($top[1] / $top[0]), (int)round($top[2] / $top[0]), (int)round($top[3] / $top[0]));
        @file_put_contents($cf, $hex);
        return $hex;
    }

    /**
     * Średni kolor tła za tekstem: obrazek przeskalowany do 32×18, środkowa część (tam, gdzie po prawej/lewej stronie stoi tekst).
     * Zwraca [r, g, b].
     */
    public static function sredniKolor(string $src, string $fallbackHex = '#eaeaea'): array
    {
        $fb = self::rgb($fallbackHex);
        if (!is_file($src)) return $fb;
        $cf = self::cacheDir() . '/' . sha1('avg|' . $src . '|' . filemtime($src) . '|' . filesize($src)) . '.txt';
        if (is_file($cf)) { $p = array_map('intval', explode(',', trim((string)file_get_contents($cf)))); if (count($p) === 3) return $p; }
        $im = self::load($src);
        if (!$im) return $fb;
        $s = imagecreatetruecolor(32, 18);
        imagecopyresampled($s, $im, 0, 0, 0, 0, 32, 18, imagesx($im), imagesy($im));
        $r = $g = $b = $n = 0;
        for ($y = 2; $y < 16; $y++) for ($x = 4; $x < 28; $x++) {
            $c = imagecolorat($s, $x, $y);
            $r += ($c >> 16) & 255; $g += ($c >> 8) & 255; $b += $c & 255; $n++;
        }
        $out = [(int)round($r / $n), (int)round($g / $n), (int)round($b / $n)];
        @file_put_contents($cf, implode(',', $out));
        return $out;
    }

    public static function rgb(string $hex): array
    {
        $hex = self::hex($hex) ?: '#eaeaea';
        return [hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2))];
    }

    public static function lum(array $rgb): float
    {
        $f = function ($c) { $c /= 255; return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4; };
        return 0.2126 * $f($rgb[0]) + 0.7152 * $f($rgb[1]) + 0.0722 * $f($rgb[2]);
    }

    public static function kontrast(array $a, array $b): float
    {
        $la = self::lum($a); $lb = self::lum($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** Niebieski akcent czytelny na tle $bg (WCAG AA ≥ 4.5:1): jasny #7CC0F2 na ciemnym, granat #084A85 na jasnym; w razie potrzeby przyciemniany / rozjaśniany. */
    public static function akcent(array $bg, bool $jasnyTekst): string
    {
        $c = $jasnyTekst ? [124, 192, 242] : [8, 74, 133];
        $cel = $jasnyTekst ? [255, 255, 255] : [0, 0, 0];
        for ($i = 0; $i < 20 && self::kontrast($bg, $c) < 4.5; $i++) $c = self::mix($c, $cel, 0.15);
        return sprintf('#%02x%02x%02x', $c[0], $c[1], $c[2]);
    }

    private static function mix(array $c, array $o, float $a): array
    {
        return [(int)round($c[0] * (1 - $a) + $o[0] * $a), (int)round($c[1] * (1 - $a) + $o[1] * $a), (int)round($c[2] * (1 - $a) + $o[2] * $a)];
    }

    /**
     * Kolory tekstu i przycisku oraz nakładka dla tła o średnim kolorze $bg.
     * Cel: kontrast co najmniej 4.5:1 (WCAG AA). Zwraca tablicę zmiennych CSS.
     */
    public static function kolory(array $bg, bool $obraz): array
    {
        $dark = [34, 31, 28]; $light = [255, 255, 255];
        $cd = self::kontrast($bg, $dark); $cl = self::kontrast($bg, $light);
        $jasnyTekst = $cl > $cd;
        $overlay = 0.0; $ov = $jasnyTekst ? [8, 12, 28] : [255, 255, 255];
        $eff = $bg;
        $cel = 4.6;
        if ($obraz) {
            // na zdjęciu jasność się zmienia – zawsze delikatna nakładka
            $overlay = 0.18;
            $eff = self::mix($bg, $ov, $overlay);
        }
        while (max(self::kontrast($eff, $dark), self::kontrast($eff, $light)) < $cel && $overlay < 0.75) {
            $overlay += 0.05;
            $eff = self::mix($bg, $ov, $overlay);
        }
        $jasnyTekst = self::kontrast($eff, $light) > self::kontrast($eff, $dark);
        if ($jasnyTekst) {
            $fg = '#ffffff'; $fg2 = 'rgba(255,255,255,.88)';
            $btnBg = '#ffffff'; $btnFg = '#1f2a24';
            $chipBg = 'rgba(255,255,255,.16)'; $chipFg = '#ffffff'; $chipLine = 'rgba(255,255,255,.55)';
        } else {
            $fg = '#221f1c'; $fg2 = 'rgba(34,31,28,.86)';
            $btnBg = '#2b2622'; $btnFg = '#ffffff';
            $chipBg = 'rgba(255,255,255,.55)'; $chipFg = '#221f1c'; $chipLine = 'rgba(34,31,28,.35)';
        }
        // t509u: kolor akcentów (eyebrow, linki „Czytaj więcej”, skróty miesięcy) – niebieski z kontrastem ≥ 4.5:1 do tła pasa
        $acc = self::akcent($eff, $jasnyTekst);
        $ovCss = sprintf('rgba(%d,%d,%d,%.2f)', $ov[0], $ov[1], $ov[2], $overlay);
        return ['fg' => $fg, 'fg2' => $fg2, 'btn_bg' => $btnBg, 'btn_fg' => $btnFg, 'chip_bg' => $chipBg, 'chip_fg' => $chipFg, 'chip_line' => $chipLine,
            'acc' => $acc, 'overlay' => $ovCss, 'kontrast' => round(max(self::kontrast($eff, $dark), self::kontrast($eff, $light)), 2), 'jasny_tekst' => $jasnyTekst];
    }
}
