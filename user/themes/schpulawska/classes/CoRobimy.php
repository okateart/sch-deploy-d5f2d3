<?php
declare(strict_types=1);

namespace Grav\Theme\Schpulawska;

use Grav\Common\Grav;

/**
 * t467u: Kafelki strony „Co robimy” (służby i grupy z podmenu).
 * Dane trwałe na hostingu: user/data/redakcja/co-robimy.json.
 * Gdy pliku jeszcze nie ma, zwracany jest domyślny zestaw zbudowany z istniejących stron Mokotowa.
 */
class CoRobimy
{
    private static ?array $memo = null;

    public static function plik(): string
    {
        $dir = Grav::instance()['locator']->findResource('user://data', true) . '/redakcja';
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        return $dir . '/co-robimy.json';
    }

    /** Wersja domyślnego układu. 2 = (t468u–t470u) Najmłodsi + osobne kafelki zamiast grup Dorośli i seniorzy / Modlitwa i pozostałe. */
    public const WERSJA = 2;

    /** Zdjęcia istniejących podstron (tylko materiały ze strony); 'contain' = logo/plakat bez przycinania. */
    public const ZDJECIA = [
        'male-grupy' => ['user/pages/10.mokotow/20.male-grupy/male-grupy-hero.jpg', 'cover'],
        'poradnia' => ['user/pages/10.mokotow/40.poradnia/Projekt-06-logo-Wytchnienie-03-scaled.jpg', 'contain'],
        'kobiety' => ['user/pages/10.mokotow/27.wokol-kobiety/logo.png', 'contain'],
        'nabozenstwa-rodzinne' => ['user/pages/10.mokotow/23.nabozenstwa-rodzinne/ARW00351.jpg', 'cover'],
        'dla-seniorow' => ['user/pages/10.mokotow/26.dla-seniorow/FB-post_02.jpg', 'contain'],
        'modlitwa' => ['user/pages/10.mokotow/31.modlitwa/Baner_Modlitwa_Razem.jpg', 'contain'],
        'szabat' => ['user/pages/10.mokotow/30.szabat/LogoNB.webp', 'contain'],
        'coffee-house' => ['user/pages/10.mokotow/32.coffee-house/coffee-house.jpg', 'cover'],
    ];

    private static function kafel(string $id, string $nazwa, string $link, array $podmenu = []): array
    {
        [$img, $fit] = self::ZDJECIA[$id] ?? ['', 'cover'];
        $sub = [];
        foreach ($podmenu as [$pid, $pn]) $sub[] = ['id' => $pid, 'nazwa' => $pn, 'link' => $pid, 'ukryty' => false];
        return ['id' => $id, 'nazwa' => $nazwa, 'opis' => '', 'zdjecie' => $img, 'dopasuj' => $fit, 'link' => $link, 'ukryty' => false, 'podmenu' => $sub];
    }

    /** Domyślna lista kafelków z realnych podstron 10.mokotow (zero wymyślonych służb). */
    public static function domyslne(): array
    {
        return [
            self::kafel('male-grupy', 'Małe grupy', 'male-grupy'),
            self::kafel('kurs-alpha', 'Kurs ALPHA', 'kurs-alpha'),
            self::kafel('poradnia', 'Poradnia', 'poradnia'),
            self::kafel('kobiety', 'Kobiety', '', [['wokol-kobiety', 'Wokół kobiety'], ['sniadanie-z-przeslaniem', 'Śniadanie z przesłaniem']]),
            self::kafel('dzieci-i-mlodziez', 'Najmłodsi', 'dzieci-i-mlodziez', [['szkola-niedzielna', 'Szkoła Niedzielna'], ['standardy-ochrony-dzieci', 'Standardy Ochrony Dzieci']]),
            self::kafel('nabozenstwa-rodzinne', 'Nabożeństwa rodzinne', 'nabozenstwa-rodzinne'),
            self::kafel('dla-mlodziezy', 'Dla młodzieży', 'dla-mlodziezy'),
            self::kafel('dla-rodzin', 'Dla rodzin', 'dla-rodzin'),
            self::kafel('dla-mezczyzn', 'Dla mężczyzn', 'dla-mezczyzn'),
            self::kafel('dla-seniorow', 'Dla seniorów', 'dla-seniorow'),
            self::kafel('modlitwa', 'Modlitwa', 'modlitwa'),
            self::kafel('szabat', 'Szabat w SCh Puławska', 'szabat'),
            self::kafel('coffee-house', 'Coffee House', 'coffee-house'),
            self::kafel('sluzba-miedzynarodowa', 'Służba międzynarodowa', 'sluzba-miedzynarodowa'),
        ];
    }

