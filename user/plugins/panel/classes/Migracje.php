<?php
namespace Grav\Plugin\Panel;

use Grav\Common\Yaml;

/**
 * Jednorazowe naprawy danych po wdrożeniu (poza Gitem: flagi w user/data/panel-migracje/).
 */
class Migracje
{
    /**
     * Jeśli „Małe grupy” zniknęły przy pierwszym zapisie nowej kolejności bloków
     * (podwójne przełączniki widoczności), przywraca pas. Nie cofa świadomego wyłączenia.
     * Zwraca liczbę naprawionych stron głównych.
     */
    public static function naprawWidocznoscGrup($grav): int
    {
        $pages = Redakcja::pagesRoot($grav);
        if ($pages === '') return 0;
        $n = 0;
        foreach (glob($pages . '/*/lokalizacja.md') ?: [] as $file) {
            $rel = self::relatywna($grav, $file);
            if ($rel === '' || self::juzRobione($grav, $rel)) continue;
            $wynik = self::ocenINapraw($grav, $file, $rel);
            self::zapiszFlage($grav, $rel, $wynik);
            $n++;
        }
        return $n; // każda nowo zapisana flaga: wyczyść cache (nawet gdy pliku nie ruszono)
    }

    private static function ocenINapraw($grav, string $file, string $rel): array
    {
        $para = self::czytajMd($file);
        if (!$para) return ['decyzja' => 'pominieto', 'powod' => 'nieczytelny-plik', 'zmiana' => false];
        [$h, $c] = $para;
        if (self::grupyWidoczne($h)) {
            return ['decyzja' => 'pominieto', 'powod' => 'juz-widoczne', 'zmiana' => false];
        }
        $werdykt = self::werdyktHistorii($grav, $rel);
        if ($werdykt === 'swiadome') {
            return ['decyzja' => 'pominieto', 'powod' => 'swiadome-wylaczenie', 'zmiana' => false];
        }
        if ($werdykt !== 'blad-pierwszego-zapisu') {
            return ['decyzja' => 'pominieto', 'powod' => 'niepewne', 'zmiana' => false];
        }
        if (!isset($h['pas_grupy']) || !is_array($h['pas_grupy'])) $h['pas_grupy'] = [];
        $h['pas_grupy']['pokaz'] = true;
        if (!empty($h['kolejnosc_blokow']) && is_array($h['kolejnosc_blokow'])) {
            $jest = false;
            foreach ($h['kolejnosc_blokow'] as $i => $row) {
                if (!is_array($row)) continue;
                if (($row['id'] ?? '') === 'grupy') {
                    $h['kolejnosc_blokow'][$i]['pokaz'] = true;
                    $jest = true;
                }
            }
            if (!$jest) $h['kolejnosc_blokow'][] = ['id' => 'grupy', 'pokaz' => true];
        }
        self::zapiszMd($file, $h, $c);
        Redakcja::chron($grav, $file);
        return ['decyzja' => 'naprawiono', 'powod' => 'blad-pierwszego-zapisu', 'zmiana' => true];
    }

    /**
     * @return 'blad-pierwszego-zapisu'|'swiadome'|'niepewne'
     */
    private static function werdyktHistorii($grav, string $rel): string
    {
        $dir = Historia::katalog($grav);
        $wpisy = glob($dir . '/wpisy/*.json') ?: [];
        if (!$wpisy) return 'niepewne';
        sort($wpisy);
        $bug = false;
        $swiadome = false;
        $trafil = false;
        foreach ($wpisy as $f) {
            $j = json_decode((string)@file_get_contents($f), true);
            if (!is_array($j)) continue;
            if (($j['typ'] ?? '') !== 'strona-glowna') continue;
            $plik = (string)($j['plik'] ?? '');
            if ($plik !== $rel && !str_ends_with($plik, '/' . ltrim($rel, '/'))) continue;
            $trafil = true;
            $przed = self::naglowekPakietu($j['przed'] ?? null);
            $po = self::naglowekPakietu($j['po'] ?? null);
            if ($przed === null || $po === null) continue;
            $v0 = self::grupyWidoczne($przed);
            $v1 = self::grupyWidoczne($po);
            $mialaKol = self::maKolejnosc($przed);
            if ($v0 && !$v1) {
                if ($mialaKol) { $swiadome = true; $bug = false; }
                else { $bug = true; $swiadome = false; }
            } elseif (!$v0 && $v1) {
                $bug = false;
                $swiadome = false;
            }
        }
        if ($swiadome) return 'swiadome';
        if ($bug) return 'blad-pierwszego-zapisu';
        return 'niepewne';
    }

