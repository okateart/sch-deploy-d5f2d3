<?php
// Jednorazowy skrypt: nakłada pliki z _stage/ na docelowe ścieżki, czyści cache Grava i usuwa się.
// Wywołanie: apply-stage.php?t=<token>
if (!isset($_GET['t']) || !hash_equals('c85b69477de53908cfd94d33f781df48', (string)$_GET['t'])) { http_response_code(403); exit('no'); }
@set_time_limit(120);
header('Content-Type: text/plain; charset=utf-8');
$root = __DIR__;
$stage = $root . '/_stage';
$errors = 0;
function say($m) { echo $m . "\n"; }
function fail($m) { global $errors; $errors++; say('BŁĄD: ' . $m); }

function put($from, $to) {
    $dir = dirname($to);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) { fail("nie mogę utworzyć katalogu $dir"); return false; }
    $tmp = $to . '.new' . getmypid();
    if (!@copy($from, $tmp)) { fail("nie mogę skopiować do $tmp"); return false; }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $to)) {
        // rename nie zawsze działa nad istniejącym plikiem innego właściciela: spróbuj skasować i przenieść
        if (file_exists($to)) { @unlink($to); }
        if (!@rename($tmp, $to)) {
            if (!@copy($from, $to)) { @unlink($tmp); fail("nie mogę zapisać $to"); return false; }
            @unlink($tmp);
        }
    }
    @chmod($to, 0644);
    return true;
}
function rrmdir($d) {
    if (!is_dir($d)) return true;
    $ok = true;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $ok = ($f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname())) && $ok;
    }
    return @rmdir($d) && $ok;
}

say('apply-stage: katalog główny = ' . $root);
if (!is_dir($stage)) { fail('brak katalogu _stage/ (czy wdrożenie Git się wykonało?)'); say('Skrypt NIE został usunięty.'); exit; }

// 1. Pliki z _stage -> docelowe ścieżki
$map = [
    '/htaccess' => '/.htaccess',
    '/robots.txt' => '/robots.txt',
    '/user/config/system.yaml' => '/user/config/system.yaml',
    '/user/pages/01.home/default.md' => '/user/pages/01.home/default.md',
    '/user/pages/02.typography/default.md' => '/user/pages/02.typography/default.md', // wersja z published: false
];
foreach ($map as $src => $dst) {
    if (!is_file($stage . $src)) { fail("brak pliku w _stage: $src"); continue; }
    if (put($stage . $src, $root . $dst)) say('OK: zapisano ' . ltrim($dst, '/'));
}

// 2. AuthUserFile = bezwzględna ścieżka tego hostingu (__DIR__/.htpasswd)
$ht = $root . '/.htaccess';
$pw = $root . '/.htpasswd';
if (is_file($ht)) {
    $c = file_get_contents($ht);
    $n = preg_replace_callback('/^AuthUserFile .*$/m', function () use ($pw) { return 'AuthUserFile ' . $pw; }, $c, -1, $cnt);
    if ($cnt === 1 && $n !== null) {
        if (file_put_contents($ht, $n) === false) fail('nie mogę zapisać AuthUserFile w .htaccess');
        else { @chmod($ht, 0644); say('OK: AuthUserFile ustawiony na ' . $pw); }
    } else {
        fail('nie znalazłem linii AuthUserFile w .htaccess');
    }
}
if (is_file($pw)) { say('OK: .htpasswd istnieje (' . filesize($pw) . ' B)'); @chmod($pw, 0644); }
else fail('.htpasswd NIE istnieje pod ' . $pw . ' (Basic auth da błąd 500)');

// 3. Czyszczenie cache Grava (zawartość cache/)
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
} else { say('cache/ nie istnieje (pomijam)'); }

// 4. Sprzątanie
if ($errors === 0) {
    if (rrmdir($stage)) say('OK: usunięto _stage/'); else fail('nie udało się usunąć _stage/');
}
if ($errors === 0) {
    say('Gotowe. Skrypt usuwa się.');
    @unlink(__FILE__);
} else {
    say("Błędów: $errors. Skrypt i _stage/ zostały (można wywołać ponownie).");
}
