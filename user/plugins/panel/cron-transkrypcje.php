<?php
/**
 * Skrypt CLI pod CRON OVH: automatyczne transkrypcje kazań przez Gemini API.
 * Ścieżka do wpisania w panelu OVH CRON: www/user/plugins/panel/cron-transkrypcje.php (język: PHP 8.4)
 *
 * Jedno uruchomienie:
 *   1) generuje transkrypcję PL dla najnowszych kazań, którym jej brakuje (domyślnie 1),
 *   2) uzupełnia brakujące tłumaczenia (języki z ustawień w /panel/kazania, domyślnie EN + RU)
 *      dla kazań, które mają już transkrypcję PL – od najnowszego (domyślnie do 4 tłumaczeń),
 *   3) pilnuje limitu czasu (domyślnie 480 s), żeby nie przekroczyć limitu CRON OVH.
 * Błędy są dopisywane do user/data/redakcja/transkrypcje-gemini-bledy.log (poza Gitem).
 *
 * Opcje CLI:
 *   --force              ignoruje wyłącznik w configu (do ręcznego uruchomienia)
 *   --video=<11 znaków>  generuje transkrypcję PL (jeśli jej brak) i brakujące tłumaczenia dla konkretnego filmu
 *   --od-nowa            razem z --video: generuje PL ponownie, nawet jeśli już istnieje
 *   --limit=<N>          maksymalna liczba nowych transkrypcji PL na jedno uruchomienie (domyślnie 1, 0 = pomiń PL)
 *   --tlumaczenia=<N>    maksymalna liczba tłumaczeń na jedno uruchomienie (domyślnie 4, 0 = pomiń tłumaczenia)
 *   --czas=<sekundy>     limit czasu całego uruchomienia (domyślnie 480, maks. 3000)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

@set_time_limit(0);

$root = dirname(__DIR__, 3);
chdir($root);
if (!defined('GRAV_ROOT')) define('GRAV_ROOT', $root);
if (!defined('GRAV_CLI')) define('GRAV_CLI', true);

$loader = require $root . '/vendor/autoload.php';
$grav = \Grav\Common\Grav::instance(['loader' => $loader]);
$grav->setup();
$grav['config']->init();
$grav['uri']->init();
$grav['streams'];
foreach (['plugins', 'themes'] as $s) {
    try { $grav[$s]->init(); } catch (\Throwable $e) {}
}
// Bez stron Grav lista kazań z YouTube jest pusta – CRON nie widziałby nowych kazań.
try { $grav['pages']->init(); } catch (\Throwable $e) {}
date_default_timezone_set((string)($grav['config']->get('themes.schpulawska.strefa_czasowa') ?: 'Europe/Warsaw'));

$themeDir = $root . '/user/themes/schpulawska/classes';
if (!class_exists('Grav\\Theme\\Schpulawska\\Tresci') && is_file($themeDir . '/Tresci.php')) require_once $themeDir . '/Tresci.php';
if (!class_exists('Grav\\Theme\\Schpulawska\\Transkrypcje') && is_file($themeDir . '/Transkrypcje.php')) require_once $themeDir . '/Transkrypcje.php';
require_once __DIR__ . '/classes/TranskrypcjeGemini.php';

$opts = getopt('', ['force', 'video::', 'od-nowa', 'limit::', 'tlumaczenia::', 'czas::']);
$force = array_key_exists('force', $opts);
$odNowa = array_key_exists('od-nowa', $opts);
$onlyVideo = isset($opts['video']) ? trim((string)$opts['video']) : '';
$limit = isset($opts['limit']) ? max(0, min(10, (int)$opts['limit'])) : 1;
$limitTl = isset($opts['tlumaczenia']) ? max(0, min(20, (int)$opts['tlumaczenia'])) : 4;
$budzet = isset($opts['czas']) ? max(60, min(3000, (int)$opts['czas'])) : 480;
$start = microtime(true);

$tg = \Grav\Plugin\Panel\TranskrypcjeGemini::fromGrav();
$cfg = $tg->wczytajConfig();
$jezyki = array_values((array)($cfg['tlumacz_jezyki'] ?? []));
$transDir = $root . '/user/data/transkrypcje';

$log = function (string $m): void { echo '[transkrypcje-gemini] ' . $m . "\n"; };
$blad = function (string $m) use ($tg): void {
    fwrite(STDERR, '[transkrypcje-gemini] ' . $m . "\n");
    $tg->zapiszBlad($m);
};

if (!$force && empty($cfg['wlaczone'])) {
    $log('Automatyczne generowanie wyłączone w /panel/kazania (użyj --force do testu).');
    exit(0);
}
if ($tg->kluczApi($cfg) === '') {
    $blad('Błąd: brak klucza API Gemini (zapisz go w /panel/kazania albo ustaw GEMINI_API_KEY).');
    exit(1);
}

$res = $tg->zBlokada(function () use ($tg, $jezyki, $onlyVideo, $odNowa, $limit, $limitTl, $budzet, $start, $transDir, $log, $blad) {
    $uplynelo = fn() => microtime(true) - $start;
    // zapas na jedno wywołanie Gemini (limit pojedynczego zapytania to 240 s + ewentualna ponowna próba)
    $jestCzas = fn() => $uplynelo() < $budzet - 250;
    $bledy = 0; $zrobionePL = 0; $zrobioneTl = 0; $pominiete = [];

    $tlumaczBrakujace = function (string $vid) use ($tg, $jezyki, &$limitTl, &$zrobioneTl, &$bledy, $jestCzas, $transDir, $log, $blad, &$pominiete) {
        foreach ($jezyki as $lang) {
            if (is_file($transDir . '/' . $vid . '.' . $lang . '.json')) continue;
            if ($tg->pominieteTlumaczenie($vid, $lang)) { $log("Pomijam {$vid} {$lang} – 3 nieudane próby (szczegóły w dzienniku błędów)."); continue; }
            if ($limitTl <= 0) { $pominiete[] = $vid . ' ' . $lang; continue; }
            if (!$jestCzas()) { $pominiete[] = $vid . ' ' . $lang . ' (limit czasu)'; continue; }
            $limitTl--;
            $log("Tłumaczę {$vid} -> {$lang}...");
            $rt = $tg->tlumacz($vid, $lang);
            $tg->zapiszProbe($vid, $lang, (bool)$rt['ok']);
            if ($rt['ok']) {
                $zrobioneTl++;
                $log("OK {$vid} {$lang}: {$rt['zdania']} zdań, czas {$rt['czas_s']} s");
            } else {
                $bledy++;
                $blad("BŁĄD tłumaczenia {$vid} {$lang}: {$rt['blad']}");
            }
        }
    };

    // --- 1) transkrypcje PL ---
    $cele = [];
    if ($onlyVideo !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $onlyVideo)) {
            $blad('Nieprawidłowe ID filmu YouTube: ' . $onlyVideo);
            return ['ok' => false];
        }
        $cele[] = ['video' => $onlyVideo, 'title' => ''];
    } elseif ($limit > 0) {
        $cele = $tg->znajdzBrakujace($limit);
        if (!$cele) $log('Wszystkie kazania z YouTube mają już transkrypcję PL.');
    }

    foreach ($cele as $k) {
        $vid = $k['video'];
        $maPL = is_file($transDir . '/' . $vid . '.pl.json');
        if ($onlyVideo !== '' && $maPL && !$odNowa) {
            $log("{$vid} ma już transkrypcję PL – uzupełniam tylko brakujące tłumaczenia (użyj --od-nowa, aby wygenerować PL ponownie).");
        } elseif (!$jestCzas()) {
            $log("Pomijam PL dla {$vid} – limit czasu uruchomienia.");
        } else {
            $log("Generuję PL dla {$vid}" . ($k['title'] !== '' ? " ({$k['title']})" : '') . '...');
            $r = $tg->generujPL($vid);
            if (!$r['ok']) {
                $bledy++;
                $blad("BŁĄD {$vid} PL: {$r['blad']} ({$r['czas_s']} s)");
                continue;
            }
            $zrobionePL++;
            $log("OK {$vid} PL: {$r['akapity']} akapitów, {$r['zdania']} zdań, długość {$r['dlugosc']} s, czas {$r['czas_s']} s (finish={$r['finishReason']})");
        }
        if (is_file($transDir . '/' . $vid . '.pl.json')) $tlumaczBrakujace($vid);
    }

    // --- 2) brakujące tłumaczenia starszych kazań, które mają już PL ---
    if ($onlyVideo === '' && $jezyki) {
        $braki = $tg->znajdzBrakujaceTlumaczenia($jezyki, 500);
        if (!$braki) {
            $log('Wszystkie kazania z transkrypcją PL mają już tłumaczenia: ' . strtoupper(implode(', ', $jezyki)) . '.');
        } else {
            $log('Brakujących tłumaczeń (' . strtoupper(implode(', ', $jezyki)) . '): ' . count($braki) . '.');
            $juz = array_map(fn($k) => $k['video'], $cele);
            foreach ($braki as $b) {
                if (in_array($b['video'], $juz, true)) continue;
                if ($limitTl <= 0 || !$jestCzas()) break;
                if (is_file($transDir . '/' . $b['video'] . '.' . $b['lang'] . '.json')) continue;
                if ($tg->pominieteTlumaczenie($b['video'], $b['lang'])) continue;
                $limitTl--;
                $log("Tłumaczę {$b['video']} -> {$b['lang']}" . ($b['title'] !== '' ? " ({$b['title']})" : '') . '...');
                $rt = $tg->tlumacz($b['video'], $b['lang']);
                $tg->zapiszProbe($b['video'], $b['lang'], (bool)$rt['ok']);
                if ($rt['ok']) {
                    $zrobioneTl++;
                    $log("OK {$b['video']} {$b['lang']}: {$rt['zdania']} zdań, czas {$rt['czas_s']} s");
                } else {
                    $bledy++;
                    $blad("BŁĄD tłumaczenia {$b['video']} {$b['lang']}: {$rt['blad']}");
                }
            }
            $zostalo = count($tg->znajdzBrakujaceTlumaczenia($jezyki, 500));
            $log("Pozostało brakujących tłumaczeń: {$zostalo}.");
        }
    }

    $log(sprintf('Podsumowanie: PL %d, tłumaczenia %d, błędy %d, czas %.1f s.', $zrobionePL, $zrobioneTl, $bledy, $uplynelo()));
    // Błędy Gemini (np. chwilowe 503) są zapisane w dzienniku; kod wyjścia 0, żeby OVH nie wyłączył zadania po 10 nieudanych próbach.
    return ['ok' => true, 'bledy' => $bledy];
});

if (empty($res['ok'])) {
    if (!empty($res['blad'])) $blad((string)$res['blad']);
    // zajęta blokada = inne uruchomienie w toku, to nie błąd
    exit(!empty($res['blad']) && str_contains((string)$res['blad'], 'już trwa') ? 0 : 1);
}
exit(0);
