<?php
namespace Grav\Theme\Schpulawska;

require_once __DIR__ . '/Ics.php';
require_once __DIR__ . '/Kolor.php';
require_once __DIR__ . '/KolorKal.php';
require_once __DIR__ . '/Transkrypcje.php';

use Grav\Common\Grav;
use Grav\Common\Page\Interfaces\PageInterface;

/**
 * Wspólna baza treści dla stron lokalizacji (Mokotów, Ursynów).
 *
 * Treści leżą w user/pages/90.wspolne/ (strony niewidoczne w menu i bez własnego adresu):
 *   kazania/<seria>/seria-kazan.md      – seria kazań (+ link do playlisty YouTube)
 *   aktualnosci/<wpis>/aktualnosc.md    – aktualność (przełącznik „Wyróżnij”)
 *   wydarzenia/<wpis>/wydarzenie.md     – wydarzenie kalendarza (może się powtarzać)
 * Każdy wpis ma pole „gdzie” (Gdzie pokazać): razem | mokotow | ursynow.
 * Strona lokalizacji pokazuje wpisy „razem” i swoje; opcjonalnie także wydarzenia innej lokalizacji
 * (ustawienie lokalizacji: pokazuj_wydarzenia_z).
 *
 * Ta sama klasa zasila szablony Twig i kanał JSON dla aplikacji (/api-feed/*.json).
 */
class Tresci
{
    public const ROOT = '/wspolne';
    public const NAZWY = ['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'];
    private const MIES_D = ['stycznia','lutego','marca','kwietnia','maja','czerwca','lipca','sierpnia','września','października','listopada','grudnia'];

    /** @var array<string,mixed> */
    private static $memo = [];

    // Ics.php: termin wydarzenia przy aktualnościach (Dodaj do kalendarza)


    /** Bloki strony głównej (kolejność jak w lokalizacja.html.twig). */
    public const BLOKI_GLOWNEJ = [
        'hero' => 'Hasło i zdjęcie na górze',
        'transmisja' => 'Transmisja online',
        'aktualnosci' => 'Aktualności',
        'kazania' => 'Nauczanie',
        'grupy' => 'Małe grupy',
        'rodzina' => 'Dla rodzin i wsparcie',
        'kontakt' => 'O nas i kontakt',
        'spolecznosc' => 'Media społecznościowe',
    ];

    /**
     * Kolejność i widoczność bloków strony głównej (z nagłówka lokalizacji).
     * @return list<array{id:string,pokaz:bool,etykieta:string}> albo, gdy $tylkoWidoczne, list<string>
     */
    public static function blokiGlownej($h, bool $tylkoWidoczne = false): array
    {
        if (is_object($h) && method_exists($h, 'toArray')) $h = $h->toArray();
        elseif (!is_array($h)) $h = (array)$h;
        $gp = (array)($h['pas_grupy'] ?? []);
        $rd = (array)($h['rodzina'] ?? []);
        $domyslne = [
            'hero' => true,
            'transmisja' => true,
            'aktualnosci' => true,
            'kazania' => true,
            'grupy' => !array_key_exists('pokaz', $gp) || !empty($gp['pokaz']),
            'rodzina' => !empty($rd['pokaz']),
            'kontakt' => false, // audyt 12/2026: pasmo ukryte, włączane w panelu
            'spolecznosc' => true,
        ];
        $out = []; $seen = [];
        foreach ((array)($h['kolejnosc_blokow'] ?? []) as $row) {
            $id = is_array($row) ? (string)($row['id'] ?? '') : (string)$row;
            if (!isset(self::BLOKI_GLOWNEJ[$id]) || isset($seen[$id])) continue;
            $pokaz = is_array($row) && array_key_exists('pokaz', $row) ? !empty($row['pokaz']) : !empty($domyslne[$id]);
            if ($id === 'kontakt' && empty($h['audyt_kontakt'])) $pokaz = false; // stare zapisy (sprzed audytu) nie przywracają pasma
            $out[] = ['id' => $id, 'pokaz' => $pokaz, 'etykieta' => self::BLOKI_GLOWNEJ[$id]];
            $seen[$id] = true;
        }
        foreach (self::BLOKI_GLOWNEJ as $id => $etykieta) {
            if (isset($seen[$id])) continue;
            $out[] = ['id' => $id, 'pokaz' => !empty($domyslne[$id]), 'etykieta' => $etykieta];
        }
        if ($tylkoWidoczne) return array_values(array_map(fn($b) => $b['id'], array_filter($out, fn($b) => !empty($b['pokaz']))));
        return $out;
    }

    public static function grav(): Grav { return Grav::instance(); }

    /** Sanityzator HTML z wtyczki panel (jeśli jest); bez niego opisy są pokazywane jako zwykły tekst. */
    public static function san(): ?string
    {
        $c = 'Grav\\Plugin\\Panel\\Sanitizer';
        if (!class_exists($c, false)) {
            $f = GRAV_ROOT . '/user/plugins/panel/classes/Sanitizer.php';
            if (is_file($f)) require_once $f;
        }
        return class_exists($c, false) ? $c : null;
    }

    /** Oczyszcza HTML białą listą (ten sam sanityzator co przy zapisie w panelu). Bez sanityzatora: zwraca pusty ciąg. */
    public static function cleanHtml(string $html): string
    {
        $c = self::san();
        return $c ? $c::clean($html) : '';
    }

