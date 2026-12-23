<?php
namespace Grav\Plugin\Panel;

/**
 * Indeks zdjęć dla galerii w panelu.
 *
 * - Zbiera zdjęcia wgrane do wspólnej galerii (90.wspolne/00.galeria) ORAZ te, które już są użyte na stronie
 *   (aktualności, wydarzenia, okładki serii, grupy, zdjęcie główne, podstrony). Miniatury odcinków kazań
 *   (k-ep-*, k-wp-*) są pomijane.
 * - Ten sam obraz (ta sama zawartość) jest w indeksie raz, bez kopiowania plików.
 * - Dane redaktora (tagi) są w user/data/panel-galeria/indeks.json, pod kluczem = skrót zawartości pliku,
 *   więc tagi nie giną po przeniesieniu/zmianie nazwy pliku. Miniatury w user/data/panel-galeria/mini/.
 * - Usuwać można tylko pliki z 00.galeria; pliki użyte na stronach nie są ruszane.
 */
class Galeria
{
    public const EXT = '/\.(jpe?g|png|webp|gif)$/i';
    public const KAT_ZDJECIE = 'zdjecie';
    public const KAT_GRAFIKA = 'grafika';
    private const POMIN = '/^k-(ep|wp)-/i';

    private $pages;
    private $data;
    private $redakcjaDir;
    private $idx = null;
    private $stan = null;     // zapisane: tagi, sig, oryg, kat
    private $zmiana = false;
    private $mdCache = [];

    public function __construct(string $pagesRoot, string $dataDir)
    {
        $this->pages = rtrim($pagesRoot, '/');
        $this->data = rtrim($dataDir, '/') . '/panel-galeria';
        $this->redakcjaDir = rtrim($dataDir, '/') . '/redakcja';
    }

    public function katalogGalerii(): string { return $this->pages . '/90.wspolne/00.galeria'; }

    /* ------------------------------ stan ------------------------------ */

    private function plik(): string { return $this->data . '/indeks.json'; }
    private function plikKatRedakcja(): string { return $this->redakcjaDir . '/galeria-kategorie.json'; }

    private function wczytaj(): void
    {
        if ($this->stan !== null) return;
        $this->stan = ['v' => 2, 'tagi' => [], 'sig' => [], 'oryg' => [], 'kat' => []];
        $raw = @file_get_contents($this->plik());
        if ($raw !== false) {
            $j = json_decode($raw, true);
            if (is_array($j)) foreach (['tagi', 'sig', 'oryg', 'kat'] as $k) if (isset($j[$k]) && is_array($j[$k])) $this->stan[$k] = $j[$k];
        }
        $rawR = @file_get_contents($this->plikKatRedakcja());
        if ($rawR !== false) {
            $jr = json_decode($rawR, true);
            if (is_array($jr)) {
                foreach ($jr as $id => $k) {
                    if (is_string($id) && !isset($this->stan['kat'][$id]) && in_array($k, [self::KAT_ZDJECIE, self::KAT_GRAFIKA], true)) {
                        $this->stan['kat'][$id] = $k;
                    }
                }
            }
        }
    }