    /**
     * Migracja zapisanego pliku z wersji 1 (przy odczycie, bez nadpisywania pliku):
     * - grupa „Dzieci i młodzież” → „Najmłodsi” (nazwa zmieniana tylko, jeśli nie była edytowana); w podmenu zostają
     *   Szkoła Niedzielna i Standardy, pozostałe pozycje stają się osobnymi kafelkami tuż za grupą;
     * - grupy „Dorośli i seniorzy” i „Modlitwa i pozostałe” rozbijane na osobne kafelki z ich pozycji (z zachowaniem ukryć,
     *   kolejności i nazw nadanych przez redakcję). Inne kafelki i ręczne zmiany zostają bez zmian.
     */
    public static function migruj(array $dzialy): array
    {
        $tile = function (array $p, bool $grupaUkryta): array {
            $sl = trim(explode('#', (string)($p['link'] ?? ''))[0], '/');
            [$img, $fit] = self::ZDJECIA[$sl] ?? ['', 'cover'];
            return ['id' => (string)($p['id'] ?? $sl), 'nazwa' => (string)($p['nazwa'] ?? ''), 'opis' => '', 'zdjecie' => $img, 'dopasuj' => $fit,
                'link' => (string)($p['link'] ?? ''), 'ukryty' => !empty($p['ukryty']) || $grupaUkryta, 'podmenu' => []];
        };
        $out = [];
        foreach ($dzialy as $k) {
            $id = (string)($k['id'] ?? '');
            $sub = (array)($k['podmenu'] ?? []);
            if ($id === 'dzieci-i-mlodziez' && $sub) {
                if (trim((string)($k['nazwa'] ?? '')) === 'Dzieci i młodzież') $k['nazwa'] = 'Najmłodsi';
                $keep = []; $rest = [];
                foreach ($sub as $p) {
                    $sl = trim(explode('#', (string)($p['link'] ?? ''))[0], '/');
                    if (in_array($sl, ['szkola-niedzielna', 'standardy-ochrony-dzieci'], true)) $keep[] = $p; else $rest[] = $p;
                }
                if (($k['zdjecie'] ?? '') === 'user/pages/10.mokotow/23.nabozenstwa-rodzinne/ARW00351.jpg') $k['zdjecie'] = '';
                $k['podmenu'] = $keep;
                $out[] = $k;
                foreach ($rest as $p) $out[] = $tile($p, !empty($k['ukryty']));
                continue;
            }
            if (in_array($id, ['dorosli-i-seniorzy', 'modlitwa-i-pozostale'], true) && $sub) {
                foreach ($sub as $p) $out[] = $tile($p, !empty($k['ukryty']));
                continue;
            }
            $out[] = $k;
        }
        return $out;
    }

    /** Zwraca wszystkie kafelki (w tym ukryte – do panelu). */
    public static function wszystkie(): array
    {
        if (self::$memo !== null) return self::$memo;
        $f = self::plik();
        if (is_file($f)) {
            $d = json_decode((string)@file_get_contents($f), true);
            if (is_array($d) && isset($d['dzialy']) && is_array($d['dzialy'])) {
                $dz = $d['dzialy'];
                if ((int)($d['wersja'] ?? 1) < self::WERSJA) $dz = self::migruj($dz);
                return self::$memo = array_values(array_map([self::class, 'norm'], $dz));
            }
        }
        return self::$memo = self::domyslne();
    }

    /** Zwraca tylko widoczne kafelki (i tylko widoczne pozycje w podmenu) – do strony publicznej. */
    public static function widoczne(): array
    {
        $out = [];
        foreach (self::wszystkie() as $k) {
            if (!empty($k['ukryty'])) continue;
            $sub = [];
            foreach ((array)($k['podmenu'] ?? []) as $p) {
                if (!empty($p['ukryty'])) continue;
                if (trim((string)($p['nazwa'] ?? '')) === '') continue;
                $sub[] = $p;
            }
            $k['podmenu'] = $sub;
            // pomijamy grupę bez linku i bez widocznych pozycji podmenu
            if (!$sub && trim((string)($k['link'] ?? '')) === '') continue;
            $out[] = $k;
        }
        return $out;
    }

    /** Zbiór wszystkich linków (slugów) należących do „Co robimy” – do podświetlenia pozycji w menu i okruszków. */
    public static function adresy(): array
    {
        $set = ['co-robimy' => true];
        foreach (self::wszystkie() as $k) {
            $l = trim((string)($k['link'] ?? ''), '/');
            if ($l !== '' && !str_contains($l, '://')) $set[explode('#', $l)[0]] = true;
            foreach ((array)($k['podmenu'] ?? []) as $p) {
                $pl = trim((string)($p['link'] ?? ''), '/');
                if ($pl !== '' && !str_contains($pl, '://')) $set[explode('#', $pl)[0]] = true;
            }
        }
        return array_keys($set);
    }

    public static function zapisz(array $dzialy): bool
    {
        self::$memo = null;
        $norm = array_values(array_map([self::class, 'norm'], $dzialy));
        $tmp = self::plik() . '.tmp' . getmypid();
        $json = json_encode(['wersja' => self::WERSJA, 'dzialy' => $norm, 'updated' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (@file_put_contents($tmp, $json, LOCK_EX) === false || !@rename($tmp, self::plik())) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    public static function norm(array $k): array
    {
        $sub = [];
        foreach ((array)($k['podmenu'] ?? []) as $p) {
            if (!is_array($p)) continue;
            $n = trim((string)($p['nazwa'] ?? ''));
            if ($n === '') continue;
            $sub[] = [
                'id' => trim((string)($p['id'] ?? '')) ?: substr(sha1($n . ($p['link'] ?? '')), 0, 8),
                'nazwa' => $n,
                'link' => trim((string)($p['link'] ?? '')),
                'ukryty' => !empty($p['ukryty']),
            ];
        }
        return [
            'id' => trim((string)($k['id'] ?? '')) ?: substr(sha1((string)($k['nazwa'] ?? '') . microtime()), 0, 8),
            'nazwa' => trim((string)($k['nazwa'] ?? '')),
            'opis' => trim((string)($k['opis'] ?? '')),
            'zdjecie' => ltrim(trim((string)($k['zdjecie'] ?? '')), '/'),
            'dopasuj' => (($k['dopasuj'] ?? '') === 'contain') ? 'contain' : 'cover',
            'link' => trim((string)($k['link'] ?? '')),
            'ukryty' => !empty($k['ukryty']),
            'podmenu' => $sub,
        ];
    }
}