    /** Opis (z pola nagłówka) jako bezpieczny HTML: tekst z edytora WYSIWYG albo stary zwykły tekst (akapity). */
    public static function richHtml(string $s): string
    {
        $s = trim($s);
        if ($s === '') return '';
        $c = self::san();
        if (!$c) return '<p>' . nl2br(htmlspecialchars(strip_tags($s), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        return $c::looksHtml($s) ? $c::clean($s) : $c::fromPlain($s);
    }

    /** Opis bez znaczników (dymki, wyszukiwanie, kanał JSON). */
    public static function plainText(string $s): string
    {
        $c = self::san();
        return $c ? $c::plain($s) : trim(strip_tags($s));
    }

    /** Klucz lokalizacji strony (z nagłówka strony lokalizacji), np. 'mokotow'. */
    public static function locKey(?PageInterface $loc): string
    {
        if (!$loc) return 'mokotow';
        $h = (array)$loc->header();
        $k = $h['lokalizacja']['klucz'] ?? 'mokotow';
        return in_array($k, ['mokotow', 'ursynow'], true) ? $k : 'mokotow';
    }

    /** Strona lokalizacji (szablon „lokalizacja”) dla dowolnej strony w jej drzewie. */
    public static function locPage(?PageInterface $page): ?PageInterface
    {
        $p = $page;
        while ($p) {
            if ($p->template() === 'lokalizacja') return $p;
            $p = $p->parent();
        }
        // domyślnie pierwsza strona lokalizacji o danym kluczu
        return null;
    }

    /** Strona lokalizacji o kluczu (np. dla kanału JSON). */
    public static function locByKey(string $key): ?PageInterface
    {
        foreach (self::grav()['pages']->all() as $p) {
            if ($p->template() === 'lokalizacja' && self::locKey($p) === $key) return $p;
        }
        return null;
    }

    /** Czy wpis z polem gdzie=$g ma się pokazać w lokalizacji $key. $extra – dodatkowe dopuszczone lokalizacje. */
    public static function visible(string $g, string $key, array $extra = []): bool
    {
        $g = $g ?: 'razem';
        return $g === 'razem' || $g === $key || in_array($g, $extra, true);
    }

    public static function scopeLabel(string $g): string
    {
        if ($g === 'razem' || $g === '') return 'Mokotów + Ursynów';
        return 'Tylko ' . (self::NAZWY[$g] ?? $g);
    }

    /** Dzieci folderu wspólnych treści (także niepublikowane pomijamy). */
    private static function items(string $folder): array
    {
        $root = self::grav()['pages']->find(self::ROOT . '/' . $folder, true);
        if (!$root) return [];
        $out = [];
        foreach ($root->children() as $ch) {
            if (!$ch->published()) continue;
            $out[] = $ch;
        }
        return $out;
    }

    /** Maks. szerokość obrazka bez kadrowania (0 = oryginał); ustawiane tylko na czas jednego wywołania img(). */
    private static int $imgMaxW = 0;

    /** Obrazek bez kadrowania, zmniejszony proporcjonalnie do szerokości $maxW, jeśli jest szerszy. */
    /**
     * t334: lekka wersja zdjęcia pokazu slajdów „O nas i kontakt”.
     * Skaluje proporcjonalnie tak, aby DŁUŻSZY bok miał najwyżej $max px (zdjęcia pionowe też), JPEG quality $q,
     * zapis w cache obrazów Grava (images/). Zwraca URL albo '' gdy się nie da (wtedy szablon użyje zwykłego adresu).
     */
    public static function imgSlide(PageInterface $p, $file, int $max = 1600, int $q = 78): string
    {
        if (is_array($file)) { $file = reset($file); $file = is_array($file) ? ($file['name'] ?? '') : $file; }
        $file = basename(trim((string)$file));
        if ($file === '' || !function_exists('imagecreatetruecolor')) return '';
        $src = self::imgPath($p, $file);
        if ($src === '') return '';
        $info = @getimagesize($src);
        if (!$info || !in_array($info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) return '';
        try {
            $grav = \Grav\Common\Grav::instance();
            $cdir = (string)$grav['locator']->findResource('cache://images', true, true);
            $curl = rtrim((string)$grav['uri']->rootUrl(false), '/') . '/' . trim((string)$grav['locator']->findResource('cache://images', false), '/');
        } catch (\Throwable $e) { return ''; }
        if ($cdir === '' || !is_dir($cdir)) return '';
        $ext = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
        $key = substr(sha1($src . '|' . filemtime($src) . '|' . filesize($src) . '|slide|' . $max . '|' . $q), 0, 24);
        $name = 'sch-slide-' . $key . '-' . $max . '.' . $ext;
        $dst = rtrim($cdir, '/') . '/' . $name;
        if (!is_file($dst)) {
            // duże oryginały (np. 6000×4000 z aparatu wrzucone przez FTP) potrzebują dużo pamięci GD;
            // jeśli się nie da, zwracamy '' i szablon użyje zwykłego adresu (strona nie może się wywalić)
            $need = (int)($info[0] * $info[1] * 5.5) + 24 * 1024 * 1024;
            $lim = self::memBytes((string)ini_get('memory_limit'));
            if ($lim > 0 && memory_get_usage(true) + $need > $lim) {
                $want = (int)ceil((memory_get_usage(true) + $need) / 1048576) + 16;
                if ($want > 512 || @ini_set('memory_limit', $want . 'M') === false) return '';
                $lim2 = self::memBytes((string)ini_get('memory_limit'));
                if ($lim2 > 0 && memory_get_usage(true) + $need > $lim2) return '';
            }
            $im = @imagecreatefromstring((string)file_get_contents($src));
            if (!$im) return '';
            if ($info[2] === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
                $ex = @exif_read_data($src);
                $o = (int)($ex['Orientation'] ?? 0);
                if ($o === 3) $im = imagerotate($im, 180, 0);
                elseif ($o === 6) $im = imagerotate($im, -90, 0);
                elseif ($o === 8) $im = imagerotate($im, 90, 0);
            }
            $w = imagesx($im); $h = imagesy($im);
            $sc = min(1, $max / max($w, $h));
            if ($sc < 1) {
                $nw = max(1, (int)round($w * $sc)); $nh = max(1, (int)round($h * $sc));
                $rs = imagecreatetruecolor($nw, $nh);
                if ($ext === 'png') { imagealphablending($rs, false); imagesavealpha($rs, true); }
                imagecopyresampled($rs, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
                $im = $rs;
            }
            $tmp = $dst . '.tmp' . getmypid();
            $ok = $ext === 'png' ? imagepng($im, $tmp, 7) : imagejpeg($im, $tmp, $q);
            if (!$ok || !@rename($tmp, $dst)) { @unlink($tmp); return ''; }
            @chmod($dst, 0644);
        }
        return $curl . '/' . $name . '?v=' . (int)filemtime($src);
    }

    /** memory_limit w bajtach (-1 = bez limitu → 0). */
    private static function memBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') return 0;
        $n = (int)$v; $u = strtolower(substr($v, -1));
        if ($u === 'g') $n *= 1024 * 1024 * 1024; elseif ($u === 'm') $n *= 1024 * 1024; elseif ($u === 'k') $n *= 1024;
        return $n;
    }

    /** t334: wymiary lekkiej wersji (do atrybutów width/height), albo null. */
    public static function imgSlideDims(PageInterface $p, $file, int $max = 1600): ?array
    {
        $src = self::imgPath($p, is_array($file) ? (string)(reset($file) ?: '') : $file);
        $info = $src !== '' ? @getimagesize($src) : false;
        if (!$info) return null;
        $sc = min(1, $max / max($info[0], $info[1]));
        return [(int)round($info[0] * $sc), (int)round($info[1] * $sc)];
    }

    public static function imgFit(PageInterface $p, $file, int $maxW, bool $abs = false): string
    {
        self::$imgMaxW = $maxW;
        try { return self::img($p, $file, null, $abs); } finally { self::$imgMaxW = 0; }
    }

    /** Adres obrazu z mediów strony (opcjonalnie przycięty cropZoom: [szer, wys] – zachowuje proporcje, nie rozciąga). */
    public static function img(PageInterface $p, $file, ?array $crop = null, bool $abs = false): string
    {
        if (is_array($file)) { $file = reset($file); $file = is_array($file) ? ($file['name'] ?? '') : $file; }
        $file = (string)$file;
        if ($file === '') return '';
        if (preg_match('~^(https?:)?//~', $file)) return $file;
        $m = $p->media()->get(basename($file));
        if (!$m) return '';
        // ?v=mtime pliku źródłowego, żeby po zmianie okładki/miniatury przeglądarka nie trzymała starego obrazka (ten sam URL)
        $ver = 0;
        try {
            $src = method_exists($m, 'path') ? (string)$m->path() : '';
            if ($src !== '' && is_file($src)) $ver = (int)filemtime($src);
        } catch (\Throwable $e) {}
        try {
            $srcW = 0;
            if (!$crop && self::$imgMaxW > 0 && $src !== '' && is_file($src)) {
                $sz = @getimagesize($src);
                $srcW = $sz ? (int)$sz[0] : 0;
            }
            if ($srcW > self::$imgMaxW && self::$imgMaxW > 0 && is_callable([$m, 'cropResize'])) {
                // proporcjonalne zmniejszenie bez kadrowania (cropResize z samą szerokością zachowuje proporcje)
                $m = $m->cropResize(self::$imgMaxW);
            }
            if ($crop && method_exists($m, 'cropZoom')) {
                $m = $m->cropZoom($crop[0], $crop[1]);
                if (method_exists($m, 'quality')) $m = $m->quality(82);
            }
            $url = (string)$m->url(true, $abs);
        } catch (\Throwable $e) {
            return '';
        }
        if ($url !== '' && $ver > 0) $url .= (str_contains($url, '?') ? '&' : '?') . 'v=' . $ver;
        return $url;
    }

    /** Szerokość i wysokość pliku graficznego (do zachowania proporcji na karcie). */
    public static function imgDims(PageInterface $p, $file): array
    {
        if (is_array($file)) { $file = reset($file); $file = is_array($file) ? ($file['name'] ?? '') : $file; }
        $file = (string)$file;
        if ($file === '') return [0, 0];
        try {
            $m = $p->media()->get(basename($file));
            if (!$m) return [0, 0];
            $src = method_exists($m, 'path') ? (string)$m->path() : '';
            if ($src !== '' && is_file($src)) {
                $s = @getimagesize($src);
                if ($s && (int)$s[0] > 0 && (int)$s[1] > 0) return [(int)$s[0], (int)$s[1]];
            }
            if (method_exists($m, 'width') && method_exists($m, 'height')) {
                $w = (int)$m->width();
                $h = (int)$m->height();
                if ($w > 0 && $h > 0) return [$w, $h];
            }
        } catch (\Throwable $e) {}
        return [0, 0];
    }

    /** Podpis cytatu w polskim zapisie: "Mt 3:16-17" -> "Mt 3,16–17" (przecinek, półpauza, bez spacji po przecinku). */
    public static function sygnatura($s): string
    {
        $s = trim((string)$s);
        $s = preg_replace('/(\d)\s*[:;]\s*(\d)/u', '$1,$2', $s);
        $s = preg_replace('/(\d),\s+(\d)/u', '$1,$2', $s);
        $s = preg_replace('/(\d[a-z]?)\s*[-‐‑‒—]\s*(\d)/u', '$1–$2', $s);
        return $s;
    }

    /** Tekst cytatu w jednym kroju cudzysłowu: „…" (bez podwajania). */
    public static function cytat($s): string
    {
        $s = trim((string)$s);
        $s = trim($s, " \t\n\r\"'„”“‟«»");
        return $s === '' ? '' : '„' . $s . '”';
    }

    /** Usuwa z treści artykułu zdjęcia, które powtarzają grafikę z nagłówka (ten sam plik albo ta sama kompozycja w innym kadrze). */
    /**
     * Zabezpieczenie przed podwójnym tytułem (12.2026): jeśli pierwszy element treści to nagłówek (h1–h6)
     * albo akapit złożony wyłącznie z pogrubienia, który po normalizacji (wielkość liter, polskie znaki,
     * interpunkcja, białe znaki) jest równy tytułowi strony – pomijamy go. Nagłówki inne niż tytuł zostają.
     * Działa też na kopiach redakcyjnych (panel), które mogą przywrócić stary nagłówek.
     */
    public static function bezDuplikatuNaglowka(string $html, $tytul): string
    {
        $tytul = trim(html_entity_decode(strip_tags((string)$tytul), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($html === '' || $tytul === '') return $html;
        $cel = self::normNaglowek($tytul);
        if ($cel === '') return $html;
        if (!preg_match('~^\s*(?:<!--.*?-->\s*)?<(h[1-6]|p)\b[^>]*>(.*?)</\1>~is', $html, $m, PREG_OFFSET_CAPTURE)) return $html;
        $tag = strtolower($m[1][0]);
        $inner = $m[2][0];
        if ($tag === 'p') {
            $t = trim($inner);
            // pogrubiony akapit w całości: <strong>…</strong> / <b>…</b> (ew. z <em> w środku), bez dalszego tekstu
            if (!preg_match('~^(?:<(?:strong|b)\b[^>]*>\s*)+(?:<em\b[^>]*>\s*)?.*?(?:\s*</em>)?(?:\s*</(?:strong|b)>)+$~is', $t)) return $html;
        }
        if (stripos($inner, '<img') !== false) return $html;
        $txt = trim(html_entity_decode(strip_tags($inner), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if ($txt === '' || self::normNaglowek($txt) !== $cel) return $html;
        $start = $m[0][1];
        $len = strlen($m[0][0]);
        return substr($html, 0, $start) . substr($html, $start + $len);
    }

    private static function normNaglowek(string $s): string
    {
        $s = html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace("\xc2\xa0", ' ', $s);
        $s = mb_strtolower($s, 'UTF-8');
        $s = strtr($s, ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z']);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', (string)$s));
    }

    public static function bezDuplikatuObrazu($page, string $html, $obraz = ''): string
    {
        if (!$page || $html === '' || stripos($html, '<img') === false) return $html;
        if (is_array($obraz)) { $obraz = reset($obraz); $obraz = is_array($obraz) ? (string)($obraz['name'] ?? '') : (string)$obraz; }
        $heroBase = strtolower(basename((string)$obraz));
        $heroPath = '';
        if ($heroBase !== '') {
            try {
                $m = $page->media()->get(basename((string)$obraz));
                if ($m && method_exists($m, 'path')) $heroPath = (string)$m->path();
            } catch (\Throwable $e) {}
        }
        $out = preg_replace_callback('~(?:<p(?:\s[^>]*)?>\s*)?<img\b[^>]*>\s*(?:</p>)?~i', function ($m) use ($page, $heroBase, $heroPath) {
            if (!preg_match('~\bsrc="([^"]+)"~i', $m[0], $s)) return $m[0];
            $src = html_entity_decode($s[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $path = parse_url($src, PHP_URL_PATH);
            $base = strtolower(basename($path ?: $src));
            $base = preg_replace('~\?.*$~', '', $base) ?? $base;
            if ($heroBase !== '' && ($base === $heroBase || str_ends_with($base, '-' . $heroBase))) return '';
            $bodyPath = '';
            try {
                foreach ($page->media()->all() as $name => $file) {
                    $n = strtolower((string)$name);
                    if ($n === $base || str_ends_with($base, '-' . $n)) {
                        if (method_exists($file, 'path')) $bodyPath = (string)$file->path();
                        break;
                    }
                }
            } catch (\Throwable $e) {}
            if ($heroPath !== '' && $bodyPath !== '' && self::obrazyTaSamaKompozycja($heroPath, $bodyPath)) return '';
            return $m[0];
        }, $html);
        if (!is_string($out)) return $html;
        $out = preg_replace('~<p(?:\s[^>]*)?>\s*</p>~i', '', $out) ?? $out;
        return $out;
    }

    /** Prosty aHash: niski dystans Hamminga = ta sama kompozycja (inny kadr lub rozmiar). */
    private static function obrazyTaSamaKompozycja(string $a, string $b): bool
    {
        if ($a === $b || !is_file($a) || !is_file($b) || !function_exists('imagecreatefromstring')) return $a === $b;
        $ha = self::ahashPliku($a);
        $hb = self::ahashPliku($b);
        if ($ha === null || $hb === null) return false;
        return self::hamming($ha, $hb) <= 40; // 40/144 ≈ 28%
    }

    /** @return ?string 144-bit hash as binary string */
    private static function ahashPliku(string $path): ?string
    {
        $raw = @file_get_contents($path);
        if ($raw === false) return null;
        $im = @imagecreatefromstring($raw);
        if (!$im) return null;
        $n = 12;
        $rs = imagecreatetruecolor($n, $n);
        if (!$rs) { imagedestroy($im); return null; }
        imagecopyresampled($rs, $im, 0, 0, 0, 0, $n, $n, imagesx($im), imagesy($im));
        imagedestroy($im);
        $sum = 0;
        $px = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                $rgb = imagecolorat($rs, $x, $y);
                $g = ((($rgb >> 16) & 255) * 30 + (($rgb >> 8) & 255) * 59 + ($rgb & 255) * 11) / 100;
                $px[] = $g;
                $sum += $g;
            }
        }
        imagedestroy($rs);
        $avg = $sum / count($px);
        $bits = '';
        foreach ($px as $g) $bits .= $g >= $avg ? '1' : '0';
        return $bits;
    }

    private static function hamming(string $a, string $b): int
    {
        $d = 0;
        $n = min(strlen($a), strlen($b));
        for ($i = 0; $i < $n; $i++) if ($a[$i] !== $b[$i]) $d++;
        return $d;
    }

    public static function dataPl(string $ymd): string
    {
        $t = strtotime($ymd);
        if (!$t) return '';
        return (int)date('j', $t) . ' ' . self::MIES_D[(int)date('n', $t) - 1] . ' ' . date('Y', $t);
    }

    /* ======================= AKTUALNOŚCI ======================= */

    /** @return array<int,array> posortowane od najnowszych */
    /** t506u: niezapisany wpis z panelu do podglądu strony głównej (ustawia tylko Podglad). */
    public static ?array $podgladAkt = null;
    public static function ustawPodglad(?array $a): void { self::$podgladAkt = $a; self::$memo = []; }

    public static function aktualnosci(string $key, bool $abs = false): array
    {
        $mk = "akt:$key:" . (int)$abs . (self::$podgladAkt ? ':pv' : '');
        if (isset(self::$memo[$mk])) return self::$memo[$mk];
        $out = [];
        foreach (self::items('aktualnosci') as $p) {
            $h = (array)$p->header();
            if (!empty($h['archiwum'])) continue; // archiwum: nigdzie na stronie, w feedach ani w karuzeli
            $g = (string)($h['gdzie'] ?? 'razem');
            if (!self::visible($g, $key)) continue;
            $date = !empty($h['date']) ? date('Y-m-d', strtotime((string)$h['date'])) : date('Y-m-d', $p->date());
            $termRaw = (string)($h['termin'] ?? '');
            $termStart = Ics::hasTime($termRaw) ? strtotime($termRaw) : 0;
            $termEndT = (string)($h['termin_koniec'] ?? '');
            $termEnd = 0;
            if ($termStart) {
                $termEnd = $termEndT !== '' ? strtotime(date('Y-m-d', $termStart) . ' ' . $termEndT) : $termStart + 7200;
                if ($termEnd && $termEnd <= $termStart) $termEnd += 86400;
            }
            $out[] = [
                'id' => $p->slug(),
                'tytul' => (string)$p->title(),
                'data' => $date,
                '_sort' => !empty($h['date']) ? date('Y-m-d H:i', strtotime((string)$h['date'])) : date('Y-m-d H:i', $p->date()),
                'data_tekst' => self::dataPl($date),
                'termin' => $termStart ?: null,
                'termin_do' => $termEnd ?: null,
                'kal_przycisk' => !(array_key_exists('kal_przycisk', $h) && in_array($h['kal_przycisk'], [false, 0, '0', 'false', ''], true)), // t559u
                'wstep' => (string)($h['wstep'] ?? ''),
                'tresc_html' => null, // uzupełniane leniwie (detail)
                'obraz_w' => ($__d = self::imgDims($p, $h['obraz'] ?? ''))[0],
                'obraz_h' => $__d[1],
                // Szeroka grafika (np. slajder) bez kadrowania do kwadratu — na kartach i wyróżnieniu; pionowy plakat zostaje w treści.
                'obraz' => self::img($p, $h['obraz'] ?? '', ($__d[0] > $__d[1] && $__d[1] > 0) ? null : [800, 800], $abs),
                'obraz_duzy' => self::img($p, $h['obraz'] ?? '', null, $abs),
                'wyroznij' => !empty($h['wyroznij']),
                // t516u: znaczek z datą na karcie (brak pola = pokazuj, jak dotąd)
                'pokaz_date' => !array_key_exists('pokaz_date', $h) || !empty($h['pokaz_date']),
                // t502u: kolejność wśród wyróżnionych (mniejsza = wyżej); brak = według daty
                'wyr_kolejnosc' => (isset($h['wyroznij_kolejnosc']) && is_numeric($h['wyroznij_kolejnosc'])) ? (int)$h['wyroznij_kolejnosc'] : null,
                // rodzaj wpisu: brak pola = aktualność; „dzialanie” = stała inicjatywa (sekcja „Działania” pod aktualnościami)
                'rodzaj' => (($h['rodzaj'] ?? '') === 'dzialanie') ? 'dzialanie' : 'aktualnosc',
                'wyr' => self::wyroznienieTlo($p, $h, $abs),
                'na_glownej' => !array_key_exists('na_glownej', $h) || !empty($h['na_glownej']),
                'gdzie' => $g,
                'etykieta' => self::scopeLabel($g),
                'przycisk_tekst' => (string)($h['przycisk']['tekst'] ?? ''),
                'przycisk_link' => (string)($h['przycisk']['link'] ?? ''),
                // t547u: „prosto” = kafelek i każdy link do wpisu prowadzi od razu pod adres z przycisku, bez osobnej strony wpisu
                'prosto' => !empty($h['prosto']) && trim((string)($h['przycisk']['link'] ?? '')) !== '',
                'przyklad' => !empty($h['przyklad']),
                'widoczna_do' => !empty($h['widoczna_do']) ? date('Y-m-d', strtotime((string)$h['widoczna_do'])) : '',
                '_page' => $p,
            ];
            $out[array_key_last($out)]['w_terminie'] = $out[array_key_last($out)]['widoczna_do'] === '' || $out[array_key_last($out)]['widoczna_do'] >= date('Y-m-d');
        }
        if (self::$podgladAkt) {
            // t506u: podgląd z panelu – niezapisany wpis zastępuje zapisany (albo dochodzi jako nowy); nic nie trafia na dysk
            $pv = self::$podgladAkt;
            $out = array_values(array_filter($out, fn($a) => $a['id'] !== $pv['id']));
            if (empty($pv['archiwum']) && self::visible((string)($pv['gdzie'] ?? 'razem'), $key)) $out[] = $pv + ['w_terminie' => true, 'widoczna_do' => '', '_page' => null];
        }
        usort($out, fn($a, $b) => strcmp($b['_sort'] ?? $b['data'], $a['_sort'] ?? $a['data']));
        $out = self::sortujWyroznione($out);
        return self::$memo[$mk] = $out;
    }

    /** t547u: adres wpisu z flagą „prosto” (adres z przycisku, rozwiązany jak makro href) albo '' gdy wpis ma zwykłą stronę. */
    public static function aktProsto(array $a, string $base, bool $abs = false): string
    {
        $l = trim((string)($a['przycisk_link'] ?? ''));
        if (empty($a['prosto']) || $l === '') return '';
        $grav = self::grav();
        $root = rtrim((string)$grav['uri']->rootUrl($abs), '/');
        if (preg_match('~^(https?:|mailto:|tel:|#|//)~i', $l)) return $l;
        if ($l[0] === '/') return $root . $l;
        return rtrim($base, '/') . '/' . $l;
    }

    /**
     * t502u: wyróżnione wpisy zamieniają się miejscami tylko między sobą (zajmują te same pozycje na liście),
     * według „Kolejność wśród wyróżnionych” (mniejsza = wyżej). Bez numeru: za numerowanymi, od najnowszego.
     */
    public static function sortujWyroznione(array $out): array
    {
        $poz = []; $wyr = [];
        foreach ($out as $i => $a) { if (!empty($a['wyroznij'])) { $poz[] = $i; $wyr[] = [$i, $a]; } }
        if (count($wyr) < 2) return $out;
        usort($wyr, function ($x, $y) {
            $kx = $x[1]['wyr_kolejnosc'] ?? null; $ky = $y[1]['wyr_kolejnosc'] ?? null;
            if ($kx !== null && $ky !== null && $kx !== $ky) return $kx <=> $ky;
            if (($kx === null) !== ($ky === null)) return $kx === null ? 1 : -1;
            return $x[0] <=> $y[0];
        });
        foreach ($poz as $n => $i) $out[$i] = $wyr[$n][1];
        return $out;
    }

    /** Adres obrazka z katalogu (bez obiektu strony), proporcjonalnie zmniejszony do $maxW. */
    private static function imgFitUrl(string $dir, string $src, bool $abs, int $maxW = 1600): string
    {
        $grav = \Grav\Common\Grav::instance();
        $root = rtrim((string)$grav['locator']->findResource('page://', true), '/');
        $rel = substr($dir, strlen($root) + 1);
        $base = rtrim((string)$grav['uri']->rootUrl($abs), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $rel))) . '/';
        return $base . rawurlencode(basename($src));
    }

    /** Ścieżka pliku obrazka z mediów strony (albo ''). */
    public static function imgPath($p, $file): string
    {
        if (is_array($file)) { $file = reset($file); $file = is_array($file) ? ($file['name'] ?? '') : $file; }
        $file = basename(trim((string)$file));
        if ($file === '' || !$p) return '';
        try { $m = $p->media()->get($file); $src = $m && method_exists($m, 'path') ? (string)$m->path() : ''; } catch (\Throwable $e) { $src = ''; }
        if ($src === '' || !is_file($src)) { $src = rtrim((string)$p->path(), '/') . '/' . $file; }
        return is_file($src) ? $src : '';
    }

    /**
     * Tło pasa wyróżnionej aktualności. $h – nagłówek wpisu (albo niezapisane pola podglądu), $dir – katalog wpisu (gdy brak strony).
     * @return array{tryb:string,kolor:string,kolor_auto:string,blur:int,bg:string,bg_mobile:string,style:string,kontrast:float}
     */
    public static function wyroznienieTlo($p, array $h, bool $abs = false, ?string $dir = null, ?string $obrazUrl = null, ?string $tloUrlOverride = null): array
    {
        $tryb = Wyroznienie::tryb($h['wyroznienie_tlo'] ?? '');
        // t505u: „Brak” = wpis nie ustala tła (pas bierze tło innego wyróżnionego albo domyślne)
        $brak = $tryb === 'brak';
        if ($brak) $tryb = 'kolor';
        $dir = $dir ?? ($p ? (string)$p->path() : '');
        $imgSrc = $p ? self::imgPath($p, $h['obraz'] ?? '') : '';
        if ($imgSrc === '' && $dir !== '') { $f = basename((string)(is_array($h['obraz'] ?? '') ? '' : ($h['obraz'] ?? ''))); if ($f !== '' && is_file($dir . '/' . $f)) $imgSrc = $dir . '/' . $f; }
        $auto = $imgSrc !== '' ? Wyroznienie::dominujacy($imgSrc) : '#eaeaea';
        $kolor = Wyroznienie::hex($h['wyroznienie_kolor'] ?? '') ?: $auto;
        $blur = Wyroznienie::rozmycie($h['wyroznienie_rozmycie'] ?? null, $tryb);
        $bg = '';
        $tloPlik = basename(trim((string)($h['wyroznienie_tlo_plik'] ?? '')));
        if ($tryb === 'grafika' && $tloUrlOverride === null && ($tloPlik === '' || $dir === '' || !is_file($dir . '/' . $tloPlik))) $tryb = 'kolor'; // t505u: po usunięciu grafiki – „Wybrany kolor”
        if ($tryb === 'rozmyte') {
            if ($p) $bg = self::imgFit($p, $h['obraz'] ?? '', 1600, $abs);
            elseif ($obrazUrl !== null) $bg = $obrazUrl;
            elseif ($imgSrc !== '') $bg = self::imgFitUrl($dir, $imgSrc, $abs);
            if ($bg === '') $tryb = 'kolor';
        } elseif ($tryb === 'grafika') {
            if ($tloUrlOverride !== null) $bg = $tloUrlOverride;
            elseif ($p) $bg = self::imgFit($p, $tloPlik, 2400, $abs);
            if ($bg === '' && $dir !== '' && $tloPlik !== '' && is_file($dir . '/' . $tloPlik)) {
                $root = rtrim((string)\Grav\Common\Grav::instance()['locator']->findResource('page://', true), '/');
                $rel = substr($dir, strlen($root) + 1);
                $bg = rtrim((string)\Grav\Common\Grav::instance()['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $rel))) . '/' . rawurlencode($tloPlik);
            }
            if ($bg === '') $tryb = 'kolor';
        }
        if ($tryb === 'kolor') {
            $avg = Wyroznienie::rgb($kolor);
        } else {
            $src = $tryb === 'grafika' ? ($dir !== '' ? $dir . '/' . $tloPlik : '') : $imgSrc;
            $avg = $src !== '' && is_file($src) ? Wyroznienie::sredniKolor($src, $kolor) : Wyroznienie::rgb($kolor);
        }
        $k = Wyroznienie::kolory($avg, $tryb !== 'kolor');
        $style = '--fb-bg:' . $kolor . ';--fb-fg:' . $k['fg'] . ';--fb-fg2:' . $k['fg2'] . ';--fb-btn-bg:' . $k['btn_bg'] . ';--fb-btn-fg:' . $k['btn_fg']
            . ';--fb-acc:' . $k['acc'] . ';--fb-chip-bg:' . $k['chip_bg'] . ';--fb-chip-fg:' . $k['chip_fg'] . ';--fb-chip-line:' . $k['chip_line'] . ';--fb-ov:' . $k['overlay'] . ';--fb-blur:' . $blur . 'px'
            . ($bg !== '' ? ";--fb-img:url('" . str_replace(["'", '"', '(', ')'], '', $bg) . "')" : '');
        $jawny = Wyroznienie::hex($h['wyroznienie_kolor'] ?? '');
        // t508u: kolor wybrany w panelu świadomie (znacznik wyroznienie_kolor_wybrany) jest własnym tłem także wtedy, gdy równa się kolorowi dominującemu grafiki;
        // stare wpisy bez znacznika: jak dotąd – własny tylko kolor inny niż dominujący
        $wybrany = !empty($h['wyroznienie_kolor_wybrany']) && $jawny !== '';
        $wlasne = !$brak && ($tryb !== 'kolor' || $wybrany || ($jawny !== '' && strtolower($jawny) !== strtolower($auto)));
        $sig = !$wlasne ? '' : ($tryb === 'kolor' ? 'k:' . strtolower($kolor) : ($tryb === 'grafika' ? 'g:' . ($tloUrlOverride ?? (($dir !== '' && is_file($dir . '/' . $tloPlik)) ? md5_file($dir . '/' . $tloPlik) : $tloPlik)) : 'r:' . ($imgSrc !== '' ? md5_file($imgSrc) : (string)$obrazUrl)));
        return ['wlasne' => $wlasne, 'sig' => $sig, 'tryb_zapisany' => $brak ? 'brak' : (string)($h['wyroznienie_tlo'] ?? 'kolor'), 'plik' => $tloPlik, 'tryb' => $tryb, 'kolor' => $kolor, 'kolor_auto' => $auto, 'blur' => $blur, 'bg' => $bg, 'style' => $style, 'kontrast' => $k['kontrast'], 'jasny_tekst' => $k['jasny_tekst']];
    }

    /* ======================= KAZANIA ======================= */

    /** Pobiera playlistę YouTube z kanału RSS (serwerowo, z pamięcią podręczną). Zwraca listę filmów albo []. */
    /** Nieblokująca blokada pliku (ochrona przed cache stampede przy dużym ruchu). */
    private static function withLock(string $dir, string $name, callable $fn, $fallback = null)
    {
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $fh = @fopen(rtrim($dir, '/') . '/.lock-' . preg_replace('/[^A-Za-z0-9_-]/', '_', $name), 'c');
        if (!$fh) return $fn();
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return $fallback;
        }
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    public static function youtubePlaylist(string $url, bool $force = false): array
    {
        if (!preg_match('~[?&]list=([A-Za-z0-9_-]{10,})~', $url, $m)) return [];
        $id = $m[1];
        $cfg = (array)self::grav()['config']->get('themes.schpulawska.youtube', []);
        if (isset($cfg['wlaczone']) && !$cfg['wlaczone']) return [];
        $ttl = max(600, (int)($cfg['cache_godziny'] ?? 1) * 3600);
        $dir = self::grav()['locator']->findResource('user://data', true) . '/youtube-cache';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $file = $dir . '/' . $id . '.json';
        $cached = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        // ver 3: starsze zapisy (sprzed poprawki kolejności warunków) traktujemy jako wygasłe; po błędzie ponów po 15 min
        if (!$force && is_array($cached) && (int)($cached['ver'] ?? 1) >= 3
            && (time() - (int)($cached['t'] ?? 0)) < (empty($cached['err']) ? $ttl : 900)) return $cached['v'] ?? [];

        $old = is_array($cached) ? ($cached['v'] ?? []) : [];
        return (array)self::withLock($dir, 'pl-' . $id, function () use ($id, $file, $old) {
            $xml = self::httpGet('https://www.youtube.com/feeds/videos.xml?playlist_id=' . rawurlencode($id), 4);
            $videos = $xml ? self::parseYoutubeFeed($xml) : [];
            // zapas: RSS YouTube bywa niedostępny (503) – lista ze strony playlisty (InnerTube / ytInitialData)
            if (!$videos) $videos = self::youtubePlaylistStrona($id);
            if ($videos) {
                @file_put_contents($file, json_encode(['t' => time(), 'ver' => 3, 'v' => $videos], JSON_UNESCAPED_UNICODE));
                return $videos;
            }
            // błąd: zostaw starą kopię (jeśli była) i zapisz czas próby
            @file_put_contents($file, json_encode(['t' => time(), 'ver' => 3, 'err' => 1, 'v' => $old], JSON_UNESCAPED_UNICODE));
            return $old;
        }, $old);
    }

    private const YT_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
    private const YT_CTX = ['client' => ['clientName' => 'WEB', 'clientVersion' => '2.20241201.00.00', 'hl' => 'pl', 'gl' => 'PL']];

    /** Zbiera [videoId => tytuł] z dowolnej struktury JSON YouTube (playlistVideoRenderer i nowszy lockupViewModel). */
    private static function ytZbierzFilmy($n, array &$out): void
    {
        if (!is_array($n)) return;
        if (isset($n['playlistVideoRenderer']['videoId'])) {
            $r = $n['playlistVideoRenderer'];
            $t = $r['title']['runs'][0]['text'] ?? ($r['title']['simpleText'] ?? '');
            $out[(string)$r['videoId']] ??= (string)$t;
        }
        if (isset($n['lockupViewModel']['contentId']) && str_contains((string)($n['lockupViewModel']['contentType'] ?? 'VIDEO'), 'VIDEO')) {
            $l = $n['lockupViewModel'];
            $out[(string)$l['contentId']] ??= (string)($l['metadata']['lockupMetadataViewModel']['title']['content'] ?? '');
        }
        foreach ($n as $v) if (is_array($v)) self::ytZbierzFilmy($v, $out);
    }

    /** Lista filmów playlisty bez RSS: InnerTube browse, a gdy zawiedzie – ytInitialData ze strony playlisty. Struktura jak parseYoutubeFeed(). */
    private static function youtubePlaylistStrona(string $id): array
    {
        $hdr = ['Accept-Language: pl,en;q=0.8', 'Cookie: SOCS=CAESEwgDEgk0ODE3Nzk3MjQaAmVuIAEaBgiA_LyaBg; CONSENT=PENDING+987'];
        $filmy = [];
        $js = self::httpGet('https://www.youtube.com/youtubei/v1/browse?prettyPrint=false', 5, self::YT_UA,
            array_merge($hdr, ['Content-Type: application/json']), json_encode(['browseId' => 'VL' . $id, 'context' => self::YT_CTX]));
        if ($js) self::ytZbierzFilmy(json_decode($js, true), $filmy);
        if (!$filmy) {
            $html = self::httpGet('https://www.youtube.com/playlist?list=' . rawurlencode($id), 5, self::YT_UA, $hdr);
            if ($html && preg_match('/ytInitialData\s*=\s*(\{.+?\});\s*<\/script>/s', $html, $m)) self::ytZbierzFilmy(json_decode($m[1], true), $filmy);
        }
        $out = [];
        $budzet = 30;
        foreach ($filmy as $vid => $tytul) {
            if (!preg_match('/^[A-Za-z0-9_-]{11}$/', (string)$vid)) continue;
            $info = self::youtubeVideoInfo((string)$vid, $budzet-- > 0, (string)$tytul);
            $t = $tytul !== '' ? $tytul : $info['tytul'];
            if ($t === '' && $info['data'] === '') continue;
            $out[] = ['video' => (string)$vid, 'tytul' => $t, 'data' => $info['data'], 'opis' => $info['opis']];
        }
        // jak RSS: najnowsze pierwsze
        usort($out, fn($a, $b) => strcmp($b['data'], $a['data']));
        return $out;
    }

    /** Data Y-m-d z tytułu filmu: „20.12.2026”, „20-12-2026” albo „2026-12-20”. */
    public static function dataZTytulu(string $t): string
    {
        if (preg_match('/\b(\d{1,2})[.\-\/](\d{1,2})[.\-\/](20\d{2})\b/', $t, $m) && checkdate((int)$m[2], (int)$m[1], (int)$m[3])) return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
        if (preg_match('/\b(20\d{2})-(\d{2})-(\d{2})\b/', $t, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]);
        return '';
    }

    /** Wyciąga datę, opis i tytuł z HTML strony watch?v=. */
    public static function parseWatchHtml(string $html): array
    {
        $data = '';
        foreach (['/<meta\s+itemprop="datePublished"\s+content="(\d{4}-\d{2}-\d{2})/i', '/<meta\s+itemprop="uploadDate"\s+content="(\d{4}-\d{2}-\d{2})/i',
                  '/"publishDate":"(\d{4}-\d{2}-\d{2})/', '/"uploadDate":"(\d{4}-\d{2}-\d{2})/'] as $re) {
            if (preg_match($re, $html, $m)) { $data = $m[1]; break; }
        }
        $opis = '';
        if (preg_match('/"shortDescription":"((?:\\\\.|[^"\\\\])*)"/', $html, $m)) { $d = json_decode('"' . $m[1] . '"'); if (is_string($d)) $opis = trim($d); }
        if ($opis === '' && preg_match('/"attributedDescription":\{"content":"((?:\\\\.|[^"\\\\])*)"/', $html, $m)) { $d = json_decode('"' . $m[1] . '"'); if (is_string($d)) $opis = trim($d); }
        if ($opis === '' && preg_match('/<meta\s+name="description"\s+content="([^"]*)"/i', $html, $m)) $opis = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $tytul = '';
        if (preg_match('/<meta\s+name="title"\s+content="([^"]*)"/i', $html, $m)) $tytul = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return ['tytul' => $tytul, 'data' => $data, 'opis' => $opis];
    }

    /** Do testów: wyłącza zapytanie InnerTube player (symulacja blokady z IP serwera). */
    public static bool $ytBezPlayer = false;

    /**
     * Tytuł, data (Y-m-d) i opis filmu. Kolejność: cache opisy.json → InnerTube player → HTML watch?v= → data z tytułu.
     * Wynik bez daty i opisu jest zapisywany jako błąd (ponowienie po 15 min), żeby pusty wpis nie blokował na długo.
     */
    public static function youtubeVideoInfo(string $vid, bool $live = true, string $tytulPl = ''): array
    {
        $map = self::ytOpisyLoad();
        $e = isset($map[$vid]) && is_array($map[$vid]) ? $map[$vid] : [];
        $mk = fn($t, $d, $o) => ['tytul' => (string)$t, 'data' => (string)$d, 'opis' => (string)$o];
        $fresh = !empty($e['data']) && (string)($e['opis'] ?? '') !== '';
        $errWait = !empty($e['err']) && (time() - (int)($e['t'] ?? 0)) < 900;
        if ($fresh || !$live || $errWait) {
            $t = (string)($e['tytul'] ?? '') ?: $tytulPl;
            return $mk($t, (string)($e['data'] ?? '') ?: self::dataZTytulu($t), $e['opis'] ?? '');
        }
        $tytul = ''; $data = ''; $opis = '';
        if (!self::$ytBezPlayer) {
            $js = self::httpGet('https://www.youtube.com/youtubei/v1/player?prettyPrint=false', 4, self::YT_UA,
                ['Accept-Language: pl-PL,pl;q=0.9', 'Content-Type: application/json'], json_encode(['videoId' => $vid, 'context' => self::YT_CTX]));
            $j = $js ? json_decode($js, true) : null;
            if (is_array($j)) {
                $mf = $j['microformat']['playerMicroformatRenderer'] ?? [];
                $data = substr((string)($mf['publishDate'] ?? ($mf['uploadDate'] ?? '')), 0, 10);
                $opis = trim((string)($j['videoDetails']['shortDescription'] ?? ''));
                $tytul = (string)($j['videoDetails']['title'] ?? ($mf['title']['simpleText'] ?? ''));
            }
        }
        if ($data === '' || $opis === '') {
            $html = self::httpGet('https://www.youtube.com/watch?v=' . rawurlencode($vid) . '&hl=pl', 5, self::YT_UA,
                ['Accept-Language: pl-PL,pl;q=0.9', 'Cookie: SOCS=CAESEwgDEgk0ODE3Nzk3MjQaAmVuIAEaBgiA_LyaBg; CONSENT=PENDING+987']);
            if ($html) {
                $w = self::parseWatchHtml($html);
                if ($data === '') $data = $w['data'];
                if ($opis === '') $opis = $w['opis'];
                if ($tytul === '') $tytul = $w['tytul'];
            }
        }
        if ($tytul === '') $tytul = (string)($e['tytul'] ?? '') ?: $tytulPl;
        if ($opis === '') $opis = (string)($e['opis'] ?? '');
        if ($opis === '') { $kan = self::youtubeKanalOpisy(); $opis = (string)($kan[$vid] ?? ''); }
        if ($data === '') $data = self::dataZTytulu($tytul);
        $rec = ['t' => time(), 'v' => 3, 'opis' => $opis, 'data' => $data, 'tytul' => $tytul];
        if ($data === '' || $opis === '') $rec['err'] = 1;
        self::$ytOpisy[$vid] = $rec;
        self::ytOpisySave();
        return $mk($tytul, $data, $opis);
    }

    /** Cache opisów pojedynczych filmów YouTube (user/data/youtube-cache/opisy.json) + limit żywych zapytań na 1 żądanie strony. */
    private static ?array $ytOpisy = null;
    private static int $ytWatchBudget = 0;

    private static function ytOpisyPlik(): string
    {
        $dir = self::grav()['locator']->findResource('user://data', true) . '/youtube-cache';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return $dir . '/opisy.json';
    }

    private static function ytOpisyLoad(): array
    {
        if (self::$ytOpisy !== null) return self::$ytOpisy;
        $f = self::ytOpisyPlik();
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        return self::$ytOpisy = is_array($d) ? $d : [];
    }

    private static function ytOpisySave(): void
    {
        if (self::$ytOpisy === null) return;
        @file_put_contents(self::ytOpisyPlik(), json_encode(self::$ytOpisy, JSON_UNESCAPED_UNICODE));
    }

    /**
     * Pobiera surowy opis pojedynczego filmu YouTube (z cache, a gdy brak/force – ze strony watch).
     * Gdy $useBudget = true (zwykłe ładowanie strony), ogranicza liczbę żywych zapytań HTTP do 2 na żądanie.
     */
    public static function youtubeVideoOpis(string $vid, bool $force = false, bool $useBudget = false, int $timeout = 4): string
    {
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $vid)) return '';
        $cfg = (array)self::grav()['config']->get('themes.schpulawska.youtube', []);
        if (isset($cfg['wlaczone']) && !$cfg['wlaczone']) return '';
        $ttl = max(600, (int)($cfg['cache_godziny'] ?? 1) * 3600);
        $map = self::ytOpisyLoad();
        $entry = isset($map[$vid]) && is_array($map[$vid]) ? $map[$vid] : null;
        // 0) RSS kanału YouTube – działa z serwerów (OVH) bez blokad; ostatnie ~15 filmów z pełnym opisem
        $kan = self::youtubeKanalOpisy($force);
        if (isset($kan[$vid]) && trim((string)$kan[$vid]) !== '') {
            self::$ytOpisy[$vid] = ['t' => time(), 'v' => 3, 'opis' => (string)$kan[$vid]] + array_intersect_key((array)$entry, ['data' => 1, 'tytul' => 1]);
            self::ytOpisySave();
            return (string)$kan[$vid];
        }
        // v3: wpisy sprzed poprawki (puste po blokadzie IP serwera / ekranie zgody) traktujemy jako nieaktualne
        if (!$force && $entry !== null && (int)($entry['v'] ?? 1) >= 3) {
            $age = time() - (int)($entry['t'] ?? 0);
            $lim = !empty($entry['err']) ? 1800 : ((string)($entry['opis'] ?? '') !== '' ? $ttl : 3600);
            if ($age < $lim) return (string)($entry['opis'] ?? '');
        }
        if ($useBudget) {
            if (self::$ytWatchBudget <= 0) return (string)($entry['opis'] ?? '');
            self::$ytWatchBudget--;
        }
        $ua = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36';
        $hdr = ['Accept-Language: pl,en;q=0.8', 'Cookie: SOCS=CAESEwgDEgk0ODE3Nzk3MjQaAmVuIAEaBgiA_LyaBg; CONSENT=PENDING+987'];
        $desc = null;
        // 1) InnerTube (JSON, bez klucza i bez ekranu zgody UE – działa też z IP OVH we Francji)
        $body = json_encode(['videoId' => $vid, 'context' => ['client' => ['clientName' => 'WEB', 'clientVersion' => '2.20241201.00.00', 'hl' => 'pl', 'gl' => 'PL']]]);
        $js = self::httpGet('https://www.youtube.com/youtubei/v1/player?prettyPrint=false', $timeout, $ua, array_merge($hdr, ['Content-Type: application/json']), $body);
        $j = $js ? json_decode($js, true) : null;
        if (is_array($j) && isset($j['videoDetails']) && is_array($j['videoDetails'])) $desc = trim((string)($j['videoDetails']['shortDescription'] ?? ''));
        // 2) strona filmu z ciasteczkiem zgody
        $html = $desc === null ? self::httpGet('https://www.youtube.com/watch?v=' . rawurlencode($vid), $timeout, $ua, $hdr) : null;
        if ($desc === null && ($html === null || !str_contains($html, 'shortDescription'))) {
            self::$ytOpisy[$vid] = ['t' => time(), 'err' => 1, 'v' => 3, 'opis' => (string)($entry['opis'] ?? '')];
            self::ytOpisySave();
            return (string)($entry['opis'] ?? '');
        }
        $desc = $desc ?? '';
        if ($html !== null && preg_match('/"shortDescription":"((?:\\\\.|[^"\\\\])*)"/', $html, $m)) {
            $dec = json_decode('"' . $m[1] . '"');
            if (is_string($dec)) $desc = trim($dec);
        }
        if ($desc === '' && $html !== null && preg_match('/<meta\s+name="description"\s+content="([^"]*)"/i', $html, $m)) {
            $desc = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }
        self::$ytOpisy[$vid] = ['t' => time(), 'v' => 3, 'opis' => $desc] + array_intersect_key((array)$entry, ['data' => 1, 'tytul' => 1]);
        self::ytOpisySave();
        return $desc;
    }

    private const YT_KANAL = 'UCYvnBTwMHCd87F-2RoGn81w';
    private static ?array $ytKanal = null;

    /** Opisy filmów z RSS kanału YouTube (videoId => opis), cache user/data/youtube-cache/kanal-opisy.json na 90 min. */
    private static ?array $ytKanalT = null;
    /** Tytuły filmów z RSS kanału (vid → tytuł), uzupełniane przy youtubeKanalOpisy(). */
    public static function youtubeKanalTytuly(): array { self::youtubeKanalOpisy(); return (array)self::$ytKanalT; }

    public static function youtubeKanalOpisy(bool $force = false): array
    {
        if (!$force && self::$ytKanal !== null) return self::$ytKanal;
        $kid = (string)(self::grav()['config']->get('themes.schpulawska.youtube.kanal') ?: self::YT_KANAL);
        if (!preg_match('/^UC[A-Za-z0-9_-]{22}$/', $kid)) return self::$ytKanal = [];
        $dir = self::grav()['locator']->findResource('user://data', true) . '/youtube-cache';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $file = $dir . '/kanal-opisy.json';
        $c = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $fresh = is_array($c) && isset($c['n']) && ($c['k'] ?? '') === $kid && (time() - (int)($c['t'] ?? 0)) < (empty($c['err']) ? 5400 : 900);
        if (!$force && $fresh) { self::$ytKanalT = (array)$c['n']; return self::$ytKanal = (array)($c['v'] ?? []); }
        self::$ytKanalT = is_array($c) ? (array)($c['n'] ?? []) : [];
        $old = is_array($c) && ($c['k'] ?? '') === $kid ? (array)($c['v'] ?? []) : [];
        return self::$ytKanal = (array)self::withLock($dir, 'kanal-' . $kid, function () use ($kid, $file, $old) {
            $xml = self::httpGet('https://www.youtube.com/feeds/videos.xml?channel_id=' . $kid, 4);
            $map = []; $tyt = [];
            foreach ($xml ? self::parseYoutubeFeed($xml) : [] as $v) { $map[(string)$v['video']] = (string)$v['opis']; $tyt[(string)$v['video']] = (string)($v['tytul'] ?? ''); }
            if ($map) { $map += $old; $tyt += self::$ytKanalT; self::$ytKanalT = $tyt; @file_put_contents($file, json_encode(['t' => time(), 'k' => $kid, 'v' => $map, 'n' => $tyt], JSON_UNESCAPED_UNICODE)); return $map; }
            @file_put_contents($file, json_encode(['t' => time(), 'k' => $kid, 'err' => 1, 'v' => $old], JSON_UNESCAPED_UNICODE));
            return $old;
        }, $old);
    }

    private static function httpGet(string $url, int $timeout, string $ua = 'SChPulawska-Grav/1.0', array $headers = [], ?string $post = null): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => $timeout,
                CURLOPT_TIMEOUT => $timeout + 2, CURLOPT_USERAGENT => $ua, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_HTTPHEADER => $headers]);
            if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $post); }
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ($body !== false && $code === 200) ? (string)$body : null;
        }
        $http = ['timeout' => $timeout, 'user_agent' => $ua, 'header' => implode("\r\n", $headers)];
        if ($post !== null) { $http['method'] = 'POST'; $http['content'] = $post; }
        $ctx = stream_context_create(['http' => $http]);
        $body = @file_get_contents($url, false, $ctx);
        return $body === false ? null : $body;
    }

    public static function parseYoutubeFeed(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if (!$x) return [];
        $out = [];
        foreach ($x->entry as $e) {
            $yt = $e->children('http://www.youtube.com/xml/schemas/2015');
            $media = $e->children('http://search.yahoo.com/mrss/');
            $vid = (string)$yt->videoId;
            if ($vid === '') continue;
            $desc = '';
            if (isset($media->group)) $desc = (string)$media->group->children('http://search.yahoo.com/mrss/')->description;
            $out[] = [
                'video' => $vid,
                'tytul' => (string)$e->title,
                'data' => substr((string)$e->published, 0, 10),
                'opis' => trim($desc),
            ];
        }
        return $out;
    }

    private static function ytId(string $url): string
    {
        if (preg_match('~(?:v=|youtu\.be/|/embed/|/live/|/shorts/)([A-Za-z0-9_-]{11})~', $url, $m)) return $m[1];
        return '';
    }

    private const PODCAST_RSS = 'https://anchor.fm/s/45f9b4fc/podcast/rss';

    /** Tytuł do porównania kazania z odcinkiem podcastu. */
    public static function normTytulAudio(string $s): string
    {
        $s = mb_strtolower(trim($s), 'UTF-8');
        $s = str_replace(["\u{2013}", "\u{2014}", '–', '—'], '-', $s);
        $s = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? $s;
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** Odcinki podcastu (Spotify/Anchor RSS: tytuł, mp3, czas, grafika, opis), z cache na dysku. */
    public static function podcastEpisodes(bool $force = false): array
    {
        $mk = 'podcast-eps';
        if (!$force && isset(self::$memo[$mk])) return self::$memo[$mk];
        $dir = self::grav()['locator']->findResource('user://data', true) . '/podcast-cache';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $file = $dir . '/episodes.json';
        $cached = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $ttl = 3600;
        // ver 5: odcinki mają też opis (description / itunes:summary) i datę publikacji
        if (!$force && is_array($cached) && isset($cached['v']) && is_array($cached['v']) && (int)($cached['ver'] ?? 1) >= 5
            && (time() - (int)($cached['t'] ?? 0)) < (empty($cached['err']) ? $ttl : 1800)) {
            return self::$memo[$mk] = $cached['v'];
        }
        $old = (is_array($cached) && isset($cached['v']) && is_array($cached['v'])) ? $cached['v'] : [];
        return self::$memo[$mk] = (array)self::withLock($dir, 'podcast-rss', function () use ($file, $old, $cached) {
            $xml = self::httpGet(self::PODCAST_RSS, 8);
            $eps = $xml ? self::parsePodcastEpisodes($xml) : [];
            if ($eps) {
                @file_put_contents($file, json_encode(['t' => time(), 'ver' => 5, 'v' => $eps], JSON_UNESCAPED_UNICODE));
                return $eps;
            }
            @file_put_contents($file, json_encode(['t' => time(), 'ver' => (int)($cached['ver'] ?? 1), 'err' => 1, 'v' => $old], JSON_UNESCAPED_UNICODE));
            return $old;
        }, $old);
    }

    public static function parsePodcastEpisodes(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if (!$x || !isset($x->channel)) return [];
        $out = [];
        foreach ($x->channel->item as $it) {
            $title = trim((string)$it->title);
            $enc = $it->enclosure;
            $url = $enc ? trim((string)$enc['url']) : '';
            $audio = self::audioFinal($url);
            if ($title === '' || $audio === '') continue;
            $it_ = $it->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
            $dur = trim((string)$it_->duration);
            $img = '';
            if (isset($it_->image)) {
                $ia = $it_->image->attributes();
                $img = $ia ? trim((string)$ia['href']) : '';
            }
            $rawDesc = trim((string)$it->description);
            if ($rawDesc === '' && isset($it_->summary)) $rawDesc = trim((string)$it_->summary);
            $rawDesc = preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', "\n", $rawDesc) ?? $rawDesc;
            $desc = trim(html_entity_decode(strip_tags($rawDesc), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            $pd = strtotime(trim((string)$it->pubDate));
            $out[] = ['title' => $title, 'norm' => self::normTytulAudio($title), 'audio' => $audio, 'dur' => $dur, 'img' => $img, 'opis' => $desc, 'date' => $pd ? date('Y-m-d', $pd) : ''];
        }
        return $out;
    }

    /** Czas z podcastu (HH:MM:SS) w formacie jak na kartach YouTube: 00:37:33 -> 37:33. */
    private static function durKrotki(string $d): string
    {
        $d = trim($d);
        if (preg_match('/^(\d{1,2}):(\d{2}):(\d{2})$/', $d, $m)) {
            $h = (int)$m[1];
            return $h > 0 ? $h . ':' . $m[2] . ':' . $m[3] : $m[2] . ':' . $m[3];
        }
        return $d;
    }

    /** Znane nazwiska mówców (z pól kaznodzieja wszystkich serii) -> zapis używany na stronie, np. "zbyszek tarkowski" => "Pastor Zbyszek Tarkowski". */
    private static function znaniMowcy(): array
    {
        $mk = 'znani-mowcy';
        if (isset(self::$memo[$mk])) return self::$memo[$mk];
        $map = [];
        foreach (self::items('kazania') as $p) {
            foreach ((array)(((array)$p->header())['kazania'] ?? []) as $k) {
                $full = trim((string)(((array)$k)['kaznodzieja'] ?? ''));
                if ($full === '') continue;
                $base = self::mowcaBezTytulu($full);
                $key = mb_strtolower($base, 'UTF-8');
                if ($key === '') continue;
                // przy kilku zapisach zostaje ten z tytułem (Pastor/Prezbiter/Dr)
                if (!isset($map[$key]) || (mb_strlen($full) > mb_strlen($map[$key]) && $base !== $full)) $map[$key] = $full;
            }
        }
        return self::$memo[$mk] = $map;
    }

    private static function mowcaBezTytulu(string $s): string
    {
        return trim((string)preg_replace('/^(pastor|prezbiter|dr|ks\.|brat)\.?\s+/iu', '', trim($s)));
    }

    /** Zapis mówcy jak w pozostałych kazaniach: "pastor Zbyszek Tarkowski" / "Zbyszek Tarkowski" -> "Pastor Zbyszek Tarkowski". */
    private static function normalizujMowce(string $s): string
    {
        $s = trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
        if ($s === '') return '';
        $key = mb_strtolower(self::mowcaBezTytulu($s), 'UTF-8');
        $known = self::znaniMowcy();
        if (isset($known[$key])) return $known[$key];
        if (preg_match('/^(pastor|prezbiter|dr)\.?\s+(.+)$/iu', $s, $m)) {
            $role = mb_strtolower($m[1], 'UTF-8');
            $role = $role === 'dr' ? 'Dr' : mb_strtoupper(mb_substr($role, 0, 1, 'UTF-8'), 'UTF-8') . mb_substr($role, 1, null, 'UTF-8');
            return $role . ' ' . trim($m[2]);
        }
        return $s;
    }

    /**
     * Tytuł filmu z YouTube/podcastu: "Kwestia życia #5 - Co jest niezbędne…? - pastor Zbyszek Tarkowski".
     * Zwraca [czysty tytuł, mówca, numer odcinka|null]. Prefiks serii zdejmujemy tylko, gdy po nim jest numer
     * albo myślnik; końcówkę z mówcą tylko, gdy to znany mówca albo ma tytuł (pastor/prezbiter/dr).
     */
    private static function rozbijTytulAuto(string $title, string $seriesTitle): array
    {
        $t = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);
        $num = null;
        $st = trim($seriesTitle);
        if ($st !== '' && mb_stripos($t, $st, 0, 'UTF-8') === 0) {
            $rest = mb_substr($t, mb_strlen($st, 'UTF-8'), null, 'UTF-8');
            if (preg_match('/^\s*(?:[-–—:]\s*)?#\s*(\d+)\s*(?:[-–—:]\s*|\s+|$)(.*)$/us', $rest, $m)
                || preg_match('/^\s*(\d{1,3})\s*(?:[-–—:]\s*|\s*$)(.*)$/us', $rest, $m)
                || preg_match('/^\s*[-–—:|]\s*(?:#\s*(\d+)\s*[-–—:]?\s*)?(.+)$/us', $rest, $m)) {
                if (($m[1] ?? '') !== '' && ctype_digit($m[1])) $num = (int)$m[1];
                $cand = trim($m[2] ?? '');
                if ($cand !== '') $t = $cand;
            }
        } elseif (preg_match('/^#\s*(\d+)\s*[-–—:]\s*(.+)$/us', $t, $m)) {
            $num = (int)$m[1];
            $t = trim($m[2]);
        }
        // "#1 Bóg nie jest odległy" na początku
        if (preg_match('/^#\s*(\d+)\s+(.+)$/us', $t, $m)) {
            if ($num === null) $num = (int)$m[1];
            $t = trim($m[2]);
        }
        $speaker = '';
        if (preg_match('/^(.+?)\s+[-–—]\s+([^-–—]+?)\s*$/us', $t, $m)) {
            $tail = trim($m[2]);
            $hasRole = (bool)preg_match('/^(pastor|prezbiter|dr)\.?\s+/iu', $tail);
            $known = self::znaniMowcy();
            $isKnown = isset($known[mb_strtolower(self::mowcaBezTytulu($tail), 'UTF-8')]);
            $words = preg_split('/\s+/u', self::mowcaBezTytulu($tail)) ?: [];
            if (($hasRole || $isKnown) && count($words) >= 2 && count($words) <= 4 && trim($m[1]) !== '') {
                $speaker = self::normalizujMowce($tail);
                $t = trim($m[1]);
            }
        }
        return [$t, $speaker, $num];
    }

    /** Grafika odcinka z podcastu, zmniejszona do 800×800 i zapisana w images/sch-podcast (katalog publiczny, poza Gitem). */
    private static function podcastThumbLokalnie(string $url): string
    {
        $url = trim($url);
        if (!preg_match('~^https://[a-z0-9.-]+\.cloudfront\.net/[^\s]+\.(?:jpe?g|png|webp)(?:\?[^\s]*)?$~i', $url)) return '';
        $root = GRAV_ROOT . '/images/sch-podcast';
        $name = 'p-' . substr(sha1($url), 0, 16) . '.jpg';
        $path = $root . '/' . $name;
        $base = rtrim((string)self::grav()['uri']->rootUrl(false), '/');
        if (is_file($path) && filesize($path) > 1000) return $base . '/images/sch-podcast/' . $name . '?v=' . filemtime($path);
        $fail = $root . '/' . $name . '.fail';
        if (is_file($fail) && time() - (int)filemtime($fail) < 3600) return '';
        if (!is_dir($root) && !@mkdir($root, 0775, true)) return '';
        $bin = self::httpGet($url, 6);
        $src = $bin ? @imagecreatefromstring($bin) : false;
        if (!$src) { @touch($fail); return ''; }
        $w = imagesx($src); $h = imagesy($src);
        $side = min($w, $h);
        $dst = imagecreatetruecolor(800, 800);
        imagecopyresampled($dst, $src, 0, 0, (int)(($w - $side) / 2), (int)(($h - $side) / 2), 800, 800, $side, $side);
        $tmp = $path . '.tmp' . getmypid();
        $ok = imagejpeg($dst, $tmp, 84);
        imagedestroy($src); imagedestroy($dst);
        if (!$ok || !@rename($tmp, $path)) { @unlink($tmp); @touch($fail); return ''; }
        @unlink($fail);
        return $base . '/images/sch-podcast/' . $name . '?v=' . filemtime($path);
    }

    /** Dopasowanie kazania do odcinka podcastu po tytule (dokładne albo zawieranie, tylko jednoznaczne). */
    /** Zapas, gdy tytuły się nie zgadzają (np. „Nabożeństwo niedzielne, 20.12.2026”): jedyny odcinek z tą samą datą (±1 dzień). */
    private static function dopasujPodcastData(string $date, array $eps): ?array
    {
        $t = $date !== '' ? strtotime($date) : false;
        if (!$t) return null;
        $hits = [];
        foreach ($eps as $e) {
            $d = !empty($e['date']) ? strtotime((string)$e['date']) : false;
            if ($d && abs($d - $t) <= 86400) $hits[] = $e;
        }
        return count($hits) === 1 ? $hits[0] : null;
    }

    private static function dopasujPodcast(string $title, array $eps, array $byNorm): ?array
    {
        $norm = self::normTytulAudio($title);
        if ($norm === '') return null;
        if (isset($byNorm[$norm]) && count($byNorm[$norm]) === 1) return $byNorm[$norm][0];
        $cands = [];
        foreach ($eps as $e) {
            $pn = (string)($e['norm'] ?? '');
            if ($pn === '' || mb_strlen($norm) < 18) continue;
            if (str_contains($pn, $norm) || str_contains($norm, $pn)) $cands[] = $e;
        }
        return count($cands) === 1 ? $cands[0] : null;
    }

    /**
     * Kazania dołączone automatycznie z playlisty YouTube: czysty tytuł (bez nazwy serii, numeru i mówcy),
     * mówca w polu mówcy, miniatura w stylu pozostałych odcinków serii (grafika odcinka z podcastu,
     * jeśli ręczne odcinki serii mają takie grafiki k-ep-*).
     */
    private static function uporzadkujAutoKazania(array &$sermons, string $seriesTitle, bool $seriaMaGrafikiPodcastu): void
    {
        $auto = false;
        foreach ($sermons as $s) if (!empty($s['auto'])) { $auto = true; break; }
        if (!$auto) return;
        $eps = self::podcastEpisodes();
        $byNorm = [];
        foreach ($eps as $e) {
            $n = (string)($e['norm'] ?? '');
            if ($n !== '') $byNorm[$n][] = $e;
        }
        $used = [];
        foreach ($sermons as $s) if (empty($s['auto'])) $used[(int)$s['n']] = true;
        foreach ($sermons as &$s) {
            if (empty($s['auto'])) continue;
            $raw = (string)($s['title'] ?? '');
            [$clean, $speaker, $num] = self::rozbijTytulAuto($raw, $seriesTitle);
            $hit = $eps ? self::dopasujPodcast($raw, $eps, $byNorm) : null;
            if ($speaker === '' && $hit) {
                [, $ps] = self::rozbijTytulAuto((string)$hit['title'], $seriesTitle);
                $speaker = $ps;
            }
            if ($clean !== '') $s['title'] = $clean;
            if (trim((string)($s['preacher'] ?? '')) === '' && $speaker !== '') $s['preacher'] = $speaker;
            if ($num !== null && $num > 0 && $num !== (int)$s['n'] && empty($used[$num])) {
                $s['n'] = $num;
            }
            $used[(int)$s['n']] = true;
            if ($seriaMaGrafikiPodcastu && $hit && !empty($hit['img']) && str_contains((string)($s['thumb'] ?? ''), 'i.ytimg.com')) {
                $local = self::podcastThumbLokalnie((string)$hit['img']);
                if ($local !== '') $s['thumb'] = $local;
            }
        }
        unset($s);
    }

    /* ---------- t443u: tytuły kazań zamiast „Nabożeństwo niedzielne, DD.MM.RRRR” + korekty z panelu ---------- */

    /** Ogólny tytuł transmisji (bez tytułu kazania), np. „Nabożeństwo niedzielne, 20.12.2026”. */
    public static function tytulOgolny(string $t): bool
    {
        $t = trim($t);
        return $t === '' || (bool)preg_match('/^(nabożeństwo|nabozenstwo|transmisja|niedziela)\b[^#]{0,40}?\d{1,2}[.\/-]\d{1,2}[.\/-]\d{2,4}\s*$/iu', $t);
    }

    /** Kandydat na tytuł kazania z pierwszej linii opisu YouTube / tytułu odcinka podcastu: „Seria #2 - Tytuł - pastor X”. */
    private static function kandydatTytulu(string $line, string $seriesTitle): ?array
    {
        $line = trim(html_entity_decode(strip_tags($line), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $line = trim((string)preg_replace('/\s+/u', ' ', $line));
        if ($line === '' || mb_strlen($line) > 140 || self::tytulOgolny($line)) return null;
        $st = trim($seriesTitle);
        $wzor = ($st !== '' && mb_stripos($line, $st) === 0) || preg_match('/#\s*\d+\s*[-–—:]/u', $line);
        // zwykłe zdanie z opisu (bez wzoru „Seria #N - …”) bierzemy tylko, gdy jest krótkie i nie kończy się kropką
        if (!$wzor && (mb_strlen($line) > 90 || preg_match('/[.!]\s*$/u', $line))) return null;
        [$clean, $speaker, $num] = self::rozbijTytulAuto($line, $seriesTitle);
        if ($clean === '' || self::tytulOgolny($clean) || ($st !== '' && mb_strtolower($clean) === mb_strtolower($st))) return null;
        return [$clean, $speaker, $num];
    }

    private static ?array $korekty = null;
    /**
     * Numer części w serii. Automatycznie według daty kazania (najstarsze = cz. 1; przy tej samej dacie według n).
     * Ręcznie: pole „czesc” przy kazaniu wpisanym w serii albo „czesc” w korektach (panel → Tytuły kazań i serii).
     * „Nauczanie bez serii” nie dostaje numeru (czesc = 0). n zostaje bez zmian, bo jest identyfikatorem kazania (odtwarzacz, linki).
     */
    private static function numerujCzesci(array &$sermons, string $slug, string $kind): void
    {
        $K = self::korekty()['kazania'];
        $poj = $kind === 'pojedyncze';
        $idx = array_keys($sermons);
        usort($idx, function ($a, $b) use ($sermons) {
            $da = (string)($sermons[$a]['date'] ?? ''); $db = (string)($sermons[$b]['date'] ?? '');
            if ($da === '') $da = '9999'; if ($db === '') $db = '9999';
            return strcmp($da, $db) ?: (((int)($sermons[$a]['n'] ?? 0)) <=> ((int)($sermons[$b]['n'] ?? 0)));
        });
        $k = 0;
        foreach ($idx as $i) {
            $k++;
            $s = &$sermons[$i];
            $s['czescAuto'] = $poj ? 0 : $k;
            $reczna = (int)($s['czescReczna'] ?? 0);
            $kk = $K[self::kluczKazania($slug, $s)] ?? null;
            if (is_array($kk) && (int)($kk['czesc'] ?? 0) > 0) $reczna = (int)$kk['czesc'];
            $s['czescReczna'] = $poj ? 0 : $reczna;
            $s['czesc'] = $poj ? 0 : ($reczna > 0 ? $reczna : $k);
            unset($s);
        }
    }

    public static function korektyPlik(): string
    {
        $dir = self::grav()['locator']->findResource('user://data', true) . '/redakcja';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return $dir . '/kazania-korekty.json';
    }
    public static function korekty(): array
    {
        if (self::$korekty !== null) return self::$korekty;
        $f = self::korektyPlik();
        $d = is_file($f) ? json_decode((string)@file_get_contents($f), true) : null;
        $d = is_array($d) ? $d : [];
        return self::$korekty = ['kazania' => (array)($d['kazania'] ?? []), 'serie' => (array)($d['serie'] ?? [])];
    }
    public static function zapiszKorekty(array $k): bool
    {
        self::$korekty = null; self::$memo = [];
        return @file_put_contents(self::korektyPlik(), json_encode(['kazania' => (object)($k['kazania'] ?? []), 'serie' => (object)($k['serie'] ?? [])], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) !== false;
    }
    public static function kluczKazania(string $slug, array $s): string
    {
        $v = (string)($s['video'] ?? '');
        return $v !== '' ? $v : ($slug . '#' . (int)($s['nAuto'] ?? $s['n'] ?? 0) . '#' . (string)($s['date'] ?? ''));
    }
    public static function korektaSerii(string $slug, string $title): string
    {
        $n = trim((string)(self::korekty()['serie'][$slug] ?? ''));
        return $n !== '' ? $n : $title;
    }

    /**
     * Kolejność: korekta z panelu → tytuł z YouTube/Spotify (gdy tytuł filmu jest ogólny: pierwsza linia opisu,
     * potem odcinek podcastu z tej samej daty) → zapas „Nabożeństwo niedzielne, DD.MM.RRRR”.
     * titleAuto / nAuto = to, co wykryto automatycznie (podpowiedź w panelu).
     */
    private static function tytulyKazan(array &$sermons, string $slug, string $seriesTitle, array $ytRaw, bool $fetch): void
    {
        $K = self::korekty()['kazania'];
        $eps = null;
        $poTytule = [];
        $byNormP = null;
        // inne filmy z kanału o tym samym ogólnym tytule (np. pełna transmisja z opisem „Seria #N - Tytuł”, a w playliście skrócony upload z akapitem)
        $kanOp = self::youtubeKanalOpisy();
        foreach (self::youtubeKanalTytuly() as $kv => $kt) {
            if ($kt === '' || !self::tytulOgolny($kt) || empty($kanOp[$kv])) continue;
            $first = (string)((preg_split('/\R/u', trim(html_entity_decode(strip_tags((string)$kanOp[$kv]), ENT_QUOTES | ENT_HTML5, 'UTF-8'))) ?: [''])[0]);
            $c = self::kandydatTytulu($first, $seriesTitle);
            if ($c) $poTytule[mb_strtolower(trim($kt))] ??= $c;
        }
        // ten sam ogólny tytuł (np. drugi upload tego samego nabożeństwa) → tytuł znaleziony przy innym filmie
        for ($pass = 0; $pass < 2; $pass++)
        foreach ($sermons as &$s) {
            $t = (string)($s['title'] ?? '');
            if ($pass === 1) {
                if (!empty($s['_bezTytulu']) && isset($poTytule[$s['_bezTytulu']])) {
                    [$clean, $speaker, $num] = $poTytule[$s['_bezTytulu']];
                    $s['title'] = $clean; $s['titleAuto'] = $clean;
                    if (trim((string)($s['preacher'] ?? '')) === '' && $speaker !== '') $s['preacher'] = $speaker;
                    if ($num !== null && $num > 0 && !empty($s['auto'])) { $s['n'] = $num; $s['nAuto'] = $num; }
                    $k = $K[self::kluczKazania($slug, $s)] ?? null;
                    if (is_array($k)) {
                        if (trim((string)($k['tytul'] ?? '')) !== '') $s['title'] = trim((string)$k['tytul']);
                        if ((int)($k['nr'] ?? 0) > 0) $s['n'] = (int)$k['nr'];
                        $s['korekta'] = true;
                        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($k['data'] ?? ''))) { $s['date'] = (string)$k['data']; $s['dateText'] = self::dataPl($s['date']); }
                    }
                }
                unset($s['_bezTytulu']);
                continue;
            }
            // t450: data kazania = data nabożeństwa z tytułu („Nabożeństwo niedzielne, 20.12.2026”), a nie data wrzucenia filmu
            if (preg_match('~(\d{1,2})[./-](\d{1,2})[./-](\d{4})~', $t, $dm) && checkdate((int)$dm[2], (int)$dm[1], (int)$dm[3])
                && (!empty($s['auto']) || ($s['date'] ?? '') === '')) {
                $dN = sprintf('%04d-%02d-%02d', $dm[3], $dm[2], $dm[1]);
                if ($dN !== (string)($s['date'] ?? '')) { $s['datePub'] = (string)($s['date'] ?? ''); $s['date'] = $dN; $s['dateText'] = self::dataPl($dN); }
            }
            if (self::tytulOgolny($t)) {
                $cand = null;
                $vid = (string)($s['video'] ?? '');
                $raw = $vid !== '' ? ($ytRaw[$vid] ?? '') : '';
                if ($raw === '' && $vid !== '' && $fetch) $raw = self::youtubeVideoOpis($vid, false, true, 3);
                if ($raw === '' && $vid !== '' && !$fetch) $raw = (string)((self::ytOpisyLoad()[$vid] ?? [])['opis'] ?? '');
                if ($raw !== '') {
                    $txt = html_entity_decode(strip_tags((string)(preg_replace('~<br\s*/?>~i', "\n", $raw) ?? $raw)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    $first = (string)((preg_split('/\R/u', trim($txt)) ?: [''])[0]);
                    $cand = self::kandydatTytulu($first, $seriesTitle);
                }
                $dTyt = preg_match('~(\d{1,2})[./-](\d{1,2})[./-](\d{4})~', $t, $mm) ? sprintf('%04d-%02d-%02d', $mm[3], $mm[2], $mm[1]) : '';
                if (!$cand && $fetch && ($s['date'] ?? '') !== '') {
                    $eps ??= self::podcastEpisodes();
                    $hit = $eps ? self::dopasujPodcastData((string)$s['date'], $eps) : null;
                    if ((!$hit || !self::kandydatTytulu((string)($hit['title'] ?? ''), $seriesTitle)) && $dTyt !== '' && $dTyt !== (string)$s['date'] && $eps) $hit = self::dopasujPodcastData($dTyt, $eps);
                    if ($hit) $cand = self::kandydatTytulu((string)($hit['title'] ?? ''), $seriesTitle);
                }
                if ($cand && $t !== '') $poTytule[mb_strtolower(trim($t))] ??= $cand;
                if (!$cand && $t !== '') $s['_bezTytulu'] = mb_strtolower(trim($t));
                if ($cand) {
                    [$clean, $speaker, $num] = $cand;
                    $s['title'] = $clean;
                    if (trim((string)($s['preacher'] ?? '')) === '' && $speaker !== '') $s['preacher'] = $speaker;
                    if ($num !== null && $num > 0 && !empty($s['auto'])) $s['n'] = $num;
                } elseif ($t === '' && ($s['date'] ?? '') !== '') {
                    $s['title'] = 'Nabożeństwo niedzielne, ' . date('d.m.Y', strtotime((string)$s['date']));
                }
            }
            // film wrzucony po niedzieli: data nabożeństwa z odcinka Spotify o tym samym tytule (1–3 dni wcześniej)
            if (!empty($s['auto']) && empty($s['datePub']) && ($s['date'] ?? '') !== '' && !self::tytulOgolny((string)$s['title'])) {
                if ($byNormP === null) { $eps ??= self::podcastEpisodes(); $byNormP = []; foreach ((array)$eps as $e) if (($e['norm'] ?? '') !== '') $byNormP[$e['norm']][] = $e; }
                $hit = $eps ? (self::dopasujPodcast((string)$s['title'], $eps, $byNormP) ?: self::dopasujPodcast($seriesTitle . ' ' . (string)$s['title'], $eps, $byNormP)) : null;
                $dP = $hit && !empty($hit['date']) ? date('Y-m-d', strtotime((string)$hit['date'])) : '';
                $diff = $dP !== '' ? (strtotime((string)$s['date']) - strtotime($dP)) / 86400 : 0;
                if ($diff >= 1 && $diff <= 3) { $s['datePub'] = (string)$s['date']; $s['date'] = $dP; $s['dateText'] = self::dataPl($dP); }
            }
            $s['titleAuto'] = (string)$s['title'];
            $s['nAuto'] = (int)($s['n'] ?? 0);
            $s['dateAuto'] = (string)($s['date'] ?? '');
            $k = $K[self::kluczKazania($slug, $s)] ?? null;
            if (is_array($k)) {
                if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($k['data'] ?? ''))) { $s['date'] = (string)$k['data']; $s['dateText'] = self::dataPl($s['date']); }
                if (trim((string)($k['tytul'] ?? '')) !== '') $s['title'] = trim((string)$k['tytul']);
                if ((int)($k['nr'] ?? 0) > 0) $s['n'] = (int)$k['nr'];
                $s['korekta'] = true;
            }
        }
        unset($s);
    }


    private static function pluralPl(int $n, string $a, string $b, string $c): string
    {
        if ($n === 1) return $a;
        return (2 <= $n % 10 && $n % 10 <= 4 && !(12 <= $n % 100 && $n % 100 <= 14)) ? $b : $c;
    }

    /** "Pastor A, Pastor B i Pastor C" */
    private static function listaNazw(array $xs): string
    {
        $xs = array_values($xs);
        if (!$xs) return '';
        if (count($xs) === 1) return $xs[0];
        $last = array_pop($xs);
        return implode(', ', $xs) . ' i ' . $last;
    }

    /**
     * Opis serii złożony z danych kazań – ten sam wzór, którym powstały opisy z `opis_auto: true`:
     * "5 kazań wygłoszonych od 8 listopada do 7 grudnia 2026. Głoszą: … . Tematy kolejnych kazań: …"
     * Zwraca [opis, dymek] albo null (brak dat / zbiór „Nauczanie bez serii”).
     */
    private static function opisAutoSerii(array $sermons, string $kind): ?array
    {
        if ($kind === 'pojedyncze' || !$sermons) return null;
        $items = $sermons;
        usort($items, fn($a, $b) => strcmp((string)$a['date'], (string)$b['date']) ?: ((int)$a['n'] <=> (int)$b['n']));
        $dated = array_values(array_filter($items, fn($s) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$s['date'])));
        if (!$dated) return null;
        $first = (string)$dated[0]['date'];
        $last = (string)$dated[count($dated) - 1]['date'];
        $n = count($items);
        $cnt = [];
        foreach ($items as $s) {
            $sp = trim((string)($s['preacher'] ?? ''));
            if ($sp !== '') $cnt[$sp] = ($cnt[$sp] ?? 0) + 1;
        }
        arsort($cnt, SORT_NUMERIC); // stabilne: przy remisie zostaje kolejność wystąpień
        $spk = array_keys($cnt);
        $dm = fn(string $d) => (int)substr($d, 8, 2) . ' ' . self::MIES_D[(int)substr($d, 5, 2) - 1];
        $dpl = fn(string $d) => $dm($d) . ' ' . substr($d, 0, 4);
        if ($first === $last) $per = $dpl($first);
        elseif (substr($first, 0, 4) !== substr($last, 0, 4)) $per = $dpl($first) . ' do ' . $dpl($last);
        else $per = $dm($first) . ' do ' . $dpl($last);
        $opis = $n . ' ' . self::pluralPl($n, 'kazanie', 'kazania', 'kazań') . ' wygłoszone ' . ($first === $last ? 'w dniu ' . $dpl($first) : 'od ' . $per) . '.';
        if ($spk) $opis .= ' Głoszą: ' . self::listaNazw(array_slice($spk, 0, 6)) . (count($spk) > 6 ? ' i inni' : '') . '.';
        $titled = [];
        foreach ($items as $s) {
            $t = trim((string)($s['title'] ?? ''));
            if ($t !== '' && !preg_match('/^Część \d+$/u', $t)) $titled[] = $t;
        }
        if ($titled) {
            $shown = array_slice($titled, 0, 8);
            $tem = implode('; ', $shown) . (count($titled) > 8 ? '…' : '');
            $lastCh = mb_substr($tem, -1, 1, 'UTF-8');
            $opis .= ' Tematy kolejnych kazań: ' . $tem . (in_array($lastCh, ['.', '?', '!', '…'], true) ? '' : '.');
        }
        $fy = substr($first, 0, 4); $ly = substr($last, 0, 4);
        $dymek = $n . ' ' . self::pluralPl($n, 'kazanie', 'kazania', 'kazań') . ', ' . ($fy === $ly ? $fy : $fy . '–' . $ly) . '.'
            . ($spk ? ' Głoszą: ' . self::listaNazw(array_slice($spk, 0, 3)) . (count($spk) > 3 ? ' i inni' : '') . '.' : '');
        return [$opis, $dymek];
    }

    private static function normOpis(string $s): string
    {
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $s = str_replace("\u{00A0}", ' ', $s);
        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    /** Dopina audio, czas i opis z podcastu (Spotify/Anchor RSS) do kazań, które ich nie mają. Tylko jednoznaczne dopasowanie tytułu. */
    private static function dopnijAudioZPodcastu(array &$sermons, string $seriesTitle = ''): void
    {
        $need = false;
        foreach ($sermons as $s) {
            if ((trim((string)($s['audio'] ?? '')) === '' || trim((string)($s['opis'] ?? '')) === '') && trim((string)($s['title'] ?? '')) !== '') { $need = true; break; }
        }
        if (!$need) return;
        $eps = self::podcastEpisodes();
        if (!$eps) return;
        $byNorm = [];
        foreach ($eps as $e) {
            $n = (string)($e['norm'] ?? '');
            if ($n === '') continue;
            $byNorm[$n][] = $e;
        }
        foreach ($sermons as &$s) {
            $needAudio = trim((string)($s['audio'] ?? '')) === '';
            $needOpis = trim((string)($s['opis'] ?? '')) === '';
            if (!$needAudio && !$needOpis) continue;
            $hit = self::dopasujPodcast((string)($s['title'] ?? ''), $eps, $byNorm);
            if (!$hit && $seriesTitle !== '') {
                $hit = self::dopasujPodcast($seriesTitle . ' ' . (string)($s['title'] ?? ''), $eps, $byNorm);
            }
            if (!$hit) $hit = self::dopasujPodcastData((string)($s['date'] ?? ''), $eps);
            if (!$hit) continue;
            if ($needAudio) {
                $s['audio'] = (string)$hit['audio'];
                if (trim((string)($s['dur'] ?? '')) === '' && trim((string)($hit['dur'] ?? '')) !== '') {
                    $s['dur'] = self::durKrotki((string)$hit['dur']);
                }
            }
            if ($needOpis && !empty($hit['opis'])) {
                $od = self::opisZOpisuYouTube((string)$hit['opis'], $seriesTitle, (string)($s['title'] ?? ''));
                if ($od !== '') $s['opis'] = $od;
            }
        }
        unset($s);
    }

    /** Adres pliku audio (enclosure mp3/m4a z podcastu albo stary mp3). */
    private static function audioUrl(string $url): string
    {
        if ($url === '') return '';
        if (preg_match('~\.(?:mp3|m4a)(?:$|\?)~i', $url) || str_contains($url, 'd3ctxlq1ktw2nl.cloudfront.net') || (str_contains($url, 'anchor.fm/') && str_contains($url, '/play/'))) return self::audioFinal($url);
        return '';
    }

    /**
     * Ostateczny adres pliku: adresy anchor.fm/…/play/ID/<zakodowany adres mp3> tylko przekierowują (302) na ten zakodowany adres,
     * a blokery śledzenia (np. Brave Shields) potrafią taki adres zatrzymać. Gramy więc bezpośrednio z https://…cloudfront.net/….mp3.
     */
    public static function audioFinal(string $url): string
    {
        $url = trim($url);
        if (preg_match('~^https?://(?:www\.)?anchor\.fm/s/[^/]+/podcast/play/\d+/(https?%3A%2F%2F[^/?#]+)~i', $url, $m)) {
            $d = rawurldecode($m[1]);
            if (preg_match('~^https://[a-z0-9.-]+/[^\s]+\.(?:mp3|m4a)(?:\?[^\s]*)?$~i', $d)) return $d;
        }
        return preg_replace('~^http://(?=[^/]*cloudfront\.net/)~i', 'https://', $url);
    }

    private static function lines($v): array
    {
        if (is_array($v)) return array_values(array_filter(array_map('trim', $v), 'strlen'));
        return array_values(array_filter(array_map('trim', preg_split('/\r\n|\n|\r/', (string)$v)), 'strlen'));
    }

    /** Czy pokazywać kazania tylko audio (mp3, Apple, Spotify). Domyślnie nie — tylko filmy z YouTube. */
    public static function pokazAudio(): bool
    {
        return (bool)self::grav()['config']->get('themes.schpulawska.nauczanie.pokaz_audio', false);
    }

    /** Widoczność kazania: ukryj=true chowa zawsze; pokaz_audio=true na kazaniu pokazuje je mimo globalnego wyłączenia. */
    public static function kazanieWidoczne(array $s, ?bool $pokazAudio = null): bool
    {
        if (!empty($s['ukryj'])) return false;
        if (!empty($s['pokaz_audio'])) return true;
        $pokazAudio ??= self::pokazAudio();
        if ($pokazAudio) return true;
        return ($s['kind'] ?? '') === 'video';
    }

    /** Wszystkie serie widoczne w lokalizacji, w formacie używanym przez skrypty Nauczania (window.SCH_SERIES). */
    /** Kolory slajdu z koloru dominującego okładki: z `okladka_kolor` w danych serii, a gdy go brak (nowa okładka) – liczone i zapamiętane. */
    private static function kolorOkladki($p, array $h): ?array
    {
        $okl = trim((string)($h['okladka'] ?? ''));
        if ($okl === '') return null;
        $dom = (string)($h['okladka_kolor'] ?? '');
        if (!Kolor::jestHex($dom)) {
            $plik = $p->path() . '/' . basename($okl);
            if (!is_file($plik)) return null;
            $dir = self::grav()['locator']->findResource('user://data', true) . '/okladki-kolory';
            $cf = $dir . '/' . md5($plik) . '.json';
            $sig = filesize($plik) . ':' . filemtime($plik);
            $c = is_file($cf) ? json_decode((string)file_get_contents($cf), true) : null;
            if (is_array($c) && ($c['sig'] ?? '') === $sig && Kolor::jestHex($c['dom'] ?? '')) $dom = $c['dom'];
            else {
                $dom = (string)Kolor::dominanta($plik);
                if (!Kolor::jestHex($dom)) return null;
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                @file_put_contents($cf, json_encode(['sig' => $sig, 'dom' => $dom]));
            }
        }
        return Kolor::tlo($dom);
    }

    public static function serie(string $key, bool $abs = false, bool $fetch = true): array
    {
        $mk = "ser:$key:" . (int)$abs . (int)$fetch;
        if (isset(self::$memo[$mk])) return self::$memo[$mk];
        $out = [];
        $serPages = self::items('kazania');
        $maxDate = function ($p): string {
            $h = (array)$p->header();
            $mx = '';
            foreach ((array)($h['kazania'] ?? []) as $k) {
                $d = (string)(((array)$k)['data'] ?? '');
                if ($d > $mx) $mx = $d;
            }
            return $mx ?: sprintf('%04d-00-00', (int)($h['rok'] ?? 0));
        };
        usort($serPages, fn($a, $b) => strcmp($maxDate($b), $maxDate($a)));
        foreach ($serPages as $p) {
            $h = (array)$p->header();
            $g = (string)($h['gdzie'] ?? 'razem');
            if (!self::visible($g, $key)) continue;
            $playlist = trim((string)($h['playlista'] ?? ''));
            $manual = (array)($h['kazania'] ?? []);
            $sermons = [];
            $byVid = [];
            foreach (array_values($manual) as $i => $k) {
                $k = (array)$k;
                $url = (string)($k['link'] ?? '');
                $vid = self::ytId($url) ?: preg_replace('~[^A-Za-z0-9_-]~', '', (string)($k['youtube'] ?? ''));
                if (strlen($vid) !== 11) $vid = self::ytId($url);
                $audio = self::audioFinal(trim((string)($k['audio'] ?? '')));
                if ($audio === '') $audio = self::audioUrl($url);
                $date = !empty($k['data']) ? date('Y-m-d', strtotime((string)$k['data'])) : '';
                $thumb = !empty($k['miniatura']) ? self::img($p, $k['miniatura'], null, $abs) : ($vid ? "https://i.ytimg.com/vi/$vid/hqdefault.jpg" : '');
                $s = [
                    'title' => (string)($k['tytul'] ?? ''),
                    'preacher' => (string)($k['kaznodzieja'] ?? ''),
                    'date' => $date,
                    'dateText' => $date ? self::dataPl($date) : (string)($k['data_tekst'] ?? ''),
                    'passage' => (string)($k['fragment'] ?? ''),
                    'dur' => (string)($k['czas'] ?? ''),
                    'n' => (int)($k['nr'] ?? ($i + 1)),
                    'thumb' => $thumb,
                    'kind' => $vid ? 'video' : (preg_match('~(?:open\.)?spotify\.com/(?:episode|show)~i', $url) ? 'spotify' : (preg_match('~(?:podcasts\.apple\.com|itunes\.apple\.com)~i', $url) ? 'apple' : ($audio || preg_match('~\.mp3($|\?)~i', $url) || str_contains($url, 'anchor.fm/') || str_contains($url, 'd3ctxlq1ktw2nl.cloudfront.net') ? 'audio' : ($url ? 'link' : 'none')))),
                    'url' => $vid ? ('https://www.youtube.com/watch?v=' . $vid) : ($url ?: '#'),
                    'video' => $vid,
                    'audio' => $audio,
                    'opis' => (string)($k['opis'] ?? ''),
                    'fragmenty' => self::lines($k['cytaty'] ?? []),
                    'opisSample' => !empty($k['przyklad']),
                    'fragmentySample' => !empty($k['przyklad']),
                    'ukryj' => !empty($k['ukryj']),
                    'pokaz_audio' => !empty($k['pokaz_audio']),
                    'czescReczna' => (int)($k['czesc'] ?? 0),
                ];
                $sermons[] = $s;
                if ($vid) $byVid[$vid] = count($sermons) - 1;
            }
            // automatycznie: filmy z playlisty YouTube (uzupełniają listę; wpis ręczny z tym samym filmem ma pierwszeństwo)
            $auto = 0;
            $plChecked = [];
            $ytRaw = [];
            if ($fetch && $playlist !== '' && !empty($h['pobieraj_z_youtube'] ?? true)) {
                $vids = self::youtubePlaylist($playlist);
                $n = count($sermons);
                foreach (array_reverse($vids) as $v) {
                    $plChecked[(string)$v['video']] = true;
                    if (!empty($v['opis'])) $ytRaw[(string)$v['video']] = (string)$v['opis'];
                    if (isset($byVid[$v['video']])) {
                        $s = &$sermons[$byVid[$v['video']]];
                        if ($s['title'] === '') $s['title'] = $v['tytul'];
                        if ($s['date'] === '' && $v['data']) { $s['date'] = $v['data']; $s['dateText'] = self::dataPl($v['data']); }
                        if ($s['opis'] === '' && $v['opis']) $s['opis'] = self::opisZOpisuYouTube((string)$v['opis'], (string)$p->title(), (string)$v['tytul']);
                        unset($s);
                        continue;
                    }
                    $n++; $auto++;
                    $sermons[] = [
                        'title' => $v['tytul'], 'preacher' => (string)($h['kaznodzieja_domyslny'] ?? ''), 'date' => $v['data'], 'dateText' => self::dataPl($v['data']),
                        'passage' => '', 'dur' => '', 'n' => $n, 'thumb' => 'https://i.ytimg.com/vi/' . $v['video'] . '/hqdefault.jpg',
                        'kind' => 'video', 'url' => 'https://www.youtube.com/watch?v=' . $v['video'], 'video' => $v['video'], 'audio' => '',
                        'opis' => self::opisZOpisuYouTube((string)$v['opis'], (string)$p->title(), (string)$v['tytul']),
                        'fragmenty' => [], 'opisSample' => false, 'fragmentySample' => false, 'auto' => true,
                    ];
                }
            }
            // Dla kazań z linkiem YouTube spoza playlisty (bez ręcznego opisu) dociągamy opis filmu (od najnowszych, z cache + małym budżetem na żądanie).
            if ($fetch) {
                for ($si = count($sermons) - 1; $si >= 0; $si--) {
                    $vid = (string)($sermons[$si]['video'] ?? '');
                    if ($vid === '' || trim((string)($sermons[$si]['opis'] ?? '')) !== '') continue;
                    $raw = self::youtubeVideoOpis($vid, false, true, 3);
                    if ($raw !== '') {
                        $od = self::opisZOpisuYouTube($raw, (string)$p->title(), (string)($sermons[$si]['title'] ?? ''));
                        if ($od !== '') $sermons[$si]['opis'] = $od;
                    }
                }
            }
            // Nowe kazania z playlisty YouTube nie mają pola audio w pliku serii.
            // Jeśli w RSS podcastu (Spotify/Anchor) jest odcinek o tym samym tytule, dopinamy nagranie i opis automatycznie.
            self::dopnijAudioZPodcastu($sermons, (string)$p->title());
            // ...ani czystego tytułu, mówcy i grafiki odcinka: porządkujemy je tak jak wpisy ręczne.
            $kep = 0; $zMiniatura = 0;
            foreach ($manual as $k) {
                $mn = basename((string)(((array)$k)['miniatura'] ?? ''));
                if ($mn === '') continue;
                $zMiniatura++;
                if (str_starts_with($mn, 'k-ep-')) $kep++;
            }
            self::uporzadkujAutoKazania($sermons, (string)$p->title(), $kep > 0 && $kep * 2 >= $zMiniatura);
            self::tytulyKazan($sermons, $p->slug(), (string)$p->title(), $ytRaw, $fetch);
            $pokazAudio = self::pokazAudio();
            $sermons = array_values(array_filter($sermons, fn($s) => self::kazanieWidoczne($s, $pokazAudio)));
            if (!$sermons) continue;

            $speakers = [];
            $passages = [];
            $latest = '';
            foreach ($sermons as $s) {
                if ($s['preacher'] !== '' && !in_array($s['preacher'], $speakers, true)) $speakers[] = $s['preacher'];
                if ($s['passage'] !== '') $passages[] = $s['passage'];
                if ($s['date'] > $latest) $latest = $s['date'];
            }
            $year = (int)($h['rok'] ?? ($latest ? substr($latest, 0, 4) : date('Y')));
            $kind = in_array((string)($h['rodzaj'] ?? 'seria'), ['seria', 'pojedyncze'], true) ? (string)($h['rodzaj'] ?? 'seria') : 'seria';
            $descRaw = (string)($h['opis'] ?? '');
            $dymekRaw = (string)($h['opis_dymek'] ?? '');
            // Opis automatyczny aktualizuje się o nowe kazania, ale tylko dopóki jest dokładnie tym, co daje wzór
            // (dla samych wpisów ręcznych albo dla wszystkich). Opis zmieniony ręcznie w panelu zostaje bez zmian.
            if (!empty($h['opis_auto'])) {
                $manualS = array_values(array_filter($sermons, fn($s) => empty($s['auto'])));
                $gAll = self::opisAutoSerii($sermons, $kind);
                $gMan = self::opisAutoSerii($manualS, $kind);
                if ($gAll) {
                    $stored = self::normOpis($descRaw);
                    if ($stored === self::normOpis($gAll[0]) || ($gMan && $stored === self::normOpis($gMan[0]))) $descRaw = $gAll[0];
                    $storedD = self::normOpis($dymekRaw);
                    if ($storedD === self::normOpis($gAll[1]) || ($gMan && $storedD === self::normOpis($gMan[1]))) $dymekRaw = $gAll[1];
                }
            }
            self::numerujCzesci($sermons, $p->slug(), $kind);
            $out[] = [
                'id' => $p->slug(),
                'title' => self::korektaSerii($p->slug(), (string)$p->title()),
                'titleAuto' => (string)$p->title(),
                'year' => $year,
                // grupy lat liczone dynamicznie: ostatnie 8 lat osobno, starsze razem (nic nie trzeba zmieniać co roku)
                'yearGroup' => $year < ((int)date('Y') - 7) ? 'starsze' : (string)$year,
                'kind' => $kind,
                'descAuto' => !empty($h['opis_auto']),
                'cover' => self::img($p, $h['okladka'] ?? '', null, $abs),
                'coverAuto' => !empty($h['okladka_auto']),
                'kolor' => self::kolorOkladki($p, $h),
                'coverThumb' => self::img($p, $h['okladka'] ?? '', [480, 480], $abs),
                'desc' => self::plainText($descRaw),
                'descHtml' => self::richHtml($descRaw),
                'opis' => self::plainText($dymekRaw !== '' ? $dymekRaw : $descRaw),
                'fragmenty' => self::lines($h['cytaty'] ?? []),
                'opisSample' => !empty($h['opis_przyklad']),
                'fragmentySample' => !empty($h['opis_przyklad']),
                'sample' => !empty($h['przyklad']),
                'current' => !empty($h['aktualna']),
                'playlist' => $playlist !== '' ? $playlist : '#',
                'latest' => $latest,
                'count' => count($sermons),
                'auto' => $auto,
                'speakers' => $speakers,
                'passages' => $passages,
                'sermons' => $sermons,
                'gdzie' => $g,
                'etykieta' => self::scopeLabel($g),
            ];
        }
        // wg najnowszego kazania (seria z ostatnim kazaniem pierwsza); „Nauczanie bez serii” zawsze na końcu
        usort($out, function ($a, $b) {
            $ap = ($a['kind'] ?? '') === 'pojedyncze';
            $bp = ($b['kind'] ?? '') === 'pojedyncze';
            if ($ap !== $bp) return $ap ? 1 : -1;
            return strcmp($b['latest'] ?: (string)$b['year'], $a['latest'] ?: (string)$a['year']);
        });
        return self::$memo[$mk] = $out;
    }

    /**
     * Czyści opis kazania z YouTube albo Spotify/Anchor RSS (pełny opis bez ucinania, bez śmieci HTML).
     * Pomija szablonowe opisy typu „Seria #N - Tytuł\n\nZaprasza pastor X” (powtarzające tytuł i mówcę).
     */
    public static function opisZOpisuYouTube(string $opis, string $seriesTitle, string $sermonTitle = ''): string
    {
        $opis = preg_replace('~<(?:br\s*/?|/p|/div|/li)>~i', ' ', $opis) ?? $opis;
        $opis = html_entity_decode(strip_tags($opis), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = trim(preg_replace('/\s+/u', ' ', $opis) ?? $opis);
        if ($t === '') return '';
        // Anchor RSS potrafi skleić „...wieczne?Zaprasza pastor...” albo „...adresemZaprasza pastor...” bez spacji
        $t = trim((string)preg_replace('/(?:\s+|(?<=[.?!»”")]))zaprasza\b.*$/iu', '', $t));
        $t = trim((string)preg_replace('/(?<=[\p{Ll}])Zaprasza\b.*$/u', '', $t));
        $t = trim((string)preg_replace('/^zaprasza\b.*$/iu', '', $t));
        $seria = trim($seriesTitle);
        if ($seria !== '') {
            $t = trim((string)preg_replace('/^' . preg_quote($seria, '/') . '\s*(?:[-–—:|]\s*)?(?:#\s*\d+\s*)?(?:[-–—:|]\s*)?/iu', '', $t));
        }
        $t = trim((string)preg_replace('/^#\s*\d+\s*(?:[-–—:|]\s*)?/u', '', $t));
        $t = trim($t, " \t-–—:|");
        if ($t === '') return '';
        // zostaje sam tytuł (tytuł filmu na YouTube bywa z końcówką „- pastor X”) – dymek i tak pokazuje tytuł i mówcę
        $nt = self::normTytulAudio($t);
        $nvt = self::normTytulAudio($sermonTitle);
        if ($nt !== '' && $nvt !== '' && ($nt === $nvt || str_starts_with($nvt, $nt . ' ') || str_ends_with($nvt, ' ' . $nt) || str_contains($nvt, ' ' . $nt . ' '))) return '';
        return self::short($t, 4000);
    }

    /** Pobiera opis pojedynczego kazania na żądanie (najpierw YouTube, potem Spotify/Anchor RSS). */
    public static function pobierzOpisKazania(string $ytUrlOrId, string $title = '', string $seriesTitle = '', bool $force = true): array
    {
        $vid = preg_match('/^[A-Za-z0-9_-]{11}$/', trim($ytUrlOrId)) ? trim($ytUrlOrId) : self::ytId($ytUrlOrId);
        if ($vid !== '') {
            $raw = self::youtubeVideoOpis($vid, $force, false, 5);
            if ($raw !== '') {
                $clean = self::opisZOpisuYouTube($raw, $seriesTitle, $title);
                if ($clean !== '') return ['opis' => $clean, 'zrodlo' => 'youtube'];
            }
        }
        if ($title !== '') {
            $eps = self::podcastEpisodes($force);
            if ($eps) {
                $byNorm = [];
                foreach ($eps as $e) {
                    $n = (string)($e['norm'] ?? '');
                    if ($n !== '') $byNorm[$n][] = $e;
                }
                $hit = self::dopasujPodcast($title, $eps, $byNorm);
                if (!$hit && $seriesTitle !== '') $hit = self::dopasujPodcast($seriesTitle . ' ' . $title, $eps, $byNorm);
                if ($hit && !empty($hit['opis'])) {
                    $clean = self::opisZOpisuYouTube((string)$hit['opis'], $seriesTitle, $title);
                    if ($clean !== '') return ['opis' => $clean, 'zrodlo' => 'spotify'];
                }
            }
        }
        return ['opis' => '', 'zrodlo' => ''];
    }

    /**
     * Odświeża cache opisów z YouTube (playlisty + pojedyncze filmy) i Spotify/Anchor RSS.
     * Gdy $seriesSlug !== null, odświeża tylko wskazaną serię; w przeciwnym razie najnowsze serie i wszystkie aktywne playlisty.
     */
    public static function odswiezOpisyKazan(?string $seriesSlug = null): array
    {
        @set_time_limit(60);
        $eps = self::podcastEpisodes(true);
        self::youtubeKanalOpisy(true);
        $byNorm = [];
        foreach ($eps as $e) {
            $n = (string)($e['norm'] ?? '');
            if ($n !== '') $byNorm[$n][] = $e;
        }
        $pages = self::items('kazania');
        if ($seriesSlug !== null && $seriesSlug !== '') {
            $pages = array_values(array_filter($pages, fn($p) => $p->slug() === $seriesSlug));
        } else {
            usort($pages, function ($a, $b) {
                $ha = (array)$a->header(); $hb = (array)$b->header();
                $aa = !empty($ha['aktualna']) ? 1 : 0; $ab = !empty($hb['aktualna']) ? 1 : 0;
                if ($aa !== $ab) return $ab <=> $aa;
                return ((int)($hb['rok'] ?? 0)) <=> ((int)($ha['rok'] ?? 0));
            });
        }
        $nSer = 0; $nVid = 0; $nDesc = 0;
        $watchLimit = ($seriesSlug !== null && $seriesSlug !== '') ? 40 : 20;
        $watchUsed = 0;
        foreach ($pages as $p) {
            $h = (array)$p->header();
            $stitle = (string)$p->title();
            $playlist = trim((string)($h['playlista'] ?? ''));
            $plVids = [];
            if ($playlist !== '' && !empty($h['pobieraj_z_youtube'] ?? true)) {
                $vids = self::youtubePlaylist($playlist, true);
                foreach ($vids as $v) {
                    $plVids[(string)$v['video']] = $v;
                    $nVid++;
                    if (self::opisZOpisuYouTube((string)($v['opis'] ?? ''), $stitle, (string)($v['tytul'] ?? '')) !== '') $nDesc++;
                }
            }
            $nSer++;
            foreach ((array)($h['kazania'] ?? []) as $k) {
                $k = (array)$k;
                if (trim((string)($k['opis'] ?? '')) !== '') continue;
                $url = (string)($k['link'] ?? '');
                $vid = self::ytId($url) ?: preg_replace('~[^A-Za-z0-9_-]~', '', (string)($k['youtube'] ?? ''));
                if (strlen($vid) !== 11) $vid = self::ytId($url);
                $ktitle = (string)($k['tytul'] ?? '');
                if ($vid !== '' && $watchUsed < $watchLimit) {
                    $watchUsed++;
                    $nVid++;
                    $raw = self::youtubeVideoOpis($vid, true, false, 4);
                    if ($raw !== '' && self::opisZOpisuYouTube($raw, $stitle, $ktitle) !== '') { $nDesc++; continue; }
                }
                if ($ktitle !== '' && $eps) {
                    $hit = self::dopasujPodcast($ktitle, $eps, $byNorm) ?: ($stitle !== '' ? self::dopasujPodcast($stitle . ' ' . $ktitle, $eps, $byNorm) : null);
                    if ($hit && !empty($hit['opis']) && self::opisZOpisuYouTube((string)$hit['opis'], $stitle, $ktitle) !== '') $nDesc++;
                }
            }
        }
        self::$memo = [];
        return ['serie' => $nSer, 'filmy' => $nVid, 'opisy' => $nDesc, 'podcast' => count($eps)];
    }

    private static function short(string $t, int $max = 4000): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', $t));
        if (mb_strlen($t) <= $max) return $t;
        $cut = rtrim(mb_substr($t, 0, $max - 1));
        $sp = mb_strrpos($cut, ' ');
        if ($sp !== false && $sp > $max * 0.7) $cut = rtrim(mb_substr($cut, 0, $sp), " \t.,;:-–—");
        return $cut . '…';
    }

    /** Najnowsze kazania (wideo) ze wszystkich widocznych serii. */
    public static function ostatnieKazania(string $key, int $n = 4): array
    {
        $all = [];
        foreach (self::serie($key) as $s) {
            foreach ($s['sermons'] as $e) {
                if ($e['date'] === '' || !self::kazanieWidoczne($e)) continue;
                $e['series'] = $s['id'];
                $e['seriesTitle'] = $s['title'];
                $e['playlist'] = $s['playlist'];
                $e['seriesKind'] = $s['kind'];
                if (($e['thumb'] ?? '') === '') $e['thumb'] = $s['coverThumb'] ?: $s['cover'] ?: '';
                $all[] = $e;
            }
        }
        usort($all, fn($a, $b) => strcmp($b['date'], $a['date']) ?: ($b['n'] <=> $a['n']));
        return array_slice($all, 0, $n);
    }

    /** Zwięzła lista widocznych nauczań do odtwarzacza na stronie (wideo i/lub audio). */
    public static function odtwarzacz(string $key): array
    {
        $items = [];
        foreach (self::serie($key) as $s) {
            foreach ($s['sermons'] as $e) {
                if (!self::kazanieWidoczne($e)) continue;
                $items[] = [
                    'id' => $s['id'] . ':' . $e['n'],
                    'sid' => $s['id'],
                    'series' => $s['title'],
                    'n' => $e['n'],
                    'czesc' => (int)($e['czesc'] ?? 0),
                    'kind' => (string)($s['kind'] ?? 'seria'),
                    'title' => $e['title'],
                    'preacher' => $e['preacher'],
                    'date' => $e['date'],
                    'dateText' => $e['dateText'],
                    'dur' => $e['dur'],
                    'thumb' => $e['thumb'] ?: ($s['coverThumb'] ?? $s['cover'] ?? ''),
                    'cover' => $s['coverThumb'] ?? $s['cover'] ?? '',
                    'video' => $e['video'] ?? '',
                    'audio' => $e['audio'] ?? '',
                    'tr' => Transkrypcje::jezyki((string)($e['video'] ?? '')),
                ];
            }
        }
        return $items;
    }

    /* ======================= WYDARZENIA ======================= */

    /** Definicje wydarzeń widocznych w lokalizacji. */
    public static function wydarzeniaDef(string $key, array $extra = [], bool $abs = false): array
    {
        $mk = "evd:$key:" . implode(',', $extra) . (int)$abs;
        if (isset(self::$memo[$mk])) return self::$memo[$mk];
        $out = [];
        foreach (self::items('wydarzenia') as $p) {
            $h = (array)$p->header();
            $g = (string)($h['gdzie'] ?? 'razem');
            if (!self::visible($g, $key, $extra)) continue;
            $start = strtotime((string)($h['poczatek'] ?? ''));
            if (!$start) continue;
            $endT = (string)($h['koniec'] ?? '');
            $end = $endT !== '' ? strtotime(date('Y-m-d', $start) . ' ' . $endT) : $start + 7200;
            if ($end <= $start) $end += 86400; // np. 22:00–00:00
            $skip = [];
            foreach ((array)($h['pomin'] ?? []) as $d) { $d = is_array($d) ? ($d['data'] ?? '') : $d; if ($d) $skip[date('Y-m-d', strtotime((string)$d))] = 1; }
            // zawieszenia cyklu: lista [{od: RRRR-MM-DD, do: RRRR-MM-DD}] – terminy w tych zakresach (włącznie) się nie odbywają
            $pauzy = [];
            foreach ((array)($h['zawieszone'] ?? []) as $z) {
                if (!is_array($z)) continue;
                $od = !empty($z['od']) ? date('Y-m-d', strtotime((string)$z['od'])) : '';
                $doo = !empty($z['do']) ? date('Y-m-d', strtotime((string)$z['do'])) : $od;
                if ($od !== '') $pauzy[] = [$od, max($od, $doo)];
            }
            $out[] = [
                'id' => $p->slug(),
                'title' => (string)$p->title(),
                'place' => (string)($h['miejsce'] ?? ''),
                'desc' => self::plainText((string)($h['opis'] ?? '')),
                'descHtml' => self::richHtml((string)($h['opis'] ?? '')),
                // Bez kadrowania cropZoom do 600×400 (3:2): grafiki wydarzeń 16:9 traciły boki, a w polu 16:9 górę i dół.
                'img' => self::imgFit($p, $h['obraz'] ?? '', 1200, $abs),
                'scope' => $g ?: 'razem',
                'sample' => !empty($h['przyklad']),
                'start' => $start, 'dur' => $end - $start,
                'repeat' => (string)($h['powtarzaj'] ?? 'nie'),
                // dni tygodnia dla wydarzeń cotygodniowych / co 2 tygodnie (numery ISO 1=pon…7=ndz); puste = dzień rozpoczęcia
                'days' => array_values(array_filter(array_map(fn($d) => (int)(array_search($d, Wybor::DNI, true) + 1), Wybor::dni($h['dni'] ?? [])))),
                'rytm' => Wybor::rytm((string)($h['powtarzaj'] ?? 'nie'), $h['dni'] ?? []),
                'until' => !empty($h['powtarzaj_do']) ? strtotime(date('Y-m-d', strtotime((string)$h['powtarzaj_do'])) . ' 23:59:59') : null,
                'skip' => $skip,
                'pauzy' => $pauzy,
                'link' => (string)($h['link'] ?? ''),
                // t518u: powiązana aktualność (pole „aktualnosc” = slug, zapisywane przez „Dodaj też do Aktualności”)
                'akt' => (string)($h['aktualnosc'] ?? ''),
                'kol' => self::kolWydarzenia($p, $h),
            ];
        }
        return self::$memo[$mk] = $out;
    }

    /** t530u: paleta koloru wydarzenia + opcjonalna grafika tła (kolor_tlo: {plik, op}); grafika bez koloru – pod nią ciemny grafit. */
    private static function kolWydarzenia(PageInterface $p, array $h): ?array
    {
        $t = KolorKal::normTlo($h['kolor_tlo'] ?? null);
        $c = KolorKal::norm($h['kolor'] ?? '');
        if ($c === '' && $t) $c = KolorKal::CIEMNY;
        $pal = KolorKal::paleta($c);
        if (!$pal || !$t) return $pal;
        return KolorKal::zTlem($pal, self::imgFit($p, $t['plik'], 1000), $t);
    }

    /** Wystąpienia wydarzeń w przedziale [od, do] (znaczniki czasu).
     *  Gdy $zOdwolanymi = true (kalendarz w panelu), zwraca też terminy odwołane/zawieszone jako [$i, $start, $end, $status]. */
    public static function wystapienia(array $defs, int $from, int $to, bool $zOdwolanymi = false): array
    {
        $occ = [];
        foreach ($defs as $i => $d) {
            $start = $d['start'];
            $rep = $d['repeat'];
            $days = array_values(array_unique(array_map('intval', $d['days'] ?? [])));
            $statusOf = function ($t) use ($d): string {
                $day = date('Y-m-d', $t);
                if (!empty($d['skip'][$day])) return 'pomin';
                foreach ((array)($d['pauzy'] ?? []) as [$od, $doo]) if ($day >= $od && $day <= $doo) return 'zawieszone';
                return '';
            };
            $push = function ($t) use (&$occ, $i, $d, $from, $zOdwolanymi, $statusOf) {
                if ($t + $d['dur'] < $from) return;
                $st = $statusOf($t);
                if (!$zOdwolanymi) { if ($st === '') $occ[] = [$i, $t, $t + $d['dur']]; }
                else $occ[] = [$i, $t, $t + $d['dur'], $st];
            };
            if (in_array($rep, ['tydzien', '2tygodnie'], true) && count($days) > 0) {
                // kilka dni w tygodniu: tydzień (lub co drugi) od poniedziałku tygodnia pierwszego terminu
                $interval = $rep === '2tygodnie' ? 2 : 1;
                $until = $d['until'] ?? $to;
                $hm = date('H:i:s', $start);
                $mon = strtotime(date('Y-m-d', strtotime('monday this week', $start)) . ' ' . $hm);
                sort($days);
                for ($w = 0, $guard = 0; $guard++ < 600; $w += $interval) {
                    $weekMon = strtotime('+' . $w . ' weeks', $mon);
                    if ($weekMon > min($until, $to)) break;
                    foreach ($days as $n) {
                        $t = strtotime('+' . ($n - 1) . ' days', $weekMon);
                        if ($t < $start || $t > min($until, $to)) continue;
                        $push($t);
                    }
                }
                continue;
            }
            $t = $start;
            $step = ['tydzien' => '+1 week', '2tygodnie' => '+2 weeks', 'miesiac' => '+1 month'][$rep] ?? null;
            $until = $d['until'] ?? ($step ? $to : $t);
            $guard = 0;
            while ($t <= min($until, $to) && $guard++ < 2000) {
                $push($t);
                if (!$step) break;
                $t = strtotime($step, $t);
            }
        }
        usort($occ, fn($a, $b) => $a[1] <=> $b[1]);
        return $occ;
    }

    /**
     * t339u: najbliższe wydarzenia z kalendarza (te same definicje i wystąpienia co strona Kalendarz: wydarzeniaDef + wystapienia).
     * Tylko terminy od początku dzisiejszego dnia (strefa Europe/Warsaw), niezależnie od ustawienia „pokaż minione”.
     * Zwraca listę ['dzien','miesiac','data_iso','godz','zakres','tytul','gdzie','miejsce','trwa'].
     */
    public static function najblizszeWydarzenia(string $key, array $extra = [], int $n = 7): array
    {
        $tz = new \DateTimeZone('Europe/Warsaw');
        $now = new \DateTimeImmutable('now', $tz);
        $dzis = $now->setTime(0, 0)->getTimestamp();
        $defs = self::wydarzeniaDef($key, $extra);
        $occ = self::wystapienia($defs, $dzis, $now->modify('+12 months')->getTimestamp());
        $mies = [1 => 'sty', 2 => 'lut', 3 => 'mar', 4 => 'kwi', 5 => 'maj', 6 => 'cze', 7 => 'lip', 8 => 'sie', 9 => 'wrz', 10 => 'paź', 11 => 'lis', 12 => 'gru'];
        $dni = [1 => 'pon.', 2 => 'wt.', 3 => 'śr.', 4 => 'czw.', 5 => 'pt.', 6 => 'sob.', 7 => 'niedz.'];
        $out = [];
        // t518u: aktualności widoczne na tej stronie (bez archiwum) – link wydarzenia prowadzi do powiązanej aktualności tylko, gdy ona istnieje
        $aktIds = [];
        foreach (self::aktualnosci($key) as $a) $aktIds[(string)$a['id']] = 1;
        foreach ($occ as [$i, $s, $e]) {
            if ($e < $dzis) continue;
            $d = $defs[$i];
            $ds = (new \DateTimeImmutable('@' . $s))->setTimezone($tz);
            $de = (new \DateTimeImmutable('@' . $e))->setTimezone($tz);
            $calyDzien = $ds->format('H:i') === '00:00' && in_array($de->format('H:i'), ['23:59', '00:00'], true);
            $godz = $calyDzien ? '' : $ds->format('H:i');
            $zakres = $ds->format('Y-m-d') !== $de->format('Y-m-d') && $e - $s > 0 ? $ds->format('j') . '–' . $de->format('j.m') : '';
            $scope = (string)($d['scope'] ?? 'razem');
            $out[] = [
                'dzien' => $ds->format('j'),
                'miesiac' => $mies[(int)$ds->format('n')],
                'dzien_tyg' => $dni[(int)$ds->format('N')],
                'data_iso' => $ds->format('Y-m-d'),
                'godz' => $godz,
                'zakres' => $zakres,
                'tytul' => (string)$d['title'],
                'gdzie' => $scope === 'razem' ? 'Mokotów + Ursynów' : (self::NAZWY[$scope] ?? ''),
                'miejsce' => (string)($d['place'] ?? ''),
                'ev_id' => (string)$d['id'],
                'akt' => ($d['akt'] ?? '') !== '' && isset($aktIds[$d['akt']]) ? (string)$d['akt'] : '',
                'trwa' => $s <= $now->getTimestamp() && $e >= $now->getTimestamp() && $s < $dzis + 86400,
            ];
            if (count($out) >= $n) break;
        }
        return $out;
    }

    /**
     * Czy lokalizacja pokazuje w siatce kalendarza także minione wydarzenia (ustawienie „Pokaż minione wydarzenia w kalendarzu”,
     * w /panel → Kalendarz → „Ustawienia kalendarza na stronie”). Gdy ustawienia nigdy nie zapisano: Mokotów TAK (t571u), inne lokalizacje NIE.
     * Dotyczy tylko siatki kalendarza – lista „Najbliższe wydarzenia” i kanał danych dla aplikacji zawsze pokazują tylko trwające i przyszłe.
     */
    public static function pokazMinione(?PageInterface $loc): bool
    {
        if (!$loc) return false;
        $h = (array)$loc->header();
        $lok = (array)($h['lokalizacja'] ?? []);
        if (array_key_exists('pokaz_minione', $lok) && $lok['pokaz_minione'] !== null && $lok['pokaz_minione'] !== '') {
            return filter_var($lok['pokaz_minione'], FILTER_VALIDATE_BOOLEAN);
        }
        return self::locKey($loc) === 'mokotow';
    }

    /** Dodatkowe lokalizacje, z których strona pokazuje wydarzenia (ustawienie lokalizacji). */
    public static function extraFor(?PageInterface $loc): array
    {
        if (!$loc) return [];
        $h = (array)$loc->header();
        $x = $h['lokalizacja']['pokazuj_wydarzenia_z'] ?? '';
        $x = is_array($x) ? $x : [$x];
        return array_values(array_filter($x, fn($v) => is_string($v) && isset(self::NAZWY[$v])));
    }
}