    public function zapisz(): void
    {
        if (!$this->zmiana || $this->stan === null) return;
        if (!is_dir($this->data)) @mkdir($this->data, 0755, true);
        $tmp = $this->plik() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($this->stan, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) @rename($tmp, $this->plik());
        else @unlink($tmp);
        if (!empty($this->stan['kat'])) {
            if (!is_dir($this->redakcjaDir)) @mkdir($this->redakcjaDir, 0755, true);
            $tmpR = $this->plikKatRedakcja() . '.' . bin2hex(random_bytes(4)) . '.tmp';
            if (@file_put_contents($tmpR, json_encode($this->stan['kat'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) !== false) @rename($tmpR, $this->plikKatRedakcja());
            else @unlink($tmpR);
        }
        $this->zmiana = false;
    }

    /* ------------------------------ skanowanie ------------------------------ */

    private function mdTeksty(string $dir): array
    {
        if (isset($this->mdCache[$dir])) return $this->mdCache[$dir];
        $out = [];
        foreach (glob($dir . '/*.md') ?: [] as $f) $out[basename($f)] = (string)@file_get_contents($f);
        return $this->mdCache[$dir] = $out;
    }

    private static function tytulZMd(string $txt): string
    {
        if (preg_match('/^title:\s*(.+)$/m', $txt, $m)) return trim(trim($m[1]), "'\"");
        return '';
    }

    private function rodzaj(string $rel): string
    {
        if (str_contains($rel, '02.aktualnosci/')) return 'Aktualność';
        if (str_contains($rel, '03.wydarzenia/')) return 'Wydarzenie';
        if (str_contains($rel, '01.kazania/')) return 'Seria kazań';
        if (str_starts_with($rel, '01.home')) return 'Strona główna';
        return 'Strona';
    }

    /** Pełna lista wpisów (id => wpis). */
    public function indeks(): array
    {
        if ($this->idx !== null) return $this->idx;
        $this->wczytaj();
        $galDir = $this->katalogGalerii();
        $coRobimyRaw = (string)@file_get_contents($this->redakcjaDir . '/co-robimy.json');
        $znalezione = [];
        $nowaSig = [];
        if (is_dir($this->pages)) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->pages, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $fi) {
                if (!$fi->isFile()) continue;
                $name = $fi->getFilename();
                if (!preg_match(self::EXT, $name) || preg_match(self::POMIN, $name)) continue;
                $dir = $fi->getPath();
                $abs = $fi->getPathname();
                $rel = substr($abs, strlen($this->pages) + 1);
                $gal = $dir === $galDir;
                $mdName = ''; $title = '';
                if (!$gal) {
                    $found = false;
                    foreach ($this->mdTeksty($dir) as $mn => $txt) {
                        if (str_contains($txt, $name)) { $found = true; $mdName = $mn; $title = self::tytulZMd($txt); break; }
                    }
                    if (!$found && $coRobimyRaw !== '' && str_contains($coRobimyRaw, $rel)) {
                        $found = true;
                        $title = 'Co robimy';
                    }
                    if (!$found) continue; // plik leży w katalogu, ale nic go nie używa
                }
                $mt = $fi->getMTime(); $sz = $fi->getSize();
                $s = $this->stan['sig'][$rel] ?? null;
                if (!$s || $s[0] !== $mt || $s[1] !== $sz) {
                    $gi = @getimagesize($abs);
                    $s = [$mt, $sz, substr(md5_file($abs), 0, 16), (int)($gi[0] ?? 0), (int)($gi[1] ?? 0)];
                    $this->zmiana = true;
                }
                $nowaSig[$rel] = $s;
                $id = $s[2];
                $uz = $gal ? null : ['rodzaj' => $this->rodzaj($rel), 'tytul' => $title !== '' ? $title : basename($dir), 'rel' => $rel];
                if (!isset($znalezione[$id])) {
                    $znalezione[$id] = ['id' => $id, 'rel' => $rel, 'plik' => $name, 'galeria' => $gal, 'w' => $s[3], 'h' => $s[4], 'rozmiar' => $sz, 'uzyte' => [], 'czas' => $mt];
                } elseif ($gal && !$znalezione[$id]['galeria']) {
                    $znalezione[$id]['rel'] = $rel; $znalezione[$id]['plik'] = $name; $znalezione[$id]['galeria'] = true;
                }
                if ($uz) {
                    $dup = false;
                    foreach ($znalezione[$id]['uzyte'] as $u) if ($u['rel'] === $uz['rel']) $dup = true;
                    if (!$dup) $znalezione[$id]['uzyte'][] = $uz;
                }
            }
        }
        if (array_keys($nowaSig) !== array_keys($this->stan['sig'])) { $this->stan['sig'] = $nowaSig; $this->zmiana = true; }
        foreach ($znalezione as $id => &$z) {
            $z['tagi'] = array_values($this->stan['tagi'][$id] ?? []);
            $z['etykieta'] = $z['galeria'] || !$z['uzyte'] ? $z['plik'] : $this->ladnaEtykieta($z);
            $z['sugestie'] = array_values(array_diff($this->sugestie($z), $z['tagi']));
            $savedKat = $this->stan['kat'][$id] ?? null;
            $z['kat'] = in_array($savedKat, [self::KAT_ZDJECIE, self::KAT_GRAFIKA], true) ? $savedKat : self::domyslnaKategoria($z);
        }
        unset($z);
        // tagi i kategorie osieroconych wpisów (plik zniknął) usuwamy
        foreach (array_keys($this->stan['tagi']) as $id) if (!isset($znalezione[$id])) { unset($this->stan['tagi'][$id]); $this->zmiana = true; }
        foreach (array_keys($this->stan['kat']) as $id) if (!isset($znalezione[$id])) { unset($this->stan['kat'][$id]); $this->zmiana = true; }
        uasort($znalezione, function ($a, $b) {
            if ($a['galeria'] !== $b['galeria']) return $a['galeria'] ? -1 : 1;
            return strnatcasecmp($a['etykieta'], $b['etykieta']);
        });
        $this->zapisz();
        return $this->idx = $znalezione;
    }