    private static function grupyWidoczne(array $h): bool
    {
        if (class_exists(\Grav\Theme\Schpulawska\Tresci::class)) {
            foreach (\Grav\Theme\Schpulawska\Tresci::blokiGlownej($h, false) as $b) {
                if (($b['id'] ?? '') === 'grupy') return !empty($b['pokaz']);
            }
            return false;
        }
        if (!empty($h['kolejnosc_blokow']) && is_array($h['kolejnosc_blokow'])) {
            foreach ($h['kolejnosc_blokow'] as $row) {
                $id = is_array($row) ? (string)($row['id'] ?? '') : (string)$row;
                if ($id !== 'grupy') continue;
                return is_array($row) && array_key_exists('pokaz', $row) ? !empty($row['pokaz']) : true;
            }
            return false;
        }
        $gp = (array)($h['pas_grupy'] ?? []);
        return !array_key_exists('pokaz', $gp) || !empty($gp['pokaz']);
    }

    private static function maKolejnosc(array $h): bool
    {
        return !empty($h['kolejnosc_blokow']) && is_array($h['kolejnosc_blokow']);
    }

    private static function naglowekPakietu($pakiet): ?array
    {
        if (!is_array($pakiet)) return null;
        if (isset($pakiet['naglowek']) && is_array($pakiet['naglowek'])) return $pakiet['naglowek'];
        if (isset($pakiet[0]) && is_array($pakiet[0])) return $pakiet[0];
        return null;
    }

    private static function relatywna($grav, string $file): string
    {
        $root = realpath(Redakcja::pagesRoot($grav)) ?: Redakcja::pagesRoot($grav);
        $real = realpath($file) ?: $file;
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $real = str_replace('\\', '/', $real);
        if ($root !== '' && str_starts_with($real, $root . '/')) return ltrim(substr($real, strlen($root)), '/');
        return ltrim((string)preg_replace('~^.*/user/pages/~', '', $real), '/');
    }

    private static function flagaPlik($grav, string $rel): string
    {
        $data = (string)$grav['locator']->findResource('user://data', true);
        if ($data === '') $data = (string)$grav['locator']->findResource('user://', true) . '/data';
        $id = preg_replace('/[^A-Za-z0-9._-]+/', '_', $rel);
        return $data . '/panel-migracje/t218-grupy-widocznosc-v1/' . $id . '.json';
    }

    private static function juzRobione($grav, string $rel): bool
    {
        return is_file(self::flagaPlik($grav, $rel));
    }

    private static function zapiszFlage($grav, string $rel, array $wynik): void
    {
        $f = self::flagaPlik($grav, $rel);
        $dir = dirname($f);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return;
        $wynik['plik'] = $rel;
        $wynik['kiedy'] = (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Warsaw')))->format('c');
        $tmp = $f . '.tmp' . getmypid();
        if (@file_put_contents($tmp, json_encode($wynik, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) !== false) {
            @rename($tmp, $f);
        } else {
            @unlink($tmp);
        }
    }

    private static function czytajMd(string $file): ?array
    {
        if (!is_file($file)) return null;
        $raw = (string)file_get_contents($file);
        if (preg_match('/^---\R(.*?)\R---\R?(.*)$/s', $raw, $m)) return [(array)Yaml::parse($m[1]), $m[2]];
        return [[] , $raw];
    }

    private static function zapiszMd(string $file, array $header, string $content): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) return;
        $data = "---\n" . Yaml::dump($header, 10, 2) . "---\n" . rtrim(str_replace("\r\n", "\n", $content)) . "\n";
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $data, LOCK_EX) === false || !@rename($tmp, $file)) @unlink($tmp);
    }
}
