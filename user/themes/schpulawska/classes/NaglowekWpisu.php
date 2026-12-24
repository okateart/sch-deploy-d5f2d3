<?php
namespace Grav\Theme\Schpulawska;

/**
 * t537u: „Nagłówek wpisu” – góra pojedynczej aktualności (okruszki, „Aktualności · data”, tytuł, etykieta lokalizacji)
 * na własnej grafice albo filmie w tle. Ustawienia w nagłówku wpisu (aktualnosc.md):
 *   naglowek_tlo:            brak | grafika | film   (brak pola = brak, czyli wygląd jak dotąd)
 *   naglowek_plik:           grafika tła (albo kadr zastępczy filmu) w katalogu wpisu
 *   naglowek_film:           plik mp4/webm w katalogu wpisu albo adres filmu YouTube
 *   naglowek_wysokosc:       200–700 px (brak = 380)
 *   naglowek_przyciemnienie: -80..80 (dodatnie = przyciemnienie, ujemne = rozjaśnienie; brak = 35)
 *   naglowek_kolor:          auto | jasny | ciemny | wlasny (brak = auto)
 *   naglowek_kolor_hex:      #rrggbb dla „wlasny”
 *   naglowek_pozycja:        dol | srodek (brak = dol)
 * t538u: obraz_na_gorze: false = zdjęcie wpisu („obraz”) tylko na kartach, nie na górze wpisu (brak pola = pokazuj, jak dotąd).
 */
class NaglowekWpisu
{
    public const TLA = ['brak', 'grafika', 'film'];
    public const KOLORY = ['auto', 'jasny', 'ciemny', 'wlasny'];
    public const POZYCJE = ['dol', 'srodek'];
    public const WYS_MIN = 200, WYS_MAX = 700, WYS_DOM = 380;
    public const PRZY_DOM = 35;

    public static function tlo($v): string { $v = strtolower(trim((string)$v)); return in_array($v, self::TLA, true) ? $v : 'brak'; }
    public static function kolor($v): string { $v = strtolower(trim((string)$v)); return in_array($v, self::KOLORY, true) ? $v : 'auto'; }
    public static function pozycja($v): string { $v = strtolower(trim((string)$v)); return in_array($v, self::POZYCJE, true) ? $v : 'dol'; }

    public static function wysokosc($v): int
    {
        if ($v === null || $v === '' || !is_numeric($v)) return self::WYS_DOM;
        return max(self::WYS_MIN, min(self::WYS_MAX, (int)round((float)$v)));
    }

    public static function przyciemnienie($v): int
    {
        if ($v === null || $v === '' || !is_numeric($v)) return self::PRZY_DOM;
        return max(-80, min(80, (int)round((float)$v)));
    }

    /** t538u: czy zdjęcie wpisu pokazuje się też na górze wpisu (brak pola = tak). */
    public static function obrazNaGorze(array $h): bool
    {
        return !array_key_exists('obraz_na_gorze', $h) || !in_array($h['obraz_na_gorze'], [false, 0, '0', 'false', 'nie', ''], true);
    }

    /** Identyfikator filmu YouTube z adresu (watch, youtu.be, shorts, embed, live) albo ''. */
    public static function youtubeId(string $u): string
    {
        $u = trim($u);
        if ($u === '') return '';
        if (preg_match('~^(?:https?://)?(?:www\.|m\.)?(?:youtube\.com/(?:watch\?(?:[^#]*&)?v=|shorts/|embed/|live/)|youtube-nocookie\.com/embed/|youtu\.be/)([A-Za-z0-9_-]{11})~i', $u, $m)) return $m[1];
        return '';
    }

    public static function jestPlikiemFilmu(string $n): bool { return (bool)preg_match('/\.(mp4|webm)$/i', $n); }

    private static function nazwa($v): string
    {
        if (is_array($v)) { $v = reset($v); $v = is_array($v) ? (string)($v['name'] ?? '') : (string)$v; }
        $v = basename(trim((string)$v));
        return ($v === '.' || $v === '..') ? '' : $v;
    }

    private static function plikUrl(string $dir, string $name, string $dirUrl): string
    {
        if ($dir === '' || $name === '' || !is_file($dir . '/' . $name)) return '';
        return rtrim($dirUrl, '/') . '/' . rawurlencode($name) . '?v=' . (int)filemtime($dir . '/' . $name);
    }