    private function ladnaEtykieta(array $z): string
    {
        $u = $z['uzyte'][0];
        $base = strtolower(pathinfo($z['plik'], PATHINFO_FILENAME));
        if (preg_match('/^(okladka|obraz|zdjecie|photo|hero)/', $base)) return $u['tytul'];
        return $z['plik'];
    }

    /** Podpowiedzi tagów dla zdjęcia użytego na stronie (z rodzaju wpisu, tytułu i nazwy pliku). */
    private function sugestie(array $z): array
    {
        $out = [];
        $add = function ($t) use (&$out) { $t = self::normTag($t); if ($t !== '' && !in_array($t, $out, true)) $out[] = $t; };
        $base = strtolower($z['plik']);
        if (str_contains($base, 'logo')) $add('logo');
        if (str_starts_with($base, 'okladka')) $add('okładka');
        foreach ($z['uzyte'] as $u) {
            $add(['Aktualność' => 'aktualność', 'Wydarzenie' => 'wydarzenie', 'Seria kazań' => 'nauczanie', 'Strona główna' => 'strona główna'][$u['rodzaj']] ?? '');
            if (str_contains($u['rel'], '16.zespol')) $add('zespół');
            if (class_exists('Grav\\Theme\\Schpulawska\\Wybor') && $u['rodzaj'] !== 'Seria kazań') {
                foreach (\Grav\Theme\Schpulawska\Wybor::kategorieZTytulu((string)$u['tytul']) as $k) $add($k);
            }
        }
        return array_slice($out, 0, 5);
    }

    /* ------------------------------ tagi ------------------------------ */

    public static function normTag(string $t): string
    {
        $t = trim(preg_replace('/\s+/u', ' ', str_replace(["\0", "\r", "\n", ',', ';', '<', '>', '"'], ' ', $t)) ?? '');
        $t = trim($t, " #");
        if ($t === '') return '';
        return mb_substr(mb_strtolower($t, 'UTF-8'), 0, 40, 'UTF-8');
    }

    /** „szabat, Święta ,#rodzina” → ['szabat','święta','rodzina']. */
    public static function parsujTagi($v): array
    {
        $list = is_array($v) ? $v : preg_split('/[,;\n]+/u', (string)$v);
        $out = [];
        foreach ($list as $t) { $n = self::normTag((string)$t); if ($n !== '' && !in_array($n, $out, true)) $out[] = $n; }
        return array_slice($out, 0, 20);
    }

    public function wszystkieTagi(): array
    {
        $c = [];
        foreach ($this->indeks() as $z) foreach ($z['tagi'] as $t) $c[$t] = ($c[$t] ?? 0) + 1;
        arsort($c);
        $keys = array_keys($c);
        usort($keys, fn($a, $b) => ($c[$b] <=> $c[$a]) ?: strcoll($a, $b));
        $out = [];
        foreach ($keys as $k) $out[$k] = $c[$k];
        return $out;
    }

    public function ustawTagi(string $id, array $tagi): bool
    {
        $idx = $this->indeks();
        if (!isset($idx[$id])) return false;
        $this->wczytaj();
        if ($tagi) $this->stan['tagi'][$id] = array_values($tagi); else unset($this->stan['tagi'][$id]);
        $this->idx[$id]['tagi'] = array_values($tagi);
        $this->zmiana = true; $this->zapisz();
        return true;
    }

    public function dodajTagi(array $ids, array $tagi): int
    {
        $idx = $this->indeks();
        $this->wczytaj();
        $n = 0;
        foreach ($ids as $id) {
            if (!isset($idx[$id])) continue;
            $nowe = array_values(array_unique(array_merge($idx[$id]['tagi'], $tagi)));
            if ($nowe !== $idx[$id]['tagi']) { $this->stan['tagi'][$id] = array_slice($nowe, 0, 20); $this->idx[$id]['tagi'] = $this->stan['tagi'][$id]; $this->zmiana = true; $n++; }
        }
        $this->zapisz();
        return $n;
    }

