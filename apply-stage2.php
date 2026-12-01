<?php
// Jednorazowy skrypt: zdejmuje Basic auth (nadpisuje .htaccess i robots.txt z _stage/), czyści cache Grava i usuwa się.
// Wywołanie: apply-stage2.php?t=<token>
if (!isset($_GET['t']) || !hash_equals('55d540dfcc5bf02f5f67e70a6bbec226', (string)$_GET['t'])) { http_response_code(403); exit('no'); }
@set_time_limit(120);
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
$root = __DIR__;
$stage = $root . '/_stage';
$errors = 0;
function say($m) { echo $m . "\n"; }
function fail($m) { global $errors; $errors++; say('BŁĄD: ' . $m); }

function put($from, $to) {
    $tmp = $to . '.new' . getmypid();
    if (!@copy($from, $tmp)) { fail("nie mogę skopiować do $tmp"); return false; }
    @chmod($tmp, 0644);
    if (!@rename($tmp, $to)) {
        if (file_exists($to)) { @unlink($to); }
        if (!@rename($tmp, $to)) {
            if (!@copy($from, $to)) { @unlink($tmp); fail("nie mogę zapisać $to"); return false; }
            @unlink($tmp);
        }
    }
    @chmod($to, 0644);
    clearstatcache(true, $to);
    // odczyt zwrotny: zawartość docelowego pliku musi być identyczna ze źródłem
    if (!is_file($to) || sha1_file($to) !== sha1_file($from)) { fail("po zapisie zawartość $to różni się od źródła"); return false; }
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

say('apply-stage2: katalog główny = ' . $root);
if (!is_dir($stage)) { fail('brak katalogu _stage/ (czy wdrożenie Git się wykonało?)'); say('Skrypt NIE został usunięty.'); exit; }

$map = [
    '/htaccess-open' => '/.htaccess',
    '/robots-open.txt' => '/robots.txt',
];
foreach ($map as $src => $dst) {
    if (!is_file($stage . $src)) { fail("brak pliku w _stage: $src"); continue; }
    if (put($stage . $src, $root . $dst)) {
        $first = trim((string)strtok((string)file_get_contents($root . $dst), "\n"));
        say('OK: zapisano ' . ltrim($dst, '/') . ' (' . filesize($root . $dst) . ' B, sha1 zgodny ze źródłem, pierwsza linia: ' . $first . ')');
    }
}
// kontrola: .htaccess nie może zawierać dyrektyw Basic auth
$c = @file_get_contents($root . '/.htaccess');
if ($c === false || preg_match('/^\s*(AuthType|AuthUserFile|Require valid-user)/mi', $c)) fail('.htaccess nadal zawiera Basic auth');
else say('OK: .htaccess bez Basic auth, z nagłówkiem X-Robots-Tag: ' . (strpos($c, 'X-Robots-Tag') !== false ? 'tak' : 'NIE'));

// cache Grava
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

if ($errors === 0) {
    if (rrmdir($stage)) say('OK: usunięto _stage/'); else fail('nie udało się usunąć _stage/');
}
if ($errors === 0) { say('Gotowe. Skrypt usuwa się.'); @unlink(__FILE__); }
else say("Błędów: $errors. Skrypt i _stage/ zostały (można wywołać ponownie).");
