<?php
// Jednorazowy instalator Grav (usuwa sie po uzyciu). Wywolanie: install-grav.php?t=ecd22b6afa941977
if (!isset($_GET['t']) || $_GET['t'] !== 'ecd22b6afa941977') { http_response_code(403); exit('no'); }
@set_time_limit(300); header('Content-Type: text/plain; charset=utf-8');
$zip = __DIR__ . '/grav.zip';
$url = 'https://getgrav.org/download/core/grav-admin/latest';
$ch = curl_init($url); $fp = fopen($zip, 'w');
curl_setopt_array($ch, [CURLOPT_FILE=>$fp, CURLOPT_FOLLOWLOCATION=>true, CURLOPT_TIMEOUT=>200, CURLOPT_USERAGENT=>'Mozilla/5.0']);
curl_exec($ch); echo "curl: ".curl_error($ch)." http=".curl_getinfo($ch, CURLINFO_HTTP_CODE)."\n"; curl_close($ch); fclose($fp);
echo "zip size: ".filesize($zip)."\n";
$z = new ZipArchive;
if ($z->open($zip) !== true) exit("zip open failed\n");
$z->extractTo(__DIR__ . '/_grav_tmp'); $z->close(); unlink($zip);
// przenies zawartosc grav-admin/ do biezacego katalogu
$src = __DIR__ . '/_grav_tmp/grav-admin';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
foreach ($it as $f) { $rel = substr($f->getPathname(), strlen($src)+1); $dst = __DIR__.'/'.$rel;
  if ($f->isDir()) { @mkdir($dst, 0755, true); } else { @mkdir(dirname($dst), 0755, true); rename($f->getPathname(), $dst); } }
echo "Grav zainstalowany.\n";
@unlink(__FILE__);