    /** Dopisuje podpowiedzi zdjęciom bez własnych tagów. */
    public function zastosujPodpowiedzi(): int
    {
        $n = 0;
        foreach ($this->indeks() as $id => $z) {
            if ($z['tagi'] || !$z['sugestie']) continue;
            $this->dodajTagi([$id], $z['sugestie']);
            $n++;
        }
        return $n;
    }

    /* ------------------------------ kategorie: zdjęcia vs grafiki ------------------------------ */

    /** Domyślna kategoria dla plików bez ręcznego przypisania (nie rusza plików na dysku ani adresów URL). */
    public static function domyslnaKategoria(array $z): string
    {
        $plik = mb_strtolower((string)($z['plik'] ?? ''), 'UTF-8');
        $ext = strtolower(pathinfo($plik, PATHINFO_EXTENSION));
        if (in_array($ext, ['png', 'svg', 'gif'], true)) return self::KAT_GRAFIKA;
        if (preg_match('/(logo|plakat|grafik|baner|banner|ikona|icon|okladka|fb-seria|karta|ulotka|zaprosz|herb|znak|infograf)/i', $plik)) return self::KAT_GRAFIKA;
        foreach ((array)($z['tagi'] ?? []) as $t) {
            if (in_array((string)$t, ['logo', 'okładka', 'okladka', 'plakat', 'grafika', 'grafiki'], true)) return self::KAT_GRAFIKA;
        }
        foreach ((array)($z['uzyte'] ?? []) as $u) {
            if (($u['rodzaj'] ?? '') === 'Seria kazań') return self::KAT_GRAFIKA;
        }
        return self::KAT_ZDJECIE;
    }

    public function ustawKategorie(string $id, string $kat): bool
    {
        if (!in_array($kat, [self::KAT_ZDJECIE, self::KAT_GRAFIKA], true)) return false;
        $idx = $this->indeks();
        if (!isset($idx[$id])) return false;
        $this->wczytaj();
        $this->stan['kat'][$id] = $kat;
        $this->idx[$id]['kat'] = $kat;
        $this->zmiana = true;
        $this->zapisz();
        return true;
    }

    public function ustawKategorieWiele(array $ids, string $kat): int
    {
        if (!in_array($kat, [self::KAT_ZDJECIE, self::KAT_GRAFIKA], true)) return 0;
        $idx = $this->indeks();
        $this->wczytaj();
        $n = 0;
        foreach ($ids as $id) {
            if (!isset($idx[$id])) continue;
            $this->stan['kat'][$id] = $kat;
            $this->idx[$id]['kat'] = $kat;
            $this->zmiana = true;
            $n++;
        }
        $this->zapisz();
        return $n;
    }

    public function policzKategorie(?array $idx = null): array
    {
        $idx = $idx ?? $this->indeks();
        $z = 0; $g = 0;
        foreach ($idx as $it) {
            if (($it['kat'] ?? self::KAT_ZDJECIE) === self::KAT_GRAFIKA) $g++;
            else $z++;
        }
        return ['wszystkie' => $z + $g, self::KAT_ZDJECIE => $z, self::KAT_GRAFIKA => $g];
    }

    /* ------------------------------ pliki ------------------------------ */

    public function znajdz(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{16}$/', $id)) return null;
        return $this->indeks()[$id] ?? null;
    }

    public function sciezka(array $z): string { return $this->pages . '/' . $z['rel']; }

    /** Szuka zdjęcia po nazwie pliku w galerii (zgodność ze starym formularzem). */
    public function poNazwie(string $name): ?array
    {
        foreach ($this->indeks() as $z) if ($z['galeria'] && $z['plik'] === $name) return $z;
        return null;
    }

    /** Czy taka zawartość już jest (po skrócie oryginału albo zapisanego pliku). */
    public function istniejeSkrot(string $md5full): ?string
    {
        $this->wczytaj();
        $k = substr($md5full, 0, 16);
        if (isset($this->indeks()[$k])) return $k;
        $o = $this->stan['oryg'][$k] ?? null;
        return ($o && isset($this->idx[$o])) ? $o : null;
    }

