<?php
// Jednorazowy skrypt: zamienia treść strony głównej (user/pages/01.home/default.md) na wersję z panelem (schemat v2)
// z _stage-home/default.md, czyści cache Grava, usuwa _stage-home/ i siebie.
// Wywołanie: apply-home.php?t=<token>
if (!isset($_GET['t']) || !hash_equals('d92bede9f5d00c6e945481f1f9d5866a', (string)$_GET['t'])) { http_response_code(403); exit('no'); }
@set_time_limit(60);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
$root = __DIR__;
$src = $root . '/_stage-home/default.md';
$dst = $root . '/user/pages/01.home/default.md';
$flag = $root . '/user/data/.apply-home.done';
$errors = 0;
function say($m) { echo $m . "\n"; }
function fail($m) { global $errors; $errors++; say('BŁĄD: ' . $m); }
function rrmdir($d) {
    if (!is_dir($d)) return true;
    $ok = true;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $ok = ($f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname())) && $ok;
    }
    return @rmdir($d) && $ok;
}

if (is_file($flag)) http_response_code(410);
say('apply-home: katalog główny = ' . $root);
// Zabezpieczenie: skrypt zadziałał już kiedyś (np. wdrożenie Git przywróciło go z repo) => nie nadpisuj edycji z panelu.
if (is_file($flag)) { say('Już wykonano wcześniej (' . trim((string)@file_get_contents($flag)) . '). Niczego nie zmieniam.'); @unlink(__FILE__); exit; }
if (!is_file($src)) { fail('brak pliku _stage-home/default.md (czy wdrożenie Git się wykonało?)'); say('Skrypt NIE został usunięty.'); exit; }
if (!is_dir(dirname($dst))) { fail('brak katalogu ' . dirname($dst)); exit; }

// 1. Kopia zapasowa dotychczasowej treści (poza katalogiem stron, żeby Grav jej nie wczytał)
$bakdir = $root . '/user/data';
if (!is_dir($bakdir)) @mkdir($bakdir, 0755, true);
if (is_file($dst)) {
    $bak = $bakdir . '/home-default.' . date('Ymd-His') . '.md.bak';
    if (@copy($dst, $bak)) say('OK: kopia dotychczasowej strony głównej: user/data/' . basename($bak)); else say('Uwaga: nie udało się zrobić kopii zapasowej');
}

// 2. Nadpisanie (plik tymczasowy + rename, prawa 0644, odczyt zwrotny)
$tmp = $dst . '.new' . getmypid();
if (!@copy($src, $tmp)) { fail('nie mogę skopiować do ' . $tmp); }
else {
    @chmod($tmp, 0644);
    if (!@rename($tmp, $dst)) {
        if (file_exists($dst)) @unlink($dst);
        if (!@rename($tmp, $dst) && !@copy($src, $dst)) { @unlink($tmp); fail('nie mogę zapisać ' . $dst); }
        @unlink($tmp);
    }
    @chmod($dst, 0644);
    clearstatcache(true, $dst);
    if (!is_file($dst) || sha1_file($dst) !== sha1_file($src)) fail('po zapisie zawartość default.md różni się od źródła');
    else say('OK: zapisano user/pages/01.home/default.md (' . filesize($dst) . ' B, sha1 zgodny ze źródłem)');
}

// 3. Cache Grava
$cache = $root . '/cache';
if (is_dir($cache)) {
    $n = 0;
    foreach (new DirectoryIterator($cache) as $f) {
        if ($f->isDot()) continue;
        $name = $f->getFilename();
        if ($name === 'index.html' || $name === '.gitkeep') continue;
        if ($f->isDir() && !$f->isLink()) { rrmdir($f->getPathname()); } else { @unlink($f->getPathname()); }
        $n++;
    }
    say("OK: wyczyszczono cache/ ($n pozycji)");
}

// 4. Sprzątanie i znacznik wykonania
if ($errors === 0) {
    @file_put_contents($flag, date('c'));
    if (rrmdir($root . '/_stage-home')) say('OK: usunięto _stage-home/'); else fail('nie udało się usunąć _stage-home/');
}
if ($errors === 0) { say('Gotowe. Skrypt usuwa się.'); @unlink(__FILE__); }
else say("Błędów: $errors. Skrypt i _stage-home/ zostały (można wywołać ponownie).");
