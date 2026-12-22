<?php
namespace Grav\Theme\Schpulawska;

use Grav\Common\Grav;

/**
 * t426u: odliczanie do transmisji na stronie tytułowej (portal /).
 * Integruje się z lokalizacją: domyślnie dzień i godziny bierze z karty „Odliczanie” Mokotowa (header transmisja: dzien/od/do).
 * Puste pola = dotychczasowe wartości domyślne (wygląd po wdrożeniu bez zmian).
 */
class PortalOdliczanie
{
    public const TEKSTY = ['eyebrow' => 60, 'title_wait' => 120, 'text_wait' => 500, 'channel_button' => 80, 'channel_url' => 300, 'u_d' => 20, 'u_h' => 20, 'u_m' => 20, 'u_s' => 20];
    public const ROZMIARY = ['S' => 'clamp(1.25rem, 2.6vw, 1.8rem)', 'M' => 'clamp(1.5rem, 3.4vw, 2.3rem)', 'L' => 'clamp(1.8rem, 4.6vw, 3.1rem)', 'XL' => 'clamp(2.1rem, 6vw, 4rem)'];

    /** Odczyt pól formularza (panel i podgląd) → tablica portal.stream. */
    public static function zPost(array $p, array $cur): array
    {
        $S = $cur;
        foreach (self::TEKSTY as $k => $max) {
            if (!array_key_exists('st_' . $k, $p)) continue;
            $v = (string)$p['st_' . $k];
            $v = $k === 'text_wait' ? preg_replace("/\r\n?/", "\n", $v) : preg_replace('/\s+/u', ' ', $v);
            $S[$k] = mb_substr(trim(strip_tags((string)$v)), 0, $max);
        }
        if (isset($S['channel_url']) && $S['channel_url'] !== '' && !preg_match('~^(https?://|/)~i', $S['channel_url'])) $S['channel_url'] = '';
        if (array_key_exists('st_pokaz_tlo', $p)) {
            foreach (['pokaz', 'pokaz_start', 'pokaz_przycisk'] as $k) $S[$k] = !empty($p['st_' . $k]) ? '1' : '0';
        }
        if (isset($p['st_zrodlo'])) $S['zrodlo'] = $p['st_zrodlo'] === 'wlasne' ? 'wlasne' : 'mokotow';
        if (isset($p['st_day'])) $S['day'] = (string)max(0, min(6, (int)$p['st_day']));
        foreach (['start_time', 'end_time'] as $k) if (isset($p['st_' . $k]) && preg_match('/^\d{1,2}:\d{2}$/', (string)$p['st_' . $k])) $S[$k] = (string)$p['st_' . $k];
        if (isset($p['st_rozmiar'])) $S['rozmiar'] = isset(self::ROZMIARY[$p['st_rozmiar']]) ? (string)$p['st_rozmiar'] : '';
        if (isset($p['st_kroj'])) $S['kroj'] = isset(HeroZestawy::KROJE[$p['st_kroj']]) ? (string)$p['st_kroj'] : '';
        if (isset($p['st_wyrownanie'])) $S['wyrownanie'] = $p['st_wyrownanie'] === 'left' ? 'left' : '';
        if (isset($p['st_zegar'])) $S['zegar'] = $p['st_zegar'] === 'klapki' ? 'klapki' : '';
        foreach (['kolor_tytul', 'kolor_tekst'] as $k) {
            if (!array_key_exists('st_' . $k, $p)) continue;
            $c = (string)$p['st_' . $k];
            $S[$k] = (!empty($p['st_' . $k . '_dom']) || !preg_match('/^#[0-9a-fA-F]{6}$/', $c)) ? '' : $c;
        }
        return array_filter($S, fn($v) => $v !== null && $v !== '');
    }

    /** Dane do szablonu: harmonogram (dziedziczony z Mokotowa), flagi, styl. $s = scalone z domyślnymi, $raw = zapisane. */
    public static function dane(array $s, array $raw): array
    {
        $o = ['pokaz' => ($raw['pokaz'] ?? '1') !== '0', 'pokaz_start' => ($raw['pokaz_start'] ?? '1') !== '0', 'pokaz_przycisk' => ($raw['pokaz_przycisk'] ?? '1') !== '0',
              'zrodlo' => ($raw['zrodlo'] ?? 'mokotow') === 'wlasne' ? 'wlasne' : 'mokotow',
              'day' => (string)($s['day'] ?? '0'), 'start' => (string)($s['start_time'] ?? '10:00'), 'end' => (string)($s['end_time'] ?? '12:00'),
              'zegar' => ($raw['zegar'] ?? '') === 'klapki' ? 'klapki' : 'kafelki', 'wyrownanie' => ($raw['wyrownanie'] ?? '') === 'left' ? 'left' : 'center',
              'styl' => '', 'fonty' => '', 'jednostki' => []];
        if ($o['zrodlo'] === 'mokotow') {
            try {
                $pg = Grav::instance()['pages']->find('/mokotow');
                $TR = $pg ? (array)($pg->header()->transmisja ?? []) : [];
                if (isset($TR['dzien']) && (int)$TR['dzien'] >= 0 && (int)$TR['dzien'] <= 6) $o['day'] = (string)(int)$TR['dzien'];
                if (preg_match('/^\d{1,2}:\d{2}$/', (string)($TR['od'] ?? ''))) $o['start'] = (string)$TR['od'];
                if (preg_match('/^\d{1,2}:\d{2}$/', (string)($TR['do'] ?? ''))) $o['end'] = (string)$TR['do'];
            } catch (\Throwable $e) {}
        }
        $st = [];
        if (isset(self::ROZMIARY[$raw['rozmiar'] ?? ''])) $st[] = '--st-h2:' . self::ROZMIARY[$raw['rozmiar']];
        if (isset(HeroZestawy::KROJE[$raw['kroj'] ?? ''])) {
            $K = HeroZestawy::KROJE[$raw['kroj']];
            $st[] = '--st-font:' . $K[1];
            if ($K[2]) $o['fonty'] = '<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=' . $K[2] . '&display=swap">';
        }
        foreach (['kolor_tytul' => '--st-tc', 'kolor_tekst' => '--st-xc'] as $k => $v) if (preg_match('/^#[0-9a-fA-F]{6}$/', (string)($raw[$k] ?? ''))) $st[] = $v . ':' . $raw[$k];
        $o['styl'] = implode(';', $st);
        foreach (['d', 'h', 'm', 's'] as $u) $o['jednostki'][$u] = trim((string)($raw['u_' . $u] ?? ''));
        return $o;
    }
}
