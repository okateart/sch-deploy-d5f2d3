<?php
namespace Grav\Theme\Schpulawska;

/**
 * Transkrypcje nauczań (automatyczne napisy YouTube, uporządkowane) i ich tłumaczenia.
 * Pliki: user/data/transkrypcje/<idFilmu>.<język>.json  {v, jezyk, zrodlo, automatyczna, dlugosc, wideo_dlugosc, akapity: [[[sekunda, zdanie], …], …]}
 * Strona pobiera je przez /api-feed/transkrypcja?v=…&l=… (katalog user/ nie jest dostępny bezpośrednio z sieci).
 */
class Transkrypcje
{
    public const JEZYKI = ['pl' => 'Polski', 'en' => 'English', 'ru' => 'Русский', 'uk' => 'Українська', 'be' => 'Беларуская'];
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
        $s = str_replace('ё', 'е', $s); // rosyjskie ё i е traktowane tak samo
        $s = strtr($s, ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z']);
        $s = preg_replace('~[^\p{L}\p{N}]+~u', ' ', $s);
        return ' ' . trim($s) . ' ';
    }

    /**
     * Pliki transkrypcji do przeszukania (polskie zdania najpierw, potem tłumaczenia EN/RU/UK/BE), pogrupowane wg filmu.
     * Bez wspólnego indeksu w cache: wczytanie jednego dużego indeksu (~80 tys. zdań) przekraczało limit pamięci PHP 128 MB.
     */
    private static function plikiDoSzukania(): array
    {
        $wg = [];
        foreach (glob(self::dir() . '/*.json') ?: [] as $f) {
            if (preg_match('~/([A-Za-z0-9_-]{11})\.([a-z]{2})\.json$~', $f, $m) && isset(self::JEZYKI[$m[2]])) $wg[$m[1]][$m[2]] = $f;
        }
        $kol = array_keys(self::JEZYKI);
        foreach ($wg as $vid => $ls) {
            uksort($wg[$vid], fn($a, $b) => array_search($a, $kol, true) <=> array_search($b, $kol, true));
        }
        return $wg;
    }

    /** Wyszukiwanie w transkrypcjach widocznych nauczań lokalizacji. Wszystkie słowa zapytania muszą wystąpić w zdaniu. */
    public static function szukaj(string $key, string $q, int $max = 30): array
    {
        $slowa = array_values(array_filter(explode(' ', trim(self::norm($q))), fn($x) => mb_strlen($x) >= 2));
        if (!$slowa || mb_strlen(implode('', $slowa)) < 3) return [];
        $wg = [];
        foreach (Tresci::odtwarzacz($key) as $it) if (($it['video'] ?? '') !== '') $wg[$it['video']][] = $it;
        $pliki = self::plikiDoSzukania();
        $hits = []; $n = 0;
        foreach ($wg as $vid => $items) {
            if (!isset($pliki[$vid])) continue;
            $widziane = [];
            foreach ($pliki[$vid] as $lang => $f) {
                $d = json_decode((string)@file_get_contents($f), true);
                unset($f);
                if (!is_array($d)) continue;
                foreach ((array)($d['akapity'] ?? []) as $a) foreach ((array)$a as $z) {
                    $tekst = (string)($z[1] ?? '');
                    $nz = self::norm($tekst);
                    $ok = true;
                    foreach ($slowa as $s) if (strpos($nz, $s) === false) { $ok = false; break; }
                    if (!$ok) continue;
                    $t = (float)($z[0] ?? 0);
                    $klucz = $lang === 'pl' ? null : (string)$t; // to samo zdanie w kilku tłumaczeniach tylko raz
                    if ($klucz !== null && isset($widziane[$klucz])) continue;
                    if ($klucz !== null) $widziane[$klucz] = true;
                    if (!isset($hits[$vid])) { if ($n >= $max) break 4; $hits[$vid] = []; $n++; }
                    if (count($hits[$vid]) < 3) $hits[$vid][] = ['t' => $t, 'tekst' => mb_strlen($tekst) > 240 ? mb_substr($tekst, 0, 237) . '…' : $tekst];
                }
                unset($d);
            }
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
