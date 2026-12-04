<?php
namespace Grav\Theme\Schpulawska;

/**
 * Transkrypcje nauczań (automatyczne napisy YouTube, uporządkowane) i ich tłumaczenia.
 * Pliki: user/data/transkrypcje/<idFilmu>.<język>.json  {v, jezyk, zrodlo, automatyczna, dlugosc, wideo_dlugosc, akapity: [[[sekunda, zdanie], …], …]}
 * Strona pobiera je przez /api-feed/transkrypcja?v=…&l=… (katalog user/ nie jest dostępny bezpośrednio z sieci).
 */
class Transkrypcje
{
    public const JEZYKI = ['pl' => 'Polski', 'en' => 'English', 'uk' => 'Українська', 'be' => 'Беларуская'];
    private static ?array $lista = null;

    public static function dir(): string
    {
        return Tresci::grav()['locator']->findResource('user://', true) . '/data/transkrypcje';
    }

    /** Języki dostępne dla filmu (pl zawsze pierwszy). */
    public static function jezyki(string $vid): array
    {
        if ($vid === '') return [];
        if (self::$lista === null) {
            self::$lista = [];
            foreach (glob(self::dir() . '/*.json') ?: [] as $f) {
                if (preg_match('~/([A-Za-z0-9_-]{11})\.([a-z]{2})\.json$~', $f, $m)) self::$lista[$m[1]][] = $m[2];
            }
        }
        $l = self::$lista[$vid] ?? [];
        if (!in_array('pl', $l, true)) return [];
        return array_values(array_filter(array_keys(self::JEZYKI), fn($k) => in_array($k, $l, true)));
    }

    public static function plik(string $vid, string $lang): ?string
    {
        if (!preg_match('~^[A-Za-z0-9_-]{11}$~', $vid) || !isset(self::JEZYKI[$lang])) return null;
        $f = self::dir() . "/$vid.$lang.json";
        return is_file($f) ? $f : null;
    }

    public static function norm(string $s): string
    {
        $s = mb_strtolower($s);
        $s = strtr($s, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);
        $s = preg_replace('~[^\p{L}\p{N}]+~u', ' ', $s);
        return ' ' . trim($s) . ' ';
    }

    /** Indeks do wyszukiwania (zdania po polsku): przebudowywany, gdy przybędzie lub zmieni się plik transkrypcji. */
    private static function indeks(): array
    {
        $files = glob(self::dir() . '/*.pl.json') ?: [];
        $sig = count($files) . ':' . ($files ? max(array_map('filemtime', $files)) : 0);
        $cdir = Tresci::grav()['locator']->findResource('cache://', true) . '/transkrypcje';
        $cf = $cdir . '/szukaj.php';
        if (is_file($cf)) { $x = @include $cf; if (is_array($x) && ($x['sig'] ?? '') === $sig) return $x['w']; }
        $w = [];
        foreach ($files as $f) {
            $d = json_decode((string)file_get_contents($f), true);
            if (!is_array($d)) continue;
            foreach ((array)($d['akapity'] ?? []) as $a) foreach ((array)$a as $z) $w[] = [$d['v'], (float)$z[0], (string)$z[1], self::norm((string)$z[1])];
        }
        if (!is_dir($cdir)) @mkdir($cdir, 0775, true);
        @file_put_contents($cf, '<?php return ' . var_export(['sig' => $sig, 'w' => $w], true) . ';');
        return $w;
    }

    /** Wyszukiwanie w transkrypcjach widocznych nauczań lokalizacji. Wszystkie słowa zapytania muszą wystąpić w zdaniu. */
    public static function szukaj(string $key, string $q, int $max = 30): array
    {
        $slowa = array_values(array_filter(explode(' ', trim(self::norm($q))), fn($x) => mb_strlen($x) >= 2));
        if (!$slowa || mb_strlen(implode('', $slowa)) < 3) return [];
        $wg = [];
        foreach (Tresci::odtwarzacz($key) as $it) if (($it['video'] ?? '') !== '') $wg[$it['video']][] = $it;
        $hits = []; $n = 0;
        foreach (self::indeks() as $z) {
            if (!isset($wg[$z[0]])) continue;
            $ok = true;
            foreach ($slowa as $s) if (strpos($z[3], $s) === false) { $ok = false; break; }
            if (!$ok) continue;
            if (!isset($hits[$z[0]])) { if ($n >= $max) continue; $hits[$z[0]] = []; $n++; }
            if (count($hits[$z[0]]) < 3) $hits[$z[0]][] = ['t' => $z[1], 'tekst' => mb_strlen($z[2]) > 240 ? mb_substr($z[2], 0, 237) . '…' : $z[2]];
        }
        $out = [];
        foreach ($hits as $vid => $h) {
            $it = $wg[$vid][0];
            $out[] = ['id' => $it['id'], 'title' => $it['title'], 'series' => $it['series'], 'preacher' => $it['preacher'], 'dateText' => $it['dateText'], 'date' => $it['date'], 'trafienia' => $h];
        }
        usort($out, fn($a, $b) => strcmp((string)$b['date'], (string)$a['date']));
        return $out;
    }
}