    public function zapamietajOryginal(string $md5full, string $id): void
    {
        $this->wczytaj();
        $this->stan['oryg'][substr($md5full, 0, 16)] = $id;
        $this->zmiana = true; $this->zapisz();
    }

    /** Odświeża indeks po dodaniu pliku. */
    public function odswiez(): void { $this->idx = null; $this->mdCache = []; }

    /** Usuwa plik z 00.galeria (tylko stamtąd). Zwraca false, gdy to nie jest plik galerii. */
    public function usun(string $id): bool
    {
        $z = $this->znajdz($id);
        if (!$z || !$z['galeria']) return false;
        $path = $this->sciezka($z);
        if (dirname($path) !== $this->katalogGalerii() || !is_file($path)) return false;
        $ok = @unlink($path);
        if ($ok) {
            @unlink($this->data . '/mini/' . $id . '.jpg');
            $this->odswiez();
            $this->indeks();
        }
        return $ok;
    }

    /** Nazwa proporcji: znane (16:9, 4:3, 3:2, 1:1, 4:5, 9:16…), inaczej uproszczona lub dziesiętna (np. 1.91:1). */
    public static function proporcje(int $w, int $h): string
    {
        if ($w <= 0 || $h <= 0) return '';
        $r = $w / $h;
        $znane = ['16:9' => 16 / 9, '4:3' => 4 / 3, '3:2' => 3 / 2, '1:1' => 1.0, '5:4' => 5 / 4, '4:5' => 4 / 5, '9:16' => 9 / 16, '2:3' => 2 / 3, '3:4' => 3 / 4, '21:9' => 21 / 9, '1:2' => 0.5, '2:1' => 2.0];
        foreach ($znane as $n => $v) if (abs($r - $v) / $v <= 0.012) return $n;
        $a = $w; $b = $h;
        while ($b) { [$a, $b] = [$b, $a % $b]; }
        $sw = intdiv($w, $a); $sh = intdiv($h, $a);
        if ($sw <= 20 && $sh <= 20) return $sw . ':' . $sh;
        return $r >= 1 ? rtrim(rtrim(number_format($r, 2, '.', ''), '0'), '.') . ':1' : '1:' . rtrim(rtrim(number_format(1 / $r, 2, '.', ''), '0'), '.');
    }

    /** poziome | pionowe | kwadratowe (kwadrat: różnica do 5%). */
    public static function orientacja(int $w, int $h): string
    {
        if ($w <= 0 || $h <= 0) return '';
        $r = $w / $h;
        return $r > 1.05 ? 'poziome' : ($r < 0.95 ? 'pionowe' : 'kwadratowe');
    }

    public static function rozmiarTxt(int $b): string
    {
        if ($b >= 1048576) return number_format($b / 1048576, 1, ',', '') . ' MB';
        return max(1, (int)round($b / 1024)) . ' KB';
    }

    /** Ścieżka miniatury (tworzy, jeśli brak). Zwraca [plik, mime]. */
    public function mini(string $id): ?array
    {
        $z = $this->znajdz($id);
        if (!$z) return null;
        $src = $this->sciezka($z);
        if (!is_file($src)) return null;
        $dst = $this->data . '/mini/' . $id . '.jpg';
        if (is_file($dst) && filemtime($dst) >= filemtime($src)) return [$dst, 'image/jpeg'];
        $mime = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif'][strtolower(pathinfo($src, PATHINFO_EXTENSION))] ?? 'application/octet-stream';
        if (!function_exists('imagecreatefromstring')) return [$src, $mime];
        $info = @getimagesize($src);
        $im = $info ? @imagecreatefromstring((string)file_get_contents($src)) : false;
        if (!$im) return [$src, $mime];
        $px = 360;
        $sc = min(1, $px / max($info[0], $info[1]));
        $nw = max(1, (int)round($info[0] * $sc)); $nh = max(1, (int)round($info[1] * $sc));
        $res = imagecreatetruecolor($nw, $nh);
        imagefill($res, 0, 0, imagecolorallocate($res, 255, 255, 255));
        imagecopyresampled($res, $im, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
        if (!is_dir(dirname($dst))) @mkdir(dirname($dst), 0755, true);
        if (!@imagejpeg($res, $dst, 78)) return [$src, $mime];
        return [$dst, 'image/jpeg'];
    }
}
