<?php
declare(strict_types=1);

namespace Grav\Theme\Schpulawska;

use Grav\Common\Grav;

/**
 * t497u: Globalny wygląd cytatu biblijnego (wszystkie <blockquote> w treści, Mokotów i Ursynów).
 * Dane: user/data/redakcja/cytat.json. Brak pliku / puste pola = dotychczasowy wygląd (zmienne CSS nie są wypisywane).
 */
class Cytat
{
    public const KROJE = ['serif' => "'Libre Baskerville', 'EB Garamond', Georgia, 'Times New Roman', serif", 'sans' => "'Lato', system-ui, sans-serif", 'display' => "'Montserrat', 'Lato', system-ui, sans-serif"];
    public const DOMYSLNE = ['kroj' => 'serif', 'kursywa' => true, 'rozmiar' => 100, 'kolor' => '', 'pasek' => '', 'pasek_gr' => 3, 'tlo' => '', 'wyrownanie' => 'left', 'ref_kolor' => '', 'ref_wersaliki' => true, 'ref_kursywa' => false];

    public static function plik(): string
    {
        return Grav::instance()['locator']->findResource('user://data', true) . '/redakcja/cytat.json';
    }

    public static function wczytaj(): array
    {
        $f = self::plik();
        $c = is_file($f) ? (json_decode((string)@file_get_contents($f), true) ?: []) : [];
        return self::norm(array_merge(self::DOMYSLNE, is_array($c) ? $c : []));
    }

    private static function hex($v): string { return preg_match('/^#[0-9a-fA-F]{6}$/', (string)$v) ? strtolower((string)$v) : ''; }

    public static function norm(array $c): array
    {
        return [
            'kroj' => isset(self::KROJE[$c['kroj'] ?? '']) ? (string)$c['kroj'] : 'serif',
            'kursywa' => !empty($c['kursywa']),
            'rozmiar' => max(80, min(160, (int)($c['rozmiar'] ?? 100) ?: 100)),
            'kolor' => self::hex($c['kolor'] ?? ''),
            'pasek' => self::hex($c['pasek'] ?? ''),
            'pasek_gr' => max(0, min(12, (int)($c['pasek_gr'] ?? 3))),
            'tlo' => self::hex($c['tlo'] ?? ''),
            'wyrownanie' => in_array($c['wyrownanie'] ?? '', ['left', 'center'], true) ? (string)$c['wyrownanie'] : 'left',
            'ref_kolor' => self::hex($c['ref_kolor'] ?? ''),
            'ref_wersaliki' => !empty($c['ref_wersaliki']),
            'ref_kursywa' => !empty($c['ref_kursywa']),
        ];
    }

    /** Z formularza panelu (pola cyt_*). Puste kolory = domyślne kolory palety. */
    public static function zPost(array $p): array
    {
        $on = fn($k) => !empty($p[$k]);
        return self::norm([
            'kroj' => $p['cyt_kroj'] ?? 'serif', 'kursywa' => $on('cyt_kursywa'), 'rozmiar' => $p['cyt_rozmiar'] ?? 100,
            'kolor' => $on('cyt_kolor_wl') ? ($p['cyt_kolor'] ?? '') : '', 'pasek' => $on('cyt_pasek_wl') ? ($p['cyt_pasek'] ?? '') : '',
            'pasek_gr' => $p['cyt_pasek_gr'] ?? 3, 'tlo' => $on('cyt_tlo_wl') ? ($p['cyt_tlo'] ?? '') : '',
            'wyrownanie' => $p['cyt_wyrownanie'] ?? 'left', 'ref_kolor' => $on('cyt_ref_kolor_wl') ? ($p['cyt_ref_kolor'] ?? '') : '',
            'ref_wersaliki' => $on('cyt_ref_wersaliki'), 'ref_kursywa' => $on('cyt_ref_kursywa'),
        ]);
    }

    public static function zapisz(array $c): bool
    {
        $f = self::plik();
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
        $tmp = $f . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode(self::norm($c), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) === false) return false;
        return @rename($tmp, $f);
    }

    /** Deklaracje zmiennych CSS (bez selektora); tylko to, co różni się od domyślnego wyglądu. */
    public static function zmienne(?array $c = null): string
    {
        $c = $c ?? self::wczytaj();
        $d = self::DOMYSLNE; $v = [];
        if ($c['kroj'] !== $d['kroj']) $v['--cyt-serif'] = self::KROJE[$c['kroj']];
        if (!$c['kursywa']) $v['--cyt-styl'] = 'normal';
        if ($c['rozmiar'] !== 100) $v['--cyt-rozm'] = ($c['rozmiar'] / 100) . 'rem';
        if ($c['kolor']) $v['--cyt-kolor'] = $c['kolor'];
        if ($c['pasek']) $v['--cyt-pasek'] = $c['pasek'];
        if ($c['pasek_gr'] !== 3) $v['--cyt-pasek-gr'] = $c['pasek_gr'] . 'px';
        if ($c['tlo']) { $v['--cyt-tlo'] = $c['tlo']; $v['--cyt-pad'] = '.9rem 1.2rem .9rem 1.6rem'; }
        if ($c['wyrownanie'] !== 'left') $v['--cyt-wyr'] = $c['wyrownanie'];
        if ($c['ref_kolor']) $v['--cyt-gold'] = $c['ref_kolor'];
        if (!$c['ref_wersaliki']) $v['--cyt-ref-tt'] = 'none';
        if ($c['ref_kursywa']) $v['--cyt-ref-styl'] = 'italic';
        $o = '';
        foreach ($v as $k => $x) $o .= $k . ':' . $x . ';';
        return $o;
    }

    public static function css(): string
    {
        $z = self::zmienne();
        return $z === '' ? '' : ':root{' . $z . '}';
    }
}