    /**
     * Dane nagłówka do szablonu albo null, gdy nagłówek ma zostać jak dotąd.
     * $dir – katalog wpisu na dysku, $dirUrl – jego adres (user/pages/…).
     * $ov – podgląd panelu: nadpisania ['plik_url' => …, 'plik_path' => …, 'film' => …, 'film_url' => …, 'bez_pliku' => bool].
     */
    public static function dane(array $h, string $dir, string $dirUrl, array $ov = []): ?array
    {
        $tlo = self::tlo($h['naglowek_tlo'] ?? '');
        if ($tlo === 'brak') return null;
        $plik = self::nazwa($h['naglowek_plik'] ?? '');
        $imgUrl = empty($ov['bez_pliku']) ? self::plikUrl($dir, $plik, $dirUrl) : '';
        $imgPath = $imgUrl !== '' ? $dir . '/' . $plik : '';
        if (!empty($ov['plik_url'])) { $imgUrl = (string)$ov['plik_url']; $imgPath = (string)($ov['plik_path'] ?? ''); }

        $film = array_key_exists('film', $ov) ? trim((string)$ov['film']) : trim((string)($h['naglowek_film'] ?? ''));
        $yt = ''; $vidUrl = ''; $vidTyp = '';
        if ($tlo === 'film') {
            $yt = self::youtubeId($film);
            if ($yt === '' && self::jestPlikiemFilmu($film)) {
                $fn = self::nazwa($film);
                $vidUrl = !empty($ov['film_url']) ? (string)$ov['film_url'] : self::plikUrl($dir, $fn, $dirUrl);
                $vidTyp = str_ends_with(strtolower($fn), '.webm') ? 'video/webm' : 'video/mp4';
            }
        }
        if ($tlo === 'grafika' && $imgUrl === '') return null;      // wybrano grafikę, ale jej nie ma – jak dotąd
        if ($tlo === 'film' && $vidUrl === '' && $yt === '' && $imgUrl === '') return null;

        $wys = self::wysokosc($h['naglowek_wysokosc'] ?? null);
        $kol = self::kolor($h['naglowek_kolor'] ?? '');
        $pr = $h['naglowek_przyciemnienie'] ?? null;
        if ($pr === null || $pr === '' || !is_numeric($pr)) {
            // domyślnie: przy jasnych napisach tło ciemnieje, przy ciemnych jaśnieje (przy „auto” decyduje jasność grafiki)
            $jasneTlo = Wyroznienie::lum($bazowy0 = ($imgPath !== '' && is_file($imgPath) ? Wyroznienie::sredniKolor($imgPath, '#2b2b2b') : [43, 43, 43])) > 0.4;
            $ciemneNapisy = $kol === 'ciemny' || ($kol === 'auto' && $jasneTlo) || ($kol === 'wlasny' && Wyroznienie::hex($h['naglowek_kolor_hex'] ?? '') !== '' && Wyroznienie::lum(Wyroznienie::rgb(Wyroznienie::hex($h['naglowek_kolor_hex']))) <= 0.4);
            $przy = $ciemneNapisy ? -25 : self::PRZY_DOM;
        } else {
            $przy = self::przyciemnienie($pr);
        }
        $hex = Wyroznienie::hex($h['naglowek_kolor_hex'] ?? '');
        $poz = self::pozycja($h['naglowek_pozycja'] ?? '');

        // kolor tła pod tekstem: średni kolor grafiki (albo kadru zastępczego), bez grafiki – ciemny grafit
        $bazowy = $imgPath !== '' && is_file($imgPath) ? Wyroznienie::sredniKolor($imgPath, '#2b2b2b') : [43, 43, 43];
        $a = abs($przy) / 100;
        $nakladka = $przy >= 0 ? [8, 10, 18] : [255, 255, 255];
        $eff = [];
        for ($i = 0; $i < 3; $i++) $eff[$i] = (int)round($bazowy[$i] * (1 - $a) + $nakladka[$i] * $a);
        $jasny = Wyroznienie::kontrast($eff, [255, 255, 255]) >= Wyroznienie::kontrast($eff, [34, 31, 28]);
        if ($kol === 'jasny') $jasny = true;
        elseif ($kol === 'ciemny') $jasny = false;
        elseif ($kol === 'wlasny' && $hex !== '') $jasny = Wyroznienie::lum(Wyroznienie::rgb($hex)) > 0.4;

        if ($kol === 'wlasny' && $hex !== '') {
            $fg = $hex; $rgb = Wyroznienie::rgb($hex);
            $chipBg = sprintf('rgba(%d,%d,%d,.18)', $rgb[0], $rgb[1], $rgb[2]);
            $chipLine = sprintf('rgba(%d,%d,%d,.55)', $rgb[0], $rgb[1], $rgb[2]);
        } elseif ($jasny) {
            $fg = '#ffffff'; $chipBg = 'rgba(255,255,255,.16)'; $chipLine = 'rgba(255,255,255,.55)';
        } else {
            $fg = '#221f1c'; $chipBg = 'rgba(255,255,255,.55)'; $chipLine = 'rgba(34,31,28,.35)';
        }
        $ov = sprintf('rgba(%d,%d,%d,%.2f)', $nakladka[0], $nakladka[1], $nakladka[2], $a);
        $style = '--nh-h:' . $wys . 'px;--nh-fg:' . $fg . ';--nh-ov:' . $ov . ';--nh-chip-bg:' . $chipBg . ';--nh-chip-line:' . $chipLine
            . ';--nh-base:' . sprintf('#%02x%02x%02x', $bazowy[0], $bazowy[1], $bazowy[2]);
        return [
            'tlo' => $tlo, 'img' => $imgUrl, 'film' => $vidUrl, 'film_typ' => $vidTyp, 'yt' => $yt,
            'yt_poster' => $yt !== '' ? 'https://i.ytimg.com/vi/' . $yt . '/hqdefault.jpg' : '',
            'wys' => $wys, 'przy' => $przy, 'kolor' => $kol, 'jasny' => $jasny, 'poz' => $poz, 'style' => $style,
        ];
    }
}
