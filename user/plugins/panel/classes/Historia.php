<?php
namespace Grav\Plugin\Panel;

/**
 * Historia zmian w /panel. Zapis poza Gitem (user/data/panel-historia/),
 * żeby wdrożenie go nie kasowało. Podgląd tylko z uprawnieniem panel.historia.
 */
class Historia
{
    public const AKCJE = [
        'edycja' => 'Edycja',
        'utworzenie' => 'Utworzenie',
        'usuniecie' => 'Usunięcie',
        'wgranie' => 'Wgranie pliku',
        'przywrocenie' => 'Przywrócenie',
    ];

    public static function katalog($grav): string
    {
        $data = (string)$grav['locator']->findResource('user://data', true);
        if ($data === '') $data = (string)$grav['locator']->findResource('user://', true) . '/data';
        return $data . '/panel-historia';
    }

    public static function moze($user): bool
    {
        if (!$user) return false;
        return (bool)($user->authorize('panel.historia') || $user->get('access.panel.historia'));
    }

    /** Zapisuje wpis historii. $przed/$po to [nagłówek, treść] albo null. */
    public static function zapisz($grav, $user, string $akcja, string $plik, ?array $przed, ?array $po, array $extra = []): ?string
    {
        $id = date('Ymd-His') . '-' . substr(bin2hex(random_bytes(4)), 0, 8);
        $tz = new \DateTimeZone('Europe/Warsaw');
        $kiedy = (new \DateTimeImmutable('now', $tz))->format('c');
        $meta = self::metaPliku($grav, $plik);
        $pola = self::zmienionePola($przed, $po);
        if ($akcja === 'edycja' && !$pola && empty($extra['wymusz'])) return null;
        $kto = $user ? (string)$user->username : ($extra['kto'] ?? '');
        $ktoNazwa = $user ? (string)($user->get('fullname') ?: $user->username) : $kto;
        $skrot = [
            'id' => $id,
            'kiedy' => $kiedy,
            'kto' => $kto,
            'kto_nazwa' => $ktoNazwa,
            'akcja' => $akcja,
            'typ' => $extra['typ'] ?? $meta['typ'],
            'pozycja' => $extra['pozycja'] ?? $meta['pozycja'],
            'tytul' => $extra['tytul'] ?? self::tytulZ($po) ?? self::tytulZ($przed) ?? $meta['pozycja'],
            'plik' => $meta['rel'],
            'pola' => $pola,
        ];
        $pelny = $skrot + ['przed' => self::pakiet($przed), 'po' => self::pakiet($po)];
        $dir = self::katalog($grav);
        if (!is_dir($dir . '/wpisy') && !@mkdir($dir . '/wpisy', 0755, true)) return null;
        $wpis = $dir . '/wpisy/' . $id . '.json';
        $tmp = $wpis . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($pelny, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) === false || !@rename($tmp, $wpis)) {
            @unlink($tmp);
            return null;
        }
        self::dopiszIndeks($dir, $skrot);
        return $id;
    }

    public static function lista(string $dir, array $filtr = []): array
    {
        $idx = self::czytajIndeks($dir);
        $kto = trim((string)($filtr['kto'] ?? ''));
        $od = trim((string)($filtr['od'] ?? ''));
        $do = trim((string)($filtr['do'] ?? ''));
        $out = [];
        foreach ($idx as $w) {
            if ($kto !== '' && ($w['kto'] ?? '') !== $kto) continue;
            $d = substr((string)($w['kiedy'] ?? ''), 0, 10);
            if ($od !== '' && $d < $od) continue;
            if ($do !== '' && $d > $do) continue;
            $out[] = $w;
        }
        return $out;
    }

    public static function czytaj(string $dir, string $id): ?array
    {
        if (!preg_match('/^\d{8}-\d{6}-[a-f0-9]{8}$/', $id)) return null;
        $f = $dir . '/wpisy/' . $id . '.json';
        if (!is_file($f)) return null;
        $d = json_decode((string)file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    public static function autorzy(string $dir): array
    {
        $out = [];
        foreach (self::czytajIndeks($dir) as $w) {
            $k = (string)($w['kto'] ?? '');
            if ($k !== '') $out[$k] = (string)($w['kto_nazwa'] ?? $k);
        }
        ksort($out, SORT_NATURAL | SORT_FLAG_CASE);
        return $out;
    }

    public static function typNazwa(string $typ): string
    {
        return [
            'aktualnosc' => 'Aktualność',
            'wydarzenie' => 'Wydarzenie',
            'seria' => 'Seria nauczań',
            'strona' => 'Strona',
            'strona-glowna' => 'Strona główna',
            'galeria' => 'Galeria',
            'plik' => 'Plik',
        ][$typ] ?? $typ;
    }

    /** Spłaszczony opis różnic do widoku. */
    public static function roznice(?array $przed, ?array $po): array
    {
        $a = self::plaskie($przed);
        $b = self::plaskie($po);
        $keys = array_unique(array_merge(array_keys($a), array_keys($b)));
        sort($keys);
        $out = [];
        foreach ($keys as $k) {
            $va = $a[$k] ?? null;
            $vb = $b[$k] ?? null;
            if ((string)$va === (string)$vb) continue;
            $out[] = ['pole' => $k, 'przed' => $va, 'po' => $vb];
        }
        return $out;
    }

    private static function pakiet(?array $para): ?array
    {
        if ($para === null) return null;
        return ['naglowek' => $para[0] ?? [], 'tresc' => (string)($para[1] ?? '')];
    }

    private static function plaskie(?array $pakiet): array
    {
        if ($pakiet === null) return [];
        // pełny wpis albo para [h, content]
        if (isset($pakiet['naglowek']) || array_key_exists('tresc', $pakiet)) {
            $h = (array)($pakiet['naglowek'] ?? []);
            $c = (string)($pakiet['tresc'] ?? '');
        } else {
            $h = (array)($pakiet[0] ?? []);
            $c = (string)($pakiet[1] ?? '');
        }
        $out = [];
        $walk = function ($v, $p) use (&$out, &$walk) {
            if (is_array($v)) {
                if ($v === []) { $out[$p] = ''; return; }
                $isList = array_is_list($v);
                foreach ($v as $k => $x) $walk($x, $p === '' ? (string)$k : ($isList ? $p . '[' . $k . ']' : $p . '.' . $k));
            } else {
                $out[$p] = is_bool($v) ? ($v ? 'tak' : 'nie') : (string)$v;
            }
        };
        $walk($h, '');
        if (trim($c) !== '') $out['treść'] = $c;
        return $out;
    }

    private static function zmienionePola(?array $przed, ?array $po): array
    {
        return array_values(array_map(fn($r) => $r['pole'], self::roznice($przed, $po)));
    }

    private static function tytulZ(?array $para): ?string
    {
        if (!$para) return null;
        $h = $para[0] ?? ($para['naglowek'] ?? null);
        if (is_array($h) && !empty($h['title'])) return (string)$h['title'];
        if (is_array($h) && !empty($h['hero']['tytul'])) {
            return trim((string)$h['hero']['tytul'] . ' ' . (string)($h['hero']['tytul_wyrozniony'] ?? ''));
        }
        return null;
    }

    public static function metaPliku($grav, string $plik): array
    {
        $root = (string)$grav['locator']->findResource('page://', true);
        $real = realpath($plik) ?: $plik;
        $rootR = realpath($root) ?: $root;
        $rel = $real;
        if ($rootR && str_starts_with($real, rtrim($rootR, '/') . '/')) $rel = ltrim(substr($real, strlen($rootR)), '/');
        $typ = 'plik';
        $pozycja = basename(dirname($plik));
        if (str_contains($rel, '02.aktualnosci/')) { $typ = 'aktualnosc'; }
        elseif (str_contains($rel, '03.wydarzenia/')) { $typ = 'wydarzenie'; }
        elseif (str_contains($rel, '01.kazania/')) { $typ = 'seria'; }
        elseif (preg_match('~(?:^|/)lokalizacja\.md$~', $rel)) {
            $typ = 'strona-glowna';
            if (preg_match('~(?:^|/)(?:\d+\.)?(mokotow|ursynow)/~', $rel, $m)) $pozycja = $m[1];
        } elseif (preg_match('~(?:^|/)tresc\.md$~', $rel)) {
            $typ = 'strona';
        }
        return ['rel' => $rel, 'typ' => $typ, 'pozycja' => $pozycja];
    }

    private static function czytajIndeks(string $dir): array
    {
        $f = $dir . '/indeks.json';
        if (!is_file($f)) return [];
        $d = json_decode((string)file_get_contents($f), true);
        return is_array($d) ? $d : [];
    }

    private static function dopiszIndeks(string $dir, array $skrot): void
    {
        $f = $dir . '/indeks.json';
        $fp = @fopen($f, file_exists($f) ? 'c+b' : 'w+b');
        if (!$fp) return;
        flock($fp, LOCK_EX);
        rewind($fp);
        $raw = stream_get_contents($fp);
        $idx = json_decode((string)$raw, true);
        if (!is_array($idx)) $idx = [];
        array_unshift($idx, $skrot);
        if (count($idx) > 5000) $idx = array_slice($idx, 0, 5000);
        $json = json_encode($idx, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $json . "\n");
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}
