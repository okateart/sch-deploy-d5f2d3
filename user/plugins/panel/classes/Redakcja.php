<?php
namespace Grav\Plugin\Panel;

/**
 * Treści zapisane w /panel trzymamy dodatkowo w user/data/redakcja/ (poza Gitem).
 *
 * Wdrożenie Git na OVH robi „force-remote” (reset --hard) i przywraca pliki z repozytorium.
 * Bez tej kopii każda edycja w panelu ginęłaby przy następnym wgraniu.
 *
 * Zasada:
 * - Po zapisie w panelu plik trafia tu (seed tylko tego, co redaktor naprawdę zapisał).
 * - Przy starcie strony, zanim Grav wczyta strony, kopie wracają do user/pages/,
 *   jeśli różnią się od tego, co leży na dysku (np. tuż po wdrożeniu).
 * - Plików, których nikt nie zapisał w panelu, nie ruszamy — dalsze zmiany z repozytorium
 *   (np. nowe serie wgrane przez opiekuna) nadal wchodzą przy wdrożeniu.
 */
class Redakcja
{
    public static function katalog($grav): string
    {
        $data = (string)$grav['locator']->findResource('user://data', true);
        if ($data === '') {
            $root = (string)$grav['locator']->findResource('user://', true);
            $data = $root . '/data';
        }
        return $data . '/redakcja';
    }

    public static function pagesRoot($grav): string
    {
        return (string)$grav['locator']->findResource('page://', true);
    }

    /** Ścieżka kopii redakcyjnej dla pliku w user/pages (albo null, gdy plik nie należy do stron). */
    public static function kopiaPliku($grav, string $file): ?string
    {
        $file = self::real($file);
        $root = self::real(self::pagesRoot($grav));
        if ($root === '' || $file === '' || !self::isInside($file, $root)) return null;
        $rel = ltrim(substr($file, strlen($root)), '/');
        if ($rel === '' || str_contains($rel, '..')) return null;
        return self::katalog($grav) . '/pages/' . $rel;
    }

    public static function chron($grav, string $file): void
    {
        $dest = self::kopiaPliku($grav, $file);
        if (!$dest || !is_file($file)) return;
        $dir = dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return;
        $tmp = $dest . '.tmp' . getmypid();
        if (@copy($file, $tmp)) @rename($tmp, $dest);
        else @unlink($tmp);
    }

    public static function usun($grav, string $file): void
    {
        $dest = self::kopiaPliku($grav, $file);
        if ($dest && is_file($dest)) @unlink($dest);
        // gdy usuwamy cały wpis, $file może być katalogiem
        if ($dest && is_dir($dest)) self::rmdirR($dest);
        $asDir = self::kopiaPliku($grav, rtrim($file, '/') . '/.');
        // katalog wpisu
        $root = self::real(self::pagesRoot($grav));
        $dir = is_dir($file) ? self::real($file) : self::real(dirname($file));
        if ($root && $dir && self::isInside($dir, $root)) {
            $rel = ltrim(substr($dir, strlen($root)), '/');
            $live = self::katalog($grav) . '/pages/' . $rel;
            if (is_dir($live)) self::rmdirR($live);
        }
    }

    /**
     * Przywraca zapisane w panelu pliki do user/pages/. Zwraca liczbę nadpisanych plików.
     * Nie tworzy kopii z repozytorium — tylko odtwarza to, co już wcześniej zapisano w panelu.
     */
    public static function przywroc($grav): int
    {
        $liveRoot = self::katalog($grav) . '/pages';
        $pages = self::pagesRoot($grav);
        if (!is_dir($liveRoot) || $pages === '') return 0;
        $n = 0;
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($liveRoot, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            if (!$f->isFile()) continue;
            $src = $f->getPathname();
            if (str_ends_with($src, '.tmp') || str_contains(basename($src), '.tmp')) continue;
            $rel = ltrim(substr($src, strlen($liveRoot)), '/');
            if ($rel === '' || str_contains($rel, '..')) continue;
            $dest = $pages . '/' . $rel;
            if (is_file($dest) && self::same($src, $dest)) continue;
            $dir = dirname($dest);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true)) continue;
            $tmp = $dest . '.tmp' . getmypid();
            if (@copy($src, $tmp) && @rename($tmp, $dest)) $n++;
            else @unlink($tmp);
        }
        return $n;
    }

    private static function same(string $a, string $b): bool
    {
        if (!is_file($a) || !is_file($b)) return false;
        if (filesize($a) !== filesize($b)) return false;
        return hash_file('sha256', $a) === hash_file('sha256', $b);
    }

    private static function real(string $p): string
    {
        $r = realpath($p);
        return $r !== false ? $r : $p;
    }

    private static function isInside(string $path, string $root): bool
    {
        $path = rtrim($path, '/');
        $root = rtrim($root, '/');
        return $path === $root || str_starts_with($path, $root . '/');
    }

    private static function rmdirR(string $d): void
    {
        if (!is_dir($d)) return;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($d);
    }
}
