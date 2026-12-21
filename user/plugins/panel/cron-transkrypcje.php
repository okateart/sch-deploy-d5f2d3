<?php
/**
 * Skrypt CLI pod CRON OVH: generuje transkrypcję najnowszego brakującego kazania przez Gemini API.
 * Ścieżka do wpisania w panelu OVH CRON: www/user/plugins/panel/cron-transkrypcje.php
 *
 * Opcje CLI:
 *   --force              ignoruje wyłącznik w configu (do ręcznego uruchomienia)
 *   --video=<11 znaków>  generuje transkrypcję dla konkretnego filmu YouTube
 *   --limit=<N>          maksymalna liczba kazań na jedno uruchomienie (domyślnie 1)
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('Forbidden');
}

@set_time_limit(300);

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

$themeDir = $root . '/user/themes/schpulawska/classes';
if (!class_exists('Grav\\Theme\\Schpulawska\\Tresci') && is_file($themeDir . '/Tresci.php')) require_once $themeDir . '/Tresci.php';
if (!class_exists('Grav\\Theme\\Schpulawska\\Transkrypcje') && is_file($themeDir . '/Transkrypcje.php')) require_once $themeDir . '/Transkrypcje.php';
require_once __DIR__ . '/classes/TranskrypcjeGemini.php';

$opts = getopt('', ['force', 'video::', 'limit::']);
$force = array_key_exists('force', $opts);
$onlyVideo = isset($opts['video']) ? trim((string)$opts['video']) : '';
$limit = isset($opts['limit']) ? max(1, min(10, (int)$opts['limit'])) : 1;

$tg = \Grav\Plugin\Panel\TranskrypcjeGemini::fromGrav();
$cfg = $tg->wczytajConfig();

if (!$force && empty($cfg['wlaczone'])) {
    echo "[transkrypcje-gemini] Automatyczne generowanie wyłączone w /panel/kazania (użyj --force do testu).\n";
    exit(0);
}
if ($tg->kluczApi($cfg) === '') {
    fwrite(STDERR, "[transkrypcje-gemini] Błąd: brak klucza API Gemini (zapisz go w /panel/kazania albo ustaw GEMINI_API_KEY).\n");
    exit(1);
}

$res = $tg->zBlokada(function () use ($tg, $cfg, $onlyVideo, $limit) {
    $cele = [];
    if ($onlyVideo !== '') {
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $onlyVideo)) {
            return ['ok' => false, 'blad' => 'Nieprawidłowe ID filmu YouTube: ' . $onlyVideo];
        }
        $cele[] = ['video' => $onlyVideo, 'title' => ''];
    } else {
        $cele = $tg->znajdzBrakujace($limit);
    }

    if (!$cele) {
        echo "[transkrypcje-gemini] Wszystkie kazania z YouTube mają już transkrypcję PL.\n";
        return ['ok' => true, 'zrobione' => 0];
    }

    $okAll = true;
    foreach ($cele as $k) {
        $vid = $k['video'];
        echo "[transkrypcje-gemini] Generuję PL dla {$vid}" . ($k['title'] !== '' ? " ({$k['title']})" : '') . "...\n";
        $r = $tg->generujPL($vid);
        if (!$r['ok']) {
            fwrite(STDERR, "[transkrypcje-gemini] BŁĄD {$vid}: {$r['blad']} ({$r['czas_s']} s)\n");
            $okAll = false;
            continue;
        }
        echo "[transkrypcje-gemini] OK {$vid} PL: {$r['akapity']} akapitów, {$r['zdania']} zdań, długość {$r['dlugosc']} s, czas {$r['czas_s']} s (finish={$r['finishReason']})\n";
        foreach ((array)($cfg['tlumacz_jezyki'] ?? []) as $lang) {
            echo "[transkrypcje-gemini] Tłumaczę {$vid} -> {$lang}...\n";
            $rt = $tg->tlumacz($vid, $lang);
            if ($rt['ok']) {
                echo "[transkrypcje-gemini] OK {$vid} {$lang}: {$rt['zdania']} zdań, czas {$rt['czas_s']} s\n";
            } else {
                fwrite(STDERR, "[transkrypcje-gemini] BŁĄD tłumaczenia {$vid} {$lang}: {$rt['blad']}\n");
            }
        }
    }
    return ['ok' => $okAll];
});

if (empty($res['ok'])) {
    if (!empty($res['blad'])) fwrite(STDERR, "[transkrypcje-gemini] {$res['blad']}\n");
    exit(1);
}
exit(0);
