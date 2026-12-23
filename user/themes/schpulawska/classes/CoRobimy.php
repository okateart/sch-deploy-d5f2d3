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

    /** Domyślna lista kafelków z realnych podstron 10.mokotow (zero wymyślonych służb). */
    public static function domyslne(): array
    {
        return [
            [
                'id' => 'male-grupy',
                'nazwa' => 'Małe grupy',
                'opis' => '',
                'zdjecie' => 'user/pages/10.mokotow/20.male-grupy/male-grupy-hero.jpg',
                'link' => 'male-grupy',
                'ukryty' => false,
                'podmenu' => [],
            ],
            [
                'id' => 'kurs-alpha',
                'nazwa' => 'Kurs ALPHA',
                'opis' => '',
                'zdjecie' => '',
                'link' => 'kurs-alpha',
                'ukryty' => false,
                'podmenu' => [],
            ],
            [
                'id' => 'poradnia',
                'nazwa' => 'Poradnia',
                'opis' => '',
                'zdjecie' => 'user/pages/10.mokotow/40.poradnia/Projekt-06-logo-Wytchnienie-03-scaled.jpg',
                'dopasuj' => 'contain',
                'link' => 'poradnia',
                'ukryty' => false,
                'podmenu' => [],
            ],
            [
                'id' => 'kobiety',
                'nazwa' => 'Kobiety',
                'opis' => '',
                'zdjecie' => 'user/pages/10.mokotow/27.wokol-kobiety/logo.png',
                'dopasuj' => 'contain',
                'link' => '',
                'ukryty' => false,
                'podmenu' => [
                    ['id' => 'wokol-kobiety', 'nazwa' => 'Wokół kobiety', 'link' => 'wokol-kobiety', 'ukryty' => false],
                    ['id' => 'sniadanie-z-przeslaniem', 'nazwa' => 'Śniadanie z przesłaniem', 'link' => 'sniadanie-z-przeslaniem', 'ukryty' => false],
                ],
            ],
            [
                'id' => 'dzieci-i-mlodziez',
                'nazwa' => 'Dzieci i młodzież',
                'opis' => '',
                'zdjecie' => 'user/pages/10.mokotow/23.nabozenstwa-rodzinne/ARW00351.jpg',
                'link' => 'dzieci-i-mlodziez',
                'ukryty' => false,
                'podmenu' => [
                    ['id' => 'szkola-niedzielna', 'nazwa' => 'Szkoła Niedzielna', 'link' => 'szkola-niedzielna', 'ukryty' => false],
                    ['id' => 'nabozenstwa-rodzinne', 'nazwa' => 'Nabożeństwa rodzinne', 'link' => 'nabozenstwa-rodzinne', 'ukryty' => false],
                    ['id' => 'dla-mlodziezy', 'nazwa' => 'Dla młodzieży', 'link' => 'dla-mlodziezy', 'ukryty' => false],
                    ['id' => 'standardy-ochrony-dzieci', 'nazwa' => 'Standardy Ochrony Dzieci', 'link' => 'standardy-ochrony-dzieci', 'ukryty' => false],
                ],
            ],
            [
                'id' => 'dorosli-i-seniorzy',
                'nazwa' => 'Dorośli i seniorzy',
                'opis' => '',
                'zdjecie' => 'user/pages/10.mokotow/26.dla-seniorow/FB-post_02.jpg',
                'dopasuj' => 'contain',
                'link' => 'dorosli-i-seniorzy',
                'ukryty' => false,
                'podmenu' => [
                    ['id' => 'dla-rodzin', 'nazwa' => 'Dla rodzin', 'link' => 'dla-rodzin', 'ukryty' => false],
                    ['id' => 'dla-mezczyzn', 'nazwa' => 'Dla mężczyzn', 'link' => 'dla-mezczyzn', 'ukryty' => false],
                    ['id' => 'dla-seniorow', 'nazwa' => 'Dla seniorów', 'link' => 'dla-seniorow', 'ukryty' => false],
                ],
            ],
            [
                'id' => 'modlitwa-i-pozostale',
                'nazwa' => 'Modlitwa i pozostałe',
                'opis' => '',
                'zdjecie' => 'user/pages/10.mokotow/31.modlitwa/Baner_Modlitwa_Razem.jpg',
                'dopasuj' => 'contain',
                'link' => 'modlitwa-i-pozostale',
                'ukryty' => false,
                'podmenu' => [
                    ['id' => 'modlitwa', 'nazwa' => 'Modlitwa', 'link' => 'modlitwa', 'ukryty' => false],
                    ['id' => 'szabat', 'nazwa' => 'Szabat w SCh Puławska', 'link' => 'szabat', 'ukryty' => false],
                    ['id' => 'coffee-house', 'nazwa' => 'Coffee House', 'link' => 'coffee-house', 'ukryty' => false],
                    ['id' => 'sluzba-miedzynarodowa', 'nazwa' => 'Służba międzynarodowa', 'link' => 'sluzba-miedzynarodowa', 'ukryty' => false],
                ],
            ],
        ];
    }

    /** Zwraca wszystkie kafelki (w tym ukryte – do panelu). */
    public static function wszystkie(): array
    {
        if (self::$memo !== null) return self::$memo;
        $f = self::plik();
        if (is_file($f)) {
            $d = json_decode((string)@file_get_contents($f), true);
            if (is_array($d) && isset($d['dzialy']) && is_array($d['dzialy'])) {
                return self::$memo = array_values(array_map([self::class, 'norm'], $d['dzialy']));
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
        $json = json_encode(['dzialy' => $norm, 'updated' => date('c')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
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
