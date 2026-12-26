<?php
namespace Grav\Plugin;

use Grav\Common\Plugin;
use Grav\Common\Yaml;
use Grav\Events\PermissionsRegisterEvent;
use Grav\Framework\Acl\PermissionsReader;
use Grav\Plugin\Panel\Galeria;
use Grav\Plugin\Panel\Historia;
use Grav\Plugin\Panel\Redakcja;
use Grav\Plugin\Panel\Migracje;
use Grav\Plugin\Panel\Sanitizer;
use Grav\Plugin\Panel\TranskrypcjeGemini;
use Grav\Theme\Schpulawska\Wybor;
use Grav\Theme\Schpulawska\KolorKal;
use Grav\Theme\Schpulawska\Ikony;

require_once __DIR__ . '/classes/Sanitizer.php';
require_once __DIR__ . '/classes/Galeria.php';
require_once __DIR__ . '/classes/Redakcja.php';
require_once __DIR__ . '/classes/Historia.php';
require_once __DIR__ . '/classes/Migracje.php';
require_once __DIR__ . '/classes/TranskrypcjeGemini.php';
require_once __DIR__ . '/classes/PanelLogowanie.php';
$wybor = dirname(__DIR__, 2) . '/themes/schpulawska/classes/Wybor.php';
if (is_file($wybor)) require_once $wybor;
$tresci = dirname(__DIR__, 2) . '/themes/schpulawska/classes/Tresci.php';
if (is_file($tresci)) require_once $tresci;
$ikony = dirname(__DIR__, 2) . '/themes/schpulawska/classes/Ikony.php';
if (is_file($ikony)) require_once $ikony;

/**
 * Panel redaktora (/panel) – prosty, polski panel dla osób bez wiedzy technicznej.
 *
 * - Logowanie kontem Grava z uprawnieniem panel.edytor (albo administrator). Bez dostępu do ustawień, wtyczek i /admin.
 * - Każdy formularz ma token CSRF; po 5 nieudanych logowaniach z jednego adresu IP – blokada na 15 minut.
 * - Zapisuje do tych samych plików stron (.md) co Admin: user/pages/90.wspolne/... i podstrony lokalizacji (szablon „tresc”).
 * - Każdy zapis w panelu ma też kopię w user/data/redakcja/ (poza Gitem). Po wdrożeniu Git kopia wraca na swoje miejsce, więc edycje redaktorów nie giną.
 * - Usunięcie wpisu przenosi jego katalog do user/data/panel-kosz/ (można przywrócić).
 * - Stopka „Website: okate.art” jest w szablonie motywu – panel nie ma do niej dostępu.
 */
class PanelPlugin extends Plugin
{
    private const TYPES = [
        'aktualnosc' => ['folder' => '02.aktualnosci', 'template' => 'aktualnosc', 'nazwa' => 'Aktualność', 'mn' => 'Aktualności'],
        'wydarzenie' => ['folder' => '03.wydarzenia', 'template' => 'wydarzenie', 'nazwa' => 'Wydarzenie', 'mn' => 'Wydarzenia'],
        'seria' => ['folder' => '01.kazania', 'template' => 'seria-kazan', 'nazwa' => 'Seria nauczań', 'mn' => 'Serie nauczań'],
    ];
    private const GDZIE = ['razem' => 'Mokotów i Ursynów razem', 'mokotow' => 'Tylko Mokotów', 'ursynow' => 'Tylko Ursynów'];

    private $user = null;
    private $msg = [];
    private $isHome = false;
    private $pageKind = 'pulpit'; // pulpit (wyśrodkowany) albo edycja (pełna szerokość z podziałem)
    private $sortPath = '';
    private $editor = false; // strona ma pola WYSIWYG → ładujemy TinyMCE
    private $historiaAkcja = null; // nadpisuje typ wpisu w historii (np. przywrócenie)
    private $ciszaCache = false; // zbiorczy zapis: wyczyść cache raz na końcu
    private ?string $htmlCacheKey = null;
    private $htmlCacheLock = null;

    public static function getSubscribedEvents(): array
    {
        return [
            'onPluginsInitialized' => ['przywrocRedakcje', 10000],
            'onPagesInitialized' => ['onPagesInitialized', 200],
            'onOutputGenerated' => ['saveHtmlCache', -100],
            PermissionsRegisterEvent::class => ['onRegisterPermissions', 900],
        ];
    }

    /** Dodaje uprawnienia panelu (edytor, historia) do listy w Admin2 (Użytkownicy → Uprawnienia). */
    public function onRegisterPermissions(PermissionsRegisterEvent $event): void
    {
        $event->permissions->addActions(PermissionsReader::fromYaml('plugin://panel/permissions.yaml'));
    }

    /** Katalog cache gotowych stron HTML dla gości (czyszczony przy każdym zapisie w /panel). */
    private function htmlCacheDir(): string
    {
        return rtrim((string)$this->grav['locator']->findResource('cache://', true), '/') . '/sch-html';
    }

    /** Czyści cache Grava + cache gotowych stron HTML + znacznik przywracania redakcji. */
    private function clearAllCache(string $mode = 'standard'): void
    {
        try { $this->grav['cache']->clearCache($mode); } catch (\Throwable $e) {}
        $dir = $this->htmlCacheDir();
        if (is_dir($dir)) {
            foreach (glob($dir . '/*.html') ?: [] as $f) @unlink($f);
        }
        $stamp = rtrim((string)$this->grav['locator']->findResource('cache://', true), '/') . '/redakcja-ok.stamp';
        if (is_file($stamp)) @unlink($stamp);
    }

    /**
     * Przywraca treści z /panel nad pliki z Git, zanim Grav wczyta strony, a potem – dla publicznych żądań GET –
     * serwuje gotowy HTML z krótkiego cache (TTL 5 min + stale-while-revalidate pod blokadą, bez stampede).
     */
    public const SCH_BUILD = 'perf-2';

    public function przywrocRedakcje(): void
    {
        if (PHP_SAPI !== 'cli' && !headers_sent()) header('X-Sch-Build: ' . self::SCH_BUILD);
        if ($this->isAdmin()) return;

        // 1) Szybkie sprawdzenie redakcji: pełne skanowanie SHA-256 tylko raz na 60 s albo po wdrożeniu (nowy .git/HEAD / pusty cache)
        $cacheRoot = rtrim((string)$this->grav['locator']->findResource('cache://', true), '/');
        $stampFile = $cacheRoot . '/redakcja-ok.stamp';
        $gitHead = GRAV_ROOT . '/.git/HEAD';
        $gitSig = is_file($gitHead) ? (string)@filemtime($gitHead) . ':' . (string)@filesize($gitHead) : '0';
        $needSync = true;
        if (is_file($stampFile) && (time() - (int)@filemtime($stampFile)) < 60) {
            if (trim((string)@file_get_contents($stampFile)) === $gitSig) $needSync = false;
        }
        if ($needSync) {
            if (!is_dir($cacheRoot)) @mkdir($cacheRoot, 0775, true);
            $lf = @fopen($cacheRoot . '/.lock-redakcja', 'c');
            if (!$lf || flock($lf, LOCK_EX | LOCK_NB)) {
                try {
                    $n = Redakcja::przywroc($this->grav);
                    $m = 0;
                    try { $m = Migracje::naprawWidocznoscGrup($this->grav); } catch (\Throwable $e) { $m = 0; }
                    if ($n + $m > 0) $this->clearAllCache('standard');
                    @file_put_contents($stampFile, $gitSig);
                } finally {
                    if ($lf) { flock($lf, LOCK_UN); fclose($lf); }
                }
            } elseif ($lf) {
                fclose($lf);
            }
        }

        // 2) Pełnostronicowy cache HTML dla publicznych GET/HEAD (omija Twig, Tresci::serie i ładowanie stron)
        $this->serveHtmlCache();
    }

    private function serveHtmlCache(): void
    {
        if (PHP_SAPI === 'cli') return;
        $bypass = function (string $why) { if (!headers_sent()) header('X-Sch-Cache: BYPASS-' . $why); };
        $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        if ($method !== 'GET' && $method !== 'HEAD') { $bypass('method'); return; }
        // Zalogowany w Gravie (sesja z użytkownikiem) – bez cache. Samo Basic Auth (.htaccess) ani pusta sesja nie wyłączają cache.
        foreach ($_COOKIE as $ck => $cv) {
            if (str_starts_with((string)$ck, 'grav-rememberme')) { $bypass('login'); return; }
        }
        if (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest') return;

        $reqUri = (string)($_SERVER['REQUEST_URI'] ?? '/');
        $qPos = strpos($reqUri, '?');
        $path = $qPos === false ? $reqUri : substr($reqUri, 0, $qPos);
        $qs = $qPos === false ? '' : substr($reqUri, $qPos + 1);
        $normPath = '/' . trim($path, '/');

        $panelRoute = '/' . trim((string)$this->config->get('plugins.panel.route', '/panel'), '/');
        foreach ([$panelRoute, '/admin', '/api-feed'] as $skip) {
            if ($normPath === $skip || str_starts_with($normPath, $skip . '/')) { $bypass('route'); return; }
        }
        if (str_contains($normPath, '/ics') || str_ends_with($normPath, '.json') || str_ends_with($normPath, '.xml')) return;
        // Pozwól na cache tylko bez parametrów albo dla /nauczanie/seria?s=<slug>
        if ($qs !== '' && !preg_match('/^s=[A-Za-z0-9_-]{1,120}$/', $qs)) { $bypass('query'); return; }

        $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'default'));
        // audyt 12/2026: data (Europe/Warsaw) w kluczu – po północy zestaw hero z zakresem dat zmienia się bez czekania na odświeżenie kopii
        $dzien = (new \DateTime('now', new \DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
        $key = sha1($host . '|' . $normPath . '?' . $qs . '|' . $dzien);
        $dir = $this->htmlCacheDir();
        $file = $dir . '/' . $key . '.html';
        $ttl = 300;        // 5 minut świeżości
        $staleMax = 86400; // do doby zapasu: stara kopia idzie od razu, odświeżenie po wysłaniu odpowiedzi

        if (is_file($file)) {
            $age = time() - (int)@filemtime($file);
            if ($age < $ttl) {
                $this->emitHtmlCache($file, 'HIT', $method === 'HEAD');
            }
            if ($age < $staleMax) {
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                $lf = @fopen($dir . '/.lock-' . $key, 'c');
                if ($lf && !flock($lf, LOCK_EX | LOCK_NB)) {
                    fclose($lf);
                    $this->emitHtmlCache($file, 'STALE', $method === 'HEAD');
                }
                // Ten jeden proces odświeży stronę i zapisze ją w onOutputGenerated
                $this->htmlCacheLock = $lf ?: null;
                $this->htmlCacheKey = $key;
                if (function_exists('fastcgi_finish_request') && !headers_sent()) {
                    // Gość dostaje starą kopię natychmiast, render leci już po zamknięciu połączenia
                    header('Content-Type: text/html; charset=UTF-8');
                    header('Cache-Control: public, max-age=60, stale-while-revalidate=300');
                    header('X-Sch-Cache: STALE-REFRESH');
                    header('X-Sch-Cache-Age: ' . $age);
                    if ($method !== 'HEAD') readfile($file);
                    while (ob_get_level() > 0) @ob_end_flush();
                    flush();
                    ignore_user_abort(true);
                    fastcgi_finish_request();
                    ob_start(static fn() => ''); // reszta wyjścia Grava do kosza
                    return;
                }
                if (!headers_sent()) header('X-Sch-Cache: MISS-REFRESH');
                return;
            }
        }

        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        $lf = @fopen($dir . '/.lock-' . $key, 'c');
        if ($lf && flock($lf, LOCK_EX | LOCK_NB)) {
            $this->htmlCacheLock = $lf;
            $this->htmlCacheKey = $key;
        } elseif ($lf) {
            fclose($lf);
        }
        if (!headers_sent()) header('X-Sch-Cache: MISS');
    }

    private function emitHtmlCache(string $file, string $state, bool $headOnly): void
    {
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8');
            header('Cache-Control: public, max-age=60, stale-while-revalidate=300');
            header('X-Sch-Cache: ' . $state);
            header('X-Sch-Cache-Age: ' . (time() - (int)@filemtime($file)));
        }
        if (!$headOnly) readfile($file);
        exit;
    }

    public function saveHtmlCache(): void
    {
        if ($this->htmlCacheKey === null) return;
        $key = $this->htmlCacheKey;
        $this->htmlCacheKey = null;
        try {
            $code = http_response_code();
            $out = (string)($this->grav->output ?? '');
            if (($code === false || $code === 200) && strlen($out) > 200 && stripos($out, '</html>') !== false) {
                $dir = $this->htmlCacheDir();
                if (!is_dir($dir)) @mkdir($dir, 0775, true);
                $file = $dir . '/' . $key . '.html';
                $tmp = $file . '.tmp.' . getmypid();
                if (@file_put_contents($tmp, $out) !== false) @rename($tmp, $file);
                else { @unlink($tmp); if (!headers_sent()) header('X-Sch-Cache-Write: FAIL'); }
                if (!headers_sent()) header('Cache-Control: public, max-age=60, stale-while-revalidate=300');
            }
        } finally {
            if ($this->htmlCacheLock) {
                flock($this->htmlCacheLock, LOCK_UN);
                fclose($this->htmlCacheLock);
                $this->htmlCacheLock = null;
            }
        }
    }

    public function onPagesInitialized(): void
    {
        if ($this->isAdmin()) return;
        $route = rtrim((string)$this->config->get('plugins.panel.route', '/panel'), '/');
        $path = rtrim((string)$this->grav['uri']->path(), '/');
        if ($path !== $route && strpos($path, $route . '/') !== 0) return;
        $sub = trim(substr($path, strlen($route)), '/');
        $this->handle($route, $sub);
        exit;
    }

    /* ======================================================================= */

    private function session() { return $this->grav['session']; }
    private function sget(string $k) { $s = $this->session(); return $s->{$k} ?? null; }
    private function sset(string $k, $v): void { $s = $this->session(); $s->{$k} = $v; }

    private function csrf(): string
    {
        $t = $this->sget('panel_csrf');
        if (!$t) { $t = bin2hex(random_bytes(24)); $this->sset('panel_csrf', $t); }
        return $t;
    }
    /** audyt 12/2026: najmniejszy z limitów PHP (upload_max_filesize, post_max_size) w bajtach – dla JS zmniejszającego zdjęcia przed wysłaniem. */
    /** t424u: siatka 3×3 położenia napisu hero (radio „pion-poziom”). */
    private function siatkaPozycji(string $p, string $v, string $h): string
    {
        $o = '<div class="poz3" role="radiogroup" aria-label="Położenie napisu">';
        $nv = ['top' => 'góra', 'middle' => 'środek', 'bottom' => 'dół']; $nh = ['left' => 'lewo', 'center' => 'środek', 'right' => 'prawo'];
        foreach ($nv as $a => $an) foreach ($nh as $b => $bn) {
            $val = $a . '-' . $b;
            $o .= '<label title="' . $an . ' – ' . $bn . '"><input type="radio" name="' . $p . '[pozycja]" value="' . $val . '"' . ($a === $v && $b === $h ? ' checked' : '') . '><span></span></label>';
        }
        return $o . '</div>';
    }

    /** t431u: pola „Filtr zdjęcia” (preset + suwaki); działa na cały pokaz zdjęć, zestaw hero może nadpisać preset. */
    private function filtrPola(array $F): string
    {
        $HZ = \Grav\Theme\Schpulawska\HeroZestawy::class;
        if (!class_exists($HZ)) return '';
        $f = $HZ::filtr($F);
        $pre = []; $data = [];
        foreach ($HZ::FILTRY as $k => $d) { $pre[$k] = $d[0]; $data[$k] = ['p' => $d[1], 'j' => $d[2], 'k' => $d[3], 'n' => $d[4], 'c' => $d[5]]; }
        $o = '<div data-filtr=\'' . $this->h(json_encode($data)) . '\'>' . $this->field('filtr_preset', 'Gotowy filtr', $this->selectOpts('filtr_preset', $pre, $f['preset']), 'Wybór ustawia suwaki poniżej; potem możesz je dostroić.', 'fld-short');
        foreach (['p' => ['Przyciemnienie', 0, 80, '%'], 'j' => ['Jasność', 50, 150, '%'], 'k' => ['Kontrast', 50, 160, '%'], 'n' => ['Nasycenie', 0, 200, '%'], 'c' => ['Ciepło (− chłodniej, + cieplej)', -50, 50, '']] as $k => [$l, $min, $max, $u])
            $o .= '<div class="fld fld-range"><label for="filtr_' . $k . '">' . $l . ': <output data-out="filtr_' . $k . '">' . $f[$k] . $u . '</output></label><input type="range" id="filtr_' . $k . '" name="filtr_' . $k . '" min="' . $min . '" max="' . $max . '" value="' . $f[$k] . '" data-u="' . $u . '"></div>';
        return $o . '<p class="hint">Działa na wszystkie zdjęcia w tle (bez zmiany plików). Napis zostaje czytelny dzięki cieniowaniu tylko po jego stronie. Zestaw hero może mieć własny gotowy filtr (np. ciepły na Boże Narodzenie).</p></div>';
    }

    private function limitUploadu(): int
    {
        $b = function (string $v): int { $v = trim($v); if ($v === '' || $v === '-1') return 0; $n = (float)$v; $u = strtolower(substr($v, -1)); return (int)($n * ($u === 'g' ? 1073741824 : ($u === 'm' ? 1048576 : ($u === 'k' ? 1024 : 1)))); };
        $l = array_filter([$b((string)ini_get('upload_max_filesize')), $b((string)ini_get('post_max_size')), (int)$this->config->get('plugins.panel.max_mb', 12) * 1048576]);
        return $l ? min($l) : 12582912;
    }

    /** SZC-52: czy to żądanie AJAX panelu, które oczekuje odpowiedzi JSON (a nie strony HTML). */
    private function zadanieAjax(array $parts): bool
    {
        $a = (string)($parts[0] ?? ''); $b = (string)($parts[1] ?? '');
        if ($a === 'galeria' && in_array($b, ['lista', 'kategoria', 'wgraj'], true)) return true;
        if ($a === 'obraz') return true;
        if ($a === 'kalendarz' && $b === 'akcja') return true;
        if ($a === 'kazanie' && $b === 'opis') return true;
        if (!empty($_POST['_ajax'])) return true;
        if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) return true;
        return strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== '';
    }

    /** SZC-52: odpowiedź JSON dla AJAX panelu; pola blad/err/error/errors – różne części panel.js czytają różne klucze. */
    private function jsonPanel(array $data, int $code = 200): void
    {
        while (ob_get_level() > 0) @ob_end_clean();
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        if (isset($data['blad'])) {
            $data += ['err' => $data['blad'], 'error' => $data['blad'], 'errors' => [$data['blad']]];
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** Wysłane dane przekroczyły post_max_size – PHP wtedy wyrzuca cały formularz (pusty $_POST i $_FILES). */
    private function postZaDuzy(): bool
    {
        return ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0;
    }

    private function checkCsrf(): bool
    {
        $t = (string)($_POST['_t'] ?? '');
        return $t !== '' && hash_equals($this->csrf(), $t);
    }

    private function base(): string { return rtrim($this->grav['uri']->rootUrl(false), '/') . rtrim((string)$this->config->get('plugins.panel.route', '/panel'), '/'); }
    private function redirect(string $sub = '', string $flash = ''): void
    {
        if ($flash !== '') $this->sset('panel_flash', $flash);
        header('Location: ' . $this->base() . ($sub !== '' ? '/' . $sub : ''), true, 303);
        exit;
    }

    private function headers(bool $wIframe = false): void
    {
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store, private');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
        header($wIframe ? 'X-Frame-Options: SAMEORIGIN' : 'X-Frame-Options: DENY');
        // Podgląd na żywo jest w ramce z tego samego adresu (frame-src 'self' / blob). Odpowiedź podglądu pozwala się osadzić tylko u siebie (frame-ancestors 'self').
        $fonts = $wIframe ? " font-src 'self' data: https://fonts.gstatic.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com;" : " font-src 'self' data:; style-src 'self' 'unsafe-inline';";
        $frames = "'self' blob: https://www.google.com https://maps.google.com https://www.youtube.com https://www.youtube-nocookie.com https://player.vimeo.com";
        $anc = $wIframe ? "'self'" : "'none'";
        header("Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: https:;" . $fonts . " script-src 'self' 'unsafe-inline'; frame-src $frames; frame-ancestors $anc; form-action 'self'; base-uri 'self'; object-src 'none'; media-src 'self' blob:"); // t537u: nowy film nagłówka w podglądzie (blob:)
    }

    /* ---------------------------- logowanie ---------------------------- */

    private function ip(): string { return (string)($_SERVER['REMOTE_ADDR'] ?? '0'); }
    private function attemptsFile(): string
    {
        $d = $this->grav['locator']->findResource('user://data', true) . '/panel';
        if (!is_dir($d)) @mkdir($d, 0755, true);
        return $d . '/proby-logowania.json';
    }
    private function blocked(): int
    {
        $a = json_decode((string)@file_get_contents($this->attemptsFile()), true) ?: [];
        $r = $a[sha1($this->ip())] ?? null;
        $lim = (int)$this->config->get('plugins.panel.proby', 5);
        $min = (int)$this->config->get('plugins.panel.blokada_min', 15);
        if ($r && $r['n'] >= $lim && time() - $r['t'] < $min * 60) return (int)ceil(($min * 60 - (time() - $r['t'])) / 60);
        return 0;
    }
    private function noteAttempt(bool $ok): void
    {
        $f = $this->attemptsFile();
        $a = json_decode((string)@file_get_contents($f), true) ?: [];
        $k = sha1($this->ip());
        if ($ok) unset($a[$k]);
        else {
            $r = $a[$k] ?? ['n' => 0, 't' => time()];
            if (time() - $r['t'] > 3600) $r = ['n' => 0, 't' => time()];
            $r['n']++; $r['t'] = time(); $a[$k] = $r;
        }
        foreach ($a as $kk => $r) if (time() - $r['t'] > 86400) unset($a[$kk]);
        @file_put_contents($f, json_encode($a), LOCK_EX);
    }
    private function canUse($u): bool
    {
        if (!$u || !$u->exists() || ($u->get('state', 'enabled') !== 'enabled')) return false;
        return (bool)($u->authorize('panel.edytor') || $u->get('access.panel.edytor') || $u->authorize('admin.super'));
    }
    private function currentUser()
    {
        $name = $this->sget('panel_user');
        if (!$name) return null;
        $u = $this->grav['accounts']->load($name);
        return $this->canUse($u) ? $u : null;
    }

    /* ---------------------------- SZC-51: dłuższe logowanie ---------------------------- */

    private ?\Grav\Plugin\Panel\PanelLogowanie $pl = null;
    private function panelLogowanie(): \Grav\Plugin\Panel\PanelLogowanie
    {
        if (!$this->pl) $this->pl = new \Grav\Plugin\Panel\PanelLogowanie($this->grav);
        return $this->pl;
    }

    /**
     * SZC-51. Sesja panelu trwa 8 godzin bezczynności (Grav domyślnie 30 minut, a plik sesji PHP
     * na hostingu może zniknąć wcześniej). Stan jest w user/data/panel-remember/ i we własnym
     * ciasteczku sch-panel-sesja. Gdy sesja panelu wygasła, logowanie wraca tylko z ważnego
     * tokenu „Zapamiętaj mnie” (30 dni). Wywoływane przy każdym żądaniu do /panel poza wylogowaniem.
     */
    private function przywrocLogowanie(): void
    {
        $pl = $this->panelLogowanie();
        $now = time();
        if ($this->user) {
            $ost = (int)($this->sget('panel_aktywnosc') ?? 0);
            $zapis = $pl->sesjaUzytkownik();
            if ($zapis === null && $pl->sesjaWygasla()) {
                // Zapis sesji panelu wygasł (8 h bezczynności) albo został usunięty.
                $this->wylogujPoCzasie();
            } elseif ($zapis === null && $ost > 0 && $now - $ost > \Grav\Plugin\Panel\PanelLogowanie::SESJA_CZAS) {
                // Sesja PHP sprzed tej zmiany albo bez ciasteczka sesji panelu: liczy się czas w sesji.
                $this->wylogujPoCzasie();
            } else {
                if ($zapis !== null && $zapis !== (string)$this->user->username) { $this->wylogujPoCzasie(); }
                else {
                    $this->sset('panel_aktywnosc', $now);
                    $pl->odswiezSesje((string)$this->user->username);
                    return;
                }
            }
        } else {
            $name = $pl->sesjaUzytkownik();
            if ($name !== null) {
                $u = $this->grav['accounts']->load($name);
                if ($this->canUse($u)) {
                    // Plik sesji PHP zniknął albo ciasteczko sesji Grava wygasło, ale sesja panelu jest ważna.
                    try { $this->grav['session']->regenerateId(); } catch (\Throwable $e) {}
                    $this->sset('panel_user', $name);
                    $this->sset('panel_aktywnosc', $now);
                    $this->user = $u;
                    $pl->odswiezSesje($name);
                    return;
                }
                $pl->zakonczSesje();
            } elseif ($this->sget('panel_user')) {
                // W sesji PHP jest konto, ale sesja panelu wygasła.
                $this->sset('panel_user', null);
            }
        }
        // „Zapamiętaj mnie”: tylko gdy użytkownik sam się nie wylogował w tej sesji przeglądarki.
        if (!$this->user && $pl->maCiastkoPamietaj() && !$this->sget('panel_wylogowano')) {
            $name = $pl->sprawdzPamietaj();
            if ($name !== null) {
                $u = $this->grav['accounts']->load($name);
                if ($this->canUse($u)) {
                    try { $this->grav['session']->regenerateId(); } catch (\Throwable $e) {}
                    $this->sset('panel_csrf', null);
                    $this->sset('panel_user', $name);
                    $this->sset('panel_aktywnosc', $now);
                    $this->user = $u;
                    $pl->nowaSesja($name);
                } else {
                    // Konto usunięte lub wyłączone: token już nie zadziała.
                    $pl->zapomnij();
                }
            }
        }
    }

    private function wylogujPoCzasie(): void
    {
        $this->sset('panel_user', null);
        $this->sset('panel_aktywnosc', null);
        $this->user = null;
        $this->panelLogowanie()->zakonczSesje();
    }

    /* ---------------------------- główny podział ---------------------------- */

    private function handle(string $route, string $sub): void
    {
        $parts = $sub === '' ? [] : explode('/', $sub);
        $this->headers(($parts[0] ?? '') === 'podglad');
        if (!$this->grav['session']->isStarted()) { try { $this->grav['session']->start(); } catch (\Throwable $e) {} }
        $this->user = $this->currentUser();
        $wylogowanie = ($parts[0] ?? '') === 'wyloguj';
        if (!$wylogowanie) $this->przywrocLogowanie();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        // SZC-52: żądania AJAX panelu (wgrywanie do galerii itd.) dostają zawsze JSON, także przy za dużym pliku i wygasłej sesji.
        $ajax = $this->zadanieAjax($parts);
        if ($this->postZaDuzy()) {
            $mb = number_format($this->limitUploadu() / 1048576, 1, ',', '');
            if ($ajax) $this->jsonPanel(['ok' => false, 'blad' => 'Plik jest za duży dla serwera (limit ok. ' . $mb . ' MB na całe wysłanie). Wybierz mniejsze zdjęcie albo mniej zdjęć naraz.', 'za_duzy' => true], 413);
            if (!$this->user) { $this->loginPage($method); return; }
            $this->sset('panel_flash_err', 'Nie zapisano: wysłane zdjęcia były za duże dla serwera (limit ok. ' . $mb . ' MB na całe wysłanie). Wybierz zdjęcie jeszcze raz – panel sam je zmniejszy przed wysłaniem.');
            $this->redirect($sub);
        }

        if (($parts[0] ?? '') === 'wyloguj') {
            if ($method === 'POST' && $this->checkCsrf()) {
                $this->sset('panel_user', null); $this->sset('panel_csrf', null); $this->sset('panel_aktywnosc', null);
                // SZC-51: wylogowanie kasuje też sesję panelu (8 h) i token „zapamiętaj mnie” tego urządzenia.
                $pl = $this->panelLogowanie(); $pl->zakonczSesje(); $pl->zapomnij();
                $this->sset('panel_wylogowano', 1);
            }
            $this->redirect('', 'Wylogowano. Do zobaczenia!');
        }
        if (!$this->user) {
            if ($ajax) $this->jsonPanel(['ok' => false, 'blad' => 'Sesja wygasła – zaloguj się ponownie. Otwórz ' . $this->base() . ' w nowej karcie, zaloguj się, a potem wróć tutaj i spróbuj jeszcze raz.', 'sesja' => true, 'logowanie' => $this->base()], 401);
            $this->loginPage($method); return;
        }

        // miniatury/JSON galerii (ładowane w tle przez poprzednią stronę) nie mogą „zjadać” komunikatu po zapisie
        $zasob = ($parts[0] ?? '') === 'galeria' && in_array($parts[1] ?? '', ['mini', 'pelny', 'lista', 'kategoria', 'wgraj'], true);
        $flash = $zasob ? null : $this->sget('panel_flash'); if ($flash) { $this->msg[] = ['ok', $flash]; $this->sset('panel_flash', null); }
        $a = $parts[0] ?? '';
        try {
            if ($a === '') { $this->dashboard(); return; }
            if ($a === 'dodaj' && isset(self::TYPES[$parts[1] ?? ''])) { $this->editItem($parts[1], null, $method); return; }
            if ($a === 'edytuj' && isset(self::TYPES[$parts[1] ?? '']) && !empty($parts[2])) { $this->editItem($parts[1], $parts[2], $method); return; }
            if ($a === 'usun' && isset(self::TYPES[$parts[1] ?? '']) && !empty($parts[2])) { $this->deleteItem($parts[1], $parts[2], $method); return; }
            if ($a === 'archiwum' && ($parts[1] ?? '') === 'aktualnosc' && !empty($parts[2])) { $this->toggleArchive($parts[2], $method); return; }
            if ($a === 'tagi' && isset(self::TYPES[$parts[1] ?? ''])) { $this->zbiorczeTagi($parts[1], $method); return; }
            if ($a === 'wyroznione' && ($parts[1] ?? '') === 'kolejnosc') { $this->kolejnoscWyroznionych($method); return; }
            if ($a === 'zbiorczo' && ($parts[1] ?? '') === 'aktualnosc') { $this->zbiorczoAktualnosci($method); return; }
            if ($a === 'kosz' && ($parts[1] ?? '') === 'przywroc' && !empty($parts[2])) { $this->restoreTrash($parts[2], $method); return; }
            if ($a === 'obraz' && !empty($parts[1]) && !empty($parts[2])) { $this->editorImage($parts[1], implode('/', array_slice($parts, 2)), $method); return; }
            if ($a === 'strona-glowna') { $this->editHome($parts[1] ?? '', $method); return; }
            if ($a === 'strona-tytulowa') { $this->editPortal($method); return; }
            if ($a === 'kalendarz' && ($parts[1] ?? '') === 'kolory') { $this->calendarColors($method); return; }
            if ($a === 'kalendarz' && ($parts[1] ?? '') === 'akcja') { $this->calendarAction($method); return; }
            if ($a === 'kalendarz') { $this->calendarEditor(); return; }
            if ($a === 'kalendarz-ustawienia') { $this->calendarSiteSettings($method); return; }
            if ($a === 'co-robimy' && ($parts[1] ?? '') === 'akcja') { $this->coRobimyAction($method); return; }
            if ($a === 'co-robimy' && ($parts[1] ?? '') === 'dodaj') { $this->coRobimyAdd($method); return; }
            if ($a === 'co-robimy' && ($parts[1] ?? '') === 'edytuj' && ($parts[2] ?? '') !== '') { $this->coRobimyEdit($parts[2], $method); return; }
            if ($a === 'co-robimy') { $this->coRobimyList(); return; }
            if ($a === 'post' && ($parts[1] ?? '') === 'dzien' && ($parts[2] ?? '') !== '') { $this->postDayEditor($parts[2], $method); return; }
            if ($a === 'post') { $this->postEditor($method); return; }
            if ($a === 'galeria' && ($parts[1] ?? '') === 'mini' && !empty($parts[2])) { $this->galleryThumb((string)$parts[2]); return; }
            if ($a === 'aktualnosc' && ($parts[1] ?? '') === 'mini' && !empty($parts[2])) { $this->newsThumb('wpis', rawurldecode((string)$parts[2])); return; }
            if ($a === 'aktualnosc' && ($parts[1] ?? '') === 'mini-kosz' && !empty($parts[2])) { $this->newsThumb('kosz', rawurldecode((string)$parts[2])); return; }
            if ($a === 'galeria' && ($parts[1] ?? '') === 'pelny' && !empty($parts[2])) { $this->galleryFull((string)$parts[2]); return; }
            if ($a === 'galeria' && ($parts[1] ?? '') === 'lista') { $this->galleryJson(); return; }
            if ($a === 'galeria' && ($parts[1] ?? '') === 'kategoria') { $this->galleryKatAjax($method); return; }
            if ($a === 'galeria' && ($parts[1] ?? '') === 'wgraj') { $this->galleryUploadAjax($method); return; }
            if ($a === 'galeria') { $this->gallery($method); return; }
            if ($a === 'kazanie' && ($parts[1] ?? '') === 'opis') { $this->fetchSermonDescAjax($method); return; }
            if ($a === 'kazanie') { $this->addSermon($method); return; }
            if ($a === 'kazania' && ($parts[1] ?? '') === 'dociagnij-opisy') { $this->refreshSermonDescriptions($method); return; }
            if ($a === 'kazania' && ($parts[1] ?? '') === 'odtwarzacz-ustawienia') { $this->saveOdtwarzacz($method); return; }
            if ($a === 'kazania' && ($parts[1] ?? '') === 'transkrypcje-ustawienia') { $this->saveGeminiSettings($method); return; }
            if ($a === 'kazania' && ($parts[1] ?? '') === 'transkrypcje-generuj') { $this->runGeminiTranscription($method); return; }
            if ($a === 'kazania' && ($parts[1] ?? '') === 'tytuly') { $this->sermonTitles($method); return; }
            if ($a === 'kazania') { $this->sermonChoice(); return; }
            if ($a === 'edytuj' && ($parts[1] ?? '') === 'kazanie' && !empty($parts[2]) && !empty($parts[3])) { $this->editSermon($parts[2], (int)$parts[3], $method); return; }
            if ($a === 'usun' && ($parts[1] ?? '') === 'kazanie' && !empty($parts[2]) && !empty($parts[3])) { $this->deleteSermon($parts[2], (int)$parts[3], $method); return; }
            if ($a === 'strony') { $this->pagesList(); return; }
            if ($a === 'strona' && !empty($parts[1])) { $this->editPage(implode('/', array_slice($parts, 1)), $method); return; }
            if ($a === 'podglad') { $this->preview($method); return; }
            if ($a === 'historia') {
                $this->requireHistoria();
                $akcja = $parts[1] ?? '';
                if ($akcja === 'przywroc' && $method === 'POST') { $this->historiaPrzywroc(); return; }
                if ($akcja === 'wpis' && !empty($parts[2])) { $this->historiaWpis($parts[2]); return; }
                $this->historiaLista();
                return;
            }
        } catch (\Throwable $e) {
            $this->grav['log']->error('panel: ' . $e->getMessage());
            if ($ajax) $this->jsonPanel(['ok' => false, 'blad' => $e instanceof \DomainException ? $e->getMessage() : 'Coś poszło nie tak na serwerze i nie udało się wykonać tej czynności. Spróbuj jeszcze raz.'], $e instanceof \DomainException ? 400 : 500);
            $this->msg[] = ['err', 'Coś poszło nie tak i nie udało się wykonać tej czynności. Spróbuj jeszcze raz. Jeśli to się powtarza, napisz do osoby, która opiekuje się stroną.'];
            $this->dashboard();
            return;
        }
        http_response_code(404);
        $this->render('Nie ma takiej strony', '<p class="lead">Tej strony w panelu nie ma. <a href="' . $this->h($this->base()) . '">Wróć do początku</a>.</p>');
    }

    private function loginPage(string $method): void
    {
        $err = '';
        $flash = $this->sget('panel_flash'); if ($flash) { $this->msg[] = ['ok', $flash]; $this->sset('panel_flash', null); }
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $err = 'Strona była otwarta zbyt długo. Wpisz dane jeszcze raz.';
            elseif ($m = $this->blocked()) $err = "Zbyt wiele nieudanych prób. Spróbuj ponownie za $m min.";
            else {
                $login = strtolower(trim((string)($_POST['login'] ?? '')));
                $pass = (string)($_POST['haslo'] ?? '');
                $u = preg_match('/^[a-z0-9._@-]{2,64}$/', $login) ? $this->grav['accounts']->load($login) : null;
                $ok = $u && $u->exists() && $pass !== '' && $u->authenticate($pass) && $this->canUse($u);
                $this->noteAttempt($ok);
                if ($ok) {
                    try { $this->grav['session']->regenerateId(); } catch (\Throwable $e) {}
                    $this->sset('panel_csrf', null);
                    $this->sset('panel_user', $u->username);
                    $this->sset('panel_aktywnosc', time());
                    $this->sset('panel_wylogowano', null);
                    // SZC-51: sesja panelu 8 h bezczynności; „Zapamiętaj mnie” – 30 dni na tym urządzeniu.
                    $pl = $this->panelLogowanie();
                    $pl->nowaSesja((string)$u->username);
                    if (!empty($_POST['zapamietaj'])) $pl->zapamietaj((string)$u->username); else $pl->zapomnij();
                    $this->redirect('', 'Witaj, ' . ($u->get('fullname') ?: $u->username) . '!');
                }
                $err = 'Nie udało się zalogować. Sprawdź nazwę użytkownika i hasło (wielkość liter ma znaczenie).';
            }
        }
        $body = '<form method="post" class="card login" autocomplete="on">' . $this->tok()
            . ($err ? '<p class="msg err" role="alert">' . $this->h($err) . '</p>' : '')
            . '<label for="login">Nazwa użytkownika</label><input id="login" name="login" autocomplete="username" required autofocus value="' . $this->h((string)($_POST['login'] ?? '')) . '">'
            . '<label for="haslo">Hasło</label><input id="haslo" name="haslo" type="password" autocomplete="current-password" required>'
            . '<div class="zapamietaj"><label for="zapamietaj"><input id="zapamietaj" name="zapamietaj" type="checkbox" value="1" aria-describedby="zapamietaj-hint"' . (!empty($_POST['zapamietaj']) && $method === 'POST' ? ' checked' : '') . '> <span>Zapamiętaj mnie na tym urządzeniu (30 dni)</span></label>'
            . '<p class="hint" id="zapamietaj-hint">Po zalogowaniu panel pozostanie otwarty na tym urządzeniu przez 30 dni, także po zamknięciu przeglądarki. Nie zaznaczaj tego na wspólnym lub publicznym komputerze.</p></div>'
            . '<button class="btn big" type="submit">Zaloguj się</button>'
            . '<p class="hint">Nie pamiętasz hasła? Poproś osobę, która opiekuje się stroną, o nowe.</p></form>';
        $this->render('Logowanie do panelu', $body, false);
    }


    /* ---------------------------- sortowanie list ---------------------------- */

    private const SORT = [
        'domyslnie' => 'Domyślnie',
        'edycja-nowe' => 'Ostatnio edytowane (najnowsze)',
        'edycja-stare' => 'Ostatnio edytowane (najstarsze)',
        'nazwa-az' => 'Nazwa A–Z',
        'nazwa-za' => 'Nazwa Z–A',
    ];

    /** Wybrany sposób sortowania: ?sort= z adresu, a gdy go nie ma – ostatni wybór zapamiętany w sesji. */
    private function sortMode(): string
    {
        $q = $_GET['sort'] ?? null;
        if (is_string($q) && isset(self::SORT[$q])) { $this->sset('panel_sort', $q); return $q; }
        $m = $this->sget('panel_sort');
        return is_string($m) && isset(self::SORT[$m]) ? $m : 'domyslnie';
    }

    private function sortKey(string $s): string
    {
        return mb_strtolower(strtr($s, ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z','Ą'=>'a','Ć'=>'c','Ę'=>'e','Ł'=>'l','Ń'=>'n','Ó'=>'o','Ś'=>'s','Ź'=>'z','Ż'=>'z']));
    }

    /** Sortuje listę wg trybu; pola wiersza: tytul, mtime. Tryb „domyslnie” zostawia kolejność z listy. */
    private function sortRows(array $rows, string $mode): array
    {
        $rows = array_values($rows);
        switch ($mode) {
            case 'nazwa-az': usort($rows, fn($a, $b) => strnatcmp($this->sortKey($a['tytul']), $this->sortKey($b['tytul']))); break;
            case 'nazwa-za': usort($rows, fn($a, $b) => strnatcmp($this->sortKey($b['tytul']), $this->sortKey($a['tytul']))); break;
            case 'edycja-nowe': usort($rows, fn($a, $b) => $b['mtime'] <=> $a['mtime']); break;
            case 'edycja-stare': usort($rows, fn($a, $b) => $a['mtime'] <=> $b['mtime']); break;
        }
        return $rows;
    }

    /** Lista rozwijana „Sortuj”: GET, działa bez JavaScriptu (przycisk), z JS zmienia się od razu po wyborze. */
    private function sortBox(string $mode, string $defaultLabel): string
    {
        $o = '<form method="get" class="sortbox" action="' . $this->h($this->base() . ($this->sortPath ?? '')) . '"><label for="sort">Sortuj:</label><select id="sort" name="sort" data-auto="1">';
        foreach (self::SORT as $k => $l) $o .= '<option value="' . $k . '"' . ($mode === $k ? ' selected' : '') . '>' . $this->h($k === 'domyslnie' ? $defaultLabel : $l) . '</option>';
        return $o . '</select><noscript><button class="btn small" type="submit">Pokaż</button></noscript></form>';
    }

    /* ---------------------------- Co robimy – działy (t467u) ---------------------------- */

    private function coRobimyClass(): string
    {
        $cls = '\\Grav\\Theme\\Schpulawska\\CoRobimy';
        if (!class_exists($cls)) {
            $f = $this->grav['locator']->findResource('themes://schpulawska/classes/CoRobimy.php', true);
            if ($f && is_file($f)) require_once $f;
        }
        return $cls;
    }

    /** Mapa istniejących podstron Mokotowa: slug => ['rel' => ..., 'tytul' => ..., 'route' => ...] */
    private function coRobimyPages(): array
    {
        $out = [];
        foreach ($this->editablePages() as $rel => $p) {
            if (($p['lok'] ?? '') !== 'mokotow') continue;
            $sl = preg_replace('/^\d+\./', '', basename($rel));
            if ($sl === '' || $sl === 'co-robimy') continue;
            $out[$sl] = ['rel' => $rel, 'tytul' => $p['tytul'], 'route' => $p['route']];
        }
        $locDir = $this->pagesRoot() . '/10.mokotow';
        if (is_dir($locDir)) {
            foreach ($this->zbiorczeStrony($locDir) as $sl => $tyt) {
                if (!isset($out[$sl])) $out[$sl] = ['rel' => '', 'tytul' => $tyt . ' (strona zbiorcza)', 'route' => '/mokotow/' . $sl];
            }
        }
        uasort($out, fn($a, $b) => strcasecmp($a['tytul'], $b['tytul']));
        return $out;
    }

    /** Tworzy nową podstronę służby w 10.mokotow/NN.<slug>/tresc.md i zwraca ['slug' => ..., 'rel' => ..., 'dir' => ...]. */
    private function coRobimyCreateSubpage(string $nazwa, string $tresc = '', string $opis = ''): array
    {
        $locDir = $this->pagesRoot() . '/10.mokotow';
        $baseSlug = $this->slugify($nazwa) ?: ('dzial-' . date('His'));
        $maxNum = 35;
        $taken = [];
        foreach (glob($locDir . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            $bn = basename($d);
            if (preg_match('/^(\d+)\.(.+)$/', $bn, $m)) {
                $n = (int)$m[1];
                if ($n < 49 && $n > $maxNum) $maxNum = $n;
                $taken[$m[2]] = true;
            } else {
                $taken[$bn] = true;
            }
        }
        $slug = $baseSlug;
        for ($i = 2; isset($taken[$slug]); $i++) $slug = $baseSlug . '-' . $i;
        $num = min(48, $maxNum + 1);
        $folder = sprintf('%02d.%s', $num, $slug);
        while (is_dir($locDir . '/' . $folder)) { $num++; $folder = sprintf('%02d.%s', $num, $slug); }
        $dir = $locDir . '/' . $folder;
        if (!@mkdir($dir, 0755, true)) throw new \RuntimeException('Nie udało się utworzyć folderu podstrony.');
        $header = ['title' => $nazwa, 'nadtytul' => 'Co robimy', 'visible' => false];
        if ($opis !== '') $header['wstep'] = $opis;
        $body = trim($tresc) !== '' ? trim($tresc) : ("Tutaj opisz służbę **{$nazwa}** – kiedy się spotykacie, dla kogo jest i jak dołączyć.\n\nTreść możesz w każdej chwili zmienić w panelu (Strony → {$nazwa}).");
        $this->writeMd($dir . '/tresc.md', $header, $body);
        $this->clearAllCache();
        return ['slug' => $slug, 'rel' => '10.mokotow/' . $folder, 'dir' => $dir];
    }

    private function coRobimyList(): void
    {
        $C = $this->coRobimyClass();
        $dzialy = $C::wszystkie();
        $pages = $this->coRobimyPages();
        $b = $this->base();
        $csrf = '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">';

        $o = '<p class="lead">Zarządzaj kafelkami na stronie <a href="/mokotow/co-robimy" target="_blank" rel="noopener">/mokotow/co-robimy ↗</a>. Każdy kafelek i każda pozycja w podmenu (▼) otwiera własną podstronę działalności (<code>/mokotow/…</code>) – jej treść zmienisz przyciskiem „Treść strony” lub w dziale „Strony”. Grupy z podmenu to obecnie „Kobiety” i „Najmłodsi”. Pojedynczy kafelek możesz przenieść do grupy, a pozycję grupy – wyciągnąć na osobny kafelek. Zdjęcie kafelka najlepiej wgrać w poziomie (<strong>16:9</strong>, np. 800×450 px).</p>';
        $o .= '<div class="crp-head">'
            . '<a class="btn" href="' . $b . '/co-robimy/dodaj">＋ Dodaj dział</a>'
            . '<a class="btn ghost" href="/mokotow/co-robimy" target="_blank" rel="noopener">Podgląd strony ↗</a>'
            . '</div>';

        if (!$dzialy) {
            $o .= '<p class="hint">Brak działów. Kliknij „＋ Dodaj dział”, żeby utworzyć pierwszy kafelek i jego podstronę.</p>';
        } else {
            $o .= '<div class="crp-list">';
            $n = count($dzialy);
            foreach ($dzialy as $i => $k) {
                $id = (string)$k['id'];
                $uk = !empty($k['ukryty']);
                $sub = (array)($k['podmenu'] ?? []);
                $img = trim((string)($k['zdjecie'] ?? ''));
                $thumb = $img !== ''
                    ? '<img class="crp-thumb" src="/' . $this->h(ltrim($img, '/')) . '" alt="">'
                    : '<span class="crp-thumb crp-thumb-ph" aria-hidden="true">' . $this->h(mb_substr((string)$k['nazwa'], 0, 2)) . '</span>';
                $meta = count($sub) > 0
                    ? '<span class="badge">Grupa · ' . count($sub) . ' poz.</span>'
                    : '<span class="badge">Kafelek → ' . $this->h((string)($k['link'] ?: 'brak linku')) . '</span>';
                if ($uk) $meta .= ' <span class="badge warn">Ukryty</span>';
                $editPageLnk = '';
                $lk = trim((string)($k['link'] ?? ''), '/');
                if ($lk !== '' && !empty($pages[$lk]['rel'])) {
                    $editPageLnk = '<a class="btn small ghost" href="' . $b . '/strona/' . $this->h($pages[$lk]['rel']) . '">Treść strony</a>';
                }
                $o .= '<div class="crp-row' . ($uk ? ' is-hidden' : '') . '">'
                    . '<div class="crp-ord">'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="op" value="up"><button class="btn small ghost" type="submit" aria-label="Przesuń w górę"' . ($i === 0 ? ' disabled' : '') . '>↑</button></form>'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="op" value="down"><button class="btn small ghost" type="submit" aria-label="Przesuń w dół"' . ($i === $n - 1 ? ' disabled' : '') . '>↓</button></form>'
                    . '</div>'
                    . $thumb
                    . '<div class="crp-info"><strong>' . $this->h((string)$k['nazwa']) . '</strong><div class="crp-meta">' . $meta . '</div>'
                    . ($k['opis'] !== '' ? '<p class="hint" style="margin:.2rem 0 0">' . $this->h((string)$k['opis']) . '</p>' : '')
                    . '</div>'
                    . '<div class="crp-acts">'
                    . '<a class="btn small" href="' . $b . '/co-robimy/edytuj/' . $this->h(rawurlencode($id)) . '">Edytuj</a>'
                    . $editPageLnk
                    . ($sub ? '' : $this->coRobimyDoGrupy($id, $dzialy, $csrf))
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="op" value="toggle"><button class="btn small ghost" type="submit">' . ($uk ? 'Pokaż' : 'Ukryj') . '</button></form>'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja" onsubmit="return confirm(\'Usunąć kafelek „' . $this->h(addslashes((string)$k['nazwa'])) . '” z listy Co robimy? Kopia trafi do kosza panelu; sama podstrona z treścią pozostanie w dziale Strony.\')">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="op" value="delete"><button class="btn small danger" type="submit">Usuń</button></form>'
                    . '</div></div>';
            }
            $o .= '</div>';
        }
        $o .= '<p class="hint" style="margin-top:1rem">Konfiguracja kafelków zapisuje się w trwałym pliku <code>user/data/redakcja/co-robimy.json</code>. Usunięty kafelek odkłada kopię w koszu panelu (<code>user/data/panel-kosz</code>), a jego podstrona z treścią zostaje bezpieczna w dziale „Strony”.</p>';
        $this->render('Co robimy – działy', $o);
    }

    /** Mały formularz „Przenieś do grupy” dla pojedynczego kafelka (wybór grupy z podmenu). */
    private function coRobimyDoGrupy(string $id, array $dzialy, string $csrf): string
    {
        $opts = '';
        foreach ($dzialy as $g) if ((string)$g['id'] !== $id && !empty($g['podmenu'])) $opts .= '<option value="' . $this->h((string)$g['id']) . '">' . $this->h((string)$g['nazwa']) . '</option>';
        if ($opts === '') return '';
        return '<form method="post" action="' . $this->base() . '/co-robimy/akcja" class="crp-move">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="op" value="to_group">'
            . '<label class="sr-only" for="grp-' . $this->h($id) . '">Grupa</label><select id="grp-' . $this->h($id) . '" name="grupa">' . $opts . '</select>'
            . '<button class="btn small ghost" type="submit" title="Kafelek zniknie z siatki i stanie się pozycją podmenu wybranej grupy">Przenieś do grupy</button></form>';
    }

    private function coRobimyAdd(string $method): void
    {
        $C = $this->coRobimyClass();
        $pages = $this->coRobimyPages();
        $b = $this->base();
        $err = '';
        $vals = ['nazwa' => '', 'opis' => '', 'tryb' => 'nowa', 'istniejacy' => '', 'link_wlasny' => '', 'tresc' => ''];

        if ($method === 'POST') {
            $this->checkCsrf();
            $vals['nazwa'] = trim((string)($_POST['nazwa'] ?? ''));
            $vals['opis'] = trim((string)($_POST['opis'] ?? ''));
            $vals['tryb'] = (string)($_POST['tryb'] ?? 'nowa');
            $vals['istniejacy'] = trim((string)($_POST['istniejacy'] ?? ''));
            $vals['link_wlasny'] = trim((string)($_POST['link_wlasny'] ?? ''));
            $vals['tresc'] = trim((string)($_POST['tresc'] ?? ''));

            if ($vals['nazwa'] === '') {
                $err = 'Podaj nazwę działu.';
            } else {
                try {
                    $link = '';
                    $imgRel = '';
                    $uploadDir = $this->pagesRoot() . '/10.mokotow/08.co-robimy';
                    $imgPrefix = 'user/pages/10.mokotow/08.co-robimy/';
                    if ($vals['tryb'] === 'nowa') {
                        $created = $this->coRobimyCreateSubpage($vals['nazwa'], $vals['tresc'], $vals['opis']);
                        $link = $created['slug'];
                        $uploadDir = $created['dir'];
                        $imgPrefix = 'user/pages/' . $created['rel'] . '/';
                    } elseif ($vals['tryb'] === 'istniejaca') {
                        $link = $vals['istniejacy'] !== '' ? $vals['istniejacy'] : $vals['link_wlasny'];
                        if ($link === '') throw new \DomainException('Wybierz istniejącą stronę albo wpisz adres linku.');
                    } // tryb === 'grupa' => link opcjonalny, puste podmenu na start

                    $up = $this->upload('zdjecie', $uploadDir);
                    if ($up === '') $up = $this->copyFromGallery((string)($_POST['galeria_plik'] ?? ''), $uploadDir);
                    if ($up !== '') {
                        $imgRel = $imgPrefix . $up;
                        if ($vals['tryb'] === 'nowa' && isset($created)) {
                            [$h, $body] = $this->readMd($created['dir'] . '/tresc.md');
                            $h['zdjecie'] = $up;
                            $this->writeMd($created['dir'] . '/tresc.md', $h, $body);
                        }
                    }

                    $dzialy = $C::wszystkie();
                    $id = $this->slugify($vals['nazwa']) ?: ('dzial-' . date('His'));
                    $used = array_column($dzialy, 'id');
                    $baseId = $id;
                    for ($i = 2; in_array($id, $used, true); $i++) $id = $baseId . '-' . $i;
                    $dzialy[] = [
                        'id' => $id,
                        'nazwa' => $vals['nazwa'],
                        'opis' => $vals['opis'],
                        'zdjecie' => $imgRel,
                        'dopasuj' => (($_POST['dopasuj'] ?? '') === 'contain') ? 'contain' : 'cover',
                        'link' => $link,
                        'ukryty' => false,
                        'podmenu' => [],
                    ];
                    $C::zapisz($dzialy);
                    $this->clearAllCache();
                    if ($vals['tryb'] === 'grupa') {
                        $this->redirect('co-robimy/edytuj/' . rawurlencode($id), 'Dodano grupę „' . $vals['nazwa'] . '”. Dodaj teraz pozycje do jej podmenu poniżej.');
                    }
                    $this->redirect('co-robimy', 'Dodano dział „' . $vals['nazwa'] . '”' . ($vals['tryb'] === 'nowa' ? ' i utworzono jego nową podstronę (/mokotow/' . $link . ').' : '.'));
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                }
            }
        }

        $opts = '<option value="">— wybierz stronę —</option>';
        foreach ($pages as $sl => $p) {
            $sel = $vals['istniejacy'] === $sl ? ' selected' : '';
            $opts .= '<option value="' . $this->h($sl) . '"' . $sel . '>' . $this->h($p['tytul']) . ' (/mokotow/' . $this->h($sl) . ')</option>';
        }
        $o = '<p><a class="btn small ghost" href="' . $b . '/co-robimy">← Lista działów</a></p>';
        if ($err !== '') $o .= '<p class="flash err">' . $this->h($err) . '</p>';
        $o .= '<form method="post" enctype="multipart/form-data" class="card">' . '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">'
            . $this->field('nazwa', 'Nazwa działu (na kafelku)', '<input id="nazwa" name="nazwa" type="text" required maxlength="80" value="' . $this->h($vals['nazwa']) . '">', 'Widoczna pogrubioną czcionką pod zdjęciem kafelka.')
            . $this->field('opis', 'Krótki opis (opcjonalny)', '<input id="opis" name="opis" type="text" maxlength="140" value="' . $this->h($vals['opis']) . '">', 'Jedno krótkie zdanie pod nazwą na kafelku i jako wstęp nowej podstrony (można zostawić puste).')
            . $this->field('zdjecie', 'Zdjęcie kafelka (opcjonalne)', '<div class="preview" data-img-preview><p class="hint">Brak zdjęcia – pokaże się kafelek zastępczy w kolorze motywu.</p></div>' . $this->imagePickerControl('zdjecie', 'zdjecie', ['accept' => 'image/jpeg,image/png,image/webp', 'galName' => 'galeria_plik']), 'Wgraj z dysku albo wybierz gotowe zdjęcie z galerii. Najlepiej poziome 16:9 (min. 800×450 px, JPG/PNG/WEBP).')
            . $this->coRobimyFitField((string)($_POST['dopasuj'] ?? 'cover'), true)
            . '<fieldset class="fld"><legend>Co ma się otwierać po kliknięciu kafelka?</legend>'
            . '<label class="rad"><input type="radio" name="tryb" value="nowa"' . ($vals['tryb'] === 'nowa' ? ' checked' : '') . '> <strong>Utwórz nową podstronę służby</strong> (od razu gotowa do edycji w panelu)</label>'
            . '<label class="rad"><input type="radio" name="tryb" value="istniejaca"' . ($vals['tryb'] === 'istniejaca' ? ' checked' : '') . '> <strong>Połącz z istniejącą stroną</strong> albo wpisz link</label>'
            . '<label class="rad"><input type="radio" name="tryb" value="grupa"' . ($vals['tryb'] === 'grupa' ? ' checked' : '') . '> <strong>Grupa z rozwijanym podmenu</strong> (np. Kobiety – pozycje dodasz w następnym kroku)</label>'
            . '</fieldset>'
            . $this->field('tresc', 'Treść nowej podstrony (tylko gdy tworzysz nową podstronę)', '<textarea id="tresc" name="tresc" rows="5" placeholder="Opisz służbę, termin spotkań, kontakt…">' . $this->h($vals['tresc']) . '</textarea>', 'Możesz zostawić puste – panel wstawi szablon, który później uzupełnisz w dziale Strony.')
            . $this->field('istniejacy', 'Istniejąca strona (tylko gdy łączysz z istniejącą)', '<select id="istniejacy" name="istniejacy">' . $opts . '</select>')
            . $this->field('link_wlasny', 'Lub własny adres (np. https://…)', '<input id="link_wlasny" name="link_wlasny" type="text" value="' . $this->h($vals['link_wlasny']) . '">')
            . '<div class="form-act"><button class="btn" type="submit">Zapisz dział</button> <a class="btn ghost" href="' . $b . '/co-robimy">Anuluj</a></div>'
            . '</form>';
        $this->render('Dodaj dział – Co robimy', $o);
    }

    /** SZC-54: wybór dopasowania zdjęcia w kafelku Co robimy (cover = wypełnij, contain = całe z marginesem). */
    private function coRobimyFitField(string $fit, bool $nowy = false): string
    {
        $fit = $fit === 'contain' ? 'contain' : 'cover';
        $hint = 'Zdjęcia najlepiej wyglądają, gdy wypełniają cały kafelek (nadmiar po bokach lub górze i dole jest przycinany). „Pokaż całe” wybierz dla logo i grafik z napisami, których nie wolno przyciąć – wtedy wokół grafiki może być widoczny jasny margines. '
            . ($nowy ? 'Domyślnie: „Wypełnij cały kafelek”.' : 'Po wgraniu lub wybraniu nowego zdjęcia ustawienie samo przełącza się na „Wypełnij cały kafelek” – jeśli to logo, zaznacz ponownie „Pokaż całe”.');
        return '<fieldset class="fld cr-fit" data-cr-fit><legend>Jak pokazać zdjęcie w kafelku</legend>'
            . '<input type="hidden" name="dopasuj_zmienione" value="0" data-cr-fit-flag>'
            . '<label class="rad"><input type="radio" name="dopasuj" value="cover"' . ($fit === 'cover' ? ' checked' : '') . '> <strong>Wypełnij cały kafelek (zdjęcia)</strong></label>'
            . '<label class="rad"><input type="radio" name="dopasuj" value="contain"' . ($fit === 'contain' ? ' checked' : '') . '> <strong>Pokaż całe, z marginesem (logo, grafiki z napisami)</strong></label>'
            . '<p class="hint">' . $hint . '</p></fieldset>';
    }

    private function coRobimyEdit(string $id, string $method): void
    {
        $C = $this->coRobimyClass();
        $dzialy = $C::wszystkie();
        $idx = null;
        foreach ($dzialy as $i => $k) if ((string)$k['id'] === $id) { $idx = $i; break; }
        if ($idx === null) $this->redirect('co-robimy', 'Nie znaleziono takiego działu.');
        $k = $dzialy[$idx];
        $pages = $this->coRobimyPages();
        $b = $this->base();
        $err = '';

        if ($method === 'POST') {
            $this->checkCsrf();
            $nazwa = trim((string)($_POST['nazwa'] ?? ''));
            $opis = trim((string)($_POST['opis'] ?? ''));
            $linkSel = trim((string)($_POST['link_sel'] ?? ''));
            $linkWlasny = trim((string)($_POST['link_wlasny'] ?? ''));
            $ukryty = !empty($_POST['ukryty']);
            if ($nazwa === '') {
                $err = 'Nazwa działu nie może być pusta.';
            } else {
                try {
                    $img = (string)$k['zdjecie'];
                    if (!empty($_POST['usun_zdjecie'])) $img = '';
                    $crDir = $this->pagesRoot() . '/10.mokotow/08.co-robimy';
                    $up = $this->upload('zdjecie', $crDir);
                    if ($up === '') $up = $this->copyFromGallery((string)($_POST['galeria_plik'] ?? ''), $crDir);
                    if ($up !== '') $img = 'user/pages/10.mokotow/08.co-robimy/' . $up;
                    // SZC-54: dopasowanie zdjęcia w kafelku. Nowe zdjęcie (z dysku lub z galerii) domyślnie wypełnia kafelek,
                    // chyba że redaktor w tym samym zapisie sam zmienił wybór (znacznik ustawia panel.js po kliknięciu).
                    $fitPost = (string)($_POST['dopasuj'] ?? '');
                    if ($up !== '') {
                        $k['dopasuj'] = (!empty($_POST['dopasuj_zmienione']) && $fitPost === 'contain') ? 'contain' : 'cover';
                    } elseif (in_array($fitPost, ['cover', 'contain'], true)) {
                        $k['dopasuj'] = $fitPost;
                    }
                    $k['nazwa'] = $nazwa;
                    $k['opis'] = $opis;
                    $k['zdjecie'] = $img;
                    $k['link'] = $linkWlasny !== '' ? $linkWlasny : $linkSel;
                    $k['ukryty'] = $ukryty;
                    $dzialy[$idx] = $k;
                    $C::zapisz($dzialy);
                    $this->clearAllCache();
                    $this->redirect('co-robimy/edytuj/' . rawurlencode($id), 'Zapisano zmiany dla działu „' . $nazwa . '”.');
                } catch (\Throwable $e) {
                    $err = $e->getMessage();
                }
            }
        }

        $opts = '<option value="">— brak (kafelek tylko rozwija podmenu) —</option>';
        $knownLink = false;
        foreach ($pages as $sl => $p) {
            $sel = ((string)$k['link'] === $sl) ? ' selected' : '';
            if ($sel) $knownLink = true;
            $opts .= '<option value="' . $this->h($sl) . '"' . $sel . '>' . $this->h($p['tytul']) . ' (/mokotow/' . $this->h($sl) . ')</option>';
        }
        $customLink = (!$knownLink && (string)$k['link'] !== '') ? (string)$k['link'] : '';
        $imgPrev = $k['zdjecie'] !== ''
            ? '<div class="crp-prev" data-img-preview><img src="/' . $this->h(ltrim((string)$k['zdjecie'], '/')) . '" alt="Obecne zdjęcie kafelka"><p class="hint">Obecne zdjęcie: <b>' . $this->h(basename((string)$k['zdjecie'])) . '</b></p></div>'
            : '<div class="crp-prev" data-img-preview><p class="hint">Brak zdjęcia – wyświetla się kafelek zastępczy w kolorze motywu.</p></div>';
        $imgDel = $k['zdjecie'] !== '' ? '<label class="inline"><input type="checkbox" name="usun_zdjecie" value="1"> Usuń obecne zdjęcie (pokaż kafelek zastępczy)</label>' : '';

        $o = '<p><a class="btn small ghost" href="' . $b . '/co-robimy">← Lista działów</a>';
        $lk = trim((string)$k['link'], '/');
        if ($lk !== '' && !empty($pages[$lk]['rel'])) {
            $o .= ' <a class="btn small ghost" href="' . $b . '/strona/' . $this->h($pages[$lk]['rel']) . '">Edytuj treść tej podstrony →</a>';
        }
        $o .= '</p>';
        if ($lk !== '' && !empty($pages[$lk]['rel'])) {
            // SZC-53: zdjęcie kafelka to nie zdjęcie w nagłówku podstrony – podpowiedź, gdzie je zmienić
            $o .= '<p class="hint">„Zdjęcie kafelka” poniżej widać tylko na kafelku na stronie „Co robimy”. Duże zdjęcie u góry samej podstrony zmienisz przez „Edytuj treść tej podstrony” → karta „Nagłówek” → „Zdjęcie w nagłówku strony”.</p>';
        }
        if ($err !== '') $o .= '<p class="flash err">' . $this->h($err) . '</p>';

        $o .= '<form method="post" enctype="multipart/form-data" class="card">' . '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">'
            . '<h2>Ustawienia kafelka</h2>'
            . $this->field('nazwa', 'Nazwa działu', '<input id="nazwa" name="nazwa" type="text" required maxlength="80" value="' . $this->h((string)$k['nazwa']) . '">')
            . $this->field('opis', 'Krótki opis (opcjonalny)', '<input id="opis" name="opis" type="text" maxlength="140" value="' . $this->h((string)$k['opis']) . '">')
            . $this->field('zdjecie', 'Zdjęcie kafelka (16:9, np. 800×450 px)', $imgPrev . $this->imagePickerControl('zdjecie', 'zdjecie', ['accept' => 'image/jpeg,image/png,image/webp', 'galName' => 'galeria_plik']) . $imgDel, 'Wgraj nowe zdjęcie z dysku albo wybierz istniejące z galerii.')
            . $this->coRobimyFitField((string)($k['dopasuj'] ?? 'cover'))
            . $this->field('link_sel', 'Podstrona działalności (gdy kafelek nie ma podmenu)', '<select id="link_sel" name="link_sel">' . $opts . '</select>', 'Każdy kafelek bez podmenu otwiera wybraną osobną podstronę. Jeśli kafelek ma pozycje w podmenu poniżej, kliknięcie kafelka zawsze rozwija podmenu.')
            . $this->field('link_wlasny', 'Lub własny adres (np. https://…)', '<input id="link_wlasny" name="link_wlasny" type="text" value="' . $this->h($customLink) . '">')
            . '<label class="chk"><input type="checkbox" name="ukryty" value="1"' . (!empty($k['ukryty']) ? ' checked' : '') . '> Ukryj ten dział na stronie (zostaje w panelu)</label>'
            . '<div class="form-act"><button class="btn" type="submit">Zapisz zmiany</button></div>'
            . '</form>';

        // Podmenu grupy
        $sub = (array)($k['podmenu'] ?? []);
        $csrf = '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">';
        $o .= '<section class="card" style="margin-top:1.25rem"><h2>Podmenu grupy (' . count($sub) . ')</h2>'
            . '<p class="hint">Gdy dział ma przynajmniej jedną widoczną pozycję poniżej, staje się kafelkiem grupy ze strzałką ▼ (obecnie tak działają „Kobiety” i „Najmłodsi”). Kliknięcie otwiera ciemne podmenu z listą poniższych linków. „Wyciągnij na osobny kafelek” zamienia pozycję w duży kafelek za grupą; w drugą stronę służy „Przenieś do grupy” na liście działów.</p>';
        if ($sub) {
            $o .= '<div class="crp-list">';
            $sn = count($sub);
            foreach ($sub as $si => $p) {
                $pid = (string)$p['id'];
                $puk = !empty($p['ukryty']);
                $plk = trim((string)($p['link'] ?? ''), '/');
                $ped = ($plk !== '' && !empty($pages[$plk]['rel'])) ? '<a class="btn small ghost" href="' . $b . '/strona/' . $this->h($pages[$plk]['rel']) . '">Treść</a>' : '';
                $o .= '<div class="crp-row' . ($puk ? ' is-hidden' : '') . '">'
                    . '<div class="crp-ord">'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="pid" value="' . $this->h($pid) . '"><input type="hidden" name="op" value="sub_up"><button class="btn small ghost" type="submit"' . ($si === 0 ? ' disabled' : '') . '>↑</button></form>'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="pid" value="' . $this->h($pid) . '"><input type="hidden" name="op" value="sub_down"><button class="btn small ghost" type="submit"' . ($si === $sn - 1 ? ' disabled' : '') . '>↓</button></form>'
                    . '</div>'
                    . '<div class="crp-info"><strong>' . $this->h((string)$p['nazwa']) . '</strong> <span class="badge">' . $this->h((string)$p['link']) . '</span>' . ($puk ? ' <span class="badge warn">Ukryta</span>' : '') . '</div>'
                    . '<div class="crp-acts">' . $ped
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="pid" value="' . $this->h($pid) . '"><input type="hidden" name="op" value="sub_extract"><button class="btn small ghost" type="submit" title="Pozycja stanie się osobnym dużym kafelkiem tuż za tą grupą">Wyciągnij na osobny kafelek</button></form>'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="pid" value="' . $this->h($pid) . '"><input type="hidden" name="op" value="sub_toggle"><button class="btn small ghost" type="submit">' . ($puk ? 'Pokaż' : 'Ukryj') . '</button></form>'
                    . '<form method="post" action="' . $b . '/co-robimy/akcja" onsubmit="return confirm(\'Usunąć pozycję „' . $this->h(addslashes((string)$p['nazwa'])) . '” z podmenu?\')">' . $csrf . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="pid" value="' . $this->h($pid) . '"><input type="hidden" name="op" value="sub_delete"><button class="btn small danger" type="submit">Usuń</button></form>'
                    . '</div></div>';
            }
            $o .= '</div>';
        }

        $subOpts = '<option value="">— utwórz nową podstronę —</option>';
        foreach ($pages as $sl => $p) $subOpts .= '<option value="' . $this->h($sl) . '">' . $this->h($p['tytul']) . ' (/mokotow/' . $this->h($sl) . ')</option>';
        $o .= '<form method="post" action="' . $b . '/co-robimy/akcja" class="crp-sub-add">' . $csrf
            . '<input type="hidden" name="id" value="' . $this->h($id) . '"><input type="hidden" name="op" value="sub_add">'
            . '<h3>＋ Dodaj pozycję podmenu</h3>'
            . $this->field('sub_nazwa', 'Nazwa pozycji', '<input id="sub_nazwa" name="sub_nazwa" type="text" required maxlength="80" placeholder="np. Kobiecy Piątek">')
            . $this->field('sub_strona', 'Cel linku', '<select id="sub_strona" name="sub_strona">' . $subOpts . '</select>', 'Zostaw „utwórz nową podstronę”, żeby panel od razu założył nową stronę dla tej służby.')
            . '<button class="btn small" type="submit">Dodaj do podmenu</button></form></section>';

        $this->render('Edytuj dział: ' . (string)$k['nazwa'], $o);
    }

    private function coRobimyAction(string $method): void
    {
        if ($method !== 'POST') $this->redirect('co-robimy');
        $this->checkCsrf();
        $C = $this->coRobimyClass();
        $dzialy = $C::wszystkie();
        $id = (string)($_POST['id'] ?? '');
        $op = (string)($_POST['op'] ?? '');
        $idx = null;
        foreach ($dzialy as $i => $k) if ((string)$k['id'] === $id) { $idx = $i; break; }
        if ($idx === null) $this->redirect('co-robimy', 'Nie znaleziono działu.');

        $msg = 'Zapisano.';
        $ret = 'co-robimy';
        if ($op === 'up' && $idx > 0) {
            [$dzialy[$idx - 1], $dzialy[$idx]] = [$dzialy[$idx], $dzialy[$idx - 1]];
            $msg = 'Zmieniono kolejność działów.';
        } elseif ($op === 'down' && $idx < count($dzialy) - 1) {
            [$dzialy[$idx + 1], $dzialy[$idx]] = [$dzialy[$idx], $dzialy[$idx + 1]];
            $msg = 'Zmieniono kolejność działów.';
        } elseif ($op === 'toggle') {
            $dzialy[$idx]['ukryty'] = empty($dzialy[$idx]['ukryty']);
            $msg = $dzialy[$idx]['ukryty'] ? 'Ukryto dział „' . $dzialy[$idx]['nazwa'] . '”.' : 'Przywrócono widoczność działu „' . $dzialy[$idx]['nazwa'] . '”.';
        } elseif ($op === 'delete') {
            $removed = $dzialy[$idx];
            $tdir = $this->trashDir();
            if (!is_dir($tdir)) @mkdir($tdir, 0755, true);
            @file_put_contents($tdir . '/co-robimy-' . preg_replace('/[^a-z0-9_-]/i', '', $id) . '-' . date('Ymd-His') . '.json', json_encode($removed, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            array_splice($dzialy, $idx, 1);
            $msg = 'Usunięto kafelek „' . $removed['nazwa'] . '” (kopia w koszu panelu).';
        } elseif ($op === 'to_group') {
            $gid = (string)($_POST['grupa'] ?? '');
            $gi = null;
            foreach ($dzialy as $j => $g) if ((string)$g['id'] === $gid && $j !== $idx) { $gi = $j; break; }
            if ($gi === null || !empty($dzialy[$idx]['podmenu'])) $this->redirect('co-robimy', 'Nie można przenieść tego kafelka.');
            $t = $dzialy[$idx];
            $dzialy[$gi]['podmenu'][] = ['id' => (string)$t['id'], 'nazwa' => (string)$t['nazwa'], 'link' => (string)$t['link'], 'ukryty' => !empty($t['ukryty'])];
            array_splice($dzialy, $idx, 1);
            $msg = 'Przeniesiono „' . $t['nazwa'] . '” do podmenu grupy „' . $dzialy[$gi > $idx ? $gi - 1 : $gi]['nazwa'] . '”.';
        } elseif ($op === 'sub_extract') {
            $pid = (string)($_POST['pid'] ?? '');
            $sub = (array)($dzialy[$idx]['podmenu'] ?? []);
            foreach ($sub as $j => $p) if ((string)$p['id'] === $pid) {
                $sl = trim(explode('#', (string)$p['link'])[0], '/');
                $C2 = $this->coRobimyClass();
                [$img, $fit] = $C2::ZDJECIA[$sl] ?? ['', 'cover'];
                array_splice($sub, $j, 1);
                $dzialy[$idx]['podmenu'] = $sub;
                array_splice($dzialy, $idx + 1, 0, [['id' => (string)$p['id'], 'nazwa' => (string)$p['nazwa'], 'opis' => '', 'zdjecie' => $img, 'dopasuj' => $fit, 'link' => (string)$p['link'], 'ukryty' => !empty($p['ukryty']), 'podmenu' => []]]);
                $msg = 'Pozycja „' . $p['nazwa'] . '” jest teraz osobnym kafelkiem (za grupą). Zdjęcie dodasz w jego edycji.';
                break;
            }
        } elseif (str_starts_with($op, 'sub_')) {
            $ret = 'co-robimy/edytuj/' . rawurlencode($id);
            $sub = (array)($dzialy[$idx]['podmenu'] ?? []);
            if ($op === 'sub_add') {
                $sn = trim((string)($_POST['sub_nazwa'] ?? ''));
                $sl = trim((string)($_POST['sub_strona'] ?? ''));
                if ($sn === '') $this->redirect($ret, 'Podaj nazwę pozycji podmenu.');
                if ($sl === '') {
                    $created = $this->coRobimyCreateSubpage($sn);
                    $sl = $created['slug'];
                    $msg = 'Dodano pozycję „' . $sn . '” i utworzono nową podstronę (/mokotow/' . $sl . ').';
                } else {
                    $msg = 'Dodano pozycję „' . $sn . '” do podmenu.';
                }
                $sub[] = ['id' => ($this->slugify($sn) ?: 'poz') . '-' . substr(sha1($sn . microtime()), 0, 5), 'nazwa' => $sn, 'link' => $sl, 'ukryty' => false];
            } else {
                $pid = (string)($_POST['pid'] ?? '');
                $pi = null;
                foreach ($sub as $j => $p) if ((string)$p['id'] === $pid) { $pi = $j; break; }
                if ($pi !== null) {
                    if ($op === 'sub_up' && $pi > 0) { [$sub[$pi - 1], $sub[$pi]] = [$sub[$pi], $sub[$pi - 1]]; $msg = 'Zmieniono kolejność w podmenu.'; }
                    elseif ($op === 'sub_down' && $pi < count($sub) - 1) { [$sub[$pi + 1], $sub[$pi]] = [$sub[$pi], $sub[$pi + 1]]; $msg = 'Zmieniono kolejność w podmenu.'; }
                    elseif ($op === 'sub_toggle') { $sub[$pi]['ukryty'] = empty($sub[$pi]['ukryty']); $msg = $sub[$pi]['ukryty'] ? 'Ukryto pozycję w podmenu.' : 'Pokazano pozycję w podmenu.'; }
                    elseif ($op === 'sub_delete') { array_splice($sub, $pi, 1); $msg = 'Usunięto pozycję z podmenu.'; }
                }
            }
            $dzialy[$idx]['podmenu'] = array_values($sub);
        }
        $C::zapisz($dzialy);
        $this->clearAllCache();
        $this->redirect($ret, $msg);
    }

    /* ---------------------------- kolory w kalendarzu ---------------------------- */

    /** Klasa motywu z kolorami kalendarza (walidacja #rrggbb, kontrast WCAG, święta). */
    private function kolorKal(): string
    {
        if (!class_exists(KolorKal::class)) {
            $f = GRAV_ROOT . '/user/themes/schpulawska/classes/KolorKal.php';
            if (is_file($f)) require_once $f;
        }
        return KolorKal::class;
    }

    /** Pole „Wyróżnij kolorem”: próbnik koloru, gotowe próbki w palecie strony, „Domyślny / brak” i podgląd z automatycznym kontrastem. */
    private function kolorField(string $name, string $nameBrak, string $cur, bool $zBrak = true, string $domyslny = '', ?array $tlo = null): string
    {
        $K = $this->kolorKal();
        $cur = $K::norm($cur);
        $val = $cur !== '' ? $cur : ($domyslny !== '' ? $domyslny : '#dfe8d6');
        $id = 'k-' . $name;
        $o = '<div class="fld kolor-fld" data-kolor-box data-kolor-def="' . $this->h($domyslny) . '">';
        $o .= '<span class="klr-row"><input type="color" id="' . $id . '" name="' . $this->h($name) . '" value="' . $this->h($val) . '" data-kolor-pick aria-label="Wybierz kolor">'
            . '<input type="text" class="klr-hex" value="' . $this->h($val) . '" data-kolor-hex maxlength="7" pattern="#[0-9a-fA-F]{6}" inputmode="text" aria-label="Kolor jako #rrggbb" spellcheck="false"></span>';
        $grupy = defined($K . '::PALETA') ? $K::PALETA : ['Gotowe kolory' => $K::PROBKI];
        $o .= '<details class="klr-pal"><summary>Paleta kolorów (' . array_sum(array_map('count', $grupy)) . ' odcieni) – albo kliknij kwadrat koloru obok, żeby wybrać dowolny</summary>';
        foreach ($grupy as $gn => $probki) {
            $o .= '<span class="klr-grp-l">' . $this->h($gn) . '</span><span class="klr-sw" role="group" aria-label="' . $this->h($gn) . '">';
            foreach ($probki as $hex => $nazwa) $o .= '<button type="button" class="klr-s" data-kolor-sw="' . $this->h($hex) . '" style="background:' . $this->h($hex) . '" title="' . $this->h($nazwa . ' ' . $hex) . '" aria-label="' . $this->h($nazwa . ' ' . $hex) . '"></button>';
            $o .= '</span>';
        }
        $o .= '</details>';
        if ($zBrak) $o .= '<label class="chip-opt klr-none"><input type="checkbox" name="' . $this->h($nameBrak) . '" value="1" data-kolor-none' . ($cur === '' ? ' checked' : '') . '> ' . ($domyslny !== '' ? 'Domyślny kolor strony' : 'Domyślny / brak wyróżnienia') . '</label>';
        if ($tlo !== null) $o .= $this->kolorTloPole($tlo);
        $o .= '<span class="klr-prev" data-kolor-prev aria-live="polite"><b>Tak będzie wyglądać napis</b><small>Data, godzina i miejsce · automatyczny kontrast</small></span>';
        $o .= '</div>';
        return $o;
    }

    /** t529u/t530u: grafika tła pod kolorem – z galerii albo z dysku, suwak widoczności 0–100 %, usuwanie. $t = ['k' => klucz pól, 'url' => obecna grafika, 'op' => 0–100, 'opis' => dopisek]. */
    private function kolorTloPole(array $t): string
    {
        $k = preg_replace('/[^a-z0-9_]/', '', strtolower((string)$t['k']));
        $url = (string)($t['url'] ?? ''); $op = max(0, min(100, (int)($t['op'] ?? 35)));
        $o = '<div class="fld kt-fld" data-kt>'
            . '<span class="klr-grp-l">Grafika tła (nieobowiązkowa)</span>'
            . '<div class="preview preview-sm" data-img-preview>' . ($url !== '' ? '<img src="' . $this->h($url) . '" alt="Obecna grafika tła">' : '<p class="hint">Brak grafiki – tło to sam kolor.</p>') . '</div>'
            . $this->imagePickerControl('kt_f_' . $k, 'kt_f_' . $k, ['accept' => 'image/jpeg,image/png,image/webp', 'galName' => 'kt_g_' . $k])
            . '<label class="kt-op"><span>Widoczność grafiki</span> <input type="range" min="0" max="100" step="5" name="kt_op_' . $k . '" value="' . $op . '" data-kt-op aria-label="Widoczność grafiki tła w procentach"> <output data-kt-op-out>' . $op . '%</output></label>'
            . ($url !== '' ? '<label class="chip-opt kt-del"><input type="checkbox" name="kt_usun_' . $k . '" value="1" data-kt-del> Usuń grafikę tła przy zapisie</label>' : '')
            . '<p class="hint">Grafika leży na kolorze: 0% = sam kolor, 100% = pełna grafika. Kontrast napisu jest liczony z koloru, więc przy grafice zależy też od niej – wybierz spokojną grafikę w podobnej jasności co kolor albo zmniejsz widoczność, jeśli napis w podglądzie słabo widać.' . (($t['opis'] ?? '') !== '' ? ' ' . $this->h((string)$t['opis']) : '') . '</p>'
            . '</div>';
        return $o;
    }

    /** Zapis grafiki tła z kolorTloPole: nowa (dysk/galeria) albo dotychczasowa z nową widocznością; null = brak grafiki. Stare pliki zostają na serwerze. */
    private function zapiszKolorTlo(string $k, string $dir, ?array $stary, array &$errors, string $lab): ?array
    {
        $k = preg_replace('/[^a-z0-9_]/', '', strtolower($k));
        try {
            $n = $this->upload('kt_f_' . $k, $dir);
            if ($n === '') $n = $this->copyFromGallery((string)($_POST['kt_g_' . $k] ?? ''), $dir);
        } catch (\DomainException $e) { $errors[] = $lab . ' – grafika tła: ' . $e->getMessage(); return $stary; }
        $op = isset($_POST['kt_op_' . $k]) ? max(0, min(100, (int)$_POST['kt_op_' . $k])) : (int)($stary['op'] ?? 35);
        if ($n !== '') return ['plik' => $n, 'op' => $op];
        if (!empty($_POST['kt_usun_' . $k]) || !$stary) return null;
        return ['plik' => $stary['plik'], 'op' => $op];
    }

    /** Adres URL pliku z katalogu strony (user/pages/…). */
    private function plikStronyUrl(string $dir, string $name): string
    {
        $root = rtrim((string)realpath((string)$this->grav['locator']->findResource('page://', true)), '/');
        $path = rtrim((string)realpath($dir), '/');
        if ($name === '' || $root === '' || $path === '' || !str_starts_with($path . '/', $root . '/')) return '';
        $rel = trim((string)$this->grav['locator']->findResource('page://', false), '/') ?: 'user/pages';
        return rtrim((string)$this->grav['uri']->rootUrl(false), '/') . '/' . $rel . ($path !== $root ? '/' . substr($path, strlen($root) + 1) : '') . '/' . rawurlencode($name);
    }

    /** Domyślne kolory niedziel i świąt (Boże Narodzenie, Wielkanoc) w kalendarzu. */
    private function calendarColors(string $method): void
    {
        $K = $this->kolorKal();
        $b = $this->h($this->base());
        $file = $K::plik($this->grav);
        $errors = [];
        $cur = $K::ustawienia($this->grav);
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Zapisz jeszcze raz.';
            $nowe = [];
            foreach (['niedziela' => 'Niedziele', 'swieta' => 'Święta'] as $k => $lab) {
                $kol = trim((string)($_POST['kolor_' . $k] ?? ''));
                if (!empty($_POST['brak_' . $k]) || $kol === '') { $cur[$k] = $K::DOMYSLNE[$k]; continue; }
                $n = $K::norm($kol);
                if ($n === '') $errors[] = $lab . ': zły format koloru. Wybierz kolor z palety albo wpisz go jako #rrggbb.';
                else $cur[$k] = $nowe[$k] = $n;
            }
            $tloDir = $K::tloDir($this->grav);
            foreach (['niedziela' => 'Niedziele', 'swieta' => 'Święta'] as $k => $lab) $cur[$k . '_tlo'] = $this->zapiszKolorTlo($k, $tloDir, $cur[$k . '_tlo'] ?? null, $errors, $lab);
            $stareTla = []; foreach ($cur['okresy'] as $so) $stareTla[$so['id']] = $so['tlo'] ?? null;
            // okresy (Adwent, Post, własne): ręczne daty od–do, kolor, powtarzanie co roku, pokazuj/ukryj, usuń
            $okr = [];
            foreach ((array)($_POST['okr'] ?? []) as $row) {
                if (!is_array($row)) continue;
                $typ = in_array($row['typ'] ?? '', ['adwent', 'post'], true) ? $row['typ'] : 'wlasny';
                if ($typ === 'wlasny' && !empty($row['usun'])) continue;
                $def = $typ === 'post' ? $K::OKR_POST : $K::OKR_DOMYSLNY;
                $kol = trim((string)($row['kolor'] ?? ''));
                $kn = (!empty($row['brak']) || $kol === '') ? $def : $K::norm($kol);
                $nz = trim((string)($row['nazwa'] ?? ''));
                $lab = $typ === 'adwent' ? 'Adwent' : ($typ === 'post' ? 'Post' : ($nz !== '' ? $nz : 'Okres bez nazwy'));
                if ($kn === '') { $errors[] = $lab . ': zły format koloru. Wybierz kolor z palety albo wpisz go jako #rrggbb.'; $kn = $def; }
                $od = $K::data($row['od'] ?? ''); $do = $K::data($row['do'] ?? '');
                if (trim((string)($row['od'] ?? '')) !== '' && $od === '' || trim((string)($row['do'] ?? '')) !== '' && $do === '') $errors[] = $lab . ': niepoprawna data.';
                elseif (($od === '') !== ($do === '')) $errors[] = $lab . ': wpisz obie daty – od i do (albo zostaw obie puste, wtedy okres jest nieaktywny).';
                elseif ($od !== '' && empty($row['co_roku']) && $do < $od) $errors[] = $lab . ': data „do” jest wcześniejsza niż „od”.';
                if ($typ === 'wlasny' && $nz === '') $nz = 'Okres';
                $rid = preg_replace('/[^a-z0-9-]/', '', strtolower((string)($row['id'] ?? '')));
                $tl = $this->zapiszKolorTlo('okr_' . str_replace('-', '_', $rid), $tloDir, $stareTla[$rid] ?? null, $errors, $lab);
                $n = $K::normOkres(['id' => (string)($row['id'] ?? ''), 'typ' => $typ, 'nazwa' => $nz, 'od' => $od, 'do' => $do, 'kolor' => $kn, 'co_roku' => !empty($row['co_roku']), 'wl' => !empty($row['wl']), 'tlo' => $tl]);
                if ($n) $okr[] = $n;
            }
            if (($_POST['akcja'] ?? '') === 'dodaj') $okr[] = $K::normOkres(['id' => 'o' . substr(bin2hex(random_bytes(4)), 0, 8), 'typ' => 'wlasny', 'nazwa' => 'Nowy okres', 'kolor' => $K::OKR_DOMYSLNY, 'co_roku' => false, 'wl' => true]);
            $cur['okresy'] = $K::okresy(['okresy' => $okr]);
            if (!$errors) {
                $dir = dirname($file);
                if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new \RuntimeException('mkdir ' . $dir);
                $okZap = array_map(fn($x) => array_filter($x, fn($v) => $v !== null), array_values($cur['okresy']));
                $data = Yaml::dump(array_filter(['niedziela' => $cur['niedziela'], 'swieta' => $cur['swieta'], 'niedziela_tlo' => $cur['niedziela_tlo'] ?? null, 'swieta_tlo' => $cur['swieta_tlo'] ?? null, 'okresy' => $okZap], fn($v) => $v !== null), 4, 2);
                $tmp = $file . '.tmp' . getmypid();
                if (file_put_contents($tmp, $data, LOCK_EX) === false || !@rename($tmp, $file)) { @unlink($tmp); throw new \RuntimeException('zapis ' . $file); }
                Redakcja::chron($this->grav, $file);
                $this->clearAllCache('standard');
                if (($_POST['akcja'] ?? '') === 'dodaj') $this->redirect('kalendarz/kolory#karta-okresy', 'Dodano nowy okres na końcu listy. Wpisz nazwę, daty i kolor, a potem zapisz.');
                $this->redirect('kalendarz/kolory', 'Zapisano kolory kalendarza. Zmiana jest już widoczna na stronie.');
            }
        }
        $o = '<p class="lead">Dni w kalendarzu są wyróżnione kolorem: zwykłe niedziele delikatnym jasnoniebieskim, święta (Boże Narodzenie 24–26 grudnia oraz Wielki Piątek, Niedziela i Poniedziałek Wielkanocny — liczone same dla każdego roku) głęboką, świąteczną zielenią, a okresy – Adwent, Post i Twoje własne (np. obóz, rekolekcje, wakacje) – kolorem, który im nadasz, w datach, które sam wpiszesz. Kolor widać na stronie kalendarza (komputer i telefon) i w kalendarzu miesiąca w panelu. <b>Gdy kilka kolorów trafia na ten sam dzień, wygrywa:</b> 1) kolor pojedynczego wydarzenia, 2) święta, 3) własne okresy, 4) Adwent i Post, 5) zwykła niedziela. Gdy dwa okresy z tej samej grupy na siebie nachodzą, wygrywa krótszy (przy równej długości – niższy na liście). Na telefonie wydarzenia są kropkami: pełna = wspólne, pierścień = tylko ta lokalizacja, kwadracik = tylko druga. Kolor pojedynczego wydarzenia ustawisz w jego edycji, w karcie „Wyróżnij kolorem” — ma pierwszeństwo przed kolorem dnia.</p>';
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $o .= '<form method="post" enctype="multipart/form-data" class="card form form-cards" novalidate>' . $this->tok();
        $akt = ['niedziela' => $cur['niedziela'], 'swieta' => $cur['swieta']];
        $ktl = fn(string $k, ?array $t) => ['k' => $k, 'url' => $K::tloUrl($this->grav, $t), 'op' => $t['op'] ?? 35];
        $o .= $this->formCard('niedziele', 'Zwykłe niedziele', 'Delikatny jasnoniebieski (domyślnie) – spokojne tło, na którym dobrze widać kropki i paski wydarzeń.', '#8aa6c4', $this->kolorFieldDef('kolor_niedziela', 'brak_niedziela', $akt['niedziela'], $K::DOMYSLNE['niedziela'], $ktl('niedziela', $cur['niedziela_tlo'] ?? null)), '☀');
        $o .= $this->formCard('swieta', 'Święta: Boże Narodzenie i Wielkanoc', 'Głębsza, świąteczna zieleń.', '#2f6f4e', $this->kolorFieldDef('kolor_swieta', 'brak_swieta', $akt['swieta'], $K::DOMYSLNE['swieta'], $ktl('swieta', $cur['swieta_tlo'] ?? null)), '✦');
        $o .= $this->formCard('okresy', 'Okresy: Adwent, Post i własne', 'Daty wpisujesz sam. Puste daty = okres nieaktywny. „Powtarzaj co roku” bierze tylko dzień i miesiąc (rok nie ma znaczenia), np. 29.11–24.12; okres może przechodzić przez Nowy Rok (np. 20.12–6.01).', '#8e6bb3', $this->okresyRows($cur['okresy']), '◐');
        $o .= '<div class="actions"><button class="btn big" type="submit">Zapisz kolory</button> <a class="btn ghost" href="' . $b . '">Wróć na pulpit</a></div></form>';
        $this->render('Kolory kalendarza', $o);
    }

    /** Wiersze okresów w „Kolory kalendarza”: Adwent i Post (stałe, do wyłączenia) + własne (do usunięcia), przycisk „Dodaj okres”. */
    private function okresyRows(array $okresy): string
    {
        $K = $this->kolorKal();
        $o = '';
        foreach (array_values($okresy) as $i => $ok) {
            $q = 'okr[' . $i . ']'; $wl = $ok['typ'] === 'wlasny';
            $def = $ok['typ'] === 'post' ? $K::OKR_POST : $K::OKR_DOMYSLNY;
            $stan = !$ok['wl'] ? 'ukryty' : (($ok['od'] === '' || $ok['do'] === '') ? 'nieaktywny – brak dat' : 'aktywny');
            $o .= '<fieldset class="okr-row' . (!$ok['wl'] || $ok['od'] === '' ? ' okr-off' : '') . '" data-okr-row><legend>' . $this->h($ok['nazwa']) . ' <small class="okr-st">' . $stan . '</small></legend>'
                . '<input type="hidden" name="' . $q . '[id]" value="' . $this->h($ok['id']) . '"><input type="hidden" name="' . $q . '[typ]" value="' . $this->h($ok['typ']) . '">'
                . '<div class="okr-g">'
                . ($wl ? $this->field('okr' . $i . 'n', 'Nazwa okresu', '<input id="okr' . $i . 'n" name="' . $q . '[nazwa]" maxlength="60" value="' . $this->h($ok['nazwa']) . '">', 'Widać ją w legendzie kalendarza, np. „Obóz młodzieżowy”.') : '')
                . $this->field('okr' . $i . 'od', 'Od', '<input type="date" id="okr' . $i . 'od" name="' . $q . '[od]" value="' . $this->h($ok['od']) . '">', '', 'fld-short')
                . $this->field('okr' . $i . 'do', 'Do (włącznie)', '<input type="date" id="okr' . $i . 'do" name="' . $q . '[do]" value="' . $this->h($ok['do']) . '">', '', 'fld-short')
                . '</div><div class="okr-opts">'
                . '<label class="chip-opt"><input type="checkbox" name="' . $q . '[co_roku]" value="1"' . ($ok['co_roku'] ? ' checked' : '') . '> Powtarzaj co roku</label>'
                . '<label class="chip-opt"><input type="checkbox" name="' . $q . '[wl]" value="1"' . ($ok['wl'] ? ' checked' : '') . '> Pokazuj w kalendarzu</label>'
                . ($wl ? '<label class="chip-opt okr-del"><input type="checkbox" name="' . $q . '[usun]" value="1"> Usuń przy zapisie</label>' : '')
                . '</div>'
                . $this->kolorField($q . '[kolor]', $q . '[brak]', $ok['kolor'] === $def ? '' : $ok['kolor'], true, $def, ['k' => 'okr_' . str_replace('-', '_', $ok['id']), 'url' => $K::tloUrl($this->grav, $ok['tlo'] ?? null), 'op' => $ok['tlo']['op'] ?? 35])
                . '</fieldset>';
        }
        $o .= '<p class="hint">Adwent i Post są zawsze na liście – nie da się ich usunąć, ale możesz je ukryć (odznacz „Pokazuj w kalendarzu”). Własne okresy możesz dodawać bez limitu.</p>';
        $o .= '<button class="btn ghost" type="submit" name="akcja" value="dodaj">＋ Dodaj okres</button> <small class="hint">Zapisuje obecne zmiany i dokłada pusty okres na końcu.</small>';
        return $o;
    }

    /** Pole koloru z opcją „przywróć domyślny”: zaznaczony checkbox = kolor fabryczny. */
    /** t463u: edytowalny kalendarz miesiąca w panelu (Wariant B). Liczy terminy tą samą klasą Tresci co strona. */
    private function calendarEditor(): void
    {
        $this->wyroznienieKlasy();
        $K = $this->kolorKal();
        $fW = GRAV_ROOT . '/user/themes/schpulawska/classes/Wybor.php';
        if (!class_exists(Wybor::class) && is_file($fW)) require_once $fW;
        $T = \Grav\Theme\Schpulawska\Tresci::class;
        if (!class_exists($T)) $this->redirect('', 'Nie udało się wczytać kalendarza.');

        $ym = trim((string)($_GET['m'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}$/', $ym) || !checkdate((int)substr($ym, 5, 2), 1, (int)substr($ym, 0, 4))) {
            $ym = date('Y-m');
        }
        $y = (int)substr($ym, 0, 4);
        $m = (int)substr($ym, 5, 2);
        $first = new \DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $y, $m));
        $last = $first->modify('last day of this month');
        $off = ((int)$first->format('N')) - 1; // 0=pon … 6=ndz
        $gridStart = $first->modify('-' . $off . ' days');
        $totalDays = ($off + (int)$last->format('j')) > 35 ? 42 : 35;
        $gridEnd = $gridStart->modify('+' . ($totalDays - 1) . ' days')->setTime(23, 59, 59);

        $defs = $T::wydarzeniaDef('mokotow', ['ursynow']);
        $occ = $T::wystapienia($defs, $gridStart->getTimestamp(), $gridEnd->getTimestamp(), true);
        $kol = $K::dlaKalendarza($this->grav);
        $swieta = array_flip((array)($kol['swieta'] ?? []));
        $ndBg = (string)($kol['nd']['bg'] ?? '#e8eef5');
        $swBg = (string)($kol['sw']['bg'] ?? '#2f6f4e');
        $swFg = (string)($kol['sw']['fg'] ?? '#ffffff');
        $okd = (array)($kol['okd'] ?? []); $okr = (array)($kol['okr'] ?? []); $okrMies = [];

        $byDay = [];
        $hasUrsynow = false;
        foreach ($occ as $row) {
            [$idx, $tsS, $tsE, $st] = $row;
            $d = $defs[$idx];
            if (($d['scope'] ?? '') === 'ursynow') $hasUrsynow = true;
            $day = date('Y-m-d', $tsS);
            $byDay[$day][] = [
                'slug' => (string)$d['id'],
                'title' => (string)$d['title'],
                'start' => date('H:i', $tsS),
                'end' => date('H:i', $tsE),
                'place' => (string)($d['place'] ?? ''),
                'scope' => (string)($d['scope'] ?? 'razem'),
                'repeat' => (string)($d['repeat'] ?? 'nie'),
                'rytm' => (string)($d['rytm'] ?? ''),
                'status' => (string)$st,
                'date' => $day,
                'datePl' => self::dataPl($day),
            ];
        }

        $miesM = [1 => 'Styczeń', 'Luty', 'Marzec', 'Kwiecień', 'Maj', 'Czerwiec', 'Lipiec', 'Sierpień', 'Wrzesień', 'Październik', 'Listopad', 'Grudzień'];
        $dniK = [1 => 'pon', 'wt', 'śr', 'czw', 'pt', 'sob', 'nd'];
        $miesK = [1 => 'sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
        $prevM = $first->modify('-1 month')->format('Y-m');
        $nextM = $first->modify('+1 month')->format('Y-m');
        $todayYmd = date('Y-m-d');
        $b = $this->h($this->base());

        $o = '<p class="hint">Wszystkie terminy z miesiąca – także cykliczne (↻). Kliknij termin, żeby go odwołać, przywrócić albo przejść do edycji wydarzenia. Kliknij „⋯” przy dniu, żeby dodać wydarzenie z tą datą albo odwołać wszystkie cykliczne tego dnia. Zmiany zapisują się od razu w tych samych polach co „Wyjątki w cyklu”.</p>';
        $o .= '<section class="card pk-wrap" data-pk-cal data-pk-base="' . $b . '" data-pk-csrf="' . $this->h($this->csrf()) . '" style="--pk-nd:' . $this->h($ndBg) . ';--pk-sw:' . $this->h($swBg) . ';--pk-sw-fg:' . $this->h($swFg) . '">';
        $o .= '<div class="pk-bar">'
            . '<h2>' . $this->h($miesM[$m] . ' ' . $y) . '</h2>'
            . '<div class="pk-nav">'
            . '<a class="btn small ghost" href="' . $b . '/kalendarz?m=' . $prevM . '" aria-label="Poprzedni miesiąc">‹</a>'
            . '<a class="btn small ghost" href="' . $b . '/kalendarz">Dziś</a>'
            . '<a class="btn small ghost" href="' . $b . '/kalendarz?m=' . $nextM . '" aria-label="Następny miesiąc">›</a>'
            . '<a class="btn small" href="' . $b . '/dodaj/wydarzenie">+ Dodaj wydarzenie</a>'
            . '<a class="btn small ghost" href="' . $b . '/kalendarz/kolory">Kolory</a>'
            . '</div></div>';

        // Siatka miesiąca (komputer)
        $o .= '<div class="pk-grid" role="grid" aria-label="' . $this->h($miesM[$m] . ' ' . $y) . '">';
        foreach (['Pon', 'Wt', 'Śr', 'Czw', 'Pt', 'Sob', 'Niedz'] as $dn) $o .= '<div class="pk-dow" role="columnheader">' . $dn . '</div>';
        $agendaHtml = '';
        for ($i = 0; $i < $totalDays; $i++) {
            $cur = $gridStart->modify('+' . $i . ' days');
            $k = $cur->format('Y-m-d');
            $inM = (int)$cur->format('n') === $m;
            $dow = (int)$cur->format('N');
            $isSw = isset($swieta[$k]);
            $okI = !$isSw && isset($okd[$k]) && isset($okr[$okd[$k]]) ? $okd[$k] : null;
            if ($okI !== null && $inM) $okrMies[$okI] = 1;
            $okSt = $okI !== null ? ' style="--pk-ok:' . $this->h((string)$okr[$okI]['pal']['bg']) . '" title="' . $this->h($okr[$okI]['nazwa']) . '"' : '';
            $evs = $byDay[$k] ?? [];
            $actCyk = count(array_filter($evs, fn($e) => $e['repeat'] !== 'nie' && $e['status'] === ''));
            $cls = 'pk-day' . (!$inM ? ' out' : '') . ($dow === 7 ? ' nd' : '') . ($isSw ? ' sw' : '') . ($okI !== null ? ' ok' : '') . ($k === $todayYmd ? ' today' : '');
            $dayLbl = $dniK[$dow] . ', ' . (int)$cur->format('j') . ' ' . $miesK[(int)$cur->format('n')];

            $o .= '<div class="' . $cls . '" data-pk-k="' . $k . '"' . $okSt . '>'
                . '<div class="pk-dn"><span>' . (int)$cur->format('j') . '</span>'
                . '<button type="button" class="pk-more" data-pk-day="' . $k . '" data-pk-day-lbl="' . $this->h($dayLbl) . '" data-pk-cyk="' . $actCyk . '" title="Akcje dnia: dodaj wydarzenie lub odwołaj cykliczne" aria-label="Akcje dla ' . $this->h($dayLbl) . '">⋯</button></div>';

            $dayBtns = '';
            foreach ($evs as $e) {
                $scCls = $e['scope'] === 'mokotow' ? ' mok' : ($e['scope'] === 'ursynow' ? ' urs' : '');
                $stCls = $e['status'] === 'pomin' ? ' off' : ($e['status'] === 'zawieszone' ? ' off paused' : '');
                $scLbl = self::GDZIE[$e['scope']] ?? $e['scope'];
                $tip = $e['start'] . '–' . $e['end'] . ' ' . $e['title']
                    . ($e['place'] !== '' ? ' · ' . $e['place'] : '')
                    . ' · ' . $scLbl
                    . ($e['status'] === 'pomin' ? ' (ODWOŁANY)' : ($e['status'] === 'zawieszone' ? ' (ZAWIESZONY)' : ''));
                $json = $this->h(json_encode($e + ['scopeLbl' => $scLbl], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                $cykIc = $e['repeat'] !== 'nie' ? '<span aria-hidden="true">↻ </span>' : '';
                $dayBtns .= '<button type="button" class="pk-oc' . $scCls . $stCls . '" data-pk-ev="' . $json . '" data-pk-slug="' . $this->h($e['slug']) . '" data-pk-date="' . $k . '" data-pk-status="' . $this->h($e['status']) . '" title="' . $this->h($tip) . '">'
                    . $cykIc . '<b>' . $this->h($e['start']) . '</b> ' . $this->h($e['title']) . '</button>';
            }
            $o .= $dayBtns . '</div>';

            if ($inM && $evs) {
                $agendaHtml .= '<div class="pk-ag-d' . ($isSw ? ' sw' : ($okI !== null ? ' ok' : ($dow === 7 ? ' nd' : ''))) . ($k === $todayYmd ? ' today' : '') . '" data-pk-k="' . $k . '"' . $okSt . '>'
                    . '<div class="pk-ag-h"><strong>' . $this->h($dayLbl) . '</strong>'
                    . '<button type="button" class="pk-more" data-pk-day="' . $k . '" data-pk-day-lbl="' . $this->h($dayLbl) . '" data-pk-cyk="' . $actCyk . '" aria-label="Akcje dla ' . $this->h($dayLbl) . '">⋯</button></div>'
                    . '<div class="pk-ag-list">' . $dayBtns . '</div></div>';
            }
        }
        $o .= '</div>';

        // Widok mobilny: lista dzień po dniu (≤700 px)
        $o .= '<div class="pk-agenda" aria-label="Lista wydarzeń miesiąca">'
            . ($agendaHtml !== '' ? $agendaHtml : '<p class="hint">Brak wydarzeń w tym miesiącu.</p>')
            . '</div>';

        // Legenda
        $o .= '<div class="pk-leg">'
            . '<span><i class="pk-li raz"></i>wspólne</span>'
            . '<span><i class="pk-li mok"></i>tylko Mokotów</span>'
            . ($hasUrsynow ? '<span><i class="pk-li urs"></i>tylko Ursynów</span>' : '')
            . '<span><i class="pk-li off"></i><s>odwołany termin</s></span>'
            . '<span><i class="pk-li nd"></i>niedziela</span>'
            . '<span><i class="pk-li sw"></i>święta</span>'
            . implode('', array_map(fn($i) => '<span><i class="pk-li ok" style="--pk-ok:' . $this->h((string)$okr[$i]['pal']['bg']) . '"></i>' . $this->h($okr[$i]['nazwa']) . '</span>', array_keys($okrMies)))
            . '<span>↻ cykliczne</span>'
            . '<span>⋯ akcje dnia</span>'
            . '</div>';

        $o .= '<div class="pk-pop" id="pk-pop" role="dialog" aria-modal="false" hidden></div>';
        $o .= '<div class="pk-dim" id="pk-dim" hidden></div>';
        $o .= '<div class="pk-sheet" id="pk-sheet" role="dialog" aria-modal="true" hidden></div>';
        $o .= '<div class="pk-toast" id="pk-toast" role="status" aria-live="polite" hidden></div>';
        $o .= '</section>';
        $o .= $this->calendarSiteSettingsForm();
        $this->render('Kalendarz miesiąca', $o);
    }

    /**
     * t571u: „Pokaż minione wydarzenia w kalendarzu” (header.lokalizacja.pokaz_minione w lokalizacja.md) – formularz pod siatką
     * w /panel → Kalendarz. Zapis przez writeMd, więc trafia też do user/data/redakcja (przetrwa wdrożenie Git).
     */
    private function calendarSiteSettingsForm(): string
    {
        $T = \Grav\Theme\Schpulawska\Tresci::class;
        $files = $this->homeFiles();
        if (!$files || !class_exists($T)) return '';
        $b = $this->h($this->base());
        $nazwy = ['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'];
        $o = '<section class="card" id="ustawienia-kalendarza" style="margin-top:1.2rem"><h2>Ustawienia kalendarza na stronie</h2>'
            . '<form method="post" action="' . $b . '/kalendarz-ustawienia">' . $this->tok();
        foreach ($files as $name => $file) {
            [$h] = $this->readMd($file);
            $lok = (array)($h['lokalizacja'] ?? []);
            $zapisane = array_key_exists('pokaz_minione', $lok) && $lok['pokaz_minione'] !== null && $lok['pokaz_minione'] !== '';
            $on = $zapisane ? filter_var($lok['pokaz_minione'], FILTER_VALIDATE_BOOLEAN) : ($name === 'mokotow');
            $lab = 'Pokaż minione wydarzenia w kalendarzu' . (count($files) > 1 ? ' – ' . ($nazwy[$name] ?? ucfirst($name)) : '');
            $o .= '<input type="hidden" name="lok[]" value="' . $this->h($name) . '">'
                . '<div class="fld sw"><input type="hidden" name="pokaz_minione[' . $this->h($name) . ']" value="0"><label class="switch"><input type="checkbox" name="pokaz_minione[' . $this->h($name) . ']" value="1"' . ($on ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">' . $this->h($lab) . '</span></label>'
                . '<p class="hint">Włączone: w siatce kalendarza na stronie widać także wydarzenia, które już się odbyły – są przygaszone (50% krycia), a strzałką ‹ można cofnąć się do poprzednich miesięcy (do 2 miesięcy wstecz). Wyłączone: siatka pokazuje tylko wydarzenia, które trwają lub dopiero będą, i zaczyna się od bieżącego miesiąca. Lista „Najbliższe wydarzenia” pod kalendarzem i dane dla aplikacji zawsze pokazują tylko trwające i przyszłe wydarzenia.</p></div>';
        }
        $o .= '<div class="form-act"><button class="btn" type="submit">Zapisz ustawienia kalendarza</button> <a class="btn ghost" href="/mokotow/kalendarz" target="_blank" rel="noopener">Zobacz kalendarz na stronie ↗</a></div></form></section>';
        return $o;
    }

    /** t571u: zapis ustawień kalendarza na stronie (minione wydarzenia) do lokalizacja.md każdej lokalizacji. */
    private function calendarSiteSettings(string $method): void
    {
        if ($method !== 'POST' || !$this->checkCsrf()) $this->redirect('kalendarz', 'Formularz był otwarty zbyt długo. Ustaw jeszcze raz i zapisz.');
        $files = $this->homeFiles();
        $zadane = array_map('strval', (array)($_POST['lok'] ?? []));
        $n = 0;
        foreach ($files as $name => $file) {
            if (!in_array($name, $zadane, true)) continue;
            [$h, $content] = $this->readMd($file);
            $lok = (array)($h['lokalizacja'] ?? []);
            $lok['pokaz_minione'] = !empty(((array)($_POST['pokaz_minione'] ?? []))[$name]);
            $h['lokalizacja'] = $lok;
            $this->writeMd($file, $h, $content);
            $n++;
        }
        $this->redirect('kalendarz', $n ? 'Zapisano ustawienia kalendarza na stronie. Zmiana jest już widoczna.' : 'Nie zapisano: nie znaleziono ustawień lokalizacji.');
    }

    /** t463u: akcje AJAX z kalendarza miesiąca (odwołanie/przywrócenie pojedynczego terminu albo całego dnia). */
    private function calendarAction(string $method): void
    {
        $json = function (array $data, int $code = 200): void {
            http_response_code($code);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
            echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        };
        if ($method !== 'POST' || !$this->checkCsrf()) $json(['ok' => false, 'err' => 'Sesja wygasła – odśwież stronę i spróbuj ponownie.'], 403);
        $op = trim((string)($_POST['op'] ?? ''));
        $data = trim((string)($_POST['data'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $data) || !checkdate((int)substr($data, 5, 2), (int)substr($data, 8, 2), (int)substr($data, 0, 4))) {
            $json(['ok' => false, 'err' => 'Nieprawidłowa data.'], 400);
        }

        $zmienPomin = function (string $slug, string $data, bool $dodaj): ?string {
            $file = $this->itemFile('wydarzenie', $slug);
            if (!$file) return null;
            [$h, $c] = $this->readMd($file);
            if (($h['powtarzaj'] ?? 'nie') === 'nie') return null;
            $pomin = $this->listaDat($h['pomin'] ?? []);
            $ma = in_array($data, $pomin, true);
            if ($dodaj && !$ma) $pomin = $this->listaDat(array_merge($pomin, [$data]));
            elseif (!$dodaj && $ma) $pomin = array_values(array_filter($pomin, fn($d) => $d !== $data));
            else return (string)($h['title'] ?? $slug);
            if ($pomin) $h['pomin'] = array_map(fn($d) => ['data' => $d], $pomin);
            else unset($h['pomin']);
            $this->writeMd($file, $h, $c);
            return (string)($h['title'] ?? $slug);
        };

        if ($op === 'odwolaj' || $op === 'przywroc') {
            $slug = trim((string)($_POST['slug'] ?? ''));
            if ($slug === '') $json(['ok' => false, 'err' => 'Brak wydarzenia.'], 400);
            $dodaj = $op === 'odwolaj';
            $tyt = $zmienPomin($slug, $data, $dodaj);
            if ($tyt === null) $json(['ok' => false, 'err' => 'Nie znaleziono cyklicznego wydarzenia.'], 404);
            $json([
                'ok' => true,
                'status' => $dodaj ? 'pomin' : '',
                'slugs' => [$slug],
                'data' => $data,
                'msg' => ($dodaj ? 'Odwołano: ' : 'Przywrócono: ') . $tyt . ', ' . self::dataPl($data),
                'undo' => ['op' => $dodaj ? 'przywroc' : 'odwolaj', 'slug' => $slug, 'data' => $data],
            ]);
        }

        if ($op === 'odwolaj_dzien') {
            $this->wyroznienieKlasy();
            $this->kolorKal();
            $fW = GRAV_ROOT . '/user/themes/schpulawska/classes/Wybor.php';
            if (!class_exists(Wybor::class) && is_file($fW)) require_once $fW;
            $T = \Grav\Theme\Schpulawska\Tresci::class;
            $defs = $T::wydarzeniaDef('mokotow', ['ursynow']);
            $ts0 = strtotime($data . ' 00:00:00');
            $ts1 = strtotime($data . ' 23:59:59');
            $occ = $T::wystapienia($defs, $ts0, $ts1, false);
            $slugs = [];
            foreach ($occ as [$idx, $s]) {
                $d = $defs[$idx];
                if (($d['repeat'] ?? 'nie') !== 'nie' && date('Y-m-d', $s) === $data) $slugs[$d['id']] = true;
            }
            $slugs = array_keys($slugs);
            if (!$slugs) $json(['ok' => true, 'slugs' => [], 'data' => $data, 'msg' => 'Tego dnia nie ma aktywnych wydarzeń cyklicznych.']);
            $this->ciszaCache = true;
            foreach ($slugs as $sl) $zmienPomin($sl, $data, true);
            $this->ciszaCache = false;
            $this->clearAllCache('standard');
            $n = count($slugs);
            $json([
                'ok' => true,
                'status' => 'pomin',
                'slugs' => $slugs,
                'data' => $data,
                'msg' => 'Odwołano ' . $n . ' ' . ($n === 1 ? 'wydarzenie cykliczne' : ($n < 5 ? 'wydarzenia cykliczne' : 'wydarzeń cyklicznych')) . ' (' . self::dataPl($data) . ').',
                'undo' => ['op' => 'przywroc_dzien', 'slugs' => implode(',', $slugs), 'data' => $data],
            ]);
        }

        if ($op === 'przywroc_dzien') {
            $slugs = array_values(array_filter(array_map('trim', explode(',', (string)($_POST['slugs'] ?? '')))));
            if (!$slugs) $json(['ok' => false, 'err' => 'Brak listy wydarzeń.'], 400);
            $this->ciszaCache = true;
            foreach ($slugs as $sl) $zmienPomin($sl, $data, false);
            $this->ciszaCache = false;
            $this->clearAllCache('standard');
            $n = count($slugs);
            $json([
                'ok' => true,
                'status' => '',
                'slugs' => $slugs,
                'data' => $data,
                'msg' => 'Przywrócono ' . $n . ' ' . ($n === 1 ? 'termin' : ($n < 5 ? 'terminy' : 'terminów')) . ' (' . self::dataPl($data) . ').',
            ]);
        }

        $json(['ok' => false, 'err' => 'Nieznana akcja.'], 400);
    }

    private function kolorFieldDef(string $name, string $nameBrak, string $cur, string $def, ?array $tlo = null): string
    {
        return $this->kolorField($name, $nameBrak, $cur === $def ? '' : $cur, true, $def, $tlo);
    }

    /* ---------------------------- pulpit ---------------------------- */

    private function dashboard(): void
    {
        $b = $this->h($this->base());
        // t353u: czytelne rozdzielenie sekcji: Kalendarz i aktualności, Kazania, Strony, Narzędzia
        $tiles = '<div class="dash-sections">'
            . '<section class="dash-group" aria-labelledby="dg-kal"><h2 id="dg-kal">Kalendarz i aktualności</h2><div class="tiles tiles-3">'
            . '<a class="tile t2" href="' . $b . '/dodaj/aktualnosc"><span class="ic">✎</span><b>Dodaj aktualność</b><small>Ogłoszenie albo stała inicjatywa; na górze strony Kalendarz i w Aktualnościach</small></a>'
            . '<a class="tile t3" href="' . $b . '/dodaj/wydarzenie"><span class="ic">▦</span><b>Dodaj wydarzenie</b><small>Do kalendarza; jednorazowe albo powtarzane</small></a>'
            . '<a class="tile t1" href="' . $b . '/kalendarz"><span class="ic">📅</span><b>Kalendarz miesiąca</b><small>Wszystkie terminy na siatce; odwołaj pojedynczy termin jednym kliknięciem</small></a>'
            . '<a class="tile t5" href="' . $b . '/kalendarz/kolory"><span class="ic">🎨</span><b>Kolory kalendarza</b><small>Tło niedziel, świąt oraz okresów (Adwent, Post, własne – z datami); wyróżnienie wydarzenia w jego edycji</small></a>'
            . '</div></section>'
            . '<section class="dash-group" aria-labelledby="dg-kaz"><h2 id="dg-kaz">Kazania</h2><div class="tiles tiles-1">'
            . '<a class="tile t1" href="' . $b . '/kazania"><span class="ic">▶</span><b>Kazania i serie nauczań</b><small>Nowa seria z playlistą YouTube albo nauczanie do istniejącej serii</small></a>'
            . '</div></section>'
            . '<section class="dash-group" aria-labelledby="dg-str"><h2 id="dg-str">Strony</h2><div class="tiles tiles-2">'
            . '<a class="tile t1" href="' . $b . '/co-robimy"><span class="ic">⊞</span><b>Co robimy – działy</b><small>Kafelki służb i podmenu grup; dodawanie od razu tworzy nową podstronę</small></a>'
            . '<a class="tile t4" href="' . $b . '/strony"><span class="ic">☰</span><b>Edytuj strony</b><small>Sekcje Poznaj nas, Dzieci i młodzież, Dorośli i seniorzy, Modlitwa i osobne podstrony</small></a>'
            . '<a class="tile t5" href="' . $b . '/strona-glowna"><span class="ic">⌂</span><b>Strona główna</b><small>Hasło i zdjęcie na górze, sekcje, pokaz slajdów, paleta kolorów</small></a>'
            . '<a class="tile t3" href="' . $b . '/strona-tytulowa"><span class="ic">⌂</span><b>Strona tytułowa</b><small>Wybór lokalizacji na stronie /, połówki Mokotów i Ursynów</small></a>'
            . '<a class="tile t2" href="' . $b . '/post"><span class="ic">✝</span><b>Post 2027 – DROGOWSKAZ</b><small>Przewodnik 11 dni postu: wstęp, wskazówki, wydarzenia, cytaty SNP i blokada dat</small></a>'
            . '</div></section>'
            . '<section class="dash-group dash-admin" aria-labelledby="dg-narz"><h2 id="dg-narz">Narzędzia i historia</h2><div class="tiles tiles-2">'
            . '<a class="tile t4" href="' . $b . '/galeria"><span class="ic">🖼</span><b>Galeria</b><small>Wszystkie zdjęcia ze strony, z tagami; wgraj kilka naraz</small></a>'
            . ($this->mozeHistorie() ? '<a class="tile t6" href="' . $b . '/historia"><span class="ic">◷</span><b>Historia zmian</b><small>Kto, co i kiedy zmieniał; możesz przywrócić poprzednią wersję</small></a>' : '')
            . '</div></section>'
            . '</div>';
        $me = $this->user->username;
        $mode = $this->sortMode();
        $this->sortPath = '';
        $lists = '<div class="lists-toolbar">' . $this->sortBox($mode, 'Domyślnie (wg daty wpisu)') . '</div><div class="lists">';
        foreach (self::TYPES as $type => $t) {
            $items = $this->sortRows($this->items($type), $mode);
            $past = array_values(array_filter($items, fn($i) => !empty($i['minione'])));
            $items = array_values(array_filter($items, fn($i) => empty($i['minione'])));
            $mine = array_values(array_filter($items, fn($i) => ($i['autor'] ?? '') === $me));
            $rest = array_values(array_filter($items, fn($i) => ($i['autor'] ?? '') !== $me));
            if ($type === 'aktualnosc') { $lists .= '<div id="sekcja-aktualnosci">' . $this->newsSection($t, $items, $me, $mode) . '</div>'; continue; }
            $lists .= '<section class="list" id="sekcja-' . $this->h($type) . '" data-bulk><h2>' . $this->h($t['mn']) . '</h2>';
            if ($type === 'wydarzenie') $lists .= '<p class="hint"><a href="' . $b . '/kalendarz">Zobacz w kalendarzu →</a> · <a href="' . $b . '/kalendarz/kolory">Kolory niedziel, świąt i okresów →</a></p>';
            if ($type === 'wydarzenie') $lists .= $this->eventTrashHtml();
            $lists .= $this->bulkTagToolbar($type, '');
            $lists .= '<h3>Twoje wpisy</h3>' . ($mine ? $this->itemList($type, $mine, true) : '<p class="hint">Nie masz jeszcze własnych wpisów w tej grupie.</p>');
            if ($rest) $lists .= '<details><summary>Pozostałe wpisy (' . count($rest) . ')</summary>' . $this->itemList($type, array_slice($rest, 0, 60), false) . (count($rest) > 60 ? '<p class="hint">Pokazano 60 najnowszych.</p>' : '') . '</details>';
            if ($past) $lists .= '<details class="past"><summary>Minione wydarzenia (' . count($past) . ')</summary><p class="hint">Te wydarzenia już się odbyły i nie pokazują się na stronie. Możesz je poprawić albo usunąć swoje.</p>' . $this->itemList($type, $past, $me) . '</details>';
            $lists .= $this->bulkTagBar($type, '') . '</section>';
        }
        $lists .= '</div>';
        $this->isHome = true;
        $this->render('Co chcesz dziś zrobić?', $tiles . $lists);
    }

    /** Przycisk szybkiej zmiany statusu Aktualne ↔ Archiwum (formularz POST z CSRF). */
    private function archiveBtn(array $i): string
    {
        $arch = !empty($i['archiwum']);
        $tip = $arch ? 'Przywróć do aktualnych: wpis znów pokaże się na stronie' : 'Przenieś do archiwum: wpis zniknie ze strony, ale zostanie w panelu';
        return '<form method="post" class="inl" action="' . $this->h($this->base()) . '/archiwum/aktualnosc/' . rawurlencode($i['slug']) . '">' . $this->tok()
            . '<input type="hidden" name="stan" value="' . ($arch ? 'aktualne' : 'archiwum') . '"><button class="btn small ghost" title="' . $this->h($tip) . '">' . ($arch ? 'Przywróć z archiwum' : 'Do archiwum') . '</button></form>';
    }

    /** Nazwa pliku obrazka aktualności, jeśli leży w katalogu wpisu; inaczej ''. */
    private function newsImageName(string $dir, $obraz): string
    {
        if (is_array($obraz)) { $obraz = reset($obraz); if (is_array($obraz)) $obraz = $obraz['name'] ?? ''; }
        $obraz = basename(trim((string)$obraz));
        if ($obraz === '' || !preg_match('/\.(jpe?g|png|webp|gif)$/i', $obraz) || !is_file($dir . '/' . $obraz)) return '';
        return $obraz;
    }

    /** Miniatura 16:9 na liście aktualności (albo neutralny placeholder, gdy wpis nie ma obrazka). */
    private function newsThumbHtml(string $obraz, string $url): string
    {
        if ($obraz === '') return '<span class="akt-mini brak" aria-hidden="true"></span>';
        return '<span class="akt-mini" aria-hidden="true"><img src="' . $this->h($url) . '" alt="" loading="lazy" decoding="async" width="96" height="54"></span>';
    }

    /**
     * GET /panel/aktualnosc/mini/<slug> i /panel/aktualnosc/mini-kosz/<katalog> – mała miniatura 192×108 (16:9)
     * zamiast pełnej grafiki. Tylko dla zalogowanych (trasa jest za sprawdzeniem logowania).
     */
    private function newsThumb(string $skad, string $id): void
    {
        $dir = null;
        if ($skad === 'wpis') {
            $f = $this->itemFile('aktualnosc', $id);
            if ($f) $dir = dirname($f);
        } elseif (preg_match('/^\d{8}-\d{6}-aktualnosc-[a-z0-9][a-z0-9-]{0,120}$/', $id)) {
            $d = $this->trashDir() . '/' . $id;
            if (is_dir($d)) $dir = $d;
        }
        $src = '';
        if ($dir) {
            $f = $dir . '/' . self::TYPES['aktualnosc']['template'] . '.md';
            if (is_file($f)) { [$h] = $this->readMd($f); $n = $this->newsImageName($dir, $h['obraz'] ?? ''); if ($n !== '') $src = $dir . '/' . $n; }
        }
        $out = $src !== '' ? $this->newsThumbFile($src) : '';
        if ($out === '' || !is_file($out)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Brak miniatury.'; exit; }
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($out));
        readfile($out);
        exit;
    }

    /** Zapisuje (raz) przyciętą do 16:9 miniaturę 192×108 w cache i zwraca jej ścieżkę. */
    private function newsThumbFile(string $src): string
    {
        if (!function_exists('imagecreatefromstring')) return '';
        $cache = (string)$this->grav['locator']->findResource('cache://', true) . '/panel-mini';
        $dst = $cache . '/' . sha1($src . '|' . filemtime($src) . '|' . filesize($src)) . '.jpg';
        if (is_file($dst)) return $dst;
        $info = @getimagesize($src);
        $im = $info ? @imagecreatefromstring((string)file_get_contents($src)) : false;
        if (!$im) return '';
        if (function_exists('imagepalettetotruecolor')) @imagepalettetotruecolor($im);
        [$w, $h] = [(int)$info[0], (int)$info[1]];
        if ($w < 1 || $h < 1) return '';
        $tw = 192; $th = 108;
        // kadr ze środka, proporcje 16:9 (object-fit: cover)
        if ($w / $h > $tw / $th) { $cw = (int)round($h * $tw / $th); $ch = $h; } else { $cw = $w; $ch = (int)round($w * $th / $tw); }
        $cx = (int)(($w - $cw) / 2); $cy = (int)(($h - $ch) / 2);
        $res = imagecreatetruecolor($tw, $th);
        imagefill($res, 0, 0, imagecolorallocate($res, 255, 255, 255));
        imagecopyresampled($res, $im, 0, 0, $cx, $cy, $tw, $th, $cw, $ch);
        if (!is_dir($cache)) @mkdir($cache, 0755, true);
        return @imagejpeg($res, $dst, 80) ? $dst : '';
    }

    private function trashDir(): string
    {
        $d = (string)$this->grav['locator']->findResource('user://data', true) . '/panel-kosz';
        return $d;
    }

    /** @return array<int,array> elementy kosza z aktualnościami (najnowsze usunięte pierwsze). */
    private function trashItems(): array
    {
        $out = [];
        foreach (glob($this->trashDir() . '/*-aktualnosc-*', GLOB_ONLYDIR) ?: [] as $d) {
            $f = $d . '/' . self::TYPES['aktualnosc']['template'] . '.md';
            if (!is_file($f)) continue;
            [$h] = $this->readMd($f);
            $name = basename($d);
            $ts = substr($name, 0, 15);
            $kiedy = \DateTime::createFromFormat('Ymd-His', $ts, new \DateTimeZone('Europe/Warsaw'));
            $out[] = ['dir' => $name, 'tytul' => (string)($h['title'] ?? $name), 'autor' => (string)($h['autor'] ?? ''), 'kiedy' => $kiedy ? $kiedy->getTimestamp() : (int)filemtime($d), 'slug' => preg_replace('/^\d{8}-\d{6}-aktualnosc-/', '', $name), 'obraz' => $this->newsImageName($d, $h['obraz'] ?? ''), 'rodzaj' => (($h['rodzaj'] ?? '') === 'dzialanie') ? 'dzialanie' : 'aktualnosc'];
        }
        usort($out, fn($a, $b) => $b['kiedy'] <=> $a['kiedy']);
        return $out;
    }

    private function newsSection(array $t, array $items, string $me, string $mode): string
    {
        $tab = (string)($_GET['akt'] ?? 'aktualne');
        if (!in_array($tab, ['aktualne', 'dzialania', 'archiwum', 'kosz'], true)) $tab = 'aktualne';
        $b = $this->h($this->base());
        $jestDz = fn($i) => ($i['rodzaj'] ?? '') === 'dzialanie';
        $live = array_values(array_filter($items, fn($i) => empty($i['archiwum']) && !$jestDz($i)));
        $dzial = array_values(array_filter($items, fn($i) => empty($i['archiwum']) && $jestDz($i)));
        $arch = array_values(array_filter($items, fn($i) => !empty($i['archiwum'])));
        $kosz = $this->trashItems();
        $tabs = [['aktualne', 'Aktualne', count($live)], ['dzialania', 'Stałe inicjatywy', count($dzial)], ['archiwum', 'Archiwum', count($arch)], ['kosz', 'Kosz', count($kosz)]];
        $o = '<section class="list news-sec" id="aktualnosci-lista"' . ($tab !== 'kosz' ? ' data-bulk' : '') . '><h2>' . $this->h($t['mn']) . '</h2><div class="stabs" role="tablist" aria-label="Filtr aktualności">';
        foreach ($tabs as [$k, $n, $c]) {
            $o .= '<a role="tab" class="stab' . ($tab === $k ? ' on' : '') . '" aria-selected="' . ($tab === $k ? 'true' : 'false') . '" href="' . $b . '/?akt=' . $k . '#aktualnosci-lista" title="' . $this->h($k === 'aktualne' ? 'Pokazywane na stronie' : ($k === 'archiwum' ? 'Ukryte na stronie, zostają w panelu' : 'Usunięte; można przywrócić')) . '">' . $n . ' (' . $c . ')</a>';
        }
        $o .= '</div>';
        $powrotAkt = '/?akt=' . $tab . '#aktualnosci-lista';
        if ($tab === 'aktualne') {
            $mine = array_values(array_filter($live, fn($i) => ($i['autor'] ?? '') === $me));
            $rest = array_values(array_filter($live, fn($i) => ($i['autor'] ?? '') !== $me));
            $o .= $this->bulkTagToolbar('aktualnosc', $powrotAkt);
            $o .= '<h3>Twoje wpisy</h3>' . ($mine ? $this->itemList('aktualnosc', $mine, true) : '<p class="hint">Nie masz jeszcze własnych aktualnych wpisów.</p>');
            if ($rest) $o .= '<details><summary>Pozostałe wpisy (' . count($rest) . ')</summary>' . $this->itemList('aktualnosc', array_slice($rest, 0, 60), false) . (count($rest) > 60 ? '<p class="hint">Pokazano 60 najnowszych.</p>' : '') . '</details>';
            $o .= $this->bulkTagBar('aktualnosc', $powrotAkt, 'aktualne');
        } elseif ($tab === 'dzialania') {
            $o .= '<p class="hint">Stałe inicjatywy i sprawy (np. chrzest, 1,5% podatku). Na stronie są w sekcji „Stałe inicjatywy” na stronie Kalendarz (pod aktualnościami, nad kalendarzem) i na podstronie Aktualności. <a class="btn small" href="' . $b . '/dodaj/aktualnosc?rodzaj=dzialanie">＋ Dodaj działanie</a></p>';
            $o .= $this->bulkTagToolbar('aktualnosc', $powrotAkt);
            $o .= ($dzial ? $this->itemList('aktualnosc', $dzial, $me) : '<p class="hint">Nie ma jeszcze żadnych stałych inicjatyw. Użyj „Dodaj stałą inicjatywę” albo zaznacz aktualności i wybierz „Przenieś zaznaczone do Stałych inicjatyw”.</p>');
            if ($dzial) $o .= $this->bulkTagBar('aktualnosc', $powrotAkt, 'dzialania');
        } elseif ($tab === 'archiwum') {
            $o .= '<p class="hint">Wpisy w archiwum nie pokazują się nigdzie na stronie (ani na głównej, ani w Aktualnościach). Możesz je przywrócić.</p>';
            $o .= $this->bulkTagToolbar('aktualnosc', $powrotAkt);
            $o .= ($arch ? $this->itemList('aktualnosc', array_slice($arch, 0, 100), $me) : '<p class="hint">Archiwum jest puste.</p>');
            if ($arch) $o .= $this->bulkTagBar('aktualnosc', $powrotAkt, 'archiwum');
        } else {
            $o .= '<p class="hint">Usunięte aktualności. „Przywróć” odkłada wpis z powrotem (do archiwum, żeby nie pojawił się od razu na stronie).</p>';
            if (!$kosz) $o .= '<p class="hint">Kosz jest pusty.</p>';
            else {
                $o .= '<ul class="items">';
                foreach ($kosz as $k) {
                    $can = $k['autor'] === $me || $this->user->authorize('admin.super');
                    $o .= '<li class="kosz-li">' . $this->newsThumbHtml($k['obraz'] ?? '', $b . '/aktualnosc/mini-kosz/' . rawurlencode($k['dir'])) . '<span class="it"><b class="ttl">' . $this->h($k['tytul']) . '</b><span class="st-chip kosz">Kosz</span>' . ((($k['rodzaj'] ?? '') === 'dzialanie') ? '<span class="st-chip rodz">Działanie</span>' : '') . '<small>usunięto ' . $this->h($this->plDate(date('Y-m-d H:i', $k['kiedy']))) . ($k['autor'] ? ' · autor: ' . $this->h($k['autor']) : '') . '</small></span><span class="acts">'
                        . ($can ? '<form method="post" class="inl" action="' . $b . '/kosz/przywroc/' . rawurlencode($k['dir']) . '">' . $this->tok() . '<button class="btn small">Przywróć</button></form>' : '<small class="hint">Przywrócić może autor lub opiekun</small>') . '</span></li>';
                }
                $o .= '</ul>';
            }
        }
        $o .= '<dialog class="del-dlg" id="del-dlg" aria-labelledby="del-dlg-h"><form method="post" action="">' . $this->tok() . '<h3 id="del-dlg-h">Usunąć tę aktualność?</h3><p>Czy na pewno usunąć <b data-del-name></b>? Wpis zniknie ze strony. Trafi do kosza i będzie można go przywrócić.</p><div class="actions"><button class="btn danger">Tak, usuń</button> <button type="button" class="btn ghost" data-del-cancel>Anuluj</button></div></form></dialog>';
        return $o . '</section>';
    }

    private function toggleArchive(string $slug, string $method): void
    {
        $file = $this->itemFile('aktualnosc', $slug);
        if (!$file) $this->redirect('', '');
        if ($method !== 'POST' || !$this->checkCsrf()) $this->redirect('', 'Spróbuj jeszcze raz.');
        [$h, $c] = $this->readMd($file);
        $arch = (string)($_POST['stan'] ?? '') === 'archiwum';
        if ($arch) $h['archiwum'] = true; else unset($h['archiwum']);
        $this->writeMd($file, $h, $c);
        $tab = $arch ? 'aktualne' : 'archiwum';
        $this->sset('panel_flash', $arch ? 'Przeniesiono „' . ($h['title'] ?? $slug) . '” do archiwum. Nie pokazuje się już na stronie.' : 'Przywrócono „' . ($h['title'] ?? $slug) . '”. Znów jest na stronie.');
        header('Location: ' . $this->base() . '/?akt=' . $tab . '#aktualnosci-lista'); exit;
    }

    private function restoreTrash(string $dir, string $method): void
    {
        if ($method !== 'POST' || !$this->checkCsrf()) $this->redirect('', 'Spróbuj jeszcze raz.');
        if (preg_match('/^\d{8}-\d{6}-wydarzenie-[a-z0-9][a-z0-9-]{0,120}$/', $dir)) { $this->restoreEventTrash($dir, $method); return; }
        if (!preg_match('/^\d{8}-\d{6}-aktualnosc-[a-z0-9][a-z0-9-]{0,120}$/', $dir)) $this->redirect('', '');
        $src = $this->trashDir() . '/' . $dir;
        $f = $src . '/' . self::TYPES['aktualnosc']['template'] . '.md';
        if (!is_dir($src) || !is_file($f)) $this->redirect('', 'Tego wpisu nie ma już w koszu.');
        [$h, $c] = $this->readMd($f);
        if (($h['autor'] ?? '') !== $this->user->username && !$this->user->authorize('admin.super')) $this->redirect('', 'Przywrócić wpis może jego autor lub opiekun strony.');
        $slug = preg_replace('/^\d{8}-\d{6}-aktualnosc-/', '', $dir);
        $base = $this->typeDir('aktualnosc');
        $dst = $base . '/' . $slug; $n = 2;
        while (file_exists($dst)) { $dst = $base . '/' . $slug . '-' . $n++; }
        if (!@rename($src, $dst)) $this->redirect('', 'Nie udało się przywrócić wpisu.');
        $h['archiwum'] = true;
        $this->historiaAkcja = 'przywrocenie';
        $this->writeMd($dst . '/' . self::TYPES['aktualnosc']['template'] . '.md', $h, $c);
        @touch($base);
        $this->sset('panel_flash', 'Przywrócono „' . ($h['title'] ?? $slug) . '” z kosza. Jest w archiwum; przenieś go do aktualnych, gdy ma być widoczny.');
        header('Location: ' . $this->base() . '/?akt=archiwum#aktualnosci-lista'); exit;
    }

    /** t505u: wyróżnione aktualności z tłem (dane z motywu, w kolejności jak na stronie; obie lokalizacje). */
    private function wyroznioneTla(): array
    {
        if (!class_exists('\\Grav\\Theme\\Schpulawska\\Tresci')) return [];
        $T = '\\Grav\\Theme\\Schpulawska\\Tresci';
        $o = [];
        foreach (['mokotow', 'ursynow'] as $k) {
            try { $lista = $T::aktualnosci($k); } catch (\Throwable $e) { $lista = []; }
            foreach ($lista as $a) {
                if (empty($a['wyroznij']) || empty($a['na_glownej']) || ($a['rodzaj'] ?? '') === 'dzialanie' || isset($o[$a['id']])) continue;
                $w = (array)($a['wyr'] ?? []);
                $o[$a['id']] = ['id' => $a['id'], 'tytul' => $a['tytul'], 'wlasne' => !empty($w['wlasne']), 'sig' => (string)($w['sig'] ?? ''), 'tryb' => (string)($w['tryb'] ?? 'kolor'), 'kolor' => (string)($w['kolor'] ?? ''), 'kol' => $a['wyr_kolejnosc'] ?? null];
            }
        }
        return array_values($o);
    }
    private function wyrKonfliktHtml(?string $slug): string
    {
        $inne = $this->wyroznioneTla();
        $ja = null; foreach ($inne as $n => $x) if ($x['id'] === $slug) $ja = $n;
        return '<div class="note warn wyr-ostrz wyr-konflikt" data-wyr-konflikt hidden role="status"></div>'
            . '<input type="hidden" name="tlo_kopiuj_z" value="" data-wyr-kopiuj>'
            . '<script type="application/json" data-wyr-inne>' . json_encode(['ja' => $ja, 'slug' => (string)$slug, 'lista' => $inne], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) . '</script>';
    }

    /** t502u: wyróżnione aktualności (nie w archiwum) w kolejności jak na stronie. */
    private function wyroznioneKolejnosc(): array
    {
        // t502u: ta sama kolejność co na stronie (motyw), uzupełniona danymi z listy panelu
        $byS = []; foreach ($this->items('aktualnosc') as $i) $byS[$i['slug']] = $i;
        $w = [];
        foreach ($this->wyroznioneTla() as $x) if (isset($byS[$x['id']]) && empty($byS[$x['id']]['archiwum'])) $w[] = $byS[$x['id']] + ['wyr_kolejnosc' => $x['kol']];
        return $w;
    }
    private function wyroznioneKarta(): string
    {
        if (!class_exists('\\Grav\\Theme\\Schpulawska\\Tresci')) return '';
        $w = $this->wyroznioneKolejnosc();
        if (count($w) < 2) return '';
        $b = $this->h($this->base());
        $tla = []; foreach ($this->wyroznioneTla() as $x) $tla[$x['id']] = $x;
        $sigi = array_unique(array_filter(array_map(fn($x) => $x['wlasne'] ? $x['sig'] : '', $tla)));
        $wygr = null; foreach ($w as $i) if (!empty($tla[$i['slug']]['wlasne'])) { $wygr = $i; break; }
        $o = '<div class="card wyr-kolejnosc" id="wyroznione-kolejnosc"><h3>★ Kolejność wyróżnionych na stronie</h3><p class="hint">Tak ułożą się wyróżnione aktualności na stronie głównej i w Aktualnościach (od góry). Strzałki przesuwają wpis wyżej lub niżej. Wszystkie są w jednym pasie z jednym tłem' . ($wygr ? ': tłem wpisu „' . $this->h($wygr['tytul']) . '”' : ' (domyślnym tłem sekcji)') . '.</p>'
            . (count($sigi) > 1 ? '<p class="note warn wyr-ostrz">⚠ Wyróżnione wpisy mają różne tła, a na stronie widać tylko jedno (wpisu „' . $this->h($wygr['tytul'] ?? '') . '”). Ujednolić je możesz w edycji wpisu, przyciskiem „Użyj tego samego tła co …”.</p>' : '')
            . '<ol class="items">';
        foreach ($w as $n => $i) {
            $btn = function (string $kier, string $zn, bool $off, string $lab) use ($b, $i) {
                return '<form method="post" class="inl" action="' . $b . '/wyroznione/kolejnosc">' . $this->tok() . '<input type="hidden" name="slug" value="' . $this->h($i['slug']) . '"><input type="hidden" name="kier" value="' . $kier . '"><button class="btn small ghost" type="submit" aria-label="' . $lab . ': ' . $this->h($i['tytul']) . '"' . ($off ? ' disabled' : '') . '>' . $zn . '</button></form>';
            };
            $inneTlo = count($sigi) > 1 && !empty($tla[$i['slug']]['wlasne']) && $wygr && $wygr['slug'] !== $i['slug'] && ($tla[$i['slug']]['sig'] ?? '') !== ($tla[$wygr['slug']]['sig'] ?? '');
            $o .= '<li><span class="it"><b>' . ($n + 1) . '.</b> ' . ($inneTlo ? '<span title="Inne tło niż wpis wyżej – na stronie go nie widać" aria-label="Uwaga: inne tło">⚠</span> ' : '') . $this->h($i['tytul']) . ' <small>' . $this->h(self::GDZIE[$i['gdzie']] ?? $i['gdzie']) . '</small></span><span class="acts">'
                . $btn('gora', '↑', $n === 0, 'Wyżej') . $btn('dol', '↓', $n === count($w) - 1, 'Niżej') . '</span></li>';
        }
        return $o . '</ol></div>';
    }
    private function kolejnoscWyroznionych(string $method): void
    {
        if ($method !== 'POST' || !$this->checkCsrf()) { $this->redirect('', 'Sesja wygasła. Spróbuj jeszcze raz.'); return; }
        $w = $this->wyroznioneKolejnosc();
        $slug = (string)($_POST['slug'] ?? ''); $kier = (string)($_POST['kier'] ?? '');
        $idx = null; foreach ($w as $n => $i) if ($i['slug'] === $slug) $idx = $n;
        if ($idx === null) { $this->redirect('', 'Nie znaleziono wyróżnionego wpisu.'); return; }
        $j = $kier === 'gora' ? $idx - 1 : $idx + 1;
        if ($j >= 0 && $j < count($w)) { [$w[$idx], $w[$j]] = [$w[$j], $w[$idx]]; }
        $this->historiaAkcja = 'edycja';
        foreach ($w as $n => $i) {
            $f = $this->typeDir('aktualnosc') . '/' . $i['slug'] . '/' . self::TYPES['aktualnosc']['template'] . '.md';
            [$h, $c] = $this->readMd($f);
            if ((int)($h['wyroznij_kolejnosc'] ?? 0) === $n + 1) continue;
            $h['wyroznij_kolejnosc'] = $n + 1;
            $this->historiaAkcja = 'edycja';
            $this->writeMd($f, $h, $c);
        }
        header('Location: ' . $this->base() . '/?akt=aktualne#sekcja-aktualnosci');
        $this->sset('panel_flash', 'Zmieniono kolejność wyróżnionych aktualności.');
        exit;
    }

    /** $own: true/false dla całej listy albo nazwa użytkownika (usuwanie tylko własnych wpisów). */
    private function itemList(string $type, array $items, $own): string
    {
        $b = $this->h($this->base());
        $o = $type === 'aktualnosc' ? $this->wyroznioneKarta() : '';
        $o .= '<ul class="items">';
        foreach ($items as $i) {
            $href = $b . '/edytuj/' . $type . '/' . rawurlencode($i['slug']);
            $o .= '<li' . (!empty($i['archiwum']) ? ' class="is-arch"' : '') . '><label class="bulk-ck"><input type="checkbox" name="wpisy[]" value="' . $this->h($i['slug']) . '" form="bulk-' . $this->h($type) . '" data-bulk-item><span class="sr-only">Zaznacz: ' . $this->h($i['tytul']) . '</span></label>' . ($type === 'aktualnosc' ? $this->newsThumbHtml($i['obraz'] ?? '', $b . '/aktualnosc/mini/' . rawurlencode($i['slug'])) : '') . '<span class="it"><a class="ttl" href="' . $href . '">' . $this->h($i['tytul']) . '</a>' . ($type === 'aktualnosc' ? '<span class="st-chip ' . (!empty($i['archiwum']) ? 'arch' : 'akt') . '">' . (!empty($i['archiwum']) ? 'Archiwum' : 'Aktualne') . '</span>' . ((($i['rodzaj'] ?? '') === 'dzialanie') ? '<span class="st-chip rodz">Działanie</span>' : '') : '') . $this->tagChips((array)($i['tagi'] ?? [])) . '<small>' . $this->h($i['opis']) . ' · ' . $this->h(self::GDZIE[$i['gdzie']] ?? $i['gdzie']) . ($i['wyroznij'] ? ' · ★ wyróżnione' : '') . ' · edytowano ' . $this->h($this->plDate(date('Y-m-d H:i', $i['mtime']))) . '</small></span>'
                . '<span class="acts"><a class="btn small" href="' . $href . '">Edytuj</a>'
                . ($type === 'aktualnosc' ? $this->archiveBtn($i) : '')
                . (($type === 'wydarzenie' ? $this->mozeUsunacWpis('wydarzenie', $i) : (is_string($own) ? ($i['autor'] ?? '') === $own : $own)) ? ($type === 'aktualnosc'
                    ? '<button type="button" class="btn small ghost" data-del-open data-del-url="' . $b . '/usun/' . $type . '/' . rawurlencode($i['slug']) . '" data-del-title="' . $this->h($i['tytul']) . '">Usuń</button>'
                    : '<a class="btn small ghost" href="' . $b . '/usun/' . $type . '/' . rawurlencode($i['slug']) . '">Usuń</a>') : '') . '</span></li>';
        }
        return $o . '</ul>';
    }

    /* ---------------------------- dane ---------------------------- */

    private function pagesRoot(): string { return $this->grav['locator']->findResource('page://', true); }
    private function typeDir(string $type): string
    {
        $root = $this->pagesRoot();
        foreach (glob($root . '/*', GLOB_ONLYDIR) as $d) {
            if (preg_replace('/^\d+\./', '', basename($d)) === trim((string)$this->config->get('plugins.panel.wspolne', '/wspolne'), '/')) {
                return $d . '/' . self::TYPES[$type]['folder'];
            }
        }
        return $root . '/90.wspolne/' . self::TYPES[$type]['folder'];
    }
    private function itemFile(string $type, string $slug): ?string
    {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $slug)) return null;
        $f = $this->typeDir($type) . '/' . $slug . '/' . self::TYPES[$type]['template'] . '.md';
        return is_file($f) ? $f : null;
    }
    private function readMd(string $file): array
    {
        $raw = (string)file_get_contents($file);
        if (preg_match('/^---\R(.*?)\R---\R?(.*)$/s', $raw, $m)) return [(array)Yaml::parse($m[1]), $m[2]];
        return [[], $raw];
    }
    private function writeMd(string $file, array $header, string $content): void
    {
        $nowy = !is_file($file);
        $przed = $nowy ? null : $this->readMd($file);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) throw new \RuntimeException('mkdir ' . $dir);
        $data = "---\n" . Yaml::dump($header, 10, 2) . "---\n" . rtrim(str_replace("\r\n", "\n", $content)) . "\n";
        $tmp = $file . '.tmp' . getmypid();
        if (file_put_contents($tmp, $data, LOCK_EX) === false || !@rename($tmp, $file)) { @unlink($tmp); throw new \RuntimeException('zapis ' . $file); }
        @touch($dir); @touch(dirname($dir));
        Redakcja::chron($this->grav, $file);
        if (!$this->ciszaCache) { $this->clearAllCache('standard'); }
        $akcja = $this->historiaAkcja ?: ($nowy ? 'utworzenie' : 'edycja');
        $this->historiaAkcja = null;
        try { Historia::zapisz($this->grav, $this->user, $akcja, $file, $przed, [$header, $content]); } catch (\Throwable $e) {}
    }
    private function items(string $type): array
    {
        $out = [];
        $dir = $this->typeDir($type);
        foreach (glob($dir . '/*/' . self::TYPES[$type]['template'] . '.md') ?: [] as $f) {
            [$h] = $this->readMd($f);
            $slug = basename(dirname($f));
            $d = $type === 'wydarzenie' ? (string)($h['poczatek'] ?? '') : ($type === 'seria' ? (string)($h['rok'] ?? '') : (string)($h['date'] ?? ''));
            if (is_int($h['date'] ?? null)) $d = date('Y-m-d', $h['date']);
            $opis = $type === 'wydarzenie' ? $this->plDate($d) . (($h['powtarzaj'] ?? 'nie') !== 'nie' ? ' · powtarza się' : '') : ($type === 'seria' ? 'rok ' . $d . ' · ' . count((array)($h['kazania'] ?? [])) . ' nauczań wpisanych' : $this->plDate($d));
            $minione = $type === 'wydarzenie' && $this->isPast($h);
            $out[] = ['minione' => $minione, 'slug' => $slug, 'tytul' => (string)($h['title'] ?? $slug), 'gdzie' => (string)($h['gdzie'] ?? 'razem'), 'wyroznij' => !empty($h['wyroznij']), 'archiwum' => !empty($h['archiwum']),
                'autor' => (string)($h['autor'] ?? ''), 'mtime' => (int)filemtime($f), 'sort' => $d . (string)filemtime($f), 'opis' => $opis, 'tagi' => \Grav\Plugin\Panel\Galeria::parsujTagi($h['tagi'] ?? []),
                'obraz' => $type === 'aktualnosc' ? $this->newsImageName(dirname($f), $h['obraz'] ?? '') : '',
                'rodzaj' => $type === 'aktualnosc' && (($h['rodzaj'] ?? '') === 'dzialanie') ? 'dzialanie' : 'aktualnosc'];
        }
        usort($out, fn($a, $b) => strcmp($b['sort'], $a['sort']));
        return $out;
    }
    /** Czy wydarzenie już się skończyło (ostatni termin; powtarzane bez daty końca nigdy nie „mijają”). */
    private function isPast(array $h): bool
    {
        $start = strtotime((string)($h['poczatek'] ?? ''));
        if (!$start) return false;
        $rep = (string)($h['powtarzaj'] ?? 'nie');
        if ($rep !== 'nie') {
            if (empty($h['powtarzaj_do'])) return false;
            return strtotime(date('Y-m-d', strtotime((string)$h['powtarzaj_do'])) . ' 23:59:59') < time();
        }
        $endT = (string)($h['koniec'] ?? '');
        $end = $endT !== '' ? strtotime(date('Y-m-d', $start) . ' ' . $endT) : $start + 7200;
        if ($end <= $start) $end += 86400;
        return $end < time();
    }

    private function plDate(string $d): string
    {
        $t = strtotime($d); if (!$t) return '';
        $m = ['stycznia','lutego','marca','kwietnia','maja','czerwca','lipca','sierpnia','września','października','listopada','grudnia'];
        return (int)date('j', $t) . ' ' . $m[(int)date('n', $t) - 1] . ' ' . date('Y', $t) . (date('H:i', $t) !== '00:00' ? ', ' . date('H:i', $t) : '');
    }
    private function slugify(string $s): string
    {
        $s = strtr(mb_strtolower($s), ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z']);
        $s = preg_replace('/[^a-z0-9]+/', '-', iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s);
        $s = trim(substr((string)$s, 0, 70), '-');
        return $s !== '' ? $s : 'wpis';
    }
    private function uniqueSlug(string $type, string $base): string
    {
        $dir = $this->typeDir($type); $s = $base; $i = 2;
        while (file_exists($dir . '/' . $s)) $s = $base . '-' . $i++;
        return $s;
    }

    /** Wgrywa zdjęcie z pola $field do katalogu $dir. Zwraca nazwę pliku, '' gdy brak pliku; rzuca \DomainException z komunikatem dla redaktora. */
    private function upload(string $field, string $dir): string
    {
        return $this->uploadOne($_FILES[$field] ?? null, $dir);
    }

    /** Zapisuje jeden wgrany plik ($f = wpis z $_FILES). Zwraca nazwę pliku albo '' gdy nic nie wybrano. */
    private function uploadOne(?array $f, string $dir): string
    {
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) return '';
        $max = (int)$this->config->get('plugins.panel.max_mb', 12);
        if (is_array($f['error'] ?? null)) throw new \DomainException('Błąd formularza zdjęć (pole wielokrotne). Odśwież panel i spróbuj jeszcze raz.');
        $err = (int)($f['error'] ?? 0);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || $f['size'] > $max * 1048576) {
            $lim = number_format($this->limitUploadu() / 1048576, 1, ',', '');
            try { $this->grav['log']->warning('panel upload za duży: ' . json_encode(['plik' => $f['name'] ?? '', 'rozmiar' => $f['size'] ?? 0, 'blad' => $err, 'upload_max_filesize' => ini_get('upload_max_filesize'), 'post_max_size' => ini_get('post_max_size')])); } catch (\Throwable $e) {}
            $ile = $f['size'] > 0 ? ' (ma ' . number_format($f['size'] / 1048576, 1, ',', '') . ' MB)' : '';
            throw new \DomainException('Zdjęcie „' . (string)($f['name'] ?? '') . '”' . $ile . ' jest za duże – największy plik to ok. ' . $lim . ' MB. Wybierz mniejsze zdjęcie.');
        }
        if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) throw new \DomainException('Nie udało się wgrać zdjęcia. Spróbuj jeszcze raz.');
        $info = @getimagesize($f['tmp_name']);
        $head = (string)@file_get_contents($f['tmp_name'], false, null, 0, 32);
        if (!$info && (preg_match('/\.(heic|heif)$/i', (string)$f['name']) || preg_match('/ftyp(heic|heix|hevc|mif1|msf1)/', $head))) {
            throw new \DomainException('To zdjęcie jest w formacie HEIC (iPhone). Wybierz je jeszcze raz w Safari/Chrome – panel zamieni je na JPG – albo w iPhonie: Ustawienia → Aparat → Formaty → „Najbardziej zgodne”.');
        }
        $ext = [IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp', IMAGETYPE_GIF => 'gif'][$info[2] ?? 0] ?? null;
        if (!$ext) throw new \DomainException('To nie jest zdjęcie, które strona umie pokazać. Wybierz plik JPG, PNG albo WEBP.');
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $name = $this->slugify(pathinfo((string)$f['name'], PATHINFO_FILENAME)) . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.' . $ext;
        $dst = $dir . '/' . $name;
        $px = (int)$this->config->get('plugins.panel.max_px', 2000);
        $done = false;
        $orient = ($ext === 'jpg' && function_exists('exif_read_data')) ? (int)(@exif_read_data($f['tmp_name'])['Orientation'] ?? 1) : 1;
        if (function_exists('imagecreatefromstring') && ($info[0] > $px || $info[1] > $px || $orient > 1) && $ext !== 'gif') {
            $need = (int)($info[0] * $info[1] * 5 * 1.8) + 33554432;
            $lim = (string)ini_get('memory_limit'); $limB = (int)$lim * (stripos($lim, 'g') !== false ? 1073741824 : (stripos($lim, 'm') !== false ? 1048576 : 1));
            if ($lim !== '-1' && $limB < $need) @ini_set('memory_limit', (string)min(768, (int)ceil($need / 1048576)) . 'M');
            $im = @imagecreatefromstring((string)file_get_contents($f['tmp_name']));
            if ($im && $orient > 1) { $r = [3 => 180, 6 => -90, 8 => 90][$orient] ?? 0; if ($r) { $t = imagerotate($im, $r, 0); if ($t) { $im = $t; if ($r !== 180) $info = [$info[1], $info[0], $info[2]]; } } }
            if ($im && $info[0] <= $px && $info[1] <= $px) { $done = imagejpeg($im, $dst, 88); $im = null; }
            if ($im) {
                $sc = $px / max($info[0], $info[1]);
                $nw = (int)round($info[0] * $sc); $nh = (int)round($info[1] * $sc);
                $res = imagecreatetruecolor($nw, $nh);
                if ($ext !== 'jpg') { imagealphablending($res, false); imagesavealpha($res, true); }
                imagecopyresampled($res, $im, 0, 0, 0, 0, $nw, $nh, $info[0], $info[1]);
                $done = $ext === 'jpg' ? imagejpeg($res, $dst, 85) : ($ext === 'png' ? imagepng($res, $dst, 7) : imagewebp($res, $dst, 85));
            }
        }
        if (!$done && !move_uploaded_file($f['tmp_name'], $dst)) throw new \DomainException('Nie udało się zapisać zdjęcia na serwerze.');
        @chmod($dst, 0644);
        Redakcja::chron($this->grav, $dst);
        try { Historia::zapisz($this->grav, $this->user, 'wgranie', $dst, null, [['title' => $name], ''], ['tytul' => $name, 'wymusz' => true]); } catch (\Throwable $e) {}
        return $name;
    }

    /* ---------------------------- edytor WYSIWYG ---------------------------- */

    private function pagesUrl(): string { return rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/pages/'; }
    private function relDir(string $dir): string { return substr($dir, strlen($this->pagesRoot()) + 1); }

    /** HTML do edytora: Grav sam składa stronę (Markdown + HTML), więc edytor pokazuje dokładnie to, co widać na stronie. */
    private function editorHtml(?string $file, string $raw): string
    {
        $html = '';
        if ($file) {
            $page = $this->grav['pages']->get(dirname($file));
            if ($page) { try { $html = (string)$page->content(); } catch (\Throwable $e) { $html = ''; } }
        }
        if (trim($html) === '' && trim($raw) !== '') $html = Sanitizer::looksHtml($raw) ? $raw : Sanitizer::fromPlain($raw);
        return Sanitizer::clean($html);
    }

    /** Opis z nagłówka (stary zwykły tekst albo HTML z edytora) → HTML do edytora. */
    private function headerHtml(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        return Sanitizer::clean(Sanitizer::looksHtml($v) ? $v : Sanitizer::fromPlain($v));
    }

    /** Zapis treści z edytora: biała lista znaczników + zdjęcia strony jako same nazwy plików (Grav i motyw je rozwiązują). */
    private function saveHtml(string $html, ?string $dir): string
    {
        $html = Sanitizer::clean($html);
        if ($dir === null) return $html;
        $prefix = $this->pagesUrl() . $this->relDir($dir) . '/';
        return (string)preg_replace_callback('~(<img\b[^>]*?\bsrc=")([^"]+)(")~i', function ($m) use ($prefix) {
            $u = html_entity_decode($m[2], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $path = explode('?', $u, 2)[0];
            if (strpos(rawurldecode($path), rawurldecode($prefix)) === 0) {
                $name = substr(rawurldecode($path), strlen(rawurldecode($prefix)));
                if ($name !== '' && strpos($name, '/') === false) return $m[1] . $this->h($name) . $m[3];
            }
            return $m[0];
        }, $html);
    }

    /** Opis do nagłówka YAML: bez pustych linii między akapitami (jedna linia). */
    private function inlineHtml(string $html): string { return str_replace("\n\n", '', Sanitizer::clean($html)); }

    /** Pole WYSIWYG. $mode: full | mini. $uploadUrl: gdzie wgrywać zdjęcia z edytora ('' = bez zdjęć). */
    private function richField(string $id, string $label, string $html, string $hint = '', string $mode = 'full', string $uploadUrl = ''): string
    {
        $this->editor = true;
        $links = [];
        foreach ($this->editablePages() as $p) $links[] = ['title' => $p['tytul'], 'value' => $p['route']];
        $ta = '<textarea id="' . $id . '" name="' . $id . '" class="wysiwyg" rows="' . ($mode === 'full' ? 18 : 6) . '" data-mode="' . $mode . '"'
            . ($uploadUrl !== '' ? ' data-upload="' . $this->h($uploadUrl) . '"' : '')
            . ' data-links="' . $this->h((string)json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '">' . $this->h($html) . '</textarea>'
            . '<noscript><p class="hint">Edytor wymaga włączonego JavaScriptu – bez niego widać kod HTML.</p></noscript>'
            . ($mode === 'full' ? '<p class="hint">Gotowe bloki na pasku: <b>Karta kontaktu</b> (osoba z „Zadzwoń”/„Napisz”), <b>Karta adresowa</b> (miejsce, adres, biuro), <b>Ramka informacyjna</b> (szara ramka z nagłówkiem), <b>Konto do wpłat</b> (numer z przyciskiem „Kopiuj”, sprawdza poprawność numeru) i <b>Cytat biblijny</b> (treść i odnośnik). Kliknij w istniejący blok, a nad nim pojawią się przyciski <b>Edytuj</b>, <b>Dodaj obok</b>, <b>Przesuń obok poprzedniej</b> (gdy taka sama ramka jest wyżej), <b>Odłącz</b> i <b>Usuń</b>. Kliknij w wstawioną grafikę, żeby ustawić <b>opływanie tekstu</b> (po lewej / po prawej / na środku) i rozmiar, a przycisk <b>Przycisk</b> pozwala wybrać styl linku (domyślny ze strony, obrys, jasny lub link ze strzałką). Wygląd cytatów zmienisz w Stronie głównej → „9. Wygląd całej strony”. <b>Linki do innych stron</b> (formularze, mapy, YouTube, Facebook, Spotify itp.) otwierają się na stronie same w nowej karcie – nie trzeba tego ustawiać. Linki wewnątrz naszej strony, e-mail i telefon otwierają się jak dotąd.</p>' : '');
        return $this->field($id, $label, $ta, $hint);
    }

    /** Pole zwykłego tekstu z przyciskiem emoji (krótkie opisy czytane jako zwykły tekst: karty, dymki). */
    private function emojiField(string $id, string $label, string $value, string $hint = '', int $rows = 2, string $extra = ''): string
    {
        $ta = '<textarea id="' . $id . '" name="' . $id . '" rows="' . $rows . '"' . $extra . ' data-emoji>' . $this->h($value) . '</textarea>';
        return $this->field($id, $label, $ta, $hint);
    }

    /** POST /panel/obraz/<strona|aktualnosc>/<cel> – wgranie zdjęcia z edytora do katalogu edytowanej strony/wpisu. */
    private function editorImage(string $kind, string $target, string $method): void
    {
        header('Content-Type: application/json; charset=utf-8');
        $fail = function (string $m, int $code = 400) { http_response_code($code); echo json_encode(['error' => $m], JSON_UNESCAPED_UNICODE); };
        if ($method !== 'POST') { $fail('Metoda niedozwolona.', 405); return; }
        if (!$this->checkCsrf()) { $fail('Formularz był otwarty zbyt długo. Odśwież stronę i spróbuj jeszcze raz.', 403); return; }
        $dir = null;
        if ($kind === 'strona') { $rel = rawurldecode($target); if (isset($this->editablePages()[$rel])) $dir = $this->pagesRoot() . '/' . $rel; }
        elseif ($kind === 'aktualnosc') { $f = $this->itemFile('aktualnosc', rawurldecode($target)); if ($f) $dir = dirname($f); }
        if (!$dir) { $fail('Nie znaleziono tej strony.', 404); return; }
        try {
            // t365u: wybór ze wspólnej galerii – kopia do katalogu strony, tak samo jak w polach „Wybierz z galerii”
            $gid = (string)($_POST['galeria_id'] ?? '');
            $name = $gid !== '' ? $this->copyFromGallery($gid, $dir) : $this->upload('file', $dir);
            if ($name === '') { $fail($gid !== '' ? 'Nie znaleziono tego zdjęcia w galerii.' : 'Nie wybrano pliku.'); return; }
            if ($gid === '') $this->dodajPlikDoGalerii($dir . '/' . $name, $name);
            echo json_encode(['location' => $this->pagesUrl() . implode('/', array_map('rawurlencode', explode('/', $this->relDir($dir)))) . '/' . rawurlencode($name)], JSON_UNESCAPED_SLASHES);
        } catch (\DomainException $e) { $fail($e->getMessage()); }
    }

    /* ---------------------------- formularze wpisów ---------------------------- */

    private function editItem(string $type, ?string $slug, string $method): void
    {
        $T = self::TYPES[$type];
        $file = $slug ? $this->itemFile($type, $slug) : null;
        if ($slug && !$file) { $this->redirect('', ''); }
        [$h, $content] = $file ? $this->readMd($file) : [[], ''];
        if (!$file && $type === 'aktualnosc' && ($_GET['rodzaj'] ?? '') === 'dzialanie') $h['rodzaj'] = 'dzialanie';
        if (!$file && $type === 'wydarzenie' && $method !== 'POST' && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['data'] ?? ''))) $h['poczatek'] = (string)$_GET['data'] . ' ';
        $loaded = true; // $content to surowa treść pliku; po POST – już HTML z formularza
        $errors = [];
        if ($method === 'POST') {
            $loaded = false;
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Zapisz jeszcze raz – Twoje wpisy są zachowane.';
            $in = fn($k) => trim((string)($_POST[$k] ?? ''));
            $title = $in('tytul');
            if ($title === '') $errors[] = 'Wpisz tytuł.';
            $gdzie = isset(self::GDZIE[$in('gdzie')]) ? $in('gdzie') : 'razem';
            $nh = $h;
            $nh['title'] = $title;
            $nh['gdzie'] = $gdzie;
            $nh['tagi'] = \Grav\Plugin\Panel\Galeria::parsujTagi($_POST['tagi'] ?? '');
            if (!$nh['tagi']) unset($nh['tagi']);
            if ($type === 'aktualnosc') {
                $d = $in('data') ?: date('Y-m-d');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $errors[] = 'Data ma zły format. Wybierz ją z kalendarza.';
                $nh['date'] = $d . ' ' . (isset($h['date']) && is_string($h['date']) && strlen($h['date']) > 10 ? substr($h['date'], 11, 5) : date('H:i'));
                $nh['wyroznij'] = !empty($_POST['wyroznij']);
                $wk = trim((string)($_POST['wyroznij_kolejnosc'] ?? ''));
                if ($wk !== '' && ctype_digit($wk) && (int)$wk > 0) $nh['wyroznij_kolejnosc'] = min(99, (int)$wk); else unset($nh['wyroznij_kolejnosc']);
                $wyrBlad = $this->zapiszWyroznienieTlo($nh);
                if ($wyrBlad !== '') $errors[] = $wyrBlad;
                // rodzaj: „dzialanie” zapisujemy w nagłówku; aktualność = brak pola
                if (isset($_POST['rodzaj'])) { if ($_POST['rodzaj'] === 'dzialanie') $nh['rodzaj'] = 'dzialanie'; else unset($nh['rodzaj']); }
                if (!empty($_POST['archiwum'])) $nh['archiwum'] = true; else unset($nh['archiwum']);
                $nh['na_glownej'] = !empty($_POST['na_glownej']);
                $nh['pokaz_date'] = !empty($_POST['pokaz_date']);
                // t538u: przełącznik jest tylko w formularzu edycji (ukryte pole „obraz_na_gorze_form”); brak pola = włączone
                if (!empty($_POST['obraz_na_gorze_form'])) { if (!empty($_POST['obraz_na_gorze'])) unset($nh['obraz_na_gorze']); else $nh['obraz_na_gorze'] = false; }
                $do = $in('widoczna_do');
                if ($do !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $do)) $errors[] = 'Data „Widoczna do” ma zły format. Wybierz ją z kalendarza albo zostaw pustą.';
                if ($do !== '') $nh['widoczna_do'] = $do; else unset($nh['widoczna_do']);
                if (!empty($_POST['kal_przycisk_form'])) { if (!empty($_POST['kal_przycisk'])) unset($nh['kal_przycisk']); else $nh['kal_przycisk'] = false; }
                $termD = $in('termin_dzien'); $termT = $in('termin_godz'); $termK = $in('termin_koniec');
                if ($termD === '' && $termT === '' && $termK === '') {
                    unset($nh['termin'], $nh['termin_koniec']);
                } else {
                    $okD = preg_match('/^\d{4}-\d{2}-\d{2}$/', $termD);
                    $okT = preg_match('/^\d{1,2}:\d{2}$/', $termT);
                    if (!$okD || !$okT) $errors[] = 'Żeby dodać termin wydarzenia, podaj dzień i godzinę (albo zostaw oba puste).';
                    if ($termK !== '' && !preg_match('/^\d{1,2}:\d{2}$/', $termK)) $errors[] = 'Godzina zakończenia ma zły format, np. 17:00.';
                    if ($okD && $okT) {
                        $nh['termin'] = $termD . ' ' . $termT;
                        if ($termK !== '') $nh['termin_koniec'] = $termK; else unset($nh['termin_koniec']);
                    } else { unset($nh['termin'], $nh['termin_koniec']); }
                }
                $nh['wstep'] = $in('wstep');
                $nh['przycisk'] = ['tekst' => $in('przycisk_tekst'), 'link' => $in('przycisk_link')];
                if ($nh['przycisk']['link'] !== '' && !preg_match('~^(https?://|mailto:|tel:|/)~', $nh['przycisk']['link'])) $errors[] = 'Link przycisku musi zaczynać się od https:// (skopiuj go z paska adresu przeglądarki).';
                // t547u: kafelek prowadzi prosto do adresu z przycisku (bez osobnej strony wpisu)
                if (!empty($_POST['prosto'])) {
                    $nh['prosto'] = true;
                    if ($nh['przycisk']['link'] === '') $errors[] = 'Włączyłeś „Kafelek prowadzi prosto do adresu z przycisku”, ale pole „Dokąd prowadzi przycisk” jest puste. Wpisz tam adres (np. /post) albo wyłącz ten przełącznik.';
                } else unset($nh['prosto']);
                $content = $this->saveHtml((string)($_POST['tresc'] ?? ''), $file ? dirname($file) : null);
            } elseif ($type === 'wydarzenie') {
                $d = $in('data'); $t0 = $in('od'); $t1 = $in('do');
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $errors[] = 'Wybierz dzień wydarzenia z kalendarza.';
                if (!preg_match('/^\d{1,2}:\d{2}$/', $t0)) $errors[] = 'Wpisz godzinę rozpoczęcia, np. 18:30.';
                if ($t1 !== '' && !preg_match('/^\d{1,2}:\d{2}$/', $t1)) $errors[] = 'Godzina zakończenia ma zły format, np. 20:00.';
                $nh['poczatek'] = $d . ' ' . $t0;
                $nh['koniec'] = $t1;
                $miejsce = $in('miejsce');
                if ($miejsce === '__inne__') $miejsce = $in('miejsce_inne');
                $nh['miejsce'] = $miejsce;
                $locs = $_POST['lokalizacje'] ?? [];
                if (!is_array($locs)) $locs = $locs === '' ? [] : [$locs];
                $locs = array_values(array_intersect($locs, ['mokotow', 'ursynow']));
                if (count($locs) >= 2) $nh['gdzie'] = 'razem';
                elseif (count($locs) === 1) $nh['gdzie'] = $locs[0];
                else $errors[] = 'Zaznacz, gdzie pokazać wydarzenie: Mokotów, Ursynów albo obie lokalizacje.';
                $rep = $in('powtarzaj');
                $nh['powtarzaj'] = in_array($rep, ['nie', 'tydzien', '2tygodnie', 'miesiac'], true) ? $rep : 'nie';
                if (class_exists(Wybor::class)) {
                    $dni = Wybor::dni($_POST['dni'] ?? []);
                    if ($nh['powtarzaj'] !== 'nie') {
                        $startD = Wybor::dzienZDaty($d);
                        if (!$dni && $startD !== '') $dni = [$startD];
                        if ($startD !== '' && $dni && !in_array($startD, $dni, true)) array_unshift($dni, $startD);
                        if ($dni) $nh['dni'] = $dni; else unset($nh['dni']);
                    } else {
                        unset($nh['dni']);
                    }
                    $dk = Wybor::dlaKogo($_POST['dla_kogo'] ?? []);
                    if ($dk) $nh['dla_kogo'] = $dk; else unset($nh['dla_kogo']);
                }
                $until = $in('powtarzaj_do');
                if ($until !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) $errors[] = 'Data „do kiedy” ma zły format.';
                if ($until !== '' && $until < $d) $errors[] = 'Data „powtarzaj do” nie może być wcześniejsza niż pierwszy termin.';
                if ($until !== '') $nh['powtarzaj_do'] = $until; else unset($nh['powtarzaj_do']);
                if (!empty($_POST['wyjatki_form'])) $this->zapiszWyjatki($nh, $errors, (string)$d, $until);
                $nh['opis'] = $this->inlineHtml((string)($_POST['opis'] ?? ''));
                $nh['link'] = $in('link');
                // „Wyróżnij kolorem”: tylko poprawny #rrggbb; „Domyślny / brak” usuwa pole
                $kol = trim((string)($_POST['kolor'] ?? ''));
                if (!empty($_POST['kolor_brak']) || $kol === '') unset($nh['kolor']);
                elseif ($this->kolorKal()::norm($kol) === '') $errors[] = 'Kolor wyróżnienia ma zły format. Wybierz kolor z palety albo wpisz go jako #rrggbb.';
                else $nh['kolor'] = $this->kolorKal()::norm($kol);
            } else {
                $pl = $in('playlista');
                if ($pl !== '' && !preg_match('~^https://(www\.|m\.)?(youtube\.com|youtu\.be)/.*list=[A-Za-z0-9_-]+~', $pl)) $errors[] = 'Link do playlisty powinien wyglądać tak: https://www.youtube.com/playlist?list=… Skopiuj go z YouTube (Udostępnij → Kopiuj link).';
                $nh['playlista'] = $pl;
                $nh['aktualna'] = !empty($_POST['aktualna']);
                $nh['rok'] = (int)($in('rok') ?: date('Y'));
                $nh['opis'] = $this->inlineHtml((string)($_POST['opis'] ?? ''));
                $nh['opis_dymek'] = $in('opis_dymek') ?: Sanitizer::plain($nh['opis']);
                $nh['kaznodzieja_domyslny'] = $in('kaznodzieja');
                $nh['pobieraj_z_youtube'] = true;
                if (!isset($nh['kazania'])) $nh['kazania'] = [];
            }
            if (!$errors) {
                if (!$file) {
                    $slug = $this->uniqueSlug($type, $this->slugify($title));
                    $file = $this->typeDir($type) . '/' . $slug . '/' . $T['template'] . '.md';
                    $nh['autor'] = $this->user->username;
                }
                $imgKey = $type === 'seria' ? 'okladka' : 'obraz';
                try {
                    $img = $this->upload('zdjecie', dirname($file));
                    $zmianaObrazu = true;
                    if ($img !== '') $nh[$imgKey] = $img;
                    elseif ($gal = $this->copyFromGallery((string)($_POST['galeria_plik'] ?? ''), dirname($file))) $nh[$imgKey] = $gal;
                    elseif (!empty($_POST['usun_zdjecie'])) unset($nh[$imgKey]);
                    else $zmianaObrazu = false;
                    // nowa okładka = stary kolor dominujący i znacznik „okładka wygenerowana” są nieaktualne (kolor policzy się sam, gdy będzie potrzebny)
                    if ($zmianaObrazu && $type === 'seria') unset($nh['okladka_kolor'], $nh['okladka_auto']);
                } catch (\DomainException $e) { $errors[] = $e->getMessage(); }
                if (!$errors && $type === 'wydarzenie') {
                    $kt = $this->zapiszKolorTlo('wyd', dirname($file), $this->kolorKal()::normTlo($nh['kolor_tlo'] ?? null), $errors, 'Wyróżnij kolorem');
                    if ($kt) $nh['kolor_tlo'] = $kt; else unset($nh['kolor_tlo']);
                }
                if (!$errors && $type === 'aktualnosc') {
                    $this->zapiszNaglowekWpisu($nh, dirname($file), $errors); // t537u
                }
                if (!$errors && $type === 'aktualnosc') {
                    $tb = $this->zapiszTloGrafike(dirname($file), $nh);
                    if ($tb !== '') $errors[] = $tb;
                }
                if (!$errors) {
                    if ($type === 'seria' && !empty($nh['aktualna'])) $this->unsetCurrent($slug);
                    $nh['zmienione_przez'] = $this->user->username;
                    // t515u: „Dodaj też do Aktualności” – jednorazowa kopia wydarzenia jako zwykła aktualność (znacznik w polu „aktualnosc”)
                    $nowaAkt = '';
                    if ($type === 'wydarzenie') {
                        $powiazana = (string)($nh['aktualnosc'] ?? '');
                        if ($powiazana !== '' && !$this->itemFile('aktualnosc', $powiazana)) { unset($nh['aktualnosc']); $powiazana = ''; }
                        if ($powiazana === '' && !empty($_POST['dodaj_do_aktualnosci'])) {
                            $nowaAkt = $this->aktualnoscZWydarzenia($nh, dirname($file));
                            $nh['aktualnosc'] = $nowaAkt;
                        }
                    }
                    $this->writeMd($file, $nh, $type === 'aktualnosc' ? $content : (string)$content);
                    if ($nowaAkt !== '') {
                        $this->sset('panel_akt_nowa', $nowaAkt);
                        $this->poZapisie('edytuj/' . $type . '/' . $slug, '', 'Zapisano: „' . $title . '” i utworzono aktualność.', ['reload' => true, 'aktualnosc' => $this->base() . '/edytuj/aktualnosc/' . $nowaAkt]);
                    }
                    $this->poZapisie('edytuj/' . $type . '/' . $slug, '', 'Zapisano: „' . $title . '”. Zmiana jest już widoczna na stronie.');
                }
            }
            $h = $nh;
        }
        if ($errors && $this->chceAjax()) $this->bladJson($errors);
        if ($file) $h['_dir'] = dirname($file);
        if ($loaded && $type === 'aktualnosc') $content = $this->editorHtml($file, $content);
        $this->render(($file ? 'Edycja: ' : 'Nowy wpis: ') . $T['nazwa'], $this->itemForm($type, $h, $content, $errors, (bool)$file, $slug));
    }

    /**
     * t515u: tworzy zwykłą aktualność z danych wydarzenia – tym samym zapisem co nowa aktualność z panelu
     * (uniqueSlug + typeDir + saveHtml + writeMd, te same pola nagłówka i domyślne wartości). Bez wyróżnienia i bez tła.
     * Data publikacji = dziś (jak przy nowej aktualności); termin wydarzenia trafia do pola „Termin wydarzenia”.
     */
    private function aktualnoscZWydarzenia(array $ev, string $evDir): string
    {
        $T = self::TYPES['aktualnosc'];
        $title = (string)($ev['title'] ?? 'Wydarzenie');
        $slug = $this->uniqueSlug('aktualnosc', $this->slugify($title));
        $dir = $this->typeDir('aktualnosc') . '/' . $slug;
        $opis = (string)($ev['opis'] ?? '');
        $html = $opis !== '' ? '<p>' . $opis . '</p>' : '';
        $link = (string)($ev['link'] ?? '');
        if ($link !== '' && preg_match('~^https?://~i', $link)) $html .= '<p><a href="' . $this->h($link) . '">Więcej informacji / zapisy</a></p>';
        $wstep = Sanitizer::plain($opis);
        if (mb_strlen($wstep) > 300) $wstep = rtrim(mb_substr($wstep, 0, 297)) . '…';
        $nh = ['title' => $title, 'gdzie' => (string)($ev['gdzie'] ?? 'razem')];
        if (!empty($ev['tagi'])) $nh['tagi'] = $ev['tagi'];
        $nh['date'] = date('Y-m-d H:i');
        $nh['wyroznij'] = false;
        $nh['na_glownej'] = true;
        $nh['pokaz_date'] = true;
        $p = (string)($ev['poczatek'] ?? '');
        if (($ev['powtarzaj'] ?? 'nie') === 'nie' && preg_match('/^\d{4}-\d{2}-\d{2} \d{1,2}:\d{2}$/', $p)) {
            $nh['termin'] = $p;
            if (preg_match('/^\d{1,2}:\d{2}$/', (string)($ev['koniec'] ?? ''))) $nh['termin_koniec'] = (string)$ev['koniec'];
        }
        $nh['wstep'] = $wstep;
        $ob = (string)($ev['obraz'] ?? '');
        if ($ob !== '' && basename($ob) === $ob && is_file($evDir . '/' . $ob)) {
            @mkdir($dir, 0775, true);
            if (@copy($evDir . '/' . $ob, $dir . '/' . $ob)) $nh['obraz'] = $ob;
        }
        $nh['z_wydarzenia'] = basename($evDir);
        $nh['autor'] = $this->user->username;
        $nh['zmienione_przez'] = $this->user->username;
        $this->writeMd($dir . '/' . $T['template'] . '.md', $nh, $this->saveHtml($html, $dir));
        return $slug;
    }

    private function unsetCurrent(string $except): void
    {
        foreach (glob($this->typeDir('seria') . '/*/seria-kazan.md') ?: [] as $f) {
            if (basename(dirname($f)) === $except) continue;
            [$h, $c] = $this->readMd($f);
            if (!empty($h['aktualna'])) { $h['aktualna'] = false; $this->writeMd($f, $h, $c); }
        }
    }

    /** t530u: grafika tła koloru wydarzenia (pole kolor_tlo w nagłówku wydarzenia). */
    private function wydTloPole(array $h, string $slug): array
    {
        $t = $this->kolorKal()::normTlo($h['kolor_tlo'] ?? null);
        $f = ($t && $slug !== '') ? $this->itemFile('wydarzenie', $slug) : null;
        return ['k' => 'wyd', 'url' => $f ? $this->plikStronyUrl(dirname($f), $t['plik']) : '', 'op' => $t['op'] ?? 35,
            'opis' => 'Grafika widać na pasku wydarzenia w siatce miesiąca i w okienku po kliknięciu. Bez wybranego koloru pod grafiką będzie ciemny grafit.'];
    }

    private function itemForm(string $type, array $h, string $content, array $errors, bool $edit, ?string $slug = null): string
    {
        $v = fn($k, $d = '') => $this->h(is_scalar($h[$k] ?? null) ? (string)$h[$k] : $d);
        $o = '<form method="post" enctype="multipart/form-data" class="card form form-cards" novalidate>' . $this->tok();
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $label = ['aktualnosc' => 'Tytuł aktualności', 'wydarzenie' => 'Nazwa wydarzenia', 'seria' => 'Nazwa serii'][$type];
        $toc = $type === 'aktualnosc' ? [['podstawy', 'Podstawy'], ['widocznosc', 'Widoczność'], ['tresc', 'Treść i zdjęcie'], ['naglowek', 'Nagłówek wpisu']] : ($type === 'wydarzenie' ? [['podstawy', 'Podstawy'], ['termin', 'Termin'], ['opis', 'Opis i zdjęcie'], ['kolor', 'Kolor']] : ($edit ? [['podstawy', 'Podstawy'], ['seria', 'Seria'], ['nauczania', 'Nauczania i opisy']] : [['podstawy', 'Podstawy'], ['seria', 'Seria']]));
        $o .= $this->formToc($toc);
        $pod = $this->field('tytul', $label, '<input id="tytul" name="tytul" required maxlength="140" value="' . $v('title') . '">', 'Krótko i konkretnie, np. „Zapisy do Szkoły Niedzielnej”.');
        if ($type === 'seria') {
            $pod .= $this->field('playlista', 'Link do playlisty na YouTube', '<input id="playlista" name="playlista" type="url" inputmode="url" placeholder="https://www.youtube.com/playlist?list=…" value="' . $v('playlista') . '">', 'Na YouTube otwórz playlistę, kliknij „Udostępnij” i „Kopiuj link”, potem wklej tutaj. Nauczania z tej playlisty (tytuły, daty, miniatury) pojawią się na stronie same.');
        }
        if ($type === 'wydarzenie') $pod .= $this->gdzieChips((string)($h['gdzie'] ?? 'razem'));
        else $pod .= $this->gdzieField((string)($h['gdzie'] ?? 'razem'));
        if ($type === 'aktualnosc') {
            $rodz = (($h['rodzaj'] ?? '') === 'dzialanie') ? 'dzialanie' : 'aktualnosc';
            $pod .= '<fieldset class="grp rodzaj-fld"><legend>Rodzaj wpisu</legend><div class="rodzaj-opts">'
                . '<label class="ikon-opt"><input type="radio" name="rodzaj" value="aktualnosc"' . ($rodz === 'aktualnosc' ? ' checked' : '') . '> <span><b>Aktualność</b><small>Ogłoszenie na górze strony Kalendarz (6 najnowszych) i na podstronie Aktualności.</small></span></label>'
                . '<label class="ikon-opt"><input type="radio" name="rodzaj" value="dzialanie"' . ($rodz === 'dzialanie' ? ' checked' : '') . '> <span><b>Stała inicjatywa</b><small>Stała inicjatywa lub sprawa (np. chrzest, 1,5% podatku) – w sekcji „Stałe inicjatywy” pod aktualnościami (strona Kalendarz i podstrona Aktualności).</small></span></label>'
                . '</div></fieldset>';
        }
        $pod .= $this->tagEditor(\Grav\Plugin\Panel\Galeria::parsujTagi($h['tagi'] ?? []), 'tagi', 'Tagi', 'Np. „adwent”, „szkoła niedzielna”. Ułatwiają wyszukanie i grupowe oznaczanie wpisów.', 'wpis-tags')
            . $this->tagDatalist($this->wszystkieTagiWpisow(), 'wpis-tags');
        $o .= $this->formCard('podstawy', 'Podstawy', 'Tytuł, miejsce publikacji i tagi.', '#7a6a9e', $pod, '✎');
        if ($type === 'aktualnosc') {
            $vis = $this->switchField('archiwum', 'W archiwum (ukryta na stronie)', !empty($h['archiwum']), 'Status: wyłączone = „Aktualne” (pokazuje się na stronie), włączone = „Archiwum” (zniknie z całej strony, ale zostaje tu w panelu i można ją przywrócić).');
            $vis .= $this->switchField('wyroznij', 'Wyróżnij', !empty($h['wyroznij']), 'Wyróżniona aktualność jest pokazana duża, na samej górze sekcji Aktualności.');
            $kol = (isset($h['wyroznij_kolejnosc']) && is_numeric($h['wyroznij_kolejnosc'])) ? (string)(int)$h['wyroznij_kolejnosc'] : '';
            $vis .= '<div data-wyr-kol' . (empty($h['wyroznij']) ? ' hidden' : '') . '>' . $this->field('wyroznij_kolejnosc', 'Kolejność wśród wyróżnionych', '<input id="wyroznij_kolejnosc" name="wyroznij_kolejnosc" type="number" min="1" max="99" step="1" inputmode="numeric" value="' . $this->h($kol) . '" style="max-width:7rem">', 'Gdy wyróżnionych jest kilka: 1 = na samej górze, 2 = pod nią itd. Puste pole = według daty wpisu (nowsze wyżej), pod wpisami z numerem. Kolejność zmienisz też strzałkami ↑↓ na liście Aktualności.') . '</div>';
            $vis .= $this->wyroznienieTloFields($h, $edit ? $slug : null);
            $vis .= $this->switchField('na_glownej', 'Pokaż na stronie głównej', !array_key_exists('na_glownej', $h) || !empty($h['na_glownej']), 'Na stronie głównej wpis trafia do karuzeli (albo wyróżnienia). Wszystkie (także po terminie) są na podstronie Aktualności.');
            // t536u: stała inicjatywa nie pokazuje daty nigdzie na stronie – przełącznik ukryty (zostaje w formularzu, więc zapis zachowuje jego stan)
            $jestDz = (($h['rodzaj'] ?? '') === 'dzialanie');
            $vis .= '<div data-pd-akt' . ($jestDz ? ' hidden' : '') . '>' . $this->switchField('pokaz_date', 'Pokaż datę na karcie', !array_key_exists('pokaz_date', $h) || !empty($h['pokaz_date']), 'Znaczek z dniem i miesiącem (np. „25 GRU”) w rogu zdjęcia karty – na stronie głównej, w Aktualnościach i w podglądzie. Wyłącz, gdy wpis nie dotyczy konkretnej daty.') . '</div>'
                . '<p class="hint" data-pd-dzial' . ($jestDz ? '' : ' hidden') . '>Stała inicjatywa nie pokazuje daty na stronie – ani nad tytułem wpisu, ani na karcie. Data wpisu służy tu tylko do kolejności.</p>';
            $d = isset($h['date']) ? (is_int($h['date']) ? date('Y-m-d', $h['date']) : substr((string)$h['date'], 0, 10)) : date('Y-m-d');
            $vis .= $this->field('data', 'Data wpisu', '<input id="data" name="data" type="date" value="' . $this->h($d) . '">', 'Nowsze wpisy pokazują się wyżej. Przy stałej inicjatywie data nie jest pokazywana na stronie – służy tylko do kolejności.');
            $vis .= $this->field('widoczna_do', 'Widoczna na stronie głównej do dnia (nieobowiązkowe)', '<input id="widoczna_do" name="widoczna_do" type="date" value="' . $this->h((string)($h['widoczna_do'] ?? '')) . '">', 'Po tej dacie wpis znika z karuzeli na stronie głównej (zostaje na podstronie Aktualności). Zostaw puste, jeśli ogłoszenie nie ma terminu.');
            $term = (string)($h['termin'] ?? '');
            $termD = preg_match('/^(\d{4}-\d{2}-\d{2})/', $term, $tm) ? $tm[1] : '';
            $termT = (strlen($term) >= 16) ? substr($term, 11, 5) : '';
            $vis .= '<fieldset class="grp"><legend>Termin wydarzenia (nieobowiązkowy)</legend>'
                . $this->field('termin_dzien', 'Dzień', '<input id="termin_dzien" name="termin_dzien" type="date" value="' . $this->h($termD) . '">')
                . $this->field('termin_godz', 'Godzina rozpoczęcia', '<input id="termin_godz" name="termin_godz" type="time" value="' . $this->h($termT) . '">', 'Jeśli ogłoszenie dotyczy spotkania z konkretną datą i godziną, odwiedzający będą mogli dodać je do swojego kalendarza. Zostaw puste, gdy wpis jest tylko informacją.')
                . $this->field('termin_koniec', 'Godzina zakończenia (nieobowiązkowa)', '<input id="termin_koniec" name="termin_koniec" type="time" value="' . $this->h((string)($h['termin_koniec'] ?? '')) . '">', 'Np. 17:00.')
                // t559u: przycisk „Dodaj do kalendarza” można ukryć, termin zostaje w kalendarzu strony
                . '<input type="hidden" name="kal_przycisk_form" value="1">' . $this->switchField('kal_przycisk', 'Pokaż przycisk „Dodaj do kalendarza”', !(array_key_exists('kal_przycisk', $h) && in_array($h['kal_przycisk'], [false, 0, '0', 'false', ''], true)), 'Działa tylko, gdy wpisany jest dzień i godzina. Włączone (domyślnie): na karcie aktualności (strona główna, Aktualności) i na stronie wpisu jest przycisk, którym odwiedzający dodają termin do swojego kalendarza (Apple, Outlook, Google). Wyłączone: przycisku nie ma, a termin dalej widać w kalendarzu strony i w „Nadchodzących wydarzeniach”.')
                . '</fieldset>';
            $o .= $this->formCard('widocznosc', 'Widoczność i termin', 'Czy wpis jest aktualny, wyróżniony i jak długo widać go na stronie głównej.', '#2f5d62', $vis, '👁');
            $tresc = $this->emojiField('wstep', 'Krótki opis na kartę', (string)($h['wstep'] ?? ''), 'Jedno lub dwa zdania (zwykły tekst, można dodać emoji) – widać je na karcie na stronie głównej.', 2, ' maxlength="300"');
            $tresc .= $this->richField('tresc', 'Pełna treść', $content, $edit ? 'Pisz jak w edytorze tekstu: pogrubienie, kolory tekstu i tła (ikony A i marker), emoji (buźka), listy, linki i zdjęcia.' : 'Pisz jak w edytorze tekstu. Zdjęcia do treści dodasz po pierwszym zapisaniu wpisu.', 'full', $edit && $slug ? $this->base() . '/obraz/aktualnosc/' . rawurlencode($slug) : '');
            $tresc .= $this->imageField($h['obraz'] ?? '', 'aktualnosc', $h);
            // t538u: to samo zdjęcie jest na kafelku i (domyślnie) na górze wpisu
            $ong = !array_key_exists('obraz_na_gorze', $h) || !in_array($h['obraz_na_gorze'], [false, 0, '0', 'false', ''], true);
            $tresc .= '<input type="hidden" name="obraz_na_gorze_form" value="1">' . $this->switchField('obraz_na_gorze', 'Pokaż to zdjęcie też na górze wpisu', $ong, 'Włączone (domyślnie): zdjęcie jest na kafelku i na górze strony wpisu, pod tytułem. Wyłączone: zdjęcie widać tylko na kafelkach (strona główna, Aktualności, kalendarz), a na górze wpisu go nie ma – przydatne, gdy w treści jest inna grafika.');
            $tresc .= '<fieldset class="grp"><legend>Przycisk na karcie (nieobowiązkowy)</legend>'
                . $this->field('przycisk_tekst', 'Napis na przycisku', '<input id="przycisk_tekst" name="przycisk_tekst" maxlength="40" placeholder="np. Zapisz się" value="' . $this->h((string)($h['przycisk']['tekst'] ?? '')) . '">', 'Puste = „Więcej”.')
                . $this->field('przycisk_link', 'Dokąd prowadzi przycisk', '<input id="przycisk_link" name="przycisk_link" type="url" inputmode="url" placeholder="https://…" value="' . $this->h((string)($h['przycisk']['link'] ?? '')) . '">', 'Np. link do formularza zapisów. Puste = przycisk otworzy pełną treść tej aktualności.')
                . $this->switchField('prosto', 'Kafelek prowadzi prosto do adresu z przycisku (bez osobnej strony wpisu)', !empty($h['prosto']), 'Włączone: kliknięcie kafelka lub linku tej aktualności (strona główna, Aktualności, kalendarz, „Poprzednia/Następna”) otwiera od razu adres z pola „Dokąd prowadzi przycisk”, np. /post. Osobna strona wpisu nie jest pokazywana – stary adres przekierowuje pod ten adres. Wyłączone (domyślnie): kafelek otwiera stronę wpisu jak dotąd.')
                . '</fieldset>';
            $o .= $this->formCard('tresc', 'Treść i zdjęcie', 'Opis na kartę, pełny tekst, zdjęcie i przycisk.', '#8a6d1f', $tresc, '🖼');
            $o .= $this->formCard('naglowek', 'Nagłówek wpisu', 'Góra strony wpisu: własna grafika albo film w tle, wysokość, przyciemnienie i kolor napisów.', '#7a6a9e', $this->naglowekWpisuFields($h, $edit ? $slug : null), '🏞');
        } elseif ($type === 'wydarzenie') {
            $p = (string)($h['poczatek'] ?? '');
            $term = '<div class="row3">'
                . $this->field('data', 'Dzień', '<input id="data" name="data" type="date" required value="' . $this->h(substr($p, 0, 10)) . '">')
                . $this->field('od', 'Od godziny', '<input id="od" name="od" type="time" required value="' . $this->h(substr($p, 11, 5)) . '">')
                . $this->field('do', 'Do godziny', '<input id="do" name="do" type="time" value="' . $v('koniec') . '">')
                . '</div>';
            $miejscaEv = ['Kaplica', 'Kawiarenka', 'Nowoursynowska 154a'];
            $curM = (string)($h['miejsce'] ?? '');
            if ($curM !== '' && !in_array($curM, $miejscaEv, true)) $miejscaEv[] = $curM;
            $term .= $this->selectInneField('miejsce', 'Miejsce', 'miejsce', 'miejsce_inne', $miejscaEv, $curM);
            $rep = (string)($h['powtarzaj'] ?? 'nie');
            $opts = class_exists(Wybor::class) ? Wybor::POWTARZAJ : ['nie' => 'Nie, to jednorazowe wydarzenie', 'tydzien' => 'Tak, co tydzień', '2tygodnie' => 'Tak, co dwa tygodnie', 'miesiac' => 'Tak, co miesiąc'];
            $term .= '<div class="fld g-ed-span"><span class="lab">Czy się powtarza?</span><div class="chip-opts" role="radiogroup">';
            foreach ($opts as $k => $l) {
                $oid = 'powtarzaj-' . $k;
                $ck = $rep === $k ? ' checked' : '';
                $term .= '<label class="chip-opt" for="' . $oid . '"><input id="' . $oid . '" type="radio" name="powtarzaj" value="' . $this->h($k) . '"' . $ck . ' data-powtarzaj-opt> ' . $this->h($l) . '</label>';
            }
            $term .= '</div></div>';
            $dniSel = class_exists(Wybor::class) ? Wybor::dni($h['dni'] ?? []) : [];
            if (!$dniSel && $rep !== 'nie' && class_exists(Wybor::class)) {
                $d0 = Wybor::dzienZDaty((string)($h['poczatek'] ?? ''));
                if ($d0 !== '') $dniSel = [$d0];
            }
            $dniOpts = class_exists(Wybor::class) ? Wybor::DNI : ['Poniedziałek','Wtorek','Środa','Czwartek','Piątek','Sobota','Niedziela'];
            $term .= '<div data-dni-wrap' . ($rep === 'nie' ? ' hidden' : '') . '>';
            $term .= $this->chipsField('dni', 'Dni tygodnia', 'dni[]', $dniOpts, $dniSel, true, 'Zaznacz wszystkie dni, w które odbywa się to wydarzenie. Jeśli brakuje dnia, dopisz go w „Inne”.');
            $term .= '</div>';
            $term .= $this->field('powtarzaj_do', 'Powtarzaj do dnia (nieobowiązkowe)', '<input id="powtarzaj_do" name="powtarzaj_do" type="date" value="' . $v('powtarzaj_do') . '">', 'Puste = bez końca. Pojedyncze odwołane terminy i przerwy ustawisz niżej, w sekcji „Wyjątki w cyklu”.');
            $dkOpts = class_exists(Wybor::class) ? Wybor::opcje(Wybor::DLA_KOGO_WYDARZENIA, class_exists(Wybor::class) ? Wybor::dlaKogo($h['dla_kogo'] ?? []) : []) : [];
            $dkSel = class_exists(Wybor::class) ? Wybor::dlaKogo($h['dla_kogo'] ?? []) : [];
            $term .= $this->chipsField('dla_kogo', 'Dla kogo / typ wydarzenia', 'dla_kogo[]', $dkOpts, $dkSel, true, 'Możesz zaznaczyć kilka. Jeśli brakuje pozycji, dopisz ją w „Inne”.');
            $o .= $this->formCard('termin', 'Termin i miejsce', 'Kiedy, gdzie i dla kogo jest to wydarzenie, oraz czy się powtarza.', '#2f5d62', $term, '📅');
            $opis = $this->richField('opis', 'Opis', $this->headerHtml((string)($h['opis'] ?? '')), 'Widać go po kliknięciu wydarzenia w kalendarzu.', 'mini');
            $opis .= $this->imageField($h['obraz'] ?? '', 'wydarzenie', $h);
            $opis .= $this->field('link', 'Link (nieobowiązkowy), np. do zapisów', '<input id="link" name="link" type="url" inputmode="url" placeholder="https://…" value="' . $v('link') . '">');
            $opis .= $this->doAktualnosciHtml($h);
            $o .= $this->formCard('opis', 'Opis i zdjęcie', 'Szczegóły, które widać po kliknięciu w kalendarzu.', '#8a6d1f', $opis, '🖼');
            $o .= $this->formCard('kolor', 'Wyróżnij kolorem', 'Nieobowiązkowe. Kolor tła wydarzenia w kalendarzu; napisy dobiorą się same, żeby były czytelne.', '#2f6f4e', $this->kolorField('kolor', 'kolor_brak', (string)($h['kolor'] ?? ''), true, '', $this->wydTloPole($h, $edit ? (string)$slug : '')), '🎨');
            if ($edit && $rep !== 'nie') $o .= $this->wyjatkiCard($h, (string)($slug ?? ''));
        } else {
            $ser = $this->switchField('aktualna', 'To jest aktualna seria', !empty($h['aktualna']), 'Aktualna seria jest pierwsza w „Nauczaniu” i na banerze. Może być tylko jedna – poprzednia przestanie być aktualna.');
            $ser .= $this->field('rok', 'Rok', '<input id="rok" name="rok" type="number" min="2000" max="2100" inputmode="numeric" value="' . $this->h((string)($h['rok'] ?? date('Y'))) . '">', '', 'fld-num');
            $ser .= $this->richField('opis', 'Opis serii', $this->headerHtml((string)($h['opis'] ?? '')), 'Widać go na stronie serii.', 'mini');
            $ser .= $this->emojiField('opis_dymek', 'Krótki opis do dymka (nieobowiązkowy)', (string)($h['opis_dymek'] ?? ''), 'Zwykły tekst (można dodać emoji). Pokazuje się po najechaniu na serię. Puste = opis serii bez formatowania.', 2);
            $ser .= $this->field('kaznodzieja', 'Kaznodzieja (nieobowiązkowy)', '<input id="kaznodzieja" name="kaznodzieja" value="' . $v('kaznodzieja_domyslny') . '">', 'YouTube nie podaje kaznodziei. Wpisz, jeśli w serii mówi głównie jedna osoba.');
            $ser .= $this->imageField($h['okladka'] ?? '', 'seria', $h, 'Okładka serii (najlepiej kwadrat)');
            $o .= $this->formCard('seria', 'Seria nauczań', 'Czy to aktualna seria, opis, kaznodzieja i okładka.', '#7a6a9e', $ser, '▶');
        }
        if ($type === 'wydarzenie' && $edit && $slug) {
            $cykl = ($h['powtarzaj'] ?? 'nie') !== 'nie';
            $o .= '<section class="fcard del-ev" id="karta-usun-wydarzenie"><h2 class="del-ev-h">Usuń ' . ($cykl ? 'całe wydarzenie cykliczne' : 'wydarzenie') . '</h2>'
                . '<p class="hint">' . ($cykl ? 'Usuwa całe wydarzenie razem ze wszystkimi terminami cyklu.' : 'Usuwa to wydarzenie.') . ' Trafi do kosza wydarzeń na liście wpisów, skąd można je przywrócić. '
                . ($cykl ? 'Jeśli chcesz odwołać tylko jeden termin albo zawiesić spotkania na jakiś czas, użyj sekcji „Wyjątki w cyklu” powyżej.' : '') . '</p>'
                . ($this->mozeUsunacWpis('wydarzenie', $h)
                    ? '<a class="btn danger" href="' . $this->h($this->base()) . '/usun/wydarzenie/' . rawurlencode((string)$slug) . '">' . ($cykl ? 'Usuń całe wydarzenie cykliczne' : 'Usuń wydarzenie') . '</a>'
                    : '<p class="hint">To wydarzenie może usunąć tylko jego autor albo opiekun strony.</p>')
                . '</section>';
        }
        if ($type === 'seria' && $edit && $slug) {
            $o .= $this->seriaKazaniaCard((string)$slug, $h);
        }
        $o .= $this->saveBar($edit ? 'Zapisz zmiany' : 'Zapisz i opublikuj', $this->base()) . '</form>';
        return $this->previewShell($o, $type, ['slug' => (string)($slug ?? '')]);
    }

    private function gdzieField(string $cur): string
    {
        $o = '<fieldset class="grp gdzie"><legend>Gdzie pokazać</legend><div class="choice">';
        foreach (self::GDZIE as $k => $l) {
            $o .= '<label class="ch"><input type="radio" name="gdzie" value="' . $k . '"' . ($cur === $k ? ' checked' : '') . '><span>' . $l . ($k === 'razem' ? ' <small>(najczęściej)</small>' : '') . '</span></label>';
        }
        return $o . '</div><p class="hint">Wpis „razem” pojawi się na stronach Mokotowa i Ursynowa.</p></fieldset>';
    }

    /** Gdzie pokazać jako wielokrotny wybór (Mokotów i Ursynów = „razem”). */
    private function gdzieChips(string $cur): string
    {
        $sel = [];
        if ($cur === 'razem' || $cur === '') $sel = ['mokotow', 'ursynow'];
        elseif ($cur === 'mokotow' || $cur === 'ursynow') $sel = [$cur];
        $o = '<fieldset class="grp gdzie"><legend>Gdzie pokazać</legend>';
        $o .= '<div class="chip-opts" role="group">';
        foreach (['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'] as $k => $l) {
            $ck = in_array($k, $sel, true) ? ' checked' : '';
            $o .= '<label class="chip-opt" for="lok-' . $k . '"><input id="lok-' . $k . '" type="checkbox" name="lokalizacje[]" value="' . $k . '"' . $ck . '> ' . $this->h($l) . '</label>';
        }
        $o .= '</div><p class="hint">Zaznacz obie lokalizacje, żeby wydarzenie było widoczne na Mokotowie i Ursynowie.</p></fieldset>';
        return $o;
    }
    private function wyroznienieKlasy(): void
    {
        foreach (['Wyroznienie', 'Tresci'] as $c) {
            $f = GRAV_ROOT . '/user/themes/schpulawska/classes/' . $c . '.php';
            if (!class_exists('\\Grav\\Theme\\Schpulawska\\' . $c) && is_file($f)) require_once $f;
        }
    }

    /** Pola „Tło wyróżnienia” w edycji aktualności. */
    private function wyroznienieTloFields(array $h, ?string $slug): string
    {
        $this->wyroznienieKlasy();
        $W = '\\Grav\\Theme\\Schpulawska\\Wyroznienie';
        $tryb = $W::tryb($h['wyroznienie_tlo'] ?? '');
        $auto = '#eaeaea';
        $dir = !empty($h['_dir']) ? (string)$h['_dir'] : '';
        if ($dir !== '') {
            $ob = $h['obraz'] ?? '';
            if (is_array($ob)) { $ob = reset($ob); $ob = is_array($ob) ? ($ob['name'] ?? '') : $ob; }
            $src = $dir . '/' . basename((string)$ob);
            if ((string)$ob !== '' && is_file($src)) $auto = $W::dominujacy($src);
        }
        $kolor = $W::hex($h['wyroznienie_kolor'] ?? '') ?: $auto;
        $blur = $W::rozmycie($h['wyroznienie_rozmycie'] ?? null, $tryb);
        $plik = basename((string)($h['wyroznienie_tlo_plik'] ?? ''));
        $maPlik = $plik !== '' && $dir !== '' && is_file($dir . '/' . $plik);
        $opt = function (string $v, string $t, string $d) use ($tryb) {
            return '<label class="ikon-opt"><input type="radio" name="wyroznienie_tlo" value="' . $v . '"' . ($tryb === $v ? ' checked' : '') . ' data-wyr-tryb> <span><b>' . $t . '</b><small>' . $d . '</small></span></label>';
        };
        $o = '<fieldset class="grp wyr-fld" data-wyr><legend>Tło wyróżnienia</legend>'
            . '<p class="hint">Wszystkie wyróżnione aktualności są na stronie głównej w jednym pasie sekcji Aktualności, jako jednakowe karty w kolumnie, więc widać tylko <b>jedno tło</b>: tło pierwszego wyróżnionego wpisu (według kolejności), który ma własne tło. Jeśli ten wpis go nie ma, liczy się tło innego wyróżnionego, a gdy żaden – domyślne tło sekcji. Po usunięciu grafiki tła liczy się „Wybrany kolor”. Kolor wybrany ręcznie (także równy kolorowi grafiki) liczy się jako własne tło. Kolory napisów, linków (np. „Czytaj więcej →”, „Cały kalendarz →”) i przycisku dobierają się same do jasnego lub ciemnego tła: na ciemnym jasnoniebieskie, na jasnym granatowe – zawsze czytelne.</p>'
            . '<div class="rodzaj-opts">'
            . $opt('rozmyte', 'Rozmyte tło', 'Ta sama grafika co przy wpisie, rozmyta, na całym pasie.')
            . $opt('kolor', 'Wybrany kolor', 'Jednolity kolor. Na początku kolor dominujący grafiki (' . $this->h($auto) . ').')
            . $opt('grafika', 'Własna grafika tła', 'Osobna grafika jako tło pasa, np. niebo z falami.')
            . $opt('brak', 'Brak (bez własnego tła)', 'Wpis nie ustala tła – pas weźmie tło innego wyróżnionego wpisu albo domyślne tło sekcji.')
            . '</div>'
            . $this->wyrKonfliktHtml($slug)
            . '<div class="note warn wyr-ostrz" data-wyr-ostrz role="status" hidden><b>⚠ Uwaga: ustawiasz inne tło niż domyślne.</b> <span data-wyr-ostrz-txt></span> '
            . '<a href="' . $this->h(rtrim((string)$this->grav['uri']->rootUrl(false), '/')) . '/mokotow#aktualnosci" target="_blank" rel="noopener">Podgląd na stronie ↗</a> <small>(pokazuje stan po zapisie)</small></div>';
        $o .= '<div class="fld kolor-fld" data-wyr-kolor><label for="k-wyroznienie_kolor">Kolor tła</label><span class="klr-row">'
            . '<input type="color" id="k-wyroznienie_kolor" name="wyroznienie_kolor" value="' . $this->h($kolor) . '" aria-label="Wybierz kolor tła wyróżnienia">'
            . '<input type="text" class="klr-hex" name="wyroznienie_kolor_hex" value="' . $this->h($kolor) . '" maxlength="7" pattern="#[0-9a-fA-F]{6}" aria-label="Kolor jako #rrggbb" spellcheck="false"></span>'
            . '<input type="hidden" name="wyroznienie_kolor_wybrany" value="' . (!empty($h['wyroznienie_kolor_wybrany']) ? '1' : '0') . '" data-wyr-wybrany>'
            . '<p class="hint">Kolor dominujący grafiki: <b>' . $this->h($auto) . '</b>. <button type="button" class="btn small ghost" data-wyr-auto="' . $this->h($auto) . '">Użyj koloru grafiki</button></p></div>';
        $o .= '<div class="fld" data-wyr-grafika><label for="tlo_grafika">Grafika tła</label>'
            . '<div class="preview" data-img-preview>'
            . ($maPlik ? '<img src="' . $this->h($this->pagesUrl() . implode('/', array_map('rawurlencode', explode('/', $this->relDir($dir) . '/' . $plik)))) . '" alt="Obecna grafika tła" style="max-width:20rem;border-radius:8px"><p class="hint">Obecna grafika tła: <b>' . $this->h($plik) . '</b></p>'
                : '<p class="hint">Nie ma jeszcze grafiki tła. Bez niej pas pokaże rozmytą grafikę wpisu albo kolor.</p>')
            . '</div>'
            . $this->imagePickerControl('tlo_grafika', 'tlo_grafika', ['galName' => 'tlo_grafika_galeria'])
            . ($maPlik ? '<label class="inline"><input type="checkbox" name="usun_tlo_grafika" value="1"> Usuń grafikę tła</label>' : '')
            . '<p class="hint">Wgraj grafikę z dysku albo wybierz z galerii (JPG, PNG lub WEBP). Plik zostanie zapisany jako tlo-….jpg w katalogu wpisu.</p></div>';
        $o .= '<div class="fld" data-wyr-blur><label for="wyroznienie_rozmycie">Siła rozmycia: <output data-wyr-blur-out>' . (int)$blur . '</output> px</label>'
            . '<input type="range" id="wyroznienie_rozmycie" name="wyroznienie_rozmycie" min="0" max="40" step="1" value="' . (int)$blur . '" data-wyr-blur-in>'
            . '<p class="hint">0 = ostre tło, 40 = bardzo rozmyte. Działa dla „Rozmyte tło” i „Własna grafika tła”.</p></div>';
        return $o . '</fieldset>';
    }

    /**
     * Zapis pól „Tło wyróżnienia”. Plik tła jest sprawdzany tak samo jak zdjęcie wpisu (upload()), a potem zapisywany jako tlo-*.jpg.
     * Zwraca komunikat błędu albo ''.
     */
    private function zapiszWyroznienieTlo(array &$nh): string
    {
        if (!isset($_POST['wyroznienie_tlo'])) return '';
        $this->wyroznienieKlasy();
        $W = '\\Grav\\Theme\\Schpulawska\\Wyroznienie';
        $tryb = $W::tryb($_POST['wyroznienie_tlo']);
        $nh['wyroznienie_tlo'] = $tryb;
        $kol = trim((string)($_POST['wyroznienie_kolor_hex'] ?? ''));
        if ($W::hex($kol) === '') $kol = trim((string)($_POST['wyroznienie_kolor'] ?? ''));
        $kol = $W::hex($kol);
        if ($kol !== '') $nh['wyroznienie_kolor'] = $kol;
        // t508u: znacznik „kolor wybrany świadomie” (ustawia go panel.js po wyborze koloru / „Wybrany kolor”)
        if ($tryb === 'kolor' && ($_POST['wyroznienie_kolor_wybrany'] ?? '') === '1' && $kol !== '') $nh['wyroznienie_kolor_wybrany'] = true;
        else unset($nh['wyroznienie_kolor_wybrany']);
        if (isset($_POST['wyroznienie_rozmycie']) && is_numeric($_POST['wyroznienie_rozmycie'])) {
            $nh['wyroznienie_rozmycie'] = $W::rozmycie($_POST['wyroznienie_rozmycie'], $tryb);
        }
        $this->wyrUpload = null;
        return '';
    }

    /** Po zapisaniu zdjęcia: obsługa pliku tła (potrzebny katalog wpisu). */
    private ?array $wyrUpload = null;

    private function zapiszTloGrafike(string $dir, array &$nh): string
    {
        if (!isset($_POST['wyroznienie_tlo'])) return '';
        try {
            $name = $this->upload('tlo_grafika', $dir);
            if ($name === '') $name = $this->copyFromGallery((string)($_POST['tlo_grafika_galeria'] ?? ''), $dir);
        } catch (\DomainException $e) {
            return 'Grafika tła: ' . $e->getMessage();
        }
        $stary = basename((string)($nh['wyroznienie_tlo_plik'] ?? ''));
        if ($name !== '') {
            $jpg = $this->naJpgTlo($dir, $name);
            if ($jpg === '') return 'Grafika tła: nie udało się zapisać pliku jako JPG.';
            if ($stary !== '' && $stary !== $jpg && is_file($dir . '/' . $stary)) $this->usunPlikTla($dir . '/' . $stary);
            $nh['wyroznienie_tlo_plik'] = $jpg;
        } elseif (($kz = basename((string)($_POST['tlo_kopiuj_z'] ?? ''))) !== '' && is_dir($this->typeDir('aktualnosc') . '/' . $kz)) {
            // t505u: „Użyj tego samego tła co …” – kopia grafiki tła (albo zdjęcia, gdy tamten ma „Rozmyte tło”) z innego wyróżnionego wpisu
            $zd = $this->typeDir('aktualnosc') . '/' . $kz;
            [$zh] = $this->readMd($zd . '/' . self::TYPES['aktualnosc']['template'] . '.md');
            $src = ($zh['wyroznienie_tlo'] ?? '') === 'rozmyte' ? $this->newsImageName($zd, $zh['obraz'] ?? '') : basename((string)($zh['wyroznienie_tlo_plik'] ?? ''));
            if ($src !== '' && is_file($zd . '/' . $src)) {
                $tmp = 'kopia-' . preg_replace('~[^a-z0-9._-]~i', '-', $src);
                @copy($zd . '/' . $src, $dir . '/' . $tmp);
                $jpg = $this->naJpgTlo($dir, $tmp);
                if ($jpg !== '' && $tmp !== $jpg) $this->usunPlikTla($dir . '/' . $tmp);
                if ($jpg !== '') {
                    if ($stary !== '' && $stary !== $jpg && is_file($dir . '/' . $stary)) $this->usunPlikTla($dir . '/' . $stary);
                    $nh['wyroznienie_tlo_plik'] = $jpg; $nh['wyroznienie_tlo'] = 'grafika';
                    if (isset($zh['wyroznienie_rozmycie'])) $nh['wyroznienie_rozmycie'] = (int)$zh['wyroznienie_rozmycie'];
                }
            }
        } elseif (!empty($_POST['usun_tlo_grafika'])) {
            if ($stary !== '' && is_file($dir . '/' . $stary)) $this->usunPlikTla($dir . '/' . $stary);
            unset($nh['wyroznienie_tlo_plik']);
            // t505u: bez grafiki tło bierze się z „Wybranego koloru” (a gdy go nie ustawiono – z innego wyróżnionego albo domyślne)
            if (($nh['wyroznienie_tlo'] ?? '') === 'grafika') $nh['wyroznienie_tlo'] = 'kolor';
        }
        return '';
    }

    /** Zamienia wgrany plik na tlo-<nazwa>.jpg (bez powiększania). */
    private function naJpgTlo(string $dir, string $name): string
    {
        $src = $dir . '/' . $name;
        $base = preg_replace('/\.[a-z0-9]+$/i', '', $name);
        $base = preg_replace('/^tlo-/', '', (string)$base);
        $dstName = 'tlo-' . $base . '.jpg';
        $dst = $dir . '/' . $dstName;
        if (!function_exists('imagecreatefromstring')) return '';
        $im = @imagecreatefromstring((string)file_get_contents($src));
        if (!$im) return '';
        if (function_exists('imagepalettetotruecolor')) @imagepalettetotruecolor($im);
        $w = imagesx($im); $hh = imagesy($im);
        $res = imagecreatetruecolor($w, $hh);
        imagefill($res, 0, 0, imagecolorallocate($res, 255, 255, 255));
        imagecopy($res, $im, 0, 0, 0, 0, $w, $hh);
        $ok = imagejpeg($res, $dst, 86);
        if ($src !== $dst && is_file($src)) $this->usunPlikTla($src);
        if ($ok) { @chmod($dst, 0644); try { Redakcja::chron($this->grav, $dst); } catch (\Throwable $e) {} }
        return $ok ? $dstName : '';
    }

    /** t505u: usuwa plik tła także z kopii redakcyjnej (inaczej Redakcja::przywroc odtworzyłaby go przy następnym żądaniu). */
    private function usunPlikTla(string $p): void
    {
        try { $k = Redakcja::kopiaPliku($this->grav, $p); if ($k && is_file($k)) @unlink($k); } catch (\Throwable $e) {}
        if (is_file($p)) @unlink($p);
    }

    /** t515u: „Dodaj też do Aktualności” w formularzu wydarzenia – checkbox albo link do już utworzonej aktualności. */
    private function doAktualnosciHtml(array $h): string
    {
        $akt = (string)($h['aktualnosc'] ?? '');
        $af = $akt !== '' ? $this->itemFile('aktualnosc', $akt) : null;
        if ($af) {
            [$ah] = $this->readMd($af);
            $nowa = $this->sget('panel_akt_nowa') === $akt;
            if ($nowa) $this->sset('panel_akt_nowa', null);
            return '<div class="fld akt-link' . ($nowa ? ' nowa' : '') . '" id="do-aktualnosci"><p><b>' . ($nowa ? '✓ Utworzono aktualność' : 'Ta aktualność już istnieje') . ':</b> „' . $this->h((string)($ah['title'] ?? $akt)) . '”. '
                . '<a href="' . $this->h($this->base()) . '/edytuj/aktualnosc/' . rawurlencode($akt) . '">Otwórz ją w Aktualnościach →</a></p>'
                . '<p class="hint">Aktualność i wydarzenie są już niezależne: zmiany tutaj nie zmienią aktualności. Wyróżnienie, tło i kolejność ustawisz w jej edycji. Kliknięcie tego wydarzenia w „Nadchodzących wydarzeniach” na stronie głównej otwiera tę aktualność (gdy ją usuniesz lub zarchiwizujesz – otworzy się kalendarz na tym wydarzeniu).</p></div>';
        }
        return '<div class="fld sw" id="do-aktualnosci"><label class="switch"><input type="checkbox" name="dodaj_do_aktualnosci" value="1"' . (!empty($_POST['dodaj_do_aktualnosci']) ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">Dodaj też do Aktualności</span></label>'
            . '<p class="hint">Przy zapisie utworzy zwykłą aktualność z tytułem, terminem, opisem i zdjęciem tego wydarzenia (data publikacji: dziś). Wyróżnienie i kolory ustawisz potem w Aktualnościach. To jednorazowa kopia – później obie rzeczy edytujesz osobno. Bez aktualności kliknięcie wydarzenia na stronie głównej otwiera kalendarz na miesiącu tego terminu ze szczegółami wydarzenia.</p></div>';
    }
    private function switchField(string $name, string $label, bool $on, string $hint): string
    {
        return '<div class="fld sw"><label class="switch"><input type="checkbox" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">' . $this->h($label) . '</span></label><p class="hint">' . $this->h($hint) . '</p></div>';
    }
    private function field(string $id, string $label, string $control, string $hint = '', string $class = ''): string
    {
        return '<div class="fld' . ($class !== '' ? ' ' . $class : '') . '"><label for="' . $id . '">' . $this->h($label) . '</label>' . $control . ($hint ? '<p class="hint" id="' . $id . '-h">' . $this->h($hint) . '</p>' : '') . '</div>';
    }
    /**
     * t485u: Wspólny komponent pola pliku zdjęcia w panelu – polski przycisk „Wgraj z dysku”
     * (z dostępnym <input type="file">) oraz opcjonalny przycisk „Wybierz z galerii” (wspólny modal).
     */
    private function imagePickerControl(string $id, string $fileName, array $opts = []): string
    {
        $accept = (string)($opts['accept'] ?? 'image/jpeg,image/png,image/webp');
        $multiple = !empty($opts['multiple']);
        $galName = (string)($opts['galName'] ?? '');
        $extraAttr = (string)($opts['extraAttr'] ?? '');
        $usedIds = array_values(array_filter(array_map('strval', (array)($opts['used'] ?? []))));
        $btnUpload = (string)($opts['uploadLabel'] ?? ($multiple ? 'Wgraj z dysku (wiele)' : 'Wgraj z dysku'));
        $btnGal = (string)($opts['galLabel'] ?? 'Wybierz z galerii');

        $attrs = ' class="img-pick" data-img-pick';
        if ($multiple) $attrs .= ' data-gal-multiple="1"';
        if ($galName !== '') $attrs .= ' data-gal-name="' . $this->h($galName) . '"';
        if ($usedIds) $attrs .= ' data-gal-used="' . $this->h(implode(',', $usedIds)) . '"';

        $o = '<div' . $attrs . '>';
        if ($galName !== '' && !$multiple) {
            $o .= '<input type="hidden" name="' . $this->h($galName) . '" value="" data-gal-val>';
        }
        $o .= '<div class="img-pick-bar">';
        $o .= '<label class="btn small ghost img-pick-upload">'
            . '<input' . ($id !== '' ? ' id="' . $this->h($id) . '"' : '')
            . ' name="' . $this->h($fileName) . '" type="file" accept="' . $this->h($accept) . '"'
            . ($multiple ? ' multiple' : '')
            . ($extraAttr !== '' ? ' ' . $extraAttr : '')
            . ' class="sr-file">'
            . '<span>' . $this->h($btnUpload) . '</span></label>';
        if ($galName !== '') {
            $o .= '<button type="button" class="btn small ghost img-pick-gal" data-gal-open>' . $this->h($btnGal) . '</button>';
        }
        $o .= '<span class="img-pick-name" data-file-name aria-live="polite">Nie wybrano pliku</span>';
        $o .= '<button type="button" class="img-pick-clear" data-gal-clear hidden title="Wyczyść wybór">× Wyczyść</button>';
        $o .= '</div>';
        if ($galName !== '' && $multiple) {
            $o .= '<div class="img-pick-multi" data-gal-multi-list hidden></div>';
        }
        return $o . '</div>';
    }

    /** t493u: kafelki „Nasza obecność w internecie” (strona Odwiedź nas). */
    private function odwMediaPola(array $O): string
    {
        $typy = ['fb' => 'Facebook', 'yt' => 'YouTube', 'ig' => 'Instagram', 'sp' => 'Spotify', 'ap' => 'Apple Podcasts', 'www' => 'Inny link'];
        $o = $this->switchField('odw_pokaz_media', 'Pokaż ten pas', ($O['pokaz_media'] ?? true) !== false, '');
        $o .= $this->field('odw_media_tytul', 'Nagłówek pasa', '<input id="odw_media_tytul" name="odw_media_tytul" maxlength="120" value="' . $this->h((string)($O['media_tytul'] ?? 'Nasza obecność w internecie')) . '">');
        $list = array_values((array)($O['media'] ?? []));
        $list[] = []; $list[] = [];
        $o .= '<p class="hint">Każdy wiersz to jeden kafelek. „Kolejność” – mniejsza liczba wyżej. Pusty wiersz (bez nazwy i linku) jest pomijany, więc dwa ostatnie służą do dodania nowych kafelków.</p>';
        foreach ($list as $i => $m) {
            $m = (array)$m;
            $o .= '<div class="fsub" style="border:1px solid var(--line,#e2ddd5);border-radius:8px;padding:.6rem .8rem;margin:.5rem 0">'
                . '<div class="row2">'
                . $this->field('odw_m_typ_' . $i, 'Rodzaj (ikona)', $this->selectOpts('odw_m_typ[' . $i . ']', $typy, (string)($m['typ'] ?? 'www')), '', 'fld-short')
                . $this->field('odw_m_kol_' . $i, 'Kolejność', '<input id="odw_m_kol_' . $i . '" name="odw_m_kol[' . $i . ']" type="number" step="1" value="' . (($i + 1) * 10) . '" style="max-width:7em">', '', 'fld-short')
                . '</div><div class="row2">'
                . $this->field('odw_m_nazwa_' . $i, 'Nazwa', '<input id="odw_m_nazwa_' . $i . '" name="odw_m_nazwa[' . $i . ']" maxlength="80" value="' . $this->h((string)($m['nazwa'] ?? '')) . '">')
                . $this->field('odw_m_opis_' . $i, 'Opis', '<input id="odw_m_opis_' . $i . '" name="odw_m_opis[' . $i . ']" maxlength="160" value="' . $this->h((string)($m['opis'] ?? '')) . '">')
                . '</div>'
                . $this->field('odw_m_link_' . $i, 'Link', '<input id="odw_m_link_' . $i . '" name="odw_m_link[' . $i . ']" type="url" inputmode="url" placeholder="https://…" value="' . $this->h((string)($m['link'] ?? '')) . '">')
                . ($m ? '<label class="inline"><input type="checkbox" name="odw_m_usun[' . $i . ']" value="1"> Usuń ten kafelek</label>' : '')
                . '</div>';
        }
        return $o;
    }

    /** t493u: ciemny pas z adresem i mapą (strona Odwiedź nas). */
    private function odwAdresPola(array $O): string
    {
        $adr = str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string)($O['adres'] ?? ''));
        return $this->switchField('odw_pokaz_adres', 'Pokaż ten pas', ($O['pokaz_adres'] ?? true) !== false, '')
            . $this->field('odw_adres', 'Adres (każda linia osobno)', '<textarea id="odw_adres" name="odw_adres" rows="3">' . $this->h(strip_tags($adr)) . '</textarea>', 'Np. nazwa kościoła w pierwszej linii, ulica w drugiej. To jest tekst tylko tej strony – adres i godziny w nagłówku strony głównej oraz przycisk „Jak dojechać” ustawiasz w zakładce „Strona główna”.')
            . $this->field('odw_mapa', 'Mapa Google', '<input id="odw_mapa" name="odw_mapa" value="' . $this->h((string)($O['mapa'] ?? '')) . '">', 'W Mapach Google: Udostępnij → „Umieść mapę” → Kopiuj HTML i wklej tutaj (cały kod albo sam link). Puste = bez mapy.');
    }

    /** t490u: pola pasa „Zaproszenie pastora” (strona Odwiedź nas). */
    private function pastorPola(array $O, string $dir): string
    {
        $cur = (string)($O['pastor_zdjecie'] ?? '');
        $prev = '';
        if ($cur !== '' && is_file($dir . '/' . $cur)) {
            $rel = substr($dir, strlen($this->pagesRoot()) + 1);
            $prev = rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $rel . '/' . $cur)));
        }
        $styl = in_array($O['pastor_styl'] ?? '', ['wyciety', 'kolo'], true) ? $O['pastor_styl'] : 'wyciety';
        $o = '<input type="hidden" name="pastor_pole" value="1">';
        $o .= $this->field('pastor_plik', 'Zdjęcie pastora',
            '<div class="preview" data-img-preview style="background:repeating-conic-gradient(#ddd 0 25%,#f6f6f6 0 50%) 0 0/18px 18px">' . ($prev !== '' ? '<img src="' . $this->h($prev) . '" alt="Obecne zdjęcie pastora" style="max-height:260px;width:auto">' : '') . ($cur !== '' ? '<p class="hint">Obecne: <b>' . $this->h($cur) . '</b></p>' : '<p class="hint">Brak zdjęcia.</p>') . '</div>'
            . $this->imagePickerControl('pastor_plik', 'pastor_plik', ['accept' => 'image/png,image/webp,image/jpeg', 'galName' => 'pastor_galeria'])
            . ($cur !== '' ? '<label class="inline"><input type="checkbox" name="pastor_usun" value="1"> Usuń zdjęcie</label>' : ''),
            'Najlepiej wgraj PNG albo WEBP z przezroczystym tłem (sama postać, wycięta) – wtedy pastor „stoi” na dolnej krawędzi pasa obok cytatu. Zwykłe zdjęcie JPG z tłem wybierz raczej w stylu „w kółku”. Gotowe pliki są w Galerii (szukaj „pastor”).');
        $o .= $this->field('pastor_styl', 'Wygląd zdjęcia', $this->selectOpts('pastor_styl', ['wyciety' => 'Wycięta postać na całą wysokość pasa', 'kolo' => 'Małe zdjęcie w kółku (dawny wygląd)'], $styl), 'Na telefonie wycięta postać pokazuje się pod cytatem.', 'fld-short');
        $o .= $this->switchField('pastor_efekt', 'Cień i światło od góry', ($O['pastor_efekt'] ?? true) !== false, 'Miękki cień pod postacią i delikatna poświata nad głową. Działa przy wyciętej postaci.');
        $qs = ($O['pastor_cytat_styl'] ?? '') === 'klasyczny' ? 'klasyczny' : 'nowoczesny';
        $o .= $this->field('pastor_cytat_styl', 'Wygląd cytatu', $this->selectOpts('pastor_cytat_styl', ['nowoczesny' => 'Nowoczesny – prosty krój, kreska akcentowa', 'klasyczny' => 'Klasyczny – kursywa (dawny wygląd)'], $qs), 'Nowoczesny: większy, lekki tekst bez kursywy, cienka kreska po lewej i podpis z wyraźnym nazwiskiem. Klasyczny przywraca poprzedni wygląd.', 'fld-short');
        $o .= '<div class="row2">' . $this->field('pastor_osoba', 'Imię i nazwisko', '<input id="pastor_osoba" name="pastor_osoba" maxlength="80" value="' . $this->h((string)($O['pastor_osoba'] ?? '')) . '">')
            . $this->field('pastor_rola', 'Funkcja', '<input id="pastor_rola" name="pastor_rola" maxlength="80" value="' . $this->h((string)($O['pastor_rola'] ?? '')) . '">') . '</div>';
        $o .= $this->field('pastor_cytat', 'Zaproszenie (cytat)', '<textarea id="pastor_cytat" name="pastor_cytat" rows="4" maxlength="600">' . $this->h((string)($O['pastor_cytat'] ?? '')) . '</textarea>', 'Puste = pas się nie pokaże.');
        return $o;
    }

    /* ---------------------------- t537u: „Nagłówek wpisu” ---------------------------- */

    private function naglowekClass(): string
    {
        $c = '\\Grav\\Theme\\Schpulawska\\NaglowekWpisu';
        if (!class_exists($c)) {
            $f = GRAV_ROOT . '/user/themes/schpulawska/classes/NaglowekWpisu.php';
            if (is_file($f)) require_once $f;
        }
        return $c;
    }

    /** Karta „Nagłówek wpisu” w edycji aktualności. */
    private function naglowekWpisuFields(array $h, ?string $slug): string
    {
        $N = $this->naglowekClass();
        $f = ($slug && $slug !== '') ? $this->itemFile('aktualnosc', $slug) : null;
        $dir = $f ? dirname($f) : (string)($h['_dir'] ?? '');
        $tlo = $N::tlo($h['naglowek_tlo'] ?? '');
        $plik = basename((string)($h['naglowek_plik'] ?? ''));
        $plikUrl = ($plik !== '' && $dir !== '' && is_file($dir . '/' . $plik)) ? $this->plikStronyUrl($dir, $plik) : '';
        $film = trim((string)($h['naglowek_film'] ?? ''));
        $filmPlik = $N::jestPlikiemFilmu($film) ? basename($film) : '';
        $filmUrl = ($filmPlik !== '' && $dir !== '' && is_file($dir . '/' . $filmPlik)) ? $this->plikStronyUrl($dir, $filmPlik) : '';
        $yt = $filmPlik === '' ? $film : '';
        $wys = $N::wysokosc($h['naglowek_wysokosc'] ?? null);
        $przy = $N::przyciemnienie($h['naglowek_przyciemnienie'] ?? null);
        $kol = $N::kolor($h['naglowek_kolor'] ?? '');
        $poz = $N::pozycja($h['naglowek_pozycja'] ?? '');
        $lim = number_format($this->limitUploadu() / 1048576, 0, ',', '');

        $opt = function (string $name, string $v, string $cur, string $t, string $d) {
            return '<label class="ikon-opt"><input type="radio" name="' . $name . '" value="' . $v . '"' . ($cur === $v ? ' checked' : '') . '> <span><b>' . $this->h($t) . '</b><small>' . $this->h($d) . '</small></span></label>';
        };
        $o = '<input type="hidden" name="naglowek_form" value="1">';
        $o .= '<fieldset class="grp rodzaj-fld"><legend>Tło nagłówka</legend><div class="rodzaj-opts" data-nh-tlo-opts>'
            . $opt('naglowek_tlo', 'brak', $tlo, 'Brak', 'Jak dotąd: nagłówek na zwykłym tle strony.')
            . $opt('naglowek_tlo', 'grafika', $tlo, 'Grafika', 'Własne zdjęcie lub grafika za nagłówkiem – z dysku albo ze wspólnej galerii.')
            . $opt('naglowek_tlo', 'film', $tlo, 'Film', 'Film w tle, odtwarzany sam, w pętli i bez dźwięku – wgrany plik albo YouTube.')
            . '</div><p class="hint">Nagłówek to góra strony wpisu: ścieżka „Strona główna › …”, napis „Aktualności · data” (albo „Stałe inicjatywy”), tytuł i etykieta lokalizacji. Przy grafice lub filmie cały ten nagłówek leży na tle, na całą szerokość strony.</p></fieldset>';

        $o .= '<div data-nh-graf' . ($tlo === 'brak' ? ' hidden' : '') . '>'
            . '<div class="fld img"><label for="naglowek_plik"><span data-nh-lbl-g' . ($tlo === 'film' ? ' hidden' : '') . '>Grafika tła nagłówka</span><span data-nh-lbl-f' . ($tlo === 'film' ? '' : ' hidden') . '>Kadr zastępczy filmu (nieobowiązkowy)</span></label>'
            . '<div class="preview preview-sm" data-img-preview data-nh-prev>' . ($plikUrl !== '' ? '<img src="' . $this->h($plikUrl) . '" alt="Obecna grafika nagłówka">' : '<p class="hint">Brak grafiki.</p>') . ($plikUrl !== '' ? '<p class="hint">Obecna grafika: <b>' . $this->h($plik) . '</b></p>' : '') . '</div>'
            . $this->imagePickerControl('naglowek_plik', 'naglowek_plik', ['galName' => 'naglowek_galeria'])
            . '<p class="hint" data-nh-lbl-g' . ($tlo === 'film' ? ' hidden' : '') . '>Najlepiej szeroka grafika (np. 1920 × 800 px). Strona przycina ją do pasa, więc ważne elementy trzymaj bliżej środka.</p>'
            . '<p class="hint" data-nh-lbl-f' . ($tlo === 'film' ? '' : ' hidden') . '>Ten obrazek widać, zanim film się wczyta, oraz u osób, które w systemie wyłączyły animacje. Bez niego tło jest ciemne.</p>'
            . ($plikUrl !== '' ? '<label class="inline kt-del"><input type="checkbox" name="naglowek_usun_plik" value="1"> Usuń tę grafikę przy zapisie</label>' : '')
            . '</div></div>';

        $o .= '<div data-nh-film' . ($tlo === 'film' ? '' : ' hidden') . '>'
            . '<div class="fld"><label for="naglowek_film_plik">Film z dysku (MP4 albo WEBM)</label>'
            . ($filmUrl !== '' ? '<div class="preview preview-sm"><video src="' . $this->h($filmUrl) . '" muted loop playsinline controls preload="metadata" style="max-width:100%;max-height:220px"></video><p class="hint">Obecny film: <b>' . $this->h($filmPlik) . '</b></p></div>' : '')
            . '<div class="img-pick" data-img-pick><div class="img-pick-bar"><label class="btn small ghost img-pick-upload"><input id="naglowek_film_plik" name="naglowek_film_plik" type="file" accept="video/mp4,video/webm,.mp4,.webm" class="sr-file"><span>Wgraj film z dysku</span></label>'
            . '<span class="img-pick-name" data-file-name aria-live="polite">Nie wybrano pliku</span></div></div>'
            . '<p class="hint">Krótki film (kilka–kilkanaście sekund) w pętli wygląda najlepiej. Limit serwera to ok. ' . $lim . ' MB. Dźwięk jest zawsze wyciszony.</p></div>'
            . $this->field('naglowek_film', 'albo link do filmu na YouTube', '<input id="naglowek_film" name="naglowek_film" type="url" inputmode="url" maxlength="300" placeholder="https://www.youtube.com/watch?v=…" value="' . $this->h($yt) . '">', 'Wklej adres filmu z YouTube. Film gra w tle bez dźwięku, w pętli i bez przycisków. Nowy plik z dysku ma pierwszeństwo przed linkiem.')
            . (($filmUrl !== '' || $yt !== '') ? '<label class="inline kt-del"><input type="checkbox" name="naglowek_usun_film" value="1"> Usuń film przy zapisie</label>' : '')
            . '</div>';

        $o .= '<div data-nh-ust' . ($tlo === 'brak' ? ' hidden' : '') . '>'
            . '<div class="fld"><label for="naglowek_wysokosc">Wysokość sekcji</label><label class="kt-op"><input id="naglowek_wysokosc" type="range" min="200" max="700" step="10" name="naglowek_wysokosc" value="' . $wys . '" data-nh-out="px" aria-label="Wysokość nagłówka w pikselach"> <output>' . $wys . ' px</output></label>'
            . '<p class="hint">Od 200 do 700 px. Na telefonie sekcja nie będzie wyższa niż ok. 80% ekranu.</p></div>'
            . '<div class="fld"><label for="naglowek_przyciemnienie">Przyciemnienie / rozjaśnienie tła</label><label class="kt-op"><input id="naglowek_przyciemnienie" type="range" min="-80" max="80" step="5" name="naglowek_przyciemnienie" value="' . $przy . '" data-nh-out="przy" aria-label="Przyciemnienie lub rozjaśnienie tła"> <output>' . $this->h($this->przyOpis($przy)) . '</output></label>'
            . '<p class="hint">W prawo tło ciemnieje (dla jasnych napisów), w lewo jaśnieje (dla ciemnych napisów). Ustaw tak, żeby napisy były dobrze czytelne w podglądzie.</p></div>';
        $o .= '<fieldset class="grp rodzaj-fld"><legend>Kolor napisów</legend><div class="chip-opts" role="radiogroup" data-nh-kolor>';
        foreach (['auto' => 'Automatyczny', 'jasny' => 'Jasny', 'ciemny' => 'Ciemny', 'wlasny' => 'Własny'] as $k => $l) {
            $o .= '<label class="chip-opt"><input type="radio" name="naglowek_kolor" value="' . $k . '"' . ($kol === $k ? ' checked' : '') . '> ' . $l . '</label>';
        }
        $o .= '</div><p class="hint">Automatyczny dobiera jasne albo ciemne napisy do grafiki i przyciemnienia. Dotyczy ścieżki, napisu „Aktualności”, tytułu i etykiety lokalizacji.</p></fieldset>';
        $o .= '<div data-nh-hex' . ($kol === 'wlasny' ? '' : ' hidden') . '>' . $this->kolorField('naglowek_kolor_hex', 'naglowek_kolor_hex_brak', (string)($h['naglowek_kolor_hex'] ?? ''), false, '#ffffff') . '</div>';
        $o .= '<fieldset class="grp rodzaj-fld"><legend>Położenie napisów</legend><div class="chip-opts" role="radiogroup">'
            . '<label class="chip-opt"><input type="radio" name="naglowek_pozycja" value="dol"' . ($poz === 'dol' ? ' checked' : '') . '> Na dole po lewej</label>'
            . '<label class="chip-opt"><input type="radio" name="naglowek_pozycja" value="srodek"' . ($poz === 'srodek' ? ' checked' : '') . '> Na środku</label>'
            . '</div></fieldset>';
        $o .= '</div>';
        return $o;
    }

    private function przyOpis(int $p): string
    {
        return $p > 0 ? 'przyciemnienie ' . $p . '%' : ($p < 0 ? 'rozjaśnienie ' . (-$p) . '%' : 'bez zmian');
    }

    /** Zapis karty „Nagłówek wpisu” (tylko gdy formularz ją zawierał). */
    private function zapiszNaglowekWpisu(array &$nh, string $dir, array &$errors): void
    {
        if (empty($_POST['naglowek_form'])) return;
        $N = $this->naglowekClass();
        $tlo = $N::tlo($_POST['naglowek_tlo'] ?? '');
        if ($tlo === 'brak') unset($nh['naglowek_tlo']); else $nh['naglowek_tlo'] = $tlo;

        // grafika / kadr zastępczy
        $stary = basename((string)($nh['naglowek_plik'] ?? ''));
        try {
            $n = $this->upload('naglowek_plik', $dir);
            if ($n === '') $n = $this->copyFromGallery((string)($_POST['naglowek_galeria'] ?? ''), $dir);
        } catch (\DomainException $e) { $errors[] = 'Nagłówek wpisu – grafika: ' . $e->getMessage(); $n = ''; }
        if ($n !== '') {
            if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', $n)) { $errors[] = 'Nagłówek wpisu: grafika musi być plikiem JPG, PNG albo WEBP.'; }
            else {
                if (strpos($n, 'naglowek-') !== 0) {
                    $nn = 'naglowek-' . $n;
                    if (@rename($dir . '/' . $n, $dir . '/' . $nn)) { try { Redakcja::chron($this->grav, $dir . '/' . $nn); } catch (\Throwable $e) {} $n = $nn; }
                }
                $nh['naglowek_plik'] = $n;
            }
        } elseif (!empty($_POST['naglowek_usun_plik'])) {
            unset($nh['naglowek_plik']);
        }

        // film: nowy plik, link YouTube, usunięcie albo bez zmian
        $staryFilm = trim((string)($nh['naglowek_film'] ?? ''));
        $vf = $_FILES['naglowek_film_plik'] ?? null;
        $ytIn = trim((string)($_POST['naglowek_film'] ?? ''));
        if ($vf && (int)($vf['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $err = $this->zapiszFilmNaglowka($vf, $dir);
            if (is_array($err)) $errors[] = 'Nagłówek wpisu – film: ' . $err['blad'];
            else $nh['naglowek_film'] = $err;
        } elseif (!empty($_POST['naglowek_usun_film'])) {
            unset($nh['naglowek_film']);
        } elseif ($ytIn !== '') {
            if ($N::youtubeId($ytIn) === '') $errors[] = 'Nagłówek wpisu: to nie wygląda na adres filmu z YouTube, np. https://www.youtube.com/watch?v=…';
            else $nh['naglowek_film'] = mb_substr($ytIn, 0, 300);
        } elseif ($staryFilm !== '' && !$N::jestPlikiemFilmu($staryFilm)) {
            unset($nh['naglowek_film']); // wyczyszczony link
        }

        $w = $_POST['naglowek_wysokosc'] ?? '';
        if ($w !== '' && is_numeric($w)) $nh['naglowek_wysokosc'] = $N::wysokosc($w);
        $p = $_POST['naglowek_przyciemnienie'] ?? '';
        if ($p !== '' && is_numeric($p)) $nh['naglowek_przyciemnienie'] = $N::przyciemnienie($p);
        $k = $N::kolor($_POST['naglowek_kolor'] ?? '');
        if ($k === 'auto') unset($nh['naglowek_kolor']); else $nh['naglowek_kolor'] = $k;
        $hex = trim((string)($_POST['naglowek_kolor_hex'] ?? ''));
        $hx = '';
        if (class_exists('\\Grav\\Theme\\Schpulawska\\Wyroznienie')) $hx = \Grav\Theme\Schpulawska\Wyroznienie::hex($hex);
        if ($k === 'wlasny') {
            if ($hex !== '' && $hx === '') $errors[] = 'Nagłówek wpisu: własny kolor napisów ma zły format. Wybierz go z palety albo wpisz jako #rrggbb.';
            elseif ($hx !== '') $nh['naglowek_kolor_hex'] = $hx;
        }
        $poz = $N::pozycja($_POST['naglowek_pozycja'] ?? '');
        if ($poz === 'dol') unset($nh['naglowek_pozycja']); else $nh['naglowek_pozycja'] = $poz;

        if ($tlo === 'grafika' && empty($nh['naglowek_plik'])) $errors[] = 'Nagłówek wpisu: wybrałeś tło „Grafika”, ale nie ma grafiki. Wgraj ją albo wybierz z galerii (albo ustaw tło „Brak”).';
        if ($tlo === 'film' && empty($nh['naglowek_film']) && empty($nh['naglowek_plik'])) $errors[] = 'Nagłówek wpisu: wybrałeś tło „Film”, ale nie ma filmu. Wgraj plik MP4/WEBM albo wklej link z YouTube (albo ustaw tło „Brak”).';
    }

    /** Zapis wgranego filmu tła. Zwraca nazwę pliku albo ['blad' => …]. */
    private function zapiszFilmNaglowka(array $f, string $dir)
    {
        $max = (int)$this->config->get('plugins.panel.max_mb', 12);
        $limB = $this->limitUploadu();
        if ($limB > 0) $max = min($max > 0 ? $max : 12, (int)floor($limB / 1048576) ?: $max);
        $err = (int)($f['error'] ?? 0);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)($f['size'] ?? 0) > $max * 1048576) {
            return ['blad' => 'plik „' . (string)($f['name'] ?? '') . '” jest za duży (limit ok. ' . $max . ' MB). Zmniejsz film albo użyj linku z YouTube.'];
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) return ['blad' => 'nie udało się wgrać pliku. Spróbuj jeszcze raz.'];
        $head = (string)@file_get_contents((string)$f['tmp_name'], false, null, 0, 16);
        $ext = '';
        if (substr($head, 4, 4) === 'ftyp') $ext = 'mp4';
        elseif (substr($head, 0, 4) === "\x1A\x45\xDF\xA3") $ext = 'webm';
        if ($ext === '' || !preg_match('/\.(mp4|webm|m4v)$/i', (string)$f['name'])) return ['blad' => 'to nie jest film MP4 ani WEBM.'];
        if ($ext === 'mp4' && preg_match('/\.webm$/i', (string)$f['name'])) return ['blad' => 'rozszerzenie pliku nie zgadza się z jego zawartością.'];
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $name = 'naglowek-film-' . $this->slugify(pathinfo((string)$f['name'], PATHINFO_FILENAME)) . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.' . $ext;
        if (!move_uploaded_file((string)$f['tmp_name'], $dir . '/' . $name)) return ['blad' => 'nie udało się zapisać filmu na serwerze.'];
        @chmod($dir . '/' . $name, 0644);
        try { Redakcja::chron($this->grav, $dir . '/' . $name); } catch (\Throwable $e) {}
        return $name;
    }
    private function imageField($cur, string $type, array $h, string $label = 'Zdjęcie', string $hint = '', string $usunLabel = ''): string
    {
        $cur = is_array($cur) ? (string)reset($cur) : (string)$cur;
        $prev = '';
        if ($cur !== '' && !empty($h['_dir']) && is_file($h['_dir'] . '/' . $cur)) {
            $rel = substr($h['_dir'], strlen($this->pagesRoot()) + 1);
            $prev = rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $rel . '/' . $cur)));
        }
        $o = '<div class="fld img"><label for="zdjecie">' . $this->h($label) . '</label>';
        $o .= '<div class="preview" id="preview" data-img-preview>' . ($prev !== '' ? '<img src="' . $this->h($prev) . '" alt="Obecne zdjęcie">' : '') . ($cur !== '' ? '<p class="hint">Obecne zdjęcie: <b>' . $this->h($cur) . '</b></p>' : '<p class="hint">Brak zdjęcia.</p>') . '</div>';
        $o .= $this->imagePickerControl('zdjecie', 'zdjecie', ['galName' => 'galeria_plik']);
        $o .= '<p class="hint">' . ($hint !== '' ? $hint : 'Wgraj zdjęcie z dysku (JPG, PNG, WEBP) albo wybierz gotowe ze wspólnej galerii. Duże zdjęcia strona sama zmniejszy.') . '</p>';
        if ($cur !== '') $o .= '<label class="inline"><input type="checkbox" name="usun_zdjecie" value="1"> ' . $this->h($usunLabel !== '' ? $usunLabel : 'Usuń obecne zdjęcie') . '</label>';
        return $o . '</div>';
    }
    /* ---------------------------- kazania ---------------------------- */

    private function sermonChoice(): void
    {
        $b = $this->h($this->base());
        $o = '<div class="tiles two">'
            . '<a class="tile t1" href="' . $b . '/dodaj/seria"><span class="ic">＋</span><b>Nowa seria</b><small>Wklej link do playlisty YouTube – nauczania pojawią się same</small></a>'
            . '<a class="tile t2" href="' . $b . '/kazanie"><span class="ic">▶</span><b>Nauczanie do istniejącej serii</b><small>Gdy chcesz dopisać kaznodzieję, tekst biblijny albo film spoza playlisty</small></a></div>';
        $o .= '<section class="card kaz-sync-card" style="margin-top:1.2rem"><h2>Opisy kazań z YouTube i Spotify</h2>'
            . '<p class="hint">Opisy kazań pobierają się automatycznie przy zaciąganiu z YouTube i Spotify (gdy kazanie nie ma własnego opisu). Jeśli dopisałeś opis na YouTube lub Spotify później, kliknij poniżej, żeby dociągnąć go od razu.</p>'
            . '<form method="post" action="' . $b . '/kazania/dociagnij-opisy" style="margin-top:.75rem">' . $this->tok()
            . '<button class="btn primary" type="submit">Dociągnij opisy z YouTube i Spotify</button></form></section>';
        $o .= '<section class="card" style="margin-top:1.2rem"><h2>Tytuły kazań i serii</h2>'
            . '<p class="hint">Tytuły rozpoznają się same z YouTube i Spotify (zamiast „Nabożeństwo niedzielne, data” pokazuje się tytuł kazania). Tutaj możesz poprawić tytuł kazania, numer części albo nazwę serii.</p>'
            . '<a class="btn primary" style="margin-top:.75rem" href="' . $b . '/kazania/tytuly">Popraw tytuły</a></section>';
        $o .= $this->odtwarzaczCard();
        $o .= $this->geminiCard();
        $series = $this->items('seria');
        if ($series) {
            $o .= '<section class="card" style="margin-top:1.2rem"><h2>Serie nauczań</h2><p class="hint">Kliknij serię, aby edytować jej ustawienia, listę wpisanych nauczań albo dociągnąć opisy tylko dla tej serii.</p><ul class="list">';
            foreach (array_slice($series, 0, 12) as $s) {
                $o .= '<li><a href="' . $b . '/edytuj/seria/' . rawurlencode($s['slug']) . '"><b>' . $this->h($s['tytul']) . '</b> <small>' . $this->h($s['opis']) . '</small></a></li>';
            }
            $o .= '</ul></section>';
        }
        $this->render('Kazania i serie nauczań', $o);
    }

    /** Korekty tytułów kazań i nazw serii (user/data/redakcja/kazania-korekty.json). */
    private function sermonTitles(string $method): void
    {
        $this->wyroznienieKlasy();
        $T = \Grav\Theme\Schpulawska\Tresci::class;
        if (!class_exists($T)) $this->redirect('/kazania', 'Nie udało się wczytać kazań.');
        $K = $T::korekty();
        $all = [];
        foreach (['mokotow', 'ursynow'] as $loc) foreach ($T::serie($loc, false, true) as $s) $all[$s['id']] = $s;
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $this->redirect('/kazania/tytuly', 'Formularz wygasł – zapisz jeszcze raz.');
            $przywroc = (string)($_POST['przywroc'] ?? '');
            $kaz = (array)($K['kazania'] ?? []); $ser = (array)($K['serie'] ?? []);
            foreach ($all as $id => $s) {
                $v = trim((string)($_POST['s'][$id] ?? ''));
                if ($przywroc === 'seria:' . $id || $v === '' || $v === $s['titleAuto']) unset($ser[$id]); else $ser[$id] = $v;
                foreach ($s['sermons'] as $x) {
                    $key = $T::kluczKazania($id, $x);
                    $in = (array)($_POST['k'][md5($key)] ?? null);
                    if (!$in) continue;
                    $t = trim((string)($in['t'] ?? '')); $n = (int)($in['n'] ?? 0);
                    $cz = max(0, (int)($in['cz'] ?? 0));
                    $d = trim((string)($in['d'] ?? '')); if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || $d === (string)($x['dateAuto'] ?? '')) $d = '';
                    if ($t === (string)($x['titleAuto'] ?? '')) $t = '';
                    if ($n === (int)($x['nAuto'] ?? 0)) $n = 0;
                    if ($przywroc === md5($key) || ($t === '' && $n <= 0 && $d === '' && $cz <= 0)) unset($kaz[$key]);
                    else $kaz[$key] = array_filter(['tytul' => $t, 'nr' => $n > 0 ? $n : null, 'data' => $d, 'czesc' => $cz > 0 ? $cz : null], fn($q) => $q !== '' && $q !== null);
                }
            }
            $ok = $T::zapiszKorekty(['kazania' => $kaz, 'serie' => $ser]);
            $this->clearAllCache();
            $this->redirect('/kazania/tytuly', $ok ? ($przywroc !== '' ? 'Przywrócono automatyczny tytuł.' : 'Zapisano tytuły.') : 'Nie udało się zapisać.');
        }
        uasort($all, fn($a, $b) => strcmp((string)($b['latest']['date'] ?? ''), (string)($a['latest']['date'] ?? '')));
        $o = '<form method="post" action="' . $this->h($this->base()) . '/kazania/tytuly">' . $this->tok()
            . '<p class="hint">W polach jest już tytuł wykryty z YouTube/Spotify – popraw go bezpośrednio (np. dopisz lub usuń fragment), a zmieniona wersja zastąpi go na całej stronie (karty, nauczanie, seria, archiwum, odtwarzacz). Tytuł zgodny z „Wykryto” albo puste pole = tytuł automatyczny, który sam się zaktualizuje po zmianie na YouTube. Data zostaje bez zmian.</p>'
            . '<p class="hint"><b>Numer części w serii</b>: Puste = numer liczony automatycznie z dat kazań w serii (najstarsze kazanie = cz. 1). Wpisz numer, żeby go zmienić. Nad tytułem kazania i na plakietce przy miniaturze pokazuje się „nazwa serii · cz. N”. „Część” obok to numer techniczny kazania (kolejka odtwarzacza i adresy), nie zmienia plakietki.</p>';
        $i = 0;
        foreach ($all as $id => $s) {
            $sk = $K['serie'][$id] ?? '';
            $poj = ($s['kind'] ?? '') === 'pojedyncze';
            $o .= '<details class="card tyt-ser" style="margin-top:1rem"' . ($i++ < 3 ? ' open' : '') . '><summary><b>' . $this->h($s['title']) . '</b> <small>(' . count($s['sermons']) . ')</small>' . ($sk !== '' ? ' <span class="kaz-badge has">poprawiona</span>' : '') . '</summary>';
            if (!$poj) $o .= '<label style="display:block;margin:.7rem 0">Nazwa serii<input type="text" name="s[' . $this->h($id) . ']" value="' . $this->h($sk !== '' ? $sk : $s['titleAuto']) . '" placeholder="' . $this->h($s['titleAuto']) . '"></label>'
                . '<small class="hint">Wykryto: ' . $this->h($s['titleAuto']) . '</small>' . ($sk !== '' ? ' <button class="btn ghost sm" name="przywroc" value="seria:' . $this->h($id) . '">Przywróć automatyczną</button>' : '');
            $o .= '<ul class="kaz-list">';
            foreach (array_reverse($s['sermons']) as $x) {
                $h5 = md5($T::kluczKazania($id, $x));
                $kk = $K['kazania'][$T::kluczKazania($id, $x)] ?? [];
                $kt = (string)($kk['tytul'] ?? ''); $kn = (int)($kk['nr'] ?? 0); $kd = (string)($kk['data'] ?? ''); $kcz = (int)($kk['czesc'] ?? 0);
                $dA = (string)($x['dateAuto'] ?? '');
                $o .= '<li class="kaz-item" style="display:grid;grid-template-columns:1fr 10rem' . ($poj ? '' : ' 5.5rem 7rem') . ' auto;gap:.5rem;align-items:end">'
                    . '<label>Tytuł kazania<input type="text" name="k[' . $h5 . '][t]" value="' . $this->h($kt !== '' ? $kt : (string)($x['titleAuto'] ?? '')) . '" placeholder="' . $this->h((string)($x['titleAuto'] ?? '')) . '"><small class="hint">Wykryto: ' . $this->h((string)($x['titleAuto'] ?? '')) . '</small></label>'
                    . '<label>Data nabożeństwa<input type="date" name="k[' . $h5 . '][d]" value="' . $this->h($kd !== '' ? $kd : $dA) . '"><small class="hint">Wykryto: ' . $this->h($dA !== '' ? $this->plDate($dA) : '—') . (!empty($x['datePub']) ? ' (film wrzucony ' . $this->h($this->plDate((string)$x['datePub'])) . ')' : '') . '</small></label>'
                    . ($poj ? '<input type="hidden" name="k[' . $h5 . '][n]" value="0">' : '<label>Część<input type="number" min="0" name="k[' . $h5 . '][n]" value="' . ($kn ?: '') . '" placeholder="' . (int)($x['nAuto'] ?? 0) . '"></label>')
                    . ($poj ? '' : '<label>Numer części w serii<input type="number" min="1" name="k[' . $h5 . '][cz]" value="' . ($kcz ?: '') . '" placeholder="' . (int)($x['czescAuto'] ?? 0) . '"><small class="hint">' . ($kcz ? 'Ręcznie: cz. ' . $kcz . ' · ' : 'Teraz: ') . 'automatycznie cz. ' . (int)($x['czescAuto'] ?? 0) . '</small></label>')
                    . (($kt !== '' || $kn || $kd !== '' || $kcz) ? '<button class="btn ghost sm" name="przywroc" value="' . $h5 . '">Przywróć automatyczny</button>' : '<span></span>')
                    . '</li>';
            }
            $o .= '</ul></details>';
        }
        $o .= '<div style="position:sticky;bottom:0;padding:.8rem 0;background:inherit"><button class="btn primary" type="submit">Zapisz tytuły</button></div></form>';
        $this->render('Tytuły kazań i serii', $o);
    }

    /** Karta listy ręcznie wpisanych nauczań i dociągania opisów pod formularzem edycji serii. */
    private function seriaKazaniaCard(string $slug, array $h): string
    {
        $b = $this->h($this->base());
        $ks = array_values((array)($h['kazania'] ?? []));
        $T = \Grav\Theme\Schpulawska\Tresci::class;
        $wsz = null;
        if (class_exists($T)) foreach (['mokotow', 'ursynow'] as $loc) { foreach ($T::serie($loc, false, true) as $sx) if ($sx['id'] === $slug) { $wsz = $sx; break 2; } }
        $o = '<section class="fcard" id="karta-nauczania" style="margin-top:1.2rem;--fc:#7a6a9e"><div class="fcard-h"><span class="fcard-ic" aria-hidden="true">▶</span><div><h2>Nauczania i opisy</h2><p class="fcard-sub">Edytuj wpisane nauczania tej serii albo dociągnij opisy z YouTube i Spotify (np. gdy opis został dopisany później).</p></div></div><div class="fcard-b">';
        $o .= '<div class="kaz-bar" style="display:flex;flex-wrap:wrap;gap:.6rem;align-items:center;margin-bottom:1rem">'
            . '<button class="btn primary" type="submit" formaction="' . $b . '/kazania/dociagnij-opisy" formmethod="post" formnovalidate name="seria" value="' . $this->h($slug) . '">Dociągnij opisy z YouTube i Spotify</button>'
            . '<a class="btn ghost" href="' . $b . '/kazanie?seria=' . rawurlencode($slug) . '">＋ Dodaj nauczanie do tej serii</a></div>';
        if (!$ks) {
            $o .= '<p class="hint">W tej serii nie ma ręcznie wpisanych nauczań (pokazywane są filmy pobrane automatycznie z playlisty YouTube).</p>';
        } else {
            $o .= '<ul class="kaz-list">';
            foreach ($ks as $i => $k) {
                $k = (array)$k;
                $nr = (int)($k['nr'] ?? ($i + 1));
                $hasOpis = trim((string)($k['opis'] ?? '')) !== '';
                $meta = array_filter([(string)($k['kaznodzieja'] ?? ''), !empty($k['data']) ? $this->plDate((string)$k['data']) : '']);
                $o .= '<li class="kaz-item"><div class="kaz-info"><b>#' . $nr . ' ' . $this->h((string)($k['tytul'] ?? '(bez tytułu)')) . '</b>'
                    . ($meta ? '<small>' . $this->h(implode(' · ', $meta)) . '</small>' : '')
                    . '<span class="kaz-badge ' . ($hasOpis ? 'has' : 'no') . '">' . ($hasOpis ? 'ma opis' : 'brak opisu – pobierze się z YT/Spotify') . '</span></div>'
                    . '<a class="btn ghost sm" href="' . $b . '/edytuj/kazanie/' . rawurlencode($slug) . '/' . $nr . '">Edytuj</a></li>';
            }
            $o .= '</ul>';
        }
        if ($wsz && ($wsz['kind'] ?? '') !== 'pojedyncze') {
            $lst = $wsz['sermons'];
            usort($lst, fn($a, $b) => ((int)($a['czesc'] ?? 0) <=> (int)($b['czesc'] ?? 0)) ?: strcmp((string)$a['date'], (string)$b['date']));
            $o .= '<h3 style="margin:1.2rem 0 .4rem">Wszystkie nauczania w serii z numerem części</h3><p class="hint">Numer liczy się automatycznie z dat kazań (najstarsze = cz. 1). Kazania pobrane z YouTube: numer zmienisz w <a href="' . $b . '/kazania/tytuly">Popraw tytuły</a> (pole „Numer części w serii”). Kazania wpisane ręcznie: w ich edycji.</p><ul class="kaz-list">';
            foreach ($lst as $e) {
                $o .= '<li class="kaz-item"><div class="kaz-info"><b>cz. ' . (int)($e['czesc'] ?? 0) . ' · ' . $this->h((string)$e['title']) . '</b><small>' . $this->h(implode(' · ', array_filter([(string)($e['preacher'] ?? ''), (string)($e['dateText'] ?? '')]))) . (!empty($e['czescReczna']) ? ' · numer wpisany ręcznie (automatycznie cz. ' . (int)($e['czescAuto'] ?? 0) . ')' : '') . '</small></div></li>';
            }
            $o .= '</ul>';
        }
        return $o . '</div></section>';
    }

    private function addSermon(string $method): void
    {
        $series = $this->items('seria');
        $errors = [];
        $in = fn($k) => trim((string)($_POST[$k] ?? ''));
        $preSeria = $method === 'POST' ? $in('seria') : trim((string)($_GET['seria'] ?? ''));
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Zapisz jeszcze raz.';
            $file = $this->itemFile('seria', $in('seria'));
            if (!$file) $errors[] = 'Wybierz serię z listy.';
            if ($in('tytul') === '') $errors[] = 'Wpisz tytuł nauczania.';
            $link = $in('link');
            if ($link !== '' && !preg_match('~^https://~', $link)) $errors[] = 'Link do filmu musi zaczynać się od https:// – skopiuj go z YouTube („Udostępnij” → „Kopiuj”).';
            $d = $in('data');
            if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $errors[] = 'Wybierz datę z kalendarza.';
            if (!$errors) {
                [$h, $c] = $this->readMd($file);
                $opis = $in('opis');
                $autoNote = '';
                if ($opis === '' && ($link !== '' || $in('tytul') !== '')) {
                    $this->wyroznienieKlasy();
                    if (class_exists(\Grav\Theme\Schpulawska\Tresci::class)) {
                        $res = \Grav\Theme\Schpulawska\Tresci::pobierzOpisKazania($link, $in('tytul'), (string)($h['title'] ?? ''), true);
                        if (!empty($res['opis'])) {
                            $opis = (string)$res['opis'];
                            $autoNote = ' Opis pobrano automatycznie z ' . ($res['zrodlo'] === 'spotify' ? 'Spotify' : 'YouTube') . '.';
                        }
                    }
                }
                $k = array_values((array)($h['kazania'] ?? []));
                $nr = 0; foreach ($k as $x) $nr = max($nr, (int)($x['nr'] ?? 0));
                $k[] = array_filter(['tytul' => $in('tytul'), 'kaznodzieja' => $in('kaznodzieja'), 'data' => $d, 'link' => $link, 'fragment' => $in('fragment'), 'opis' => $opis, 'nr' => $nr + 1, 'dodal' => $this->user->username], fn($x) => $x !== '' && $x !== null);
                $h['kazania'] = $k;
                $this->writeMd($file, $h, $c);
                $this->poZapisie('kazanie', '', 'Dodano nauczanie „' . $in('tytul') . '” do serii „' . ($h['title'] ?? '') . '”.' . $autoNote);
            }
        }
        $opt = '<select id="seria" name="seria" required><option value="">— wybierz serię —</option>';
        foreach ($series as $s) $opt .= '<option value="' . $this->h($s['slug']) . '"' . ($preSeria === $s['slug'] ? ' selected' : '') . '>' . $this->h($s['tytul'] . ' (' . $s['opis'] . ')') . '</option>';
        $opt .= '</select>';
        if ($errors && $this->chceAjax()) $this->bladJson($errors);
        $b = $this->h($this->base());
        $o = '<form method="post" class="card form form-cards" novalidate>' . $this->tok();
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $o .= $this->formToc([['nauczanie', 'Nauczanie']]);
        $fetchBtn = '<div class="kaz-fetch-row"><button type="button" class="btn ghost sm" data-fetch-opis="' . $b . '/kazanie/opis">Pobierz opis z YouTube / Spotify</button><span class="hint" data-fetch-status></span></div>';
        $o .= $this->formCard('nauczanie', 'Nowe nauczanie', 'Dodaj jedno nauczanie do wybranej serii.', '#7a6a9e',
            $this->field('seria', 'Seria', $opt, 'Nie ma serii na liście? Najpierw dodaj nową serię.')
            . $this->field('tytul', 'Tytuł nauczania', '<input id="tytul" name="tytul" required value="' . $this->h($in('tytul')) . '">')
            . $this->field('kaznodzieja', 'Kaznodzieja', '<input id="kaznodzieja" name="kaznodzieja" placeholder="np. Pastor Zbyszek Tarkowski" value="' . $this->h($in('kaznodzieja')) . '">')
            . $this->field('data', 'Data nauczania', '<input id="data" name="data" type="date" value="' . $this->h($in('data') ?: date('Y-m-d')) . '">', '', 'fld-short')
            . $this->field('link', 'Link do filmu na YouTube', '<input id="link" name="link" type="url" inputmode="url" placeholder="https://www.youtube.com/watch?v=…" value="' . $this->h($in('link')) . '">', 'Jeśli film jest już na playliście serii, wklej ten sam link – strona połączy dane.')
            . $this->field('fragment', 'Tekst biblijny (nieobowiązkowy)', '<input id="fragment" name="fragment" placeholder="np. Rz 8,1-11" value="' . $this->h($in('fragment')) . '">', '', 'fld-short')
            . $this->emojiField('opis', 'Opis nauczania (nieobowiązkowy)', $in('opis'), 'Zostaw puste, żeby przy zapisie automatycznie pobrać opis z YouTube lub Spotify.', 5)
            . $fetchBtn, '▶');
        $o .= $this->saveBar('Dodaj nauczanie', $this->base() . '/kazania') . '</form>';
        $this->render('Nauczanie do istniejącej serii', $o);
    }

    /** Edycja ręcznie wpisanego nauczania w serii (w tym ręczne lub automatyczne pobranie opisu z YT/Spotify). */
    /** [numer automatyczny, numer pokazywany teraz] dla ręcznie wpisanego kazania serii; '' gdy nie da się ustalić. */
    private function czescKazania(string $slug, array $k): array
    {
        $T = \Grav\Theme\Schpulawska\Tresci::class;
        if (!class_exists($T)) return ['', ''];
        $vid = '';
        if (preg_match('~(?:v=|youtu\.be/|/embed/|/live/|/shorts/)([A-Za-z0-9_-]{11})~', (string)($k['link'] ?? ''), $m)) $vid = $m[1];
        elseif (strlen((string)($k['youtube'] ?? '')) === 11) $vid = (string)$k['youtube'];
        foreach (['mokotow', 'ursynow'] as $loc) foreach ($T::serie($loc, false, true) as $s) {
            if ($s['id'] !== $slug) continue;
            foreach ($s['sermons'] as $e) {
                $hit = $vid !== '' ? ((string)($e['video'] ?? '') === $vid) : (trim((string)$e['title']) === trim((string)($k['tytul'] ?? '')));
                if ($hit) return [(string)(int)($e['czescAuto'] ?? 0) ?: '', (string)(int)($e['czesc'] ?? 0) ?: ''];
            }
        }
        return ['', ''];
    }

    private function editSermon(string $slug, int $nr, string $method): void
    {
        $file = $this->itemFile('seria', $slug);
        if (!$file) $this->redirect('/kazania', 'Nie znaleziono takiej serii.');
        [$h, $c] = $this->readMd($file);
        $ks = array_values((array)($h['kazania'] ?? []));
        $idx = null;
        foreach ($ks as $i => $x) {
            if ((int)(((array)$x)['nr'] ?? ($i + 1)) === $nr) { $idx = $i; break; }
        }
        if ($idx === null) $this->redirect('/edytuj/seria/' . rawurlencode($slug), 'Nie znaleziono tego nauczania w serii.');
        $cur = (array)$ks[$idx];
        $errors = [];
        $in = fn($k) => trim((string)($_POST[$k] ?? ''));
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Zapisz jeszcze raz.';
            if ($in('tytul') === '') $errors[] = 'Wpisz tytuł nauczania.';
            $link = $in('link');
            if ($link !== '' && !preg_match('~^https://~', $link)) $errors[] = 'Link do filmu musi zaczynać się od https://.';
            $d = $in('data');
            if ($d !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) $errors[] = 'Wybierz datę z kalendarza.';
            if (!$errors) {
                $cur['tytul'] = $in('tytul');
                if ($in('kaznodzieja') !== '') $cur['kaznodzieja'] = $in('kaznodzieja'); else unset($cur['kaznodzieja']);
                if ($d !== '') $cur['data'] = $d; else unset($cur['data']);
                if ($link !== '') {
                    $cur['link'] = $link;
                    if (preg_match('~(?:v=|youtu\.be/|/embed/|/live/|/shorts/)([A-Za-z0-9_-]{11})~', $link, $m)) $cur['youtube'] = $m[1];
                } else { unset($cur['link'], $cur['youtube']); }
                if ($in('fragment') !== '') $cur['fragment'] = $in('fragment'); else unset($cur['fragment']);
                if ($in('opis') !== '') $cur['opis'] = $in('opis'); else unset($cur['opis']);
                $cz = $in('czesc');
                if ($cz !== '' && (!ctype_digit($cz) || (int)$cz < 1)) { $errors[] = 'Numer części w serii musi być liczbą od 1 albo pusty.'; }
                elseif ($cz !== '') $cur['czesc'] = (int)$cz; else unset($cur['czesc']);
                $ks[$idx] = $cur;
                if (!$errors) { $h['kazania'] = $ks; $this->writeMd($file, $h, $c); }
                if (!$errors) $this->poZapisie('seria', $slug, 'Zapisano zmiany w nauczaniu „' . $cur['tytul'] . '”.', '/edytuj/seria/' . rawurlencode($slug));
            }
        }
        $v = fn($k, $def = '') => $this->h($method === 'POST' ? $in($k) : (string)($cur[$k] ?? $def));
        if ($errors && $this->chceAjax()) $this->bladJson($errors);
        $b = $this->h($this->base());
        $o = '<form method="post" class="card form form-cards" novalidate>' . $this->tok()
            . '<input type="hidden" id="seria" value="' . $this->h($slug) . '">';
        [$czAuto, $czTeraz] = $this->czescKazania($slug, $cur);
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $fetchBtn = '<div class="kaz-fetch-row"><button type="button" class="btn ghost sm" data-fetch-opis="' . $b . '/kazanie/opis">Pobierz opis z YouTube / Spotify</button><span class="hint" data-fetch-status></span></div>';
        $o .= $this->formCard('nauczanie', 'Edycja nauczania #' . $nr, 'Seria: ' . (string)($h['title'] ?? $slug), '#7a6a9e',
            $this->field('tytul', 'Tytuł nauczania', '<input id="tytul" name="tytul" required value="' . $v('tytul') . '">')
            . $this->field('kaznodzieja', 'Kaznodzieja', '<input id="kaznodzieja" name="kaznodzieja" value="' . $v('kaznodzieja') . '">')
            . $this->field('data', 'Data nauczania', '<input id="data" name="data" type="date" value="' . $v('data') . '">', '', 'fld-short')
            . $this->field('link', 'Link do filmu na YouTube', '<input id="link" name="link" type="url" inputmode="url" value="' . $v('link') . '">')
            . $this->field('fragment', 'Tekst biblijny (nieobowiązkowy)', '<input id="fragment" name="fragment" value="' . $v('fragment') . '">', '', 'fld-short')
. $this->field('czesc', 'Numer części w serii', '<input id="czesc" name="czesc" type="number" min="1" step="1" inputmode="numeric" value="' . $v('czesc') . '" placeholder="' . $this->h($czAuto !== '' ? (string)$czAuto : '') . '">', 'Puste = numer liczony automatycznie z dat kazań w serii (najstarsze kazanie = cz. 1).' . ($czTeraz !== '' ? ' Teraz na stronie: cz. ' . $czTeraz . ($czAuto !== '' && $czTeraz !== (string)$czAuto ? ' (automatycznie byłoby cz. ' . $czAuto . ')' : ' (automatycznie)') . '.' : ''), 'fld-short')
            . $this->emojiField('opis', 'Opis nauczania', $method === 'POST' ? $in('opis') : (string)($cur['opis'] ?? ''), 'Kliknij poniżej, aby dociągnąć aktualny opis z YouTube lub Spotify. Puste pole pozwala stronie wyświetlać opis pobrany automatycznie.', 6)
            . $fetchBtn, '▶');
        $o .= $this->saveBar('Zapisz zmiany', $this->base() . '/edytuj/seria/' . rawurlencode($slug)) . '</form>';
        $o .= '<section class="fcard del-ev" style="margin-top:1.2rem"><h2 class="del-ev-h">Usuń to nauczanie</h2><p class="hint">Usuwa ręczny wpis tego nauczania z serii „' . $this->h((string)($h['title'] ?? $slug)) . '”.</p>'
            . '<form method="post" action="' . $b . '/usun/kazanie/' . rawurlencode($slug) . '/' . $nr . '" onsubmit="return confirm(&quot;Usunąć to nauczanie z serii?&quot;)">' . $this->tok()
            . '<button class="btn danger" type="submit">Usuń nauczanie</button></form></section>';
        $this->render('Edycja nauczania', $o);
    }

    private function deleteSermon(string $slug, int $nr, string $method): void
    {
        if ($method !== 'POST' || !$this->checkCsrf()) $this->redirect('/edytuj/seria/' . rawurlencode($slug), 'Nie udało się usunąć nauczania – spróbuj jeszcze raz.');
        $file = $this->itemFile('seria', $slug);
        if (!$file) $this->redirect('/kazania', 'Nie znaleziono takiej serii.');
        [$h, $c] = $this->readMd($file);
        $ks = array_values((array)($h['kazania'] ?? []));
        $new = []; $removed = '';
        foreach ($ks as $i => $x) {
            if ((int)(((array)$x)['nr'] ?? ($i + 1)) === $nr) { $removed = (string)(((array)$x)['tytul'] ?? '#' . $nr); continue; }
            $new[] = $x;
        }
        $h['kazania'] = $new;
        $this->writeMd($file, $h, $c);
        $this->redirect('/edytuj/seria/' . rawurlencode($slug), 'Usunięto nauczanie „' . $removed . '”.');
    }

    /** AJAX: pobiera świeży opis pojedynczego kazania z YouTube albo Spotify/Anchor RSS. */
    private function fetchSermonDescAjax(string $method): void
    {
        header('Content-Type: application/json; charset=utf-8');
        if ($method !== 'POST' || !$this->checkCsrf()) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'blad' => 'Odśwież stronę i spróbuj jeszcze raz.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $link = trim((string)($_POST['link'] ?? ''));
        $tytul = trim((string)($_POST['tytul'] ?? ''));
        $slug = trim((string)($_POST['seria'] ?? ''));
        $stitle = '';
        if ($slug !== '' && ($file = $this->itemFile('seria', $slug))) {
            [$h] = $this->readMd($file);
            $stitle = (string)($h['title'] ?? '');
        }
        $this->wyroznienieKlasy();
        $res = class_exists(\Grav\Theme\Schpulawska\Tresci::class)
            ? \Grav\Theme\Schpulawska\Tresci::pobierzOpisKazania($link, $tytul, $stitle, true)
            : ['opis' => '', 'zrodlo' => ''];
        echo json_encode(['ok' => true, 'opis' => $res['opis'] ?? '', 'zrodlo' => $res['zrodlo'] ?? ''], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** POST: odświeża cache opisów z YouTube i Spotify oraz uzupełnia puste opisy w ręcznie wpisanych kazaniach. */
    private function refreshSermonDescriptions(string $method): void
    {
        $slug = trim((string)($_POST['seria'] ?? ''));
        $back = $slug !== '' ? '/edytuj/seria/' . rawurlencode($slug) : '/kazania';
        if ($method !== 'POST' || !$this->checkCsrf()) $this->redirect($back, 'Formularz wygasł – kliknij jeszcze raz.');
        $this->wyroznienieKlasy();
        if (!class_exists(\Grav\Theme\Schpulawska\Tresci::class)) $this->redirect($back, 'Nie udało się uruchomić pobierania opisów.');
        $stats = \Grav\Theme\Schpulawska\Tresci::odswiezOpisyKazan($slug !== '' ? $slug : null);
        // Uzupełnij też puste pola opis w ręcznie wpisanych kazaniach (bez nadpisywania ręcznych opisów) – z już odświeżonego cache
        $filled = 0;
        $files = $slug !== '' ? array_filter([$this->itemFile('seria', $slug)]) : (glob($this->typeDir('seria') . '/*/seria-kazan.md') ?: []);
        foreach ($files as $f) {
            [$h, $c] = $this->readMd($f);
            $ks = array_values((array)($h['kazania'] ?? []));
            $changed = false;
            foreach ($ks as &$k) {
                $k = (array)$k;
                if (trim((string)($k['opis'] ?? '')) !== '') continue;
                $link = (string)($k['link'] ?? ($k['youtube'] ?? ''));
                $res = \Grav\Theme\Schpulawska\Tresci::pobierzOpisKazania($link, (string)($k['tytul'] ?? ''), (string)($h['title'] ?? ''), false);
                if (!empty($res['opis'])) {
                    $k['opis'] = $res['opis'];
                    $changed = true;
                    $filled++;
                }
            }
            unset($k);
            if ($changed) {
                $h['kazania'] = $ks;
                $this->writeMd($f, $h, $c);
            }
        }
        $this->clearAllCache('standard');
        $msg = 'Odświeżono opisy z YouTube i Spotify (sprawdzono ' . (int)$stats['filmy'] . ' filmów i ' . (int)$stats['podcast'] . ' odcinków podcastu'
            . ($filled > 0 ? '; uzupełniono opis w ' . $filled . ' wpisanych nauczaniach' : '') . ').';
        $this->redirect($back, $msg);
    }

    /* ---------------------------- usuwanie ---------------------------- */

    private function deleteItem(string $type, string $slug, string $method): void
    {
        $file = $this->itemFile($type, $slug);
        if (!$file) $this->redirect('', '');
        [$h, $c] = $this->readMd($file);
        if (!$this->mozeUsunacWpis($type, $h)) {
            $this->redirect('', 'Możesz usuwać tylko swoje wpisy. Ten wpis może usunąć opiekun strony.');
        }
        if ($method === 'POST' && $this->checkCsrf()) {
            try { Historia::zapisz($this->grav, $this->user, 'usuniecie', $file, [$h, $c], null); } catch (\Throwable $e) {}
            $kosz = $this->grav['locator']->findResource('user://data', true) . '/panel-kosz';
            if (!is_dir($kosz)) @mkdir($kosz, 0755, true);
            $dst = $kosz . '/' . date('Ymd-His') . '-' . $type . '-' . $slug;
            Redakcja::usun($this->grav, dirname($file));
            if (!@rename(dirname($file), $dst)) throw new \RuntimeException('kosz');
            @touch(dirname(dirname($file)));
            if ($type === 'wydarzenie') $this->redirect('', 'Usunięto „' . ($h['title'] ?? $slug) . '”. Gdyby to była pomyłka, wydarzenie można przywrócić z „Kosza wydarzeń” na liście wpisów.');
            $this->redirect('', 'Usunięto „' . ($h['title'] ?? $slug) . '”. Gdyby to była pomyłka, opiekun strony może go przywrócić.');
        }
        $b = $this->h($this->base());
        $this->render('Usunąć ten wpis?', '<form method="post" class="card">' . $this->tok() . '<p class="lead">Czy na pewno usunąć <b>„' . $this->h((string)($h['title'] ?? $slug)) . '”</b>? Wpis zniknie ze strony.</p><div class="actions"><button class="btn big danger" type="submit">Tak, usuń</button><a class="btn ghost big" href="' . $b . '">Nie, wróć</a></div></form>');
    }


    /** Karta „Automatyczne transkrypcje (Gemini)” na stronie /panel/kazania. */
    /** t481u/t484u: ustawienia odtwarzacza kazań (user/data/redakcja/odtwarzacz.json; wstecznie zgodne). */
    private function odtwarzaczPlik(): string
    {
        return rtrim((string)$this->grav['locator']->findResource('user://data', true), '/') . '/redakcja/odtwarzacz.json';
    }

    private function odtwarzaczCard(): string
    {
        $b = $this->h($this->base());
        $c = json_decode((string)@file_get_contents($this->odtwarzaczPlik()), true) ?: [];
        $on = ($c['dzwiek_przewijania'] ?? true) !== false;
        $vol = (int)round(100 * (float)($c['glosnosc_przewijania'] ?? 0.6));
        $tempo = (int)($c['tempo_przewijania'] ?? 5);
        if (!in_array($tempo, [3, 5, 8], true)) $tempo = 5;
        $opts = '';
        foreach ([3 => '3× (spokojne)', 5 => '5× (domyślne)', 8 => '8× (bardzo szybkie)'] as $k => $lbl) {
            $opts .= '<option value="' . $k . '"' . ($tempo === $k ? ' selected' : '') . '>' . $this->h($lbl) . '</option>';
        }
        return '<section class="card kaz-sync-card" id="odtwarzacz" style="margin-top:1.2rem"><h2>Odtwarzacz kazań</h2>'
            . '<form method="post" action="' . $b . '/kazania/odtwarzacz-ustawienia">' . $this->tok()
            . $this->switchField('odt_dzwiek', 'Słychać kazanie podczas przewijania', $on, 'Przy przyciskach −10 / +10 przez ok. 0,6 s słychać przeskakiwany fragment kazania w przyspieszonym tempie i z podwyższonym tonem (jak przewijanie taśmy z głowicą). Przy przeciąganiu suwaka tempo i głośność zależą od prędkości ruchu. Gdy przeglądarka nie pozwala na podgląd, przewijanie odbywa się po cichu.')
            . $this->field('odt_glosnosc', 'Głośność podglądu przewijania', '<div style="display:flex;align-items:center;gap:.8rem;max-width:420px"><input id="odt_glosnosc" name="odt_glosnosc" type="range" min="0" max="100" step="5" value="' . $vol . '" style="flex:1" oninput="document.getElementById(\'odt_gl_out\').textContent=this.value+\'%\'"><output id="odt_gl_out" style="min-width:3.2em;font-weight:600">' . $vol . '%</output></div>', 'Domyślnie 60%. 0% = wyciszone. Uwaga: na iPhonie (iOS Safari) głośność podglądu zależy od głośności telefonu.')
            . $this->field('odt_tempo', 'Tempo podglądu przy ±10 s', '<select id="odt_tempo" name="odt_tempo">' . $opts . '</select>', 'Firefox i Safari (także iOS) automatycznie ograniczają tempo do 4×, bo wyższe wartości potrafią tam wyciszać dźwięk.')
            . '<div class="form-act"><button class="btn" type="submit">Zapisz ustawienia odtwarzacza</button></div></form></section>';
    }

    private function saveOdtwarzacz(string $method): void
    {
        if ($method !== 'POST') { $this->redirect('/kazania'); return; }
        $this->checkCsrf();
        $f = $this->odtwarzaczPlik();
        $c = json_decode((string)@file_get_contents($f), true) ?: [];
        $c['dzwiek_przewijania'] = !empty($_POST['odt_dzwiek']);
        $c['glosnosc_przewijania'] = max(0, min(100, (int)($_POST['odt_glosnosc'] ?? 60))) / 100;
        $t = (int)($_POST['odt_tempo'] ?? 5);
        $c['tempo_przewijania'] = in_array($t, [3, 5, 8], true) ? $t : 5;
        if (!is_dir(dirname($f))) @mkdir(dirname($f), 0755, true);
        @file_put_contents($f, json_encode($c, JSON_PRETTY_PRINT), LOCK_EX);
        $this->clearAllCache();
        $this->redirect('/kazania', 'Zapisano ustawienia odtwarzacza kazań.');
    }

    private function geminiCard(): string
    {
        $b = $this->h($this->base());
        $tg = TranskrypcjeGemini::fromGrav();
        $cfg = $tg->wczytajConfig();
        $stat = $tg->statystyka();
        $brak = $tg->znajdzBrakujace(30);
        $log = $tg->wczytajLog();
        $maKlucz = $cfg['api_key'] !== '';
        $maska = $maKlucz ? ('…' . substr($cfg['api_key'], -4)) : '';

        $o = '<section class="card kaz-sync-card" id="transkrypcje-gemini" style="margin-top:1.2rem"><h2>Automatyczne transkrypcje (Gemini)</h2>'
            . '<p class="hint">Generuje pełną transkrypcję <b>PL</b> (ze znacznikami czasu) bezpośrednio z publicznego linku YouTube przez Gemini API, a potem tłumaczy ją na wybrane języki – domyślnie <b>EN (English)</b> i <b>RU (Русский)</b>. Pliki trafiają do <code>user/data/transkrypcje/</code>. W odtwarzaczu, w panelu „Transkrypcja”, pojawia się wtedy wybór języka: Polski, English, Русский. Wyszukiwarka na stronie Nauczanie szuka we wszystkich językach.</p>'
            . '<p class="hint" style="margin-top:.4rem"><b>Pokrycie:</b> ' . (int)$stat['ma'] . ' z ' . (int)$stat['razem'] . ' kazań z YouTube ma transkrypcję PL'
            . ($stat['brakuje'] > 0 ? ' (brakuje ' . (int)$stat['brakuje'] . ')' : ' (komplet)') . '.</p>';
        $tlStat = (array)($stat['tlumaczenia'] ?? []);
        $tlCz = [];
        foreach (['en' => 'EN', 'ru' => 'RU', 'uk' => 'UK', 'be' => 'BE'] as $kod => $skr) {
            if (in_array($kod, $cfg['tlumacz_jezyki'], true) || !empty($tlStat[$kod])) $tlCz[] = $skr . ': ' . (int)($tlStat[$kod] ?? 0) . ' z ' . (int)$stat['ma'];
        }
        if ($tlCz) $o .= '<p class="hint" style="margin-top:.25rem"><b>Tłumaczenia</b> (kazań z transkrypcją PL): ' . implode(' · ', $tlCz) . '.</p>';

        if (is_array($log)) {
            $st = ($log['status'] ?? '') === 'ok';
            $o .= '<p class="hint" style="margin-top:.35rem"><b>Ostatnie uruchomienie:</b> ' . $this->h((string)($log['data'] ?? ''))
                . ' · film <code>' . $this->h((string)($log['video'] ?? '')) . '</code> · '
                . $this->h(strtoupper((string)($log['jezyk'] ?? 'pl'))) . ' · '
                . ($st
                    ? 'OK (' . (int)($log['zdania'] ?? 0) . ' zdań, ' . $this->h((string)($log['czas_s'] ?? '0')) . ' s)'
                    : 'błąd: ' . $this->h((string)($log['blad'] ?? 'nieznany')))
                . '</p>';
        }

        // Formularz ustawień
        $o .= '<form method="post" action="' . $b . '/kazania/transkrypcje-ustawienia" style="margin-top:.9rem;padding-top:.9rem;border-top:1px solid var(--line,#e2ddd5)">' . $this->tok();
        $keyHint = $maKlucz
            ? 'Status: zapisany (' . $this->h($maska) . '). Zostaw pole puste, aby zachować obecny klucz, albo wklej nowy, aby go nadpisać.'
            : 'Wklej klucz z Google AI Studio (zapisywany poza repozytorium w <code>user/data/redakcja/</code>).';
        $o .= $this->field('gem_api_key', 'Klucz API Gemini', '<input id="gem_api_key" name="gem_api_key" type="password" autocomplete="new-password" placeholder="' . ($maKlucz ? 'Zapisany (' . $this->h($maska) . ') – wpisz nowy, aby zmienić' : 'Wklej klucz AIza…') . '">', $keyHint);
        if ($maKlucz) {
            $o .= '<label style="display:inline-flex;align-items:center;gap:.45rem;font-size:.9rem;margin:-.35rem 0 .75rem;cursor:pointer"><input type="checkbox" name="gem_usun_klucz" value="1"> Usuń zapisany klucz API</label>';
        }
        $o .= $this->field('gem_model', 'Model Gemini', $this->selectOpts('gem_model', TranskrypcjeGemini::MODELE, $cfg['model']), 'Model domyślny (Flash Lite) jest najszybszy i najtańszy.');
        $o .= $this->switchField('gem_wlaczone', 'Włącz automatyczne transkrypcje PL + EN + RU w CRON OVH', !empty($cfg['wlaczone']), 'Gdy włączone, zadanie CRON w OVH przy każdym uruchomieniu (zalecane co godzinę) robi transkrypcję PL najnowszego kazania, któremu jej brakuje, i tłumaczy ją na zaznaczone poniżej języki. Przy okazji uzupełnia brakujące tłumaczenia starszych kazań, które mają już tekst PL (do 4 tłumaczeń na uruchomienie, od najnowszych). Gdy wyłączone, CRON nic nie robi; przycisk „Wygeneruj teraz” poniżej działa zawsze.');
        $tlHtml = '<div style="display:flex;flex-wrap:wrap;gap:.9rem;margin-top:.25rem">';
        foreach (TranskrypcjeGemini::TLUMACZENIA as $code => $lbl) {
            $chk = in_array($code, $cfg['tlumacz_jezyki'], true) ? ' checked' : '';
            $tlHtml .= '<label style="display:inline-flex;align-items:center;gap:.4rem;cursor:pointer"><input type="checkbox" name="gem_tlumacz[]" value="' . $this->h($code) . '"' . $chk . '> ' . $this->h($lbl) . '</label>';
        }
        $tlHtml .= '</div>';
        $o .= $this->field('gem_tlumacz', 'Tłumaczenia transkrypcji (zalecane: English + Русский)', $tlHtml, 'Zaznaczone języki są tłumaczone z polskiego tekstu z zachowaniem tych samych czasów zdań. Domyślnie zaznaczone są English (EN) i Русский (RU). Ukraiński i białoruski są dostępne dodatkowo. Odznaczenie wszystkich języków wyłącza tłumaczenia – zostaje tylko PL.');
        $bledy = $tg->ostatnieBledy(3);
        if ($bledy) {
            $o .= '<p class="hint" style="margin-top:.4rem"><b>Ostatnie błędy</b> (dziennik <code>user/data/redakcja/transkrypcje-gemini-bledy.log</code>):</p><ul class="hint" style="margin:.2rem 0 0 1.1rem">';
            foreach ($bledy as $bl) $o .= '<li>' . $this->h($bl) . '</li>';
            $o .= '</ul>';
        }
        $o .= '<button class="btn ghost" type="submit" style="margin-top:.4rem">Zapisz ustawienia transkrypcji</button></form>';

        // Formularz generowania od ręki
        $o .= '<form method="post" action="' . $b . '/kazania/transkrypcje-generuj" style="margin-top:1rem;padding-top:.9rem;border-top:1px solid var(--line,#e2ddd5)">' . $this->tok();
        $opts = '';
        if ($brak) {
            $first = $brak[0];
            $opts .= '<option value="">Najnowsze brakujące: ' . $this->h($first['title'] ?: $first['video']) . ($first['date'] ? ' (' . $this->h($first['date']) . ')' : '') . '</option>';
            foreach ($brak as $k) {
                $opts .= '<option value="' . $this->h($k['video']) . '">[brak] ' . $this->h($k['title'] ?: $k['video']) . ($k['date'] ? ' · ' . $this->h($k['date']) : '') . ' (' . $this->h($k['video']) . ')</option>';
            }
        } else {
            $opts .= '<option value="">Brak brakujących kazań – wybierz film do odświeżenia</option>';
        }
        $recent = array_slice($tg->wszystkieKazaniaYT(), 0, 10);
        if ($recent) {
            $opts .= '<optgroup label="Ostatnie 10 kazań z YouTube (odśwież / przetłumacz)">';
            foreach ($recent as $k) {
                $opts .= '<option value="' . $this->h($k['video']) . '">' . $this->h($k['title'] ?: $k['video']) . ($k['date'] ? ' · ' . $this->h($k['date']) : '') . ' (' . $this->h($k['video']) . ')</option>';
            }
            $opts .= '</optgroup>';
        }
        $o .= $this->field('gem_video', 'Kazanie do transkrypcji', '<select id="gem_video" name="gem_video">' . $opts . '</select>', 'Generuje transkrypcję PL (jeśli jej brak) i brakujące tłumaczenia w zaznaczonych językach (domyślnie EN i RU). Uruchamia się w tle (nie blokuje panelu ani serwera) – odśwież stronę za ok. 2–4 minuty, żeby zobaczyć wynik w statusie powyżej.');
        $o .= '<button class="btn primary" type="submit"' . (!$maKlucz ? ' disabled title="Najpierw zapisz klucz API Gemini powyżej"' : '') . '>Wygeneruj teraz transkrypcję PL + tłumaczenia</button></form>';

        $o .= '<div class="hint" style="margin-top:1rem;padding:.7rem .9rem;background:rgba(0,0,0,.035);border-radius:6px"><b>CRON w panelu OVH</b> (Hosting → zakładka Cron → Utwórz zadanie):<br>Polecenie: <code>www/user/plugins/panel/cron-transkrypcje.php</code><br>Język: <b>PHP 8.4</b> · Częstotliwość: <b>co godzinę</b> (tryb zaawansowany: <code>0 * * * *</code>)<br>Jedno uruchomienie = transkrypcja PL 1 najnowszego brakującego kazania + do 4 brakujących tłumaczeń (EN, RU) od najnowszych kazań. Zadanie działa tylko przy włączonym przełączniku powyżej i zapisanym kluczu API.</div>';
        $o .= '</section>';
        return $o;
    }

    /** POST: zapis ustawień modułu transkrypcji Gemini w user/data/redakcja/transkrypcje-gemini.json. */
    private function saveGeminiSettings(string $method): void
    {
        if ($method !== 'POST') { $this->redirect('/kazania'); return; }
        $this->checkCsrf();
        $tg = TranskrypcjeGemini::fromGrav();
        $cfg = $tg->wczytajConfig();
        $newKey = trim((string)($_POST['gem_api_key'] ?? ''));
        if (!empty($_POST['gem_usun_klucz'])) {
            $cfg['api_key'] = '';
        } elseif ($newKey !== '') {
            $cfg['api_key'] = $newKey;
        }
        $mod = trim((string)($_POST['gem_model'] ?? TranskrypcjeGemini::DEFAULT_MODEL));
        $cfg['model'] = isset(TranskrypcjeGemini::MODELE[$mod]) ? $mod : TranskrypcjeGemini::DEFAULT_MODEL;
        $cfg['wlaczone'] = !empty($_POST['gem_wlaczone']);
        $cfg['tlumacz_jezyki'] = array_values(array_intersect(array_keys(TranskrypcjeGemini::TLUMACZENIA), array_map('strval', (array)($_POST['gem_tlumacz'] ?? []))));
        $tg->zapiszConfig($cfg);
        $this->redirect('/kazania', 'Zapisano ustawienia automatycznych transkrypcji Gemini.');
    }

    /** POST: generuje transkrypcję PL (i opcjonalnie wybrane tłumaczenia) dla najnowszego brakującego albo wybranego filmu. */
    private function runGeminiTranscription(string $method): void
    {
        if ($method !== 'POST') { $this->redirect('/kazania'); return; }
        $this->checkCsrf();
        @set_time_limit(240);
        $tg = TranskrypcjeGemini::fromGrav();
        $cfg = $tg->wczytajConfig();
        if ($tg->kluczApi($cfg) === '') {
            $this->redirect('/kazania', 'Najpierw zapisz klucz API Gemini w ustawieniach transkrypcji.');
            return;
        }
        $vid = trim((string)($_POST['gem_video'] ?? ''));
        if ($vid === '') {
            $brak = $tg->znajdzBrakujace(1);
            if (!$brak) { $this->redirect('/kazania', 'Wszystkie kazania z YouTube mają już transkrypcję PL.'); return; }
            $vid = $brak[0]['video'];
        }
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $vid)) {
            $this->redirect('/kazania', 'Nieprawidłowy identyfikator filmu YouTube.');
            return;
        }
        // Uruchom w tle przez PHP CLI (nie blokuje procesów PHP podczas prezentacji / ruchu na stronie)
        $script = __DIR__ . '/cron-transkrypcje.php';
        $phpBin = '';
        if (function_exists('exec') && is_file($script)) {
            foreach ([PHP_BINARY, '/usr/local/php8.3/bin/php', '/usr/local/php8.2/bin/php', '/usr/bin/php'] as $cand) {
                if ($cand && !str_contains($cand, 'fpm') && !str_contains($cand, 'cgi') && is_executable($cand)) { $phpBin = $cand; break; }
            }
        }
        if ($phpBin !== '') {
            $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($script) . ' --force --od-nowa --video=' . escapeshellarg($vid) . ' > /dev/null 2>&1 &';
            @exec($cmd);
            $this->redirect('/kazania', 'Uruchomiono generowanie transkrypcji w tle dla ' . $vid . ' – odśwież stronę za ok. 1–2 minuty, żeby zobaczyć wynik w statusie.');
            return;
        }
        // Zapas gdy exec() jest zablokowane: jeśli dostępny fastcgi_finish_request(), oddaj przeglądarce odpowiedź od razu
        $work = function () use ($tg, $cfg, $vid) {
            return $tg->zBlokada(function () use ($tg, $cfg, $vid) {
                $r = $tg->generujPL($vid);
                if (!$r['ok']) return ['ok' => false, 'msg' => 'Błąd generowania transkrypcji dla ' . $vid . ': ' . $r['blad']];
                $tlOk = [];
                foreach ((array)($cfg['tlumacz_jezyki'] ?? []) as $lang) {
                    $rt = $tg->tlumacz($vid, $lang);
                    if ($rt['ok']) $tlOk[] = strtoupper($lang);
                }
                $extra = $tlOk ? ' + tłumaczenia: ' . implode(', ', $tlOk) : '';
                return ['ok' => true, 'msg' => 'Wygenerowano transkrypcję PL dla ' . $vid . ' (' . $r['akapity'] . ' akapitów, ' . $r['zdania'] . ' zdań, ' . $r['czas_s'] . ' s)' . $extra . '.'];
            });
        };
        if (function_exists('fastcgi_finish_request')) {
            @ignore_user_abort(true);
            $this->flash('Uruchomiono generowanie transkrypcji w tle dla ' . $vid . ' – odśwież stronę za ok. 1–2 minuty, żeby zobaczyć wynik.');
            header('Location: ' . $this->base() . '/kazania', true, 303);
            header('Content-Length: 0');
            if (function_exists('session_write_close')) @session_write_close();
            fastcgi_finish_request();
            $work();
            exit;
        }
        $res = $work();
        $this->redirect('/kazania', (string)($res['msg'] ?? ($res['blad'] ?? 'Zakończono.')));
    }

    /* ---------------------------- strona główna lokalizacji ---------------------------- */

    /** Lokalizacje (z panel.yaml → lokalizacje), które mają plik lokalizacja.md: [nazwa => ścieżka pliku]. */
    private function homeFiles(): array
    {
        $out = [];
        $root = $this->pagesRoot();
        foreach ((array)$this->config->get('plugins.panel.lokalizacje', ['/mokotow']) as $route) {
            $name = trim((string)$route, '/');
            foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
                if (preg_replace('/^\d+\./', '', basename($d)) === $name && is_file($d . '/lokalizacja.md')) $out[$name] = $d . '/lokalizacja.md';
            }
        }
        return $out;
    }

    /** Prosty Markdown (akapity, **pogrubienie**, *kursywa*, [tekst](adres)) → HTML do edytora; stary tekst Poradni był w Markdownie. */
    private function mdLite(string $md): string
    {
        $out = [];
        foreach (preg_split('/\R{2,}/', trim($md)) ?: [] as $para) {
            $t = $this->h(trim($para));
            $t = preg_replace('/\*\*(.+?)\*\*/s', '<strong>$1</strong>', $t);
            $t = preg_replace('/(?<![\w*])\*(?!\s)(.+?)(?<!\s)\*(?![\w*])/s', '<em>$1</em>', $t);
            $t = preg_replace('/\[([^\]]+)\]\(([^)\s]+)\)/', '<a href="$2">$1</a>', $t);
            $out[] = '<p>' . preg_replace('/\R/', '<br>', $t) . '</p>';
        }
        return Sanitizer::clean(implode("\n\n", $out));
    }

    private function editHome(string $name, string $method): void
    {
        $files = $this->homeFiles();
        if (!$files) $this->redirect('', '');
        if ($name === '' && count($files) > 1) {
            $b = $this->h($this->base());
            $o = '<p class="lead">Której strony głównej dotyczy zmiana?</p><div class="tiles two">';
            foreach (array_keys($files) as $i => $n) $o .= '<a class="tile t' . ($i % 4 + 1) . '" href="' . $b . '/strona-glowna/' . $this->h($n) . '"><span class="ic">⌂</span><b>' . $this->h(['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'][$n] ?? ucfirst($n)) . '</b><small>Strona główna lokalizacji</small></a>';
            $this->render('Strona główna', $o . '</div>');
            return;
        }
        if ($name === '') $name = (string)array_key_first($files);
        if (!isset($files[$name])) $this->redirect('strona-glowna', '');
        $file = $files[$name];
        $label = ['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'][$name] ?? ucfirst($name);
        [$h, $content] = $this->readMd($file);
        $errors = [];
        $in = fn(string $k, int $max = 200) => mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST[$k] ?? '')))), 0, $max);
        // t328: pola wielowierszowe – zachowaj złamania linii (Shift+Enter), resztę białych znaków scal
        $ml = function (string $k, int $max = 200) {
            $v = strip_tags((string)($_POST[$k] ?? ''));
            $v = str_replace(["\r\n", "\r"], "\n", $v);
            $v = preg_replace('/[^\S\n]+/u', ' ', $v);
            $v = preg_replace('/ *\n */', "\n", $v);
            $v = preg_replace('/\n{3,}/', "\n\n", $v);
            return mb_substr(trim($v), 0, $max);
        };
        $flag = fn(string $k) => !empty($_POST[$k]);
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Zapisz jeszcze raz – Twoje wpisy są zachowane.';
            $H = (array)($h['hero'] ?? []);
            $H['plakietka'] = $in('hero_plakietka', 40);
            $H['tytul'] = $in('hero_tytul', 80);
            $H['tytul_wyrozniony'] = $in('hero_tytul_wyrozniony', 60);
            $H['opis'] = $ml('hero_opis', 400);
            $H['przycisk_dojazd'] = $in('hero_przycisk_dojazd', 40);
            // audyt 12/2026: zestawy napisów hero (okazje), migracja w locie ze starego napis.l1/l2
            if (isset($_POST['zs']) && class_exists(\Grav\Theme\Schpulawska\HeroZestawy::class)) {
                $HZ = \Grav\Theme\Schpulawska\HeroZestawy::class;
                $LOKd = (array)($h['lokalizacja'] ?? []);
                [$zs, $akt] = $HZ::zPost($_POST, $H, $LOKd);
                foreach ((array)$_POST['zs'] as $i => $zp) {
                    if (!is_array($zp) || !empty($zp['usun'])) continue;
                    try {
                        $gf = $this->uploadOne(isset($_FILES['zs_grafika']['name'][$i]) ? ['name' => $_FILES['zs_grafika']['name'][$i], 'type' => $_FILES['zs_grafika']['type'][$i], 'tmp_name' => $_FILES['zs_grafika']['tmp_name'][$i], 'error' => $_FILES['zs_grafika']['error'][$i], 'size' => $_FILES['zs_grafika']['size'][$i]] : null, dirname($file));
                        if ($gf === '') $gf = $this->copyFromGallery((string)($_POST['zs_galeria'][$i] ?? ''), dirname($file));
                    } catch (\DomainException $e) { $errors[] = $e->getMessage(); $gf = ''; }
                    if ($gf !== '') foreach ($zs as &$zz) if ($zz['id'] === (string)($zp['id'] ?? '')) { $zz['grafika'] = $gf; $zz['grafika_wl'] = true; } unset($zz);
                }
                $akcja = (string)($_POST['zs_akcja'] ?? '');
                if (preg_match('/^dup:(\d+)$/', $akcja, $m) && isset($zs[(int)$m[1]])) { $c = $zs[(int)$m[1]]; $c['id'] = ''; $c['nazwa'] = $c['nazwa'] . ' (kopia)'; $c['od'] = $c['do'] = ''; $zs[] = $HZ::zestaw($c, count($zs)); }
                if (preg_match('/^linia:(\d+)$/', $akcja, $m) && isset($zs[(int)$m[1]]) && count($zs[(int)$m[1]]['linie']) < 6) $zs[(int)$m[1]]['linie'][] = $HZ::linia(['tekst' => 'Nowa linia']);
                if (preg_match('/^szablon:([a-z-]+)$/', $akcja, $m)) { $sz = $HZ::szablony((string)($LOKd['godzina'] ?? '10:00'), (string)($LOKd['dzien'] ?? 'Niedziela')); if (isset($sz[$m[1]])) { $c = $sz[$m[1]]; $ids = array_column($zs, 'id'); if (in_array($c['id'], $ids, true)) $c['id'] = ''; $zs[] = $HZ::zestaw($c, count($zs)); } }
                $H['zestawy'] = $zs;
                $ids = array_column($zs, 'id');
                $H['zestaw_aktywny'] = in_array($akt, $ids, true) ? $akt : ($ids[0] ?? '');
                unset($H['napis']);
                if ($akcja !== '') $this->zsPoAkcji = true;
            }
            foreach (['pokaz_plakietka', 'pokaz_opis', 'pokaz_ogladaj', 'pokaz_dojazd', 'pokaz_odwiedz', 'pokaz_fakty'] as $pk) $H[$pk] = $flag('hero_' . $pk);
            $H['odwiedz_tekst'] = $in('hero_odwiedz_tekst', 40);
            $H['odwiedz_link'] = $in('hero_odwiedz_link', 300);
            $H['ogladaj_tekst'] = $in('hero_ogladaj_tekst', 40);
            if (array_key_exists('hero_ogladaj_puls', $_POST)) $H['ogladaj_puls'] = $flag('hero_ogladaj_puls'); // t429u
            $H['ogladaj_link'] = $in('hero_ogladaj_link', 300);
            $H['dojazd_link'] = $in('hero_dojazd_link', 300);
            foreach (['ogladaj_styl', 'dojazd_styl', 'odwiedz_styl'] as $sk) { $sv = (string)($_POST['hero_' . $sk] ?? ''); $H[$sk] = in_array($sv, ['brand', 'ghost'], true) ? $sv : ''; }
            foreach (['ogladaj_link', 'dojazd_link', 'odwiedz_link'] as $lk) if (preg_match('/^\s*(javascript|data|vbscript):/i', $H[$lk])) $H[$lk] = '';
            $H['zdjecie_opis'] = $in('hero_zdjecie_opis', 160);
            foreach (array_keys((array)($H['fakty'] ?? [])) as $i) {
                $H['fakty'][$i]['tytul'] = $in('fakt_tytul_' . $i, 80);
                $H['fakty'][$i]['opis'] = $in('fakt_opis_' . $i, 120);
                if (array_key_exists('fakt_ikona_' . $i, $_POST)) {
                    $ik = $this->czystaIkonaFaktu((string)($_POST['fakt_ikona_' . $i] ?? ''), (string)($H['fakty'][$i]['ikona'] ?? ''));
                    if ($ik === '') unset($H['fakty'][$i]['ikona']);
                    else $H['fakty'][$i]['ikona'] = $ik;
                }
                $sel = (string)($_POST['fakt_link_strona_' . $i] ?? '');
                $wlasny = $this->czystyLink((string)($_POST['fakt_link_' . $i] ?? ''));
                if ($sel === '__inne__') $link = $wlasny;
                elseif ($sel !== '') $link = $this->czystyLink($sel);
                else $link = '';
                if ($link === '') unset($H['fakty'][$i]['link']);
                else $H['fakty'][$i]['link'] = $link;
            }
            $h['hero'] = $H;
            $S = (array)($h['sekcje'] ?? []);
            foreach (['kazania_tytul' => 60, 'kazania_opis' => 200, 'aktualnosci_tytul' => 60, 'aktualnosci_opis' => 200] as $k => $max) if (array_key_exists('sekcje_' . $k, $_POST)) $S[$k] = in_array($k, ['kazania_opis', 'aktualnosci_opis'], true) ? $ml('sekcje_' . $k, $max) : $in('sekcje_' . $k, $max);
            $n = (int)($_POST['sekcje_aktualnosci_liczba'] ?? 10);
            if ($n < 1 || $n > 20) $errors[] = 'Liczba aktualności w karuzeli to liczba od 1 do 20.';
            $S['aktualnosci_liczba'] = max(1, min(20, $n));
            $sec = (int)($_POST['sekcje_aktualnosci_interwal'] ?? 3);
            if ($sec < 2 || $sec > 30) $errors[] = 'Przesuwanie karuzeli: wpisz od 2 do 30 sekund.';
            $S['aktualnosci_interwal'] = max(2, min(30, $sec));
            $S['aktualnosci_ukrywaj_po_terminie'] = $flag('sekcje_aktualnosci_ukrywaj_po_terminie');
            $S['aktualnosci_przesuwanie'] = $flag('sekcje_aktualnosci_przesuwanie');
            $nk = (int)($_POST['sekcje_kazania_liczba'] ?? 8);
            if ($nk < 1 || $nk > 16) $errors[] = 'Liczba ostatnich nauczań w karuzeli to liczba od 1 do 16.';
            $S['kazania_liczba'] = max(1, min(16, $nk));
            $S['kazania_przesuwanie'] = $flag('sekcje_kazania_przesuwanie');
            $h['sekcje'] = $S;
            $Wg = (array)($h['wyglad'] ?? []);
            $pal = (string)($_POST['wyglad_paleta'] ?? 'a');
            if (!in_array($pal, ['a', 'b', 'c', 'czerwona'], true)) { $errors[] = 'Wybierz paletę z listy.'; $pal = 'a'; }
            $Wg['paleta'] = $pal;
            $Wg['paralaksa'] = $flag('wyglad_paralaksa');
            if (isset($_POST['wyglad_przyciski'])) $Wg['przyciski'] = $_POST['wyglad_przyciski'] === 'stare' ? 'stare' : 'obrys';
            if (isset($_POST['wyglad_zdjecie_szer'])) { // t442u: zdjęcie na górze i zawartość menu – osobno
                $Wg['zdjecie_szer'] = $_POST['wyglad_zdjecie_szer'] === 'ogr' ? 'ogr' : 'pelna';
                $Wg['menu_szer'] = !empty($_POST['wyglad_menu_pelna']) ? 'pelna' : max(1280, min(1920, (int)($_POST['wyglad_menu_szer'] ?? 1600) ?: 1600));
                $Wg['boki'] = ($_POST['wyglad_boki'] ?? '') === 'kolor' ? 'kolor' : 'rozmyte';
                $Wg['boki_kolor'] = preg_match('/^#[0-9a-fA-F]{6}$/', (string)($_POST['wyglad_boki_kolor'] ?? '')) ? (string)$_POST['wyglad_boki_kolor'] : '#222222';
                unset($Wg['szerokosc'], $Wg['szer_max']);
            }
            $h['wyglad'] = $Wg;
            if (isset($_POST['panel_swieta'])) $this->swietaZapisz((string)$_POST['panel_swieta']); // t499u
            if (isset($_POST['cyt_pole']) && class_exists(\Grav\Theme\Schpulawska\Cytat::class)) \Grav\Theme\Schpulawska\Cytat::zapisz(\Grav\Theme\Schpulawska\Cytat::zPost($_POST)); // t497u: wspólne dla całej strony
            $Gp = (array)($h['pas_grupy'] ?? []);
            foreach (['nadtytul' => 40, 'tytul' => 120, 'przycisk' => 30] as $k => $max) $Gp[$k] = $in('pas_grupy_' . $k, $max);
            $h['pas_grupy'] = $Gp;
            $R = (array)($h['rodzina'] ?? []);
            foreach (['tytul' => 120, 'opis' => 300, 'wesprzyj_tytul' => 80, 'wesprzyj_opis' => 400, 'wesprzyj_przycisk' => 30] as $k => $max) $R[$k] = in_array($k, ['opis', 'wesprzyj_opis'], true) ? $ml('rodzina_' . $k, $max) : $in('rodzina_' . $k, $max);
            $h['rodzina'] = $R;
            $O = (array)($h['o_nas'] ?? []);
            foreach (['nadtytul' => 60, 'tytul' => 140, 'tekst' => 600] as $k => $max) $O[$k] = $k === 'tekst' ? $ml('o_nas_' . $k, $max) : $in('o_nas_' . $k, $max);
            if (array_key_exists('o_nas_pokaz_pastorzy', $_POST)) $O['pokaz_pastorzy'] = $flag('o_nas_pokaz_pastorzy');
            $h['o_nas'] = $O;

            if (!$errors) {
                try {
                    $this->zapiszKolejnoscBlokow($h);
                    $this->zapiszTransmisje($h, $in, $flag, $ml);
                    $this->zapiszTloHero($h, dirname($file));
                    $this->zapiszZdjeciaONas($h, dirname($file));
                    $img = $this->upload('zdjecie', dirname($file));
                    if ($img !== '') {
                        if (!isset($h['hero']['tla']) || !is_array($h['hero']['tla']) || !$h['hero']['tla']) {
                            $h['hero']['zdjecie'] = $img;
                        }
                    }
                } catch (\DomainException $e) { $errors[] = $e->getMessage(); }
            }
            if (!$errors) {
                $this->writeMd($file, $h, $content);
                $this->poZapisie('strona-glowna/' . $name, '', 'Zapisano stronę główną (' . $label . '). Zmiana jest już widoczna na stronie.'); 
            }
        }
        if ($errors && $this->chceAjax()) $this->bladJson($errors);
        $H = (array)($h['hero'] ?? []); $S = (array)($h['sekcje'] ?? []); $R = (array)($h['rodzina'] ?? []); $Wg = (array)($h['wyglad'] ?? []); $Gp = (array)($h['pas_grupy'] ?? []); $O = (array)($h['o_nas'] ?? []); $TR = (array)($h['transmisja'] ?? []);
        $g = fn(array $a, string $k) => is_scalar($a[$k] ?? null) ? (string)$a[$k] : '';
        $txt = fn(string $id, string $lab, string $val, string $hint = '', int $max = 120, string $cls = '') => $this->field($id, $lab, '<input id="' . $id . '" name="' . $id . '" maxlength="' . $max . '" value="' . $this->h($val) . '">', $hint, $cls);
        $dir = dirname($file);
        $o = '<form method="post" enctype="multipart/form-data" class="form form-cards" novalidate>' . $this->tok();
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $o .= '<p class="lead">Strona główna: ' . $this->h($label) . '. Zmiany widać po zapisaniu. Podgląd po prawej odświeża się na bieżąco.</p>';
        // audyt 12/2026: karty w kolejności sekcji na stronie (od góry), z numerami
        $toc = [['kolejnosc', '0. Kolejność bloków'], ['haslo', '1. Hasło (góra)'], ['tlo', '2. Zdjęcia w tle'], ['odliczanie', '3. Odliczanie'], ['aktualnosci', '4. Aktualności'], ['nauczanie', '5. Nauczanie'], ['grupy', '6. Małe grupy'], ['rodzina', '7. Dla rodziny'], ['kontakt', '8. O nas i kontakt'], ['wyglad', '9. Wygląd całej strony']];
        $o .= $this->formToc($toc);

        $bloki = class_exists(\Grav\Theme\Schpulawska\Tresci::class) ? \Grav\Theme\Schpulawska\Tresci::blokiGlownej($h) : [];
        $blokHtml = '<p class="hint">Przeciągnij wiersz albo użyj strzałek. Ukryty blok nie pokaże się na stronie.</p><ol class="blok-list" data-blok-list>';
        foreach ($bloki as $b) {
            $id = $b['id'];
            $blokHtml .= '<li draggable="true" data-blok-id="' . $this->h($id) . '"><button type="button" class="blok-handle" aria-label="Przeciągnij, aby zmienić kolejność" data-blok-handle>⋮⋮</button>'
                . '<input type="hidden" name="blok_id[]" value="' . $this->h($id) . '"><span class="blok-name">' . $this->h($b['etykieta']) . '</span>'
                . '<input type="hidden" name="blok_pokaz[' . $this->h($id) . ']" value="0"><label class="switch"><input type="checkbox" name="blok_pokaz[' . $this->h($id) . ']" value="1"' . (!empty($b['pokaz']) ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">Pokaż</span></label>'
                . '<span class="blok-acts"><button type="button" class="btn small ghost" data-blok-up aria-label="Wyżej">↑</button><button type="button" class="btn small ghost" data-blok-down aria-label="Niżej">↓</button></span></li>';
        }
        $blokHtml .= '</ol>';
        $o .= $this->formCard('kolejnosc', 'Kolejność bloków', 'Ustal, w jakiej kolejności i które bloki widać na stronie głównej.', '#6b4f9a', $blokHtml, '☰');

        $sw = fn(string $id, string $lab, bool $on) => '<div class="fld"><input type="hidden" name="' . $id . '" value="0"><label class="switch"><input type="checkbox" name="' . $id . '" value="1"' . ($on ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">' . $this->h($lab) . '</span></label></div>';
        $haslo = $this->zestawyEdytor($H, (array)($h['lokalizacja'] ?? []), $dir);
        $haslo .= $this->formSub('Przyciski pod napisem (tu m.in. „Kim jesteśmy?”)',
            $sw('hero_pokaz_ogladaj', 'Pokaż przycisk „Oglądaj online”', !empty($H['pokaz_ogladaj']))
            . '<div class="row2">' . $txt('hero_ogladaj_tekst', 'Napis', $g($H, 'ogladaj_tekst'), 'Puste = „Oglądaj online”.', 40) . $txt('hero_ogladaj_link', 'Link', $g($H, 'ogladaj_link'), 'Puste = przewiń do transmisji.', 300)
            . $this->field('hero_ogladaj_styl', 'Styl', $this->selectOpts('hero_ogladaj_styl', ['brand' => 'Pełny (kolor lokalizacji)', 'ghost' => 'Obrys (przezroczysty)'], $g($H, 'ogladaj_styl') ?: 'brand'), '', 'fld-short') . '</div>'
            . $sw('hero_ogladaj_puls', 'Pulsuj w trakcie transmisji', ($H['ogladaj_puls'] ?? true) !== false)
            . '<p class="hint">W trakcie transmisji przycisk zmienia napis na „NA ŻYWO — oglądaj” i delikatnie pulsuje; poza transmisją jest spokojny. <button type="button" class="btn small ghost" data-pv-live aria-pressed="false">Pokaż w podglądzie jak w trakcie transmisji</button></p>'
            . $sw('hero_pokaz_dojazd', 'Pokaż przycisk dojazdu', !empty($H['pokaz_dojazd']))
            . '<div class="row2">' . $txt('hero_przycisk_dojazd', 'Napis', $g($H, 'przycisk_dojazd'), 'Puste = „Jak dojechać”.', 40) . $txt('hero_dojazd_link', 'Link', $g($H, 'dojazd_link'), 'Puste = mapa lokalizacji.', 300)
            . $this->field('hero_dojazd_styl', 'Styl', $this->selectOpts('hero_dojazd_styl', ['ghost' => 'Obrys (przezroczysty)', 'brand' => 'Pełny (kolor lokalizacji)'], $g($H, 'dojazd_styl') ?: 'ghost'), '', 'fld-short') . '</div>'
            . $sw('hero_pokaz_odwiedz', 'Pokaż przycisk „Kim jesteśmy?” (prowadzi do strony Odwiedź nas)', ($H['pokaz_odwiedz'] ?? true) !== false)
            . '<div class="row2">' . $txt('hero_odwiedz_tekst', 'Napis', $g($H, 'odwiedz_tekst'), 'Puste = „Kim jesteśmy?”.', 40) . $txt('hero_odwiedz_link', 'Link', $g($H, 'odwiedz_link'), 'Puste = podstrona „Odwiedź nas” (/mokotow/odwiedz-nas). Jej treść edytujesz w Strony → Odwiedź nas.', 300)
            . $this->field('hero_odwiedz_styl', 'Styl', $this->selectOpts('hero_odwiedz_styl', ['ghost' => 'Obrys (przezroczysty)', 'brand' => 'Pełny (kolor lokalizacji)'], $g($H, 'odwiedz_styl') ?: 'ghost'), '', 'fld-short') . '</div>'
            . $sw('hero_pokaz_fakty', 'Pokaż kafelki informacyjne (edycja niżej)', !empty($H['pokaz_fakty'])));
        $haslo .= $this->formSub('Inne elementy (domyślnie ukryte)',
            $sw('hero_pokaz_plakietka', 'Pokaż plakietkę nad napisem', !empty($H['pokaz_plakietka']))
            . $txt('hero_plakietka', 'Plakietka', $g($H, 'plakietka'), 'Np. „Mokotów”.', 40, 'fld-short')
            . $sw('hero_pokaz_opis', 'Pokaż krótki opis pod napisem', !empty($H['pokaz_opis']))
            . $this->emojiField('hero_opis', 'Krótki opis', $g($H, 'opis'), 'Jedno-dwa zdania.', 3, ' maxlength="400"')
            . '<input type="hidden" name="hero_tytul" value="' . $this->h($g($H, 'tytul')) . '"><input type="hidden" name="hero_tytul_wyrozniony" value="' . $this->h($g($H, 'tytul_wyrozniony')) . '">');
        $fakty = (array)($H['fakty'] ?? []);
        if ($fakty) {
            $fk = '';
            $odn = $this->opcjeOdsylaczaKafelka($name);
            foreach (array_values($fakty) as $i => $f) {
                $fk .= '<div class="fakt-ed"><div class="row2">'
                    . $txt('fakt_tytul_' . $i, 'Kafelek ' . ($i + 1) . ' – pogrubiony napis', (string)($f['tytul'] ?? ''), '', 80)
                    . $txt('fakt_opis_' . $i, 'Mniejszy napis', (string)($f['opis'] ?? ''), '', 120)
                    . '</div>'
                    . $this->ikonaFaktuPole('fakt_ikona_' . $i, 'Ikona', (string)($f['ikona'] ?? ''))
                    . $this->odsylaczField('fakt_link_' . $i, 'Odnośnik (opcjonalnie)', 'fakt_link_strona_' . $i, 'fakt_link_' . $i, $odn, (string)($f['link'] ?? ''))
                    . '</div>';
            }
            $haslo .= $this->formSub('Kafelki pod hasłem', $fk);
        }
        $o .= $this->formCard('haslo', 'Hasło na górze strony', 'Duży dwuliniowy napis (albo grafika) na zdjęciu. Przyciski, kafelki, plakietka i opis są domyślnie ukryte – włączysz je przełącznikami.', '#7a6a9e', $haslo, '✎');

        $tla = (array)($H['tla'] ?? []);
        if (!$tla && $g($H, 'zdjecie') !== '') $tla = [['plik' => $g($H, 'zdjecie'), 'czas' => $H['tlo_czas'] ?? 8, 'punkt' => $H['tlo_punkt'] ?? '45% 40%', 'opis' => $g($H, 'zdjecie_opis')]];
        $slides = '<div class="hero-slides-ed" data-hero-ed>';
        foreach ($tla as $i => $s) {
            $plik = (string)($s['plik'] ?? '');
            $url = ($plik && is_file($dir . '/' . $plik)) ? (rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $this->relDir($dir)))) . '/' . rawurlencode($plik)) : '';
            $pos = $this->h((string)($s['punkt'] ?? '45% 40%'));
            $slides .= '<div class="hero-slide-ed" data-hero-slide><input type="hidden" name="tlo_plik[]" value="' . $this->h($plik) . '">'
                . '<div class="focal" data-focal style="--pos:' . $pos . ';' . ($url ? 'background-image:url(\'' . $this->h($url) . '\')' : '') . '" title="Kliknij, aby ustawić punkt kadru"><input type="hidden" name="tlo_punkt[]" value="' . $pos . '"></div>'
                . '<div>' . $this->field('tlo_czas_' . $i, 'Czas wyświetlania (sekundy)', '<input name="tlo_slajd_czas[]" type="number" min="2" max="30" value="' . $this->h((string)($s['czas'] ?? 8)) . '">', '', 'fld-num')
                . $this->field('tlo_opis_' . $i, 'Co jest na zdjęciu', '<input name="tlo_opis[]" maxlength="160" value="' . $this->h((string)($s['opis'] ?? '')) . '">', 'Dla osób niewidomych.')
                . '</div><div class="blok-acts"><button type="button" class="btn small ghost" data-tlo-up aria-label="Wyżej">↑</button><button type="button" class="btn small ghost" data-tlo-down aria-label="Niżej">↓</button><button type="button" class="btn small ghost" data-tlo-del>Usuń</button></div></div>';
        }
        $slides .= '</div><input type="hidden" name="tlo_edytowane" value="1"><div class="fld"><label for="hero_tla">Dodaj zdjęcia (możesz kilka naraz)</label>'
            . $this->imagePickerControl('hero_tla', 'hero_tla[]', ['multiple' => true, 'galName' => 'tlo_galeria[]', 'used' => $this->tloIdy($tla, $dir)])
            . '<p class="hint">Wgraj zdjęcia z dysku albo wybierz z galerii (możesz kilka naraz). Nowe zdjęcia trafią na początek pokazu. Duże zdjęcia strona sama zmniejszy.</p></div>'
            . $this->formSub('Przejście', $this->field('tlo_efekt', 'Efekt przejścia', $this->selectOpts('tlo_efekt', ['crossfade' => 'Płynne przenikanie', 'zoom' => 'Powolne przybliżanie', 'slide' => 'Przesuwanie', 'none' => 'Bez efektu'], (string)($H['tlo_efekt'] ?? 'crossfade')), '', 'fld-short')
                . $this->field('tlo_przejscie', 'Czas przejścia (sekundy)', '<input id="tlo_przejscie" name="tlo_przejscie" type="number" min="0.2" max="5" step="0.1" value="' . $this->h((string)($H['tlo_przejscie'] ?? '1.2')) . '">', '', 'fld-num')
                . $this->field('tlo_czas', 'Domyślny czas zdjęcia (sekundy)', '<input id="tlo_czas" name="tlo_czas" type="number" min="2" max="30" value="' . $this->h((string)($H['tlo_czas'] ?? '8')) . '">', 'Gdy przy zdjęciu nie ustawiono własnego czasu.', 'fld-num')
                )
            . $this->formSub('Filtr zdjęcia', $this->filtrPola((array)($H['filtr'] ?? [])));
        $o .= $this->formCard('tlo', 'Zdjęcia w tle', 'Kilka zdjęć, kolejność, czas wyświetlania i efekt przejścia.', '#8a6d1f', $slides, '🖼');

        $dniSel = '<select id="tr_dzien" name="tr_dzien">';
        foreach (['0' => 'Niedziela', '1' => 'Poniedziałek', '2' => 'Wtorek', '3' => 'Środa', '4' => 'Czwartek', '5' => 'Piątek', '6' => 'Sobota'] as $dk => $dl) $dniSel .= '<option value="' . $dk . '"' . ((string)($TR['dzien'] ?? '0') === $dk ? ' selected' : '') . '>' . $dl . '</option>';
        $dniSel .= '</select>';
        $typ = (string)($TR['typ'] ?? 'tygodniowy');
        $styl = (string)($TR['styl'] ?? 'minimalny');
        $odl = $this->formSub('Do czego liczyć', '<div class="chip-opts" role="radiogroup">'
            . '<label class="chip-opt"><input type="radio" name="tr_typ" value="tygodniowy"' . ($typ !== 'jednorazowy' ? ' checked' : '') . '> Co tydzień, w wybrany dzień</label>'
            . '<label class="chip-opt"><input type="radio" name="tr_typ" value="jednorazowy"' . ($typ === 'jednorazowy' ? ' checked' : '') . '> Jednorazowo, do konkretnej daty</label></div>'
            . '<div data-tr-tydz>' . $this->field('tr_dzien', 'Dzień tygodnia', $dniSel, 'Domyślnie niedziela (nabożeństwo).', 'fld-short')
            . '<div class="row2">' . $this->field('tr_od', 'Godzina startu', '<input id="tr_od" name="tr_od" type="time" value="' . $this->h($g($TR, 'od') ?: '10:00') . '">', '', 'fld-short')
            . $this->field('tr_do', 'Koniec transmisji', '<input id="tr_do" name="tr_do" type="time" value="' . $this->h($g($TR, 'do') ?: '12:00') . '">', 'Od tej godziny odliczanie wraca do następnego terminu.', 'fld-short') . '</div></div>'
            . '<div data-tr-jedn>' . $this->field('tr_data', 'Data jednorazowa', '<input id="tr_data" name="tr_data" type="datetime-local" value="' . $this->h(str_replace(' ', 'T', $g($TR, 'data'))) . '">', 'Po tym terminie: wróć do rytmu tygodniowego albo ukryj blok.', 'fld-short')
            . $this->field('tr_po', 'Po upływie daty jednorazowej', $this->selectOpts('tr_po', ['tygodniowy' => 'Wróć do odliczania tygodniowego', 'ukryj' => 'Ukryj blok'], (string)($TR['po_jednorazowym'] ?? 'tygodniowy')), '', 'fld-short') . '</div>')
            . $this->formSub('Teksty', $txt('tr_nadtytul', 'Mały napis nad nagłówkiem', $g($TR, 'nadtytul') ?: 'Transmisja online', '', 60, 'fld-short')
                . $txt('tr_tytul_czekanie', 'Nagłówek przed startem', $g($TR, 'tytul_czekanie'), '', 120)
                . $this->emojiField('tr_tekst_czekanie', 'Tekst przed startem', $g($TR, 'tekst_czekanie'), '', 2, ' maxlength="400"')
                . $txt('tr_tytul_na_zywo', 'Nagłówek, gdy trwa transmisja', $g($TR, 'tytul_na_zywo'), '', 120)
                . $this->emojiField('tr_tekst_na_zywo', 'Tekst, gdy trwa transmisja', $g($TR, 'tekst_na_zywo'), '', 2, ' maxlength="400"')
                . $txt('tr_przycisk_tekst', 'Napis na przycisku', $g($TR, 'przycisk_tekst') ?: 'Nasz kanał na YouTube', 'Puste = bez przycisku.', 60, 'fld-short')
                . $txt('tr_przycisk_link', 'Adres przycisku', $g($TR, 'przycisk_link') ?: $g($TR, 'kanal_link'), '', 200))
            . $this->formSub('Zegar', '<div class="switch-row">'
                . $this->switchField('tr_pokaz_dni', 'Dni', !array_key_exists('pokaz_dni', $TR) || !empty($TR['pokaz_dni']), '')
                . $this->switchField('tr_pokaz_godziny', 'Godziny', !array_key_exists('pokaz_godziny', $TR) || !empty($TR['pokaz_godziny']), '')
                . $this->switchField('tr_pokaz_minuty', 'Minuty', !array_key_exists('pokaz_minuty', $TR) || !empty($TR['pokaz_minuty']), '')
                . $this->switchField('tr_pokaz_sekundy', 'Sekundy', !array_key_exists('pokaz_sekundy', $TR) || !empty($TR['pokaz_sekundy']), '')
                . '</div><p class="hint">Styl zegara – podgląd na żywo jest też w okienku po prawej.</p><div class="styl-pick" role="radiogroup" aria-label="Styl zegara">'
                . $this->stylOpt('klapkowy', 'Klapkowy', 'Jak tablice na dworcu: górna połówka cyfry opada.', $styl)
                . $this->stylOpt('cyfrowy', 'Cyfrowy', 'Siedem kresek, jak w starym zegarku.', $styl)
                . $this->stylOpt('minimalny', 'Minimalny', 'Proste liczby, jak dotychczas.', $styl)
                . $this->stylOpt('kafelki', 'Kafelki', 'Duże karty z cyframi.', $styl)
                . '</div><div class="clk-demo" data-clk-demo data-styl="' . $this->h($styl) . '" hidden></div>');
        $o .= $this->formCard('odliczanie', 'Odliczanie i transmisja', 'Do czego liczy zegar, teksty, przycisk i wygląd cyfr.', '#2f5d62', $odl, '⏱');

        $o .= $this->formCard('nauczanie', 'Najnowsze kazanie', 'Sekcja z najnowszym kazaniem: nazwa serii z numerem części, tytuł, mówca, pełny opis (pobierany automatycznie z YouTube lub Spotify) i linki.', '#7a6a9e',
            $this->formSub('Teksty', $this->emojiField('sekcje_kazania_opis', 'Krótki dopisek (nieobowiązkowy)', $g($S, 'kazania_opis'), 'Zostaw puste – pod tytułem wyświetla się pełny opis kazania z YouTube lub Spotify. Wpisany dopisek pojawi się małym drukiem pod opisem.', 2, ' maxlength="200"'))
            . $this->formSub('Karuzela', $this->field('sekcje_kazania_liczba', 'Ile ostatnich nauczań w karuzeli', '<input id="sekcje_kazania_liczba" name="sekcje_kazania_liczba" type="number" min="1" max="16" inputmode="numeric" value="' . $this->h($g($S, 'kazania_liczba') !== '' ? $g($S, 'kazania_liczba') : '8') . '">', 'Od 1 do 16 (domyślnie 8). Najnowsze nauczanie jest pokazane osobno nad karuzelą i nie liczy się do tej liczby.', 'fld-num')
                . $this->switchField('sekcje_kazania_przesuwanie', 'Przesuwaj nauczania same', !array_key_exists('kazania_przesuwanie', $S) || !empty($S['kazania_przesuwanie']), 'Karuzela przesuwa się sama w pętli. Odwiedzający może przesuwać ręcznie i wstrzymać przesuwanie.')), '▶');

        $o .= $this->formCard('aktualnosci', 'Aktualności', 'Nagłówek sekcji, liczba kart i zachowanie karuzeli.', '#2f5d62',
            $this->formSub('Teksty', $txt('sekcje_aktualnosci_tytul', 'Nagłówek', $g($S, 'aktualnosci_tytul'), '', 60) . $this->emojiField('sekcje_aktualnosci_opis', 'Opis', $g($S, 'aktualnosci_opis'), '', 2, ' maxlength="200"'))
            . $this->formSub('Karuzela i zachowanie', $this->field('sekcje_aktualnosci_liczba', 'Ile kart w karuzeli', '<input id="sekcje_aktualnosci_liczba" name="sekcje_aktualnosci_liczba" type="number" min="1" max="20" inputmode="numeric" value="' . $this->h($g($S, 'aktualnosci_liczba') ?: '10') . '">', 'Od 1 do 20. Wyróżniona aktualność jest osobno, nad karuzelą.', 'fld-num')
                . $this->field('sekcje_aktualnosci_interwal', 'Co ile sekund przesuwać', '<input id="sekcje_aktualnosci_interwal" name="sekcje_aktualnosci_interwal" type="number" min="2" max="30" inputmode="numeric" value="' . $this->h($g($S, 'aktualnosci_interwal') ?: '6') . '">', 'Od 3 do 30.', 'fld-num')
                . '<div class="switch-row">' . $this->switchField('sekcje_aktualnosci_przesuwanie', 'Przesuwaj aktualności same', !array_key_exists('aktualnosci_przesuwanie', $S) || !empty($S['aktualnosci_przesuwanie']), 'Karuzela działa w pętli, gdy kart jest więcej niż w rzędzie.')
                . $this->switchField('sekcje_aktualnosci_ukrywaj_po_terminie', 'Ukrywaj po terminie', !array_key_exists('aktualnosci_ukrywaj_po_terminie', $S) || !empty($S['aktualnosci_ukrywaj_po_terminie']), 'Chowa z karuzeli wpisy z datą „Widoczna do”, której dzień już minął.') . '</div>'));

        $pals = ['a' => 'A – neutralny grafit (szarości) i niebieski z logo (zalecana)', 'b' => 'B – głęboki granat i teal', 'c' => 'C – stonowana oliwka i szałwia', 'czerwona' => 'Czerwona (dawny wygląd)'];
        $pcur = (string)($Wg['paleta'] ?? 'a'); if (!isset($pals[$pcur])) $pcur = 'a';
        $o .= $this->formCard('wyglad', 'Wygląd i paleta kolorów', 'Kolory akcentu i efekt paralaksy.', '#3b3a36',
            $this->field('wyglad_paleta', 'Paleta akcentu', $this->selectOpts('wyglad_paleta', $pals, $pcur), 'Czerwień zostaje w logo i przycisku „Oglądaj online”.', 'fld-short')
            . $this->field('wyglad_menu_szer', 'Szerokość zawartości menu (px)', '<input id="wyglad_menu_szer" name="wyglad_menu_szer" type="number" min="1280" max="1920" step="10" value="' . $this->h((string)($Wg['menu_szer'] ?? ($Wg['szer_max'] ?? 1600)) === 'pelna' ? '1600' : (string)($Wg['menu_szer'] ?? ($Wg['szer_max'] ?? 1600))) . '">', 'Biały pasek menu zawsze sięga krawędzi ekranu; logo, linki i przyciski stoją w wyśrodkowanej kolumnie tej szerokości (1280–1920, domyślnie 1600). Na mniejszych ekranach nic się nie zmienia.', 'fld-num')
            . $this->field('wyglad_menu_pelna', 'Menu na pełną szerokość', '<label class="ch"><input type="checkbox" id="wyglad_menu_pelna" name="wyglad_menu_pelna" value="1"' . ((string)($Wg['menu_szer'] ?? ($Wg['szer_max'] ?? 1600)) === 'pelna' ? ' checked' : '') . '><span>Logo i przyciski przy samych krawędziach ekranu</span></label>', '', 'fld-short')
            . $this->field('wyglad_zdjecie_szer', 'Szerokość zdjęcia na górze', $this->selectOpts('wyglad_zdjecie_szer', ['pelna' => 'Pełna szerokość (domyślnie)', 'ogr' => 'Ograniczona do szerokości menu'], ($Wg['zdjecie_szer'] ?? '') === 'ogr' ? 'ogr' : 'pelna'), 'Duże zdjęcie z napisem i pas odliczania. Przy „Ograniczonej” na bardzo szerokich ekranach po bokach jest tło wybrane niżej.', 'fld-short')
            . $this->field('wyglad_boki', 'Tło po bokach (przy ograniczonym zdjęciu)', $this->selectOpts('wyglad_boki', ['rozmyte' => 'Rozmyte zdjęcie (domyślnie)', 'kolor' => 'Jednolity kolor'], ($Wg['boki'] ?? '') === 'kolor' ? 'kolor' : 'rozmyte'), 'Rozmyte zdjęcie zmienia się razem z pokazem zdjęć i ma ten sam filtr.', 'fld-short')
            . $this->field('wyglad_boki_kolor', 'Kolor po bokach', '<input id="wyglad_boki_kolor" name="wyglad_boki_kolor" type="color" value="' . $this->h(preg_match('/^#[0-9a-fA-F]{6}$/', (string)($Wg['boki_kolor'] ?? '')) ? (string)$Wg['boki_kolor'] : '#222222') . '">', 'Używany przy „Jednolity kolor”.', 'fld-short')
            . $this->field('wyglad_przyciski', 'Styl przycisków', $this->selectOpts('wyglad_przyciski', ['obrys' => 'Obrys jak „Znajdź grupę” (domyślnie)', 'stare' => 'Dotychczasowe (zaokrąglone, kolorowe)'], ($Wg['przyciski'] ?? '') === 'stare' ? 'stare' : 'obrys'), 'Wszystkie przyciski na stronie (oprócz MOKOTÓW/URSYNÓW w menu). Ustawienie Mokotowa obowiązuje też na stronie tytułowej.', 'fld-short')
            . $this->switchField('wyglad_paralaksa', 'Efekt paralaksy', !array_key_exists('paralaksa', $Wg) || !empty($Wg['paralaksa']), 'Tło u góry strony i na pasach ze zdjęciami przesuwa się wolniej niż treść.')
            . $this->cytatForm() . $this->swietaForm(), '◐');

        $o .= $this->formCard('grupy', 'Małe grupy', 'Jasne pasmo ze zdjęciem po prawej, zachęcające do małych grup.', '#6b4f9a',
            '<p class="hint">Widoczność tego pasa ustawiasz wyżej, w sekcji „Kolejność bloków”.</p>'
            . $txt('pas_grupy_nadtytul', 'Mały napis', $g($Gp, 'nadtytul'), '', 40, 'fld-short')
            . $txt('pas_grupy_tytul', 'Nagłówek', $g($Gp, 'tytul'), '', 120)
            . $txt('pas_grupy_przycisk', 'Napis na przycisku', $g($Gp, 'przycisk'), '', 30, 'fld-short'));

        $o .= $this->formCard('rodzina', 'Dla rodziny i wsparcie', 'Pasmo dzielone pół na pół: po lewej „Dla najmłodszych” (jasne), po prawej „Wesprzyj nas” (ciemne).', '#8a6d1f',
            '<p class="hint">Widoczność tego pasa ustawiasz wyżej, w sekcji „Kolejność bloków”.</p>'
            . $this->formSub('Rodzina', $txt('rodzina_tytul', 'Nagłówek', $g($R, 'tytul'), '', 120) . $this->emojiField('rodzina_opis', 'Opis', $g($R, 'opis'), '', 2, ' maxlength="300"'))
            . $this->formSub('Wesprzyj nas', $txt('rodzina_wesprzyj_tytul', 'Nagłówek', $g($R, 'wesprzyj_tytul'), '', 80) . $this->emojiField('rodzina_wesprzyj_opis', 'Opis', $g($R, 'wesprzyj_opis'), '', 3, ' maxlength="400"') . $txt('rodzina_wesprzyj_przycisk', 'Napis na przycisku', $g($R, 'wesprzyj_przycisk'), '', 30, 'fld-short')));

        $o .= $this->formCard('kontakt', 'O nas i kontakt', 'Ciemne pasmo: po lewej pokaz slajdów, po prawej opis, godziny i kontakt, pod spodem pastorzy.', '#2f5d62',
            '<p class="hint">Na razie ukryte na stronie. Widoczność pasma włączysz w „Kolejność bloków” (przełącznik „Pokaż” przy „O nas i kontakt”).</p>'
            . '<div class="fld"><input type="hidden" name="o_nas_pokaz_pastorzy" value="0"><label class="switch"><input type="checkbox" name="o_nas_pokaz_pastorzy" value="1"' . (!empty($O['pokaz_pastorzy']) ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">Pokaż „Nasi pastorzy” pod pasmem</span></label></div>'
            . $txt('o_nas_nadtytul', 'Mały napis', $g($O, 'nadtytul'), '', 60, 'fld-short')
            . $txt('o_nas_tytul', 'Nagłówek', $g($O, 'tytul'), '', 140)
            . $this->emojiField('o_nas_tekst', 'Tekst', $g($O, 'tekst'), '', 4, ' maxlength="600"')
            . $this->oNasZdjeciaEdytor($O, $dir));

        $o = $this->kartyPoKolei($o, $bloki);
        $o .= $this->saveBar('Zapisz zmiany', $this->base()) . '</form>';
        $this->render('Strona główna: ' . $label, $this->previewShell($o, 'glowna', ['loc' => $name]));

    }

    /** Tekst z nagłówka lokalizacji (HTML z edytora albo stary Markdown) → HTML do edytora. */
    private function headerRich(string $v): string
    {
        $v = trim($v);
        if ($v === '') return '';
        return Sanitizer::looksHtml($v) ? Sanitizer::clean($v) : $this->mdLite($v);
    }

    /* ---------------------------- podstrony ---------------------------- */

    private function editablePages(): array
    {
        $out = [];
        $root = $this->pagesRoot();
        foreach ((array)$this->config->get('plugins.panel.lokalizacje', ['/mokotow']) as $route) {
            $name = trim($route, '/');
            foreach (glob($root . '/*', GLOB_ONLYDIR) as $d) {
                if (preg_replace('/^\d+\./', '', basename($d)) !== $name) continue;
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $f) {
                    if ($f->getFilename() !== 'tresc.md') continue;
                    $rel = substr(dirname($f->getPathname()), strlen($root) + 1);
                    [$h] = $this->readMd($f->getPathname());
                    $routeP = '/' . implode('/', array_map(fn($p) => preg_replace('/^\d+\./', '', $p), explode('/', $rel)));
                    $zb = $this->zbiorczeStrony($d);
                    $sl = preg_replace('/^\d+\./', '', basename($rel));
                    $wyb = $this->sekcjaZbiorcza($sl, $h);
                    $out[$rel] = ['rel' => $rel, 'route' => $routeP, 'tytul' => (string)($h['title'] ?? basename($rel)), 'grupa' => ['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'][$name] ?? ucfirst($name), 'nad' => (string)($h['nadtytul'] ?? ''), 'mtime' => (int)filemtime($f->getPathname()), 'zbiorcza' => isset($zb[$wyb]) ? $zb[$wyb] : '', 'zbiorcza_slug' => isset($zb[$wyb]) ? $wyb : '', 'lok' => $name, 'ukryta' => array_key_exists('published', $h) && !$h['published']];
                }
            }
        }
        uasort($out, fn($a, $b) => strnatcmp($a['rel'], $b['rel']));
        return $out;
    }


    /** t345u: strony zbiorcze lokalizacji (foldery z poznaj.md): slug => tytuł */
    private function zbiorczeStrony(string $locDir): array
    {
        $out = [];
        foreach (glob($locDir . '/*/poznaj.md') ?: [] as $f) {
            [$h] = $this->readMd($f);
            $out[preg_replace('/^\d+\./', '', basename(dirname($f)))] = (string)($h['title'] ?? basename(dirname($f)));
        }
        return $out;
    }

    /** t345u: wybrana strona zbiorcza podstrony: pole sekcja_zbiorcza albo domyślne przypisanie (Poznaj::ZBIORCZE), inaczej 'brak'. */
    private function sekcjaZbiorcza(string $slug, array $h): string
    {
        $v = trim((string)($h['sekcja_zbiorcza'] ?? ''));
        if ($v !== '') return $v;
        return class_exists(\Grav\Theme\Schpulawska\Poznaj::class) ? \Grav\Theme\Schpulawska\Poznaj::domyslna($slug) : 'brak';
    }

    /** t345u: pole „Strona zbiorcza (sekcja)” w edycji podstrony */
    private function zbiorczaPole(string $rel, array $h): string
    {
        $opc = $this->zbiorczeStrony($this->pagesRoot() . '/' . explode('/', $rel)[0]);
        if (!$opc) return '';
        $wyb = $this->sekcjaZbiorcza(preg_replace('/^\d+\./', '', basename($rel)), $h);
        $sel = '<select id="sekcja_zbiorcza" name="sekcja_zbiorcza"><option value="brak"' . ($wyb === 'brak' || !isset($opc[$wyb]) ? ' selected' : '') . '>Osobna strona (bez grupowania)</option>';
        foreach ($opc as $sl => $t) $sel .= '<option value="' . $this->h($sl) . '"' . ($wyb === $sl ? ' selected' : '') . '>' . $this->h($t) . '</option>';
        $sel .= '</select>';
        return $this->field('sekcja_zbiorcza', 'Strona zbiorcza (sekcja)', $sel, 'Na której wspólnej stronie ta strona ma się pokazać jako sekcja. „Osobna strona” – działa pod własnym adresem. Zmiana widoczna po zapisaniu.', 'fld-short');
    }

    private function isGrupyPage(string $rel, array $h = []): bool
    {
        if ((string)($h['template'] ?? '') === 'grupy') return true;
        $base = preg_replace('/^\d+\./', '', basename($rel));
        return $base === 'male-grupy' || str_ends_with((string)$rel, 'male-grupy');
    }

    /** @param mixed $rows */
    private function postRows(string $key): array
    {
        $rows = $_POST[$key] ?? [];
        if (!is_array($rows)) return [];
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach ($row as $k => $v) {
                if (is_array($v)) {
                    $vals = [];
                    foreach ($v as $item) {
                        $item = trim((string)$item);
                        if ($item !== '') $vals[] = $item;
                    }
                    $clean[(string)$k] = $vals;
                } else {
                    $clean[(string)$k] = trim((string)$v);
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    private function saveGrupyFields(array $h): array
    {
        $h['template'] = 'grupy';
        foreach (['opis', 'zaproszenie', 'pytania_email'] as $k) {
            $v = trim((string)($_POST[$k] ?? ''));
            if ($v === '') unset($h[$k]); else $h[$k] = $v;
        }
        $h['dlaczego'] = [];
        foreach ($this->postRows('dlaczego') as $r) {
            if (($r['tytul'] ?? '') === '' && ($r['tekst'] ?? '') === '') continue;
            $h['dlaczego'][] = ['tytul' => (string)($r['tytul'] ?? ''), 'tekst' => (string)($r['tekst'] ?? '')];
        }
        $h['kroki'] = [];
        foreach ($this->postRows('kroki') as $r) {
            if (($r['tytul'] ?? '') === '' && ($r['tekst'] ?? '') === '') continue;
            $h['kroki'][] = ['tytul' => (string)($r['tytul'] ?? ''), 'tekst' => (string)($r['tekst'] ?? '')];
        }
        $h['kontakty'] = [];
        foreach ($this->postRows('kontakty') as $r) {
            if (($r['osoba'] ?? '') === '' && ($r['email'] ?? '') === '' && ($r['telefon'] ?? '') === '') continue;
            $h['kontakty'][] = [
                'obszar' => (string)($r['obszar'] ?? ''),
                'osoba' => (string)($r['osoba'] ?? ''),
                'telefon' => (string)($r['telefon'] ?? ''),
                'email' => (string)($r['email'] ?? ''),
            ];
        }
        $h['faq'] = [];
        foreach ($this->postRows('faq') as $r) {
            if (($r['pytanie'] ?? '') === '') continue;
            $h['faq'][] = ['pytanie' => (string)($r['pytanie'] ?? ''), 'odpowiedz' => (string)($r['odpowiedz'] ?? '')];
        }
        $h['grupy'] = [];
        foreach ($this->postRows('grupy') as $i => $r) {
            if (($r['prowadzacy'] ?? '') === '') continue;
            $id = (string)($r['id'] ?? '');
            if ($id === '') $id = 'grupa-' . ($i + 1);
            $g = ['id' => $id, 'prowadzacy' => (string)$r['prowadzacy']];
            foreach (['nazwa', 'godzina'] as $k) {
                if (($r[$k] ?? '') !== '') $g[$k] = (string)$r[$k];
            }
            $miejsce = (string)($r['miejsce'] ?? '');
            if ($miejsce === '__inne__') $miejsce = trim((string)($r['miejsce_inne'] ?? ''));
            if ($miejsce !== '') $g['miejsce'] = $miejsce;
            if (class_exists(Wybor::class)) {
                $dni = Wybor::dni($r['dzien'] ?? []);
                if ($dni) $g['dzien'] = $dni;
                $cz = Wybor::czestotliwosci($r['czestotliwosc'] ?? []);
                if ($cz) $g['czestotliwosc'] = $cz;
                $dk = Wybor::dlaKogo($r['dla_kogo'] ?? []);
                if ($dk) $g['dla_kogo'] = $dk;
            } else {
                foreach (['dzien', 'czestotliwosc', 'dla_kogo'] as $k) {
                    $vals = $r[$k] ?? [];
                    if (!is_array($vals)) $vals = $vals === '' ? [] : preg_split('/\s*,\s*/', (string)$vals);
                    $vals = array_values(array_filter(array_map('trim', $vals), fn($v) => $v !== ''));
                    if ($vals) $g[$k] = $vals;
                }
            }
            if (!empty($r['obszary']) && is_array($r['obszary'])) $g['obszary'] = array_values($r['obszary']);
            $h['grupy'][] = $g;
        }
        return $h;
    }

    /** Wielokrotny wybór jako czytelne „chipsy”, z polem „Inne”. */
    private function chipsField(string $id, string $label, string $name, array $options, array $selected, bool $multiple = true, string $hint = ''): string
    {
        $type = $multiple ? 'checkbox' : 'radio';
        $o = '<div class="fld g-ed-span" data-chips data-chips-key="' . $this->h(preg_replace('/\[\d+\]/', '[]', $name) ?: $name) . '"><span class="lab" id="' . $this->h($id) . '-l">' . $this->h($label) . '</span>';
        $o .= '<div class="chip-opts" role="group" aria-labelledby="' . $this->h($id) . '-l">';
        foreach ($options as $opt) {
            $opt = (string)$opt;
            if ($opt === '') continue;
            $oid = $id . '-' . substr(sha1($opt), 0, 8);
            $ck = in_array($opt, $selected, true) ? ' checked' : '';
            $o .= '<label class="chip-opt" for="' . $this->h($oid) . '"><input id="' . $this->h($oid) . '" type="' . $type . '" name="' . $this->h($name) . '" value="' . $this->h($opt) . '"' . $ck . '> ' . $this->h($opt) . '</label>';
        }
        $o .= '</div>';
        $o .= '<div class="chip-add"><label class="sr-only" for="' . $this->h($id) . '-inne">Inne</label>';
        $o .= '<input id="' . $this->h($id) . '-inne" type="text" data-chip-new maxlength="60" placeholder="Inne… (wpisz i dodaj)">';
        $o .= '<button type="button" class="btn small ghost" data-chip-add>Dodaj</button></div>';
        if ($hint !== '') $o .= '<p class="hint">' . $this->h($hint) . '</p>';
        $o .= '</div>';
        return $o;
    }

    /** Jednokrotny wybór z listy + własne „Inne”. */
    private function selectInneField(string $id, string $label, string $name, string $nameInne, array $options, string $cur): string
    {
        $known = false;
        $o = '<div class="fld" data-select-inne><label for="' . $this->h($id) . '">' . $this->h($label) . '</label>';
        $o .= '<select id="' . $this->h($id) . '" name="' . $this->h($name) . '" data-select-inne-sel>';
        $o .= '<option value="">— wybierz —</option>';
        foreach ($options as $opt) {
            $opt = (string)$opt;
            if ($opt === '') continue;
            $sel = ($cur !== '' && $cur === $opt) ? ' selected' : '';
            if ($sel) $known = true;
            $o .= '<option value="' . $this->h($opt) . '"' . $sel . '>' . $this->h($opt) . '</option>';
        }
        $inneSel = ($cur !== '' && !$known) ? ' selected' : '';
        $o .= '<option value="__inne__"' . $inneSel . '>Inne…</option></select>';
        $show = ($cur !== '' && !$known);
        $o .= '<input id="' . $this->h($id) . '-inne" name="' . $this->h($nameInne) . '" type="text" data-select-inne-txt maxlength="80" placeholder="Wpisz miejsce" value="' . $this->h($show ? $cur : '') . '"' . ($show ? '' : ' hidden') . '>';
        $o .= '</div>';
        return $o;
    }

    /** Lista podstron i kotwic do wyboru przy kafelku pod hasłem. */
    private function opcjeOdsylaczaKafelka(string $lok): array
    {
        $out = [];
        foreach ([
            '#transmisja' => 'Transmisja online',
            '#aktualnosci' => 'Aktualności',
            '#kazania' => 'Nauczanie',
            '#grupy' => 'Małe grupy',
            '#rodzina' => 'Dla rodziny',
            '#kontakt' => 'Kontakt',
            '#spolecznosc' => 'Społeczność',
        ] as $v => $lab) $out[] = ['value' => $v, 'label' => $lab, 'grupa' => 'Na tej stronie'];
        foreach ($this->stronyDoOdnosnika($lok) as $route => $tytul) {
            $out[] = ['value' => $route, 'label' => $tytul, 'grupa' => 'Podstrony'];
        }
        return $out;
    }

    /** Trasy podstron danej lokalizacji (do listy odnośników). */
    private function stronyDoOdnosnika(string $lok): array
    {
        $out = [];
        $root = $this->pagesRoot();
        $lok = trim($lok, '/');
        if ($lok === '' || $root === '') return $out;
        foreach (glob($root . '/*', GLOB_ONLYDIR) ?: [] as $d) {
            if (preg_replace('/^\d+\./', '', basename($d)) !== $lok) continue;
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($d, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if (!$f->isFile() || !str_ends_with($f->getFilename(), '.md')) continue;
                if ($f->getFilename() === 'lokalizacja.md') continue;
                $rel = substr(dirname($f->getPathname()), strlen($root) + 1);
                $routeP = '/' . implode('/', array_map(fn($p) => preg_replace('/^\d+\./', '', $p), explode('/', $rel)));
                if ($routeP === '/' . $lok || isset($out[$routeP])) continue;
                [$h] = $this->readMd($f->getPathname());
                $tytul = trim((string)($h['title'] ?? ''));
                if ($tytul === '') $tytul = ucfirst(str_replace('-', ' ', basename($routeP)));
                $out[$routeP] = $tytul;
            }
        }
        uksort($out, 'strnatcasecmp');
        return $out;
    }

    /** Wybór podstrony albo własny adres / kotwica. */
    private function odsylaczField(string $id, string $label, string $nameSel, string $nameUrl, array $opcje, string $cur): string
    {
        $cur = $this->czystyLink($cur);
        $known = false;
        $o = '<div class="fld fld-link" data-select-inne><label for="' . $this->h($id) . '-sel">' . $this->h($label) . '</label>';
        $o .= '<select id="' . $this->h($id) . '-sel" name="' . $this->h($nameSel) . '" data-select-inne-sel>';
        $o .= '<option value="">— bez odnośnika —</option>';
        $grupa = null;
        foreach ($opcje as $opt) {
            $val = (string)($opt['value'] ?? '');
            if ($val === '' || $val === '__inne__') continue;
            $g = (string)($opt['grupa'] ?? '');
            if ($g !== $grupa) {
                if ($grupa !== null) $o .= '</optgroup>';
                $grupa = $g;
                if ($g !== '') $o .= '<optgroup label="' . $this->h($g) . '">';
            }
            $sel = ($cur !== '' && $cur === $val) ? ' selected' : '';
            if ($sel) $known = true;
            $lab = (string)($opt['label'] ?? $val);
            $o .= '<option value="' . $this->h($val) . '"' . $sel . '>' . $this->h($lab) . '</option>';
        }
        if ($grupa !== null) $o .= '</optgroup>';
        $inneSel = ($cur !== '' && !$known);
        $o .= '<option value="__inne__"' . ($inneSel ? ' selected' : '') . '>Własny adres lub kotwica…</option></select>';
        $o .= '<input id="' . $this->h($id) . '" name="' . $this->h($nameUrl) . '" type="text" inputmode="url" data-select-inne-txt maxlength="240" placeholder="https://…  albo  /mokotow/strona  albo  #sekcja" value="' . $this->h($inneSel ? $cur : '') . '"' . ($inneSel ? '' : ' hidden') . '>';
        $o .= '<p class="hint">Jeśli wybierzesz podstronę albo wpiszesz adres, cały kafelek będzie klikalny.</p></div>';
        return $o;
    }

    /** Bezpieczny odnośnik: ścieżka, kotwica, http(s), mailto, tel. Odrzuca javascript: i data:. */
    private function czystyLink(string $raw, int $max = 240): string
    {
        $s = trim(str_replace(["\r", "\n", "\0"], '', strip_tags($raw)));
        $s = mb_substr(preg_replace('/\s+/u', '', $s) ?? $s, 0, $max);
        if ($s === '') return '';
        if (preg_match('/^(javascript|data|vbscript|file):/i', $s)) return '';
        if (preg_match('/^(#|\/|\.\/|\.\.\/|https?:\/\/|mailto:|tel:)/i', $s)) return $s;
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._~\/?#&=%-]*$/', $s)) return $s;
        return '';
    }

    private function listRow(string $name, string $i, array $row, array $fields): string
    {
        $o = '<div class="g-ed-row"><div class="g-ed-grid">';
        foreach ($fields as $f) {
            $key = $f[0];
            $label = $f[1];
            $type = $f[2] ?? 'text';
            $id = $name . '-' . $i . '-' . $key;
            if ($type === 'obszary') {
                $cur = $row[$key] ?? [];
                if (!is_array($cur)) $cur = $cur === '' ? [] : preg_split('/\s*,\s*/', (string)$cur);
                $o .= '<div class="fld g-ed-span"><span class="lab">' . $this->h($label) . '</span><div class="g-ed-checks">';
                foreach (['Mokotów', 'Ursynów', 'Online'] as $opt) {
                    $oid = $id . '-' . $opt;
                    $ck = in_array($opt, $cur, true) ? ' checked' : '';
                    $o .= '<label class="inline" for="' . $this->h($oid) . '"><input id="' . $this->h($oid) . '" type="checkbox" name="' . $this->h($name) . '[' . $i . '][' . $key . '][]" value="' . $this->h($opt) . '"' . $ck . '> ' . $this->h($opt) . '</label>';
                }
                $o .= '</div></div>';
                continue;
            }
            if ($type === 'chips') {
                $opts = $f[3] ?? [];
                $cur = $row[$key] ?? [];
                if (class_exists(Wybor::class)) {
                    if ($key === 'dzien') $cur = Wybor::dni($cur);
                    elseif ($key === 'czestotliwosc') $cur = Wybor::czestotliwosci($cur);
                    elseif ($key === 'dla_kogo') $cur = Wybor::dlaKogo($cur);
                    else $cur = Wybor::jakoLista($cur);
                    $opts = Wybor::opcje((array)$opts, $cur);
                } elseif (!is_array($cur)) {
                    $cur = $cur === '' ? [] : preg_split('/\s*,\s*/', (string)$cur);
                }
                $nm = $name . '[' . $i . '][' . $key . '][]';
                $o .= $this->chipsField($id, $label, $nm, (array)$opts, (array)$cur, true, 'Możesz zaznaczyć kilka. Jeśli brakuje pozycji, dopisz ją w „Inne”.');
                continue;
            }
            if ($type === 'select-inne') {
                $opts = $f[3] ?? [];
                $cur = trim((string)($row[$key] ?? ''));
                $known = array_values(array_filter(array_map('strval', (array)$opts), fn($v) => $v !== ''));
                if ($cur !== '' && !in_array($cur, $known, true)) $known[] = $cur;
                $o .= $this->selectInneField($id, $label, $name . '[' . $i . '][' . $key . ']', $name . '[' . $i . '][' . $key . '_inne]', $known, $cur);
                continue;
            }
            $val = $this->h((string)($row[$key] ?? ''));
            $nm = $this->h($name) . '[' . $i . '][' . $this->h($key) . ']';
            $ctrl = $type === 'textarea'
                ? '<textarea id="' . $this->h($id) . '" name="' . $nm . '" rows="3">' . $val . '</textarea>'
                : '<input id="' . $this->h($id) . '" name="' . $nm . '" type="text" value="' . $val . '">';
            $o .= $this->field($id, $label, $ctrl);
        }
        $o .= '</div><p class="g-ed-del"><button type="button" class="btn small ghost" data-del-row>Usuń</button></p></div>';
        return $o;
    }

    private function listEditor(string $name, string $label, array $rows, array $fields, string $hint, string $addLabel): string
    {
        if (!$rows) $rows = [[]];
        $o = '<fieldset class="g-ed" data-list="' . $this->h($name) . '"><legend>' . $this->h($label) . '</legend>';
        if ($hint !== '') $o .= '<p class="hint">' . $this->h($hint) . '</p>';
        $o .= '<div class="g-ed-rows">';
        foreach (array_values($rows) as $i => $row) $o .= $this->listRow($name, (string)$i, is_array($row) ? $row : [], $fields);
        $o .= '</div><p><button type="button" class="btn small" data-add-row="1">' . $this->h($addLabel) . '</button></p>';
        $o .= '<template>' . $this->listRow($name, '__i__', [], $fields) . '</template></fieldset>';
        return $o;
    }

    private function grupyFormFields(array $h): string
    {
        // t457u: kolejność i nazwy jak na stronie: Pytania → Dlaczego małe grupy → Lista małych grup → Gdzie się spotykamy → Jak dołączyć → Skontaktuj się i dołącz
        $sek = fn(string $t, string $hint = '') => '<h3 class="g-ed-sek" style="margin:1.8rem 0 .4rem">' . $this->h($t) . '</h3>' . ($hint !== '' ? '<p class="hint">' . $this->h($hint) . '</p>' : '');
        $o = '<p class="hint">Sekcje poniżej są w tej samej kolejności i pod tymi samymi nazwami co na stronie. Na stronie widać zmiany po zapisaniu. Wpisuj tylko prawdziwe dane — tak jak na oficjalnej liście.</p>';
        $o .= $sek('1. Pytania', 'Na samej górze strony, jako rozwijane pytania. Gdy lista jest pusta, sekcji nie ma.');
        $o .= $this->listEditor('faq', 'Pytania', (array)($h['faq'] ?? []), [
            ['pytanie', 'Pytanie'], ['odpowiedz', 'Odpowiedź', 'textarea'],
        ], 'Odpowiedzi tylko na podstawie istniejącego tekstu.', 'Dodaj pytanie');
        $o .= $sek('2. Dlaczego małe grupy');
        $o .= $this->field('opis', 'Tekst pod nagłówkiem „Dlaczego małe grupy”', '<textarea id="opis" name="opis" rows="4">' . $this->h((string)($h['opis'] ?? '')) . '</textarea>');
        $o .= $this->listEditor('dlaczego', 'Kafelki „Dlaczego małe grupy”', (array)($h['dlaczego'] ?? []), [
            ['tytul', 'Nagłówek'], ['tekst', 'Tekst', 'textarea'],
        ], 'Krótkie punkty z istniejącego tekstu strony, bez nowych obietnic.', 'Dodaj punkt');
        $o .= $sek('3. Lista małych grup', 'Nad listą są cztery rozwijane filtry, które budują się same z kart grup: Obszar ← „Gdzie pokazać”, Dzień ← „Dzień tygodnia”, Miejsce ← „Miejsce / dzielnica”, Dla kogo ← „Dla kogo”. Opcje i liczby grup w nawiasach pojawiają się automatycznie. Miejsce wybieraj z listy (albo „Inne…” tylko dla nowego miejsca) i pisz je zawsze tak samo – inaczej „Mokotów” i „Mokotow” będą dwiema osobnymi opcjami filtra.');
        $grupy = (array)($h['grupy'] ?? []);
        $miejsca = [];
        $czestU = [];
        $dkU = [];
        foreach ($grupy as $gr) {
            if (!empty($gr['miejsce'])) $miejsca[] = (string)$gr['miejsce'];
            if (class_exists(Wybor::class)) {
                $czestU = array_merge($czestU, Wybor::czestotliwosci($gr['czestotliwosc'] ?? []));
                $dkU = array_merge($dkU, Wybor::dlaKogo($gr['dla_kogo'] ?? []));
            }
        }
        $miejsca = array_values(array_unique($miejsca));
        sort($miejsca, SORT_NATURAL | SORT_FLAG_CASE);
        $dniOpts = class_exists(Wybor::class) ? Wybor::DNI : ['Poniedziałek','Wtorek','Środa','Czwartek','Piątek','Sobota','Niedziela'];
        $czestOpts = class_exists(Wybor::class) ? Wybor::opcje(Wybor::CZESTOTLIWOSC_GRUPY, $czestU) : $czestU;
        $dkOpts = class_exists(Wybor::class) ? Wybor::opcje(Wybor::DLA_KOGO_GRUPY, $dkU) : $dkU;
        $o .= $this->listEditor('grupy', 'Lista grup', $grupy, [
            ['id', 'Identyfikator (np. dziekonscy)'],
            ['prowadzacy', 'Prowadzący (imiona i nazwiska jak na liście)'],
            ['nazwa', 'Nazwa grupy (jeśli jest)'],
            ['miejsce', 'Miejsce / dzielnica', 'select-inne', $miejsca],
            ['dzien', 'Dzień tygodnia', 'chips', $dniOpts],
            ['godzina', 'Godzina (puste, jeśli nie ma na liście)'],
            ['czestotliwosc', 'Częstotliwość', 'chips', $czestOpts],
            ['dla_kogo', 'Dla kogo', 'chips', $dkOpts],
            ['obszary', 'Gdzie pokazać', 'obszary'],
        ], 'Jedna karta na grupę. Dzień, częstotliwość i „dla kogo” można zaznaczyć kilka naraz – grupa pojawi się wtedy przy każdej zaznaczonej opcji filtra. Jeśli grupa jest na liście Mokotowa i Ursynowa, zaznacz oba obszary zamiast wpisywać ją dwa razy.', 'Dodaj grupę');
        $o .= $sek('4. Gdzie się spotykamy', 'Ta sekcja nie ma własnych pól: lista miejsc w podziale na obszary tworzy się sama z pól „Miejsce / dzielnica” i „Gdzie pokazać” w kartach grup.');
        $o .= $sek('5. Jak dołączyć');
        $o .= $this->listEditor('kroki', 'Jak dołączyć', (array)($h['kroki'] ?? []), [
            ['tytul', 'Nagłówek kroku'], ['tekst', 'Opis', 'textarea'],
        ], 'Zwykle trzy kroki, zgodne z oficjalnym sposobem zapisu (kontakt z pastorem albo malagrupa@). Gdy lista jest pusta, sekcji nie ma.', 'Dodaj krok');
        $o .= $sek('6. Skontaktuj się i dołącz');
        $o .= $this->field('zaproszenie', 'Zdanie zapraszające (przed adresem e-mail)', '<textarea id="zaproszenie" name="zaproszenie" rows="2">' . $this->h((string)($h['zaproszenie'] ?? '')) . '</textarea>');
        $o .= $this->field('pytania_email', 'Adres e-mail do pytań (w zdaniu zapraszającym i na dole sekcji)', '<input id="pytania_email" name="pytania_email" type="email" value="' . $this->h((string)($h['pytania_email'] ?? '')) . '">');
        $o .= $this->listEditor('kontakty', 'Karty pastorów', (array)($h['kontakty'] ?? []), [
            ['obszar', 'Obszar (nagłówek karty)'], ['osoba', 'Osoba (z tytułem, jak na stronie)'], ['telefon', 'Telefon → przycisk „Zadzwoń”'], ['email', 'E-mail → przycisk „Napisz”'],
        ], 'Ciemne karty z jasnymi przyciskami. Pusty telefon lub e-mail = brak tego przycisku. Tylko oficjalne dane pastorów.', 'Dodaj kontakt');
        return $o;
    }

    private function pagesList(): void
    {
        $b = $this->h($this->base());
        $mode = $this->sortMode();
        $this->sortPath = '/strony';
        $o = '<p class="lead">Wybierz stronę, którą chcesz zmienić.</p><div class="lists-toolbar">' . $this->sortBox($mode, 'Domyślnie (jak w menu strony)') . '</div><div class="lists">';
        // t353u: przejrzyste pogrupowanie stron według stron zbiorczych + osobne strony
        $rootUrl = rtrim($this->grav['uri']->rootUrl(false), '/');
        $C = $this->coRobimyClass();
        $crSlugs = array_flip($C::adresy());
        $order = ['poznaj-nas' => 'Poznaj nas', 'co-robimy' => 'Co robimy (działalności)', '_osobne' => 'Osobne strony'];
        $groups = [];
        foreach ($this->sortRows($this->editablePages(), $mode) as $p) {
            $sl = preg_replace('/^\d+\./', '', basename((string)$p['rel']));
            if (($p['zbiorcza_slug'] ?? '') !== '') $gk = $p['zbiorcza_slug'];
            elseif (isset($crSlugs[$sl])) $gk = 'co-robimy';
            else $gk = '_osobne';
            if (!isset($order[$gk])) $order[$gk] = (string)($p['zbiorcza'] ?: 'Osobne strony');
            $groups[$gk][] = $p;
        }
        foreach ($order as $gk => $gTitle) {
            if (empty($groups[$gk])) continue;
            $list = $groups[$gk];
            $lok = (string)($list[0]['lok'] ?? 'mokotow');
            if ($gk === 'co-robimy') $pvBtn = '<a class="btn small ghost" href="' . $b . '/co-robimy">Układ kafelków Co robimy</a>';
            elseif ($gk !== '_osobne') $pvBtn = '<a class="btn small ghost" href="' . $this->h($rootUrl . '/' . $lok . '/' . $gk . '?podglad=panel') . '">Podgląd z klikalnymi sekcjami</a>';
            else $pvBtn = '';
            $o .= '<section class="list pages-group"><div class="pg-head"><h2>' . $this->h($gTitle) . ' <span class="pg-cnt">(' . count($list) . ')</span></h2>' . $pvBtn . '</div><ul class="items">';
            foreach ($list as $p) {
                $href = $b . '/strona/' . $this->h(implode('/', array_map('rawurlencode', explode('/', $p['rel']))));
                $o .= '<li><span class="it"><a class="ttl" href="' . $href . '">' . $this->h($p['tytul']) . '</a>'
                    . (($p['zbiorcza'] ?? '') !== '' ? ' <span class="chip-zb">→ ' . $this->h($p['zbiorcza']) . '</span>' : '')
                    . (!empty($p['ukryta']) ? ' <span class="chip-ukr">Ukryta</span>' : '')
                    . '<small>' . $this->h(trim($p['nad'] . ' · edytowano ' . $this->plDate(date('Y-m-d H:i', $p['mtime'])), ' ·')) . '</small></span>'
                    . '<span class="acts"><a class="btn small" href="' . $href . '">Edytuj</a><a class="btn small ghost" href="' . $this->h($rootUrl . $p['route']) . '" target="_blank" rel="noopener">Zobacz</a></span></li>';
            }
            $o .= '</ul></section>';
        }
        $o .= '</div><p class="hint">Napisy i zdjęcie na stronie głównej zmienisz w kafelku <a href="' . $b . '/strona-glowna">Strona główna</a>. Menu, godziny i transmisję zmienia opiekun strony.</p>';
        $this->render('Edytuj strony', $o);
    }

    private function editPage(string $rel, string $method): void
    {
        $pages = $this->editablePages();
        $rel = rawurldecode($rel);
        if (!isset($pages[$rel])) $this->redirect('strony', '');
        $file = $this->pagesRoot() . '/' . $rel . '/tresc.md';
        [$h, $content] = $this->readMd($file);
        $errors = [];
        if ($method !== 'POST') $content = $this->editorHtml($file, $content);
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Zapisz jeszcze raz.';
            $t = trim((string)($_POST['tytul'] ?? ''));
            if ($t === '') $errors[] = 'Wpisz tytuł strony.';
            $h['title'] = $t;
            $h['nadtytul'] = trim((string)($_POST['nadtytul'] ?? ''));
            // t358u: ukrycie dużego tytułu na samej stronie (nazwa zostaje w menu, pasku sekcji i panelu)
            if (isset($_POST['naglowek_tlo_pole'])) { if (!empty($_POST['naglowek_tlo'])) $h['naglowek'] = 'tlo'; else unset($h['naglowek']); } // t475u
            if (isset($_POST['ukryj_tytul_pole'])) { if (!empty($_POST['ukryj_tytul'])) $h['ukryj_tytul'] = true; else unset($h['ukryj_tytul']); }
            $h['wstep'] = trim((string)($_POST['wstep'] ?? ''));
            if ($h['wstep'] === '') unset($h['wstep']);
            // t348u: widoczność strony (standardowe pole Grav `published`; brak pola = widoczna)
            if (isset($_POST['widocznosc_pole'])) {
                if (!empty($_POST['widoczna'])) unset($h['published']); else $h['published'] = false;
            }
            // t362u: tło sekcji na stronie zbiorczej (puste = automatycznie)
            if (isset($_POST['sekcja_tlo'])) { $tl = (string)$_POST['sekcja_tlo']; if (in_array($tl, ['cream', 'white', 'dark'], true)) $h['sekcja_tlo'] = $tl; else unset($h['sekcja_tlo']); }
            // t345u: przypisanie do strony zbiorczej; zapis tylko, gdy różni się od domyślnego
            if (isset($_POST['sekcja_zbiorcza'])) {
                $zbOpc = $this->zbiorczeStrony($this->pagesRoot() . '/' . explode('/', $rel)[0]);
                $zbV = trim((string)$_POST['sekcja_zbiorcza']);
                $zbSl = preg_replace('/^\d+\./', '', basename($rel));
                $zbDom = class_exists(\Grav\Theme\Schpulawska\Poznaj::class) ? \Grav\Theme\Schpulawska\Poznaj::domyslna($zbSl) : 'brak';
                if ($zbV !== 'brak' && !isset($zbOpc[$zbV])) $zbV = $zbDom;
                if ($zbV === $zbDom) unset($h['sekcja_zbiorcza']); else $h['sekcja_zbiorcza'] = $zbV;
            }
            $content = $this->saveHtml((string)($_POST['tresc'] ?? ''), dirname($file));
            if (!$errors) {
                try {
                    $img = $this->upload('zdjecie', dirname($file));
                    if ($img !== '') $h['zdjecie'] = $img;
                    elseif ($gal = $this->copyFromGallery((string)($_POST['galeria_plik'] ?? ''), dirname($file))) $h['zdjecie'] = $gal;
                    elseif (!empty($_POST['usun_zdjecie'])) unset($h['zdjecie']);
                } catch (\DomainException $e) { $errors[] = $e->getMessage(); }
            }
            // t490u: zdjęcie i cytat pastora na stronie „Odwiedź nas” (nagłówek `odwiedz`)
            if (!$errors && isset($_POST['pastor_pole']) && is_array($h['odwiedz'] ?? null)) {
                try {
                    $pImg = $this->upload('pastor_plik', dirname($file));
                    if ($pImg === '') $pImg = $this->copyFromGallery((string)($_POST['pastor_galeria'] ?? ''), dirname($file));
                    if ($pImg !== '') $h['odwiedz']['pastor_zdjecie'] = $pImg;
                    elseif (!empty($_POST['pastor_usun'])) unset($h['odwiedz']['pastor_zdjecie']);
                } catch (\DomainException $e) { $errors[] = $e->getMessage(); }
                $ps = (string)($_POST['pastor_styl'] ?? 'wyciety');
                $h['odwiedz']['pastor_styl'] = in_array($ps, ['wyciety', 'kolo'], true) ? $ps : 'wyciety';
                $h['odwiedz']['pastor_efekt'] = !empty($_POST['pastor_efekt']);
                $h['odwiedz']['pastor_cytat_styl'] = (string)($_POST['pastor_cytat_styl'] ?? '') === 'klasyczny' ? 'klasyczny' : 'nowoczesny';
                foreach (['pastor_osoba' => 80, 'pastor_rola' => 80, 'pastor_cytat' => 600] as $pk => $pl) {
                    if (isset($_POST[$pk])) $h['odwiedz'][$pk] = mb_substr(trim(strip_tags((string)$_POST[$pk])), 0, $pl);
                }
                // t493u: pozostałe pasy strony (widoczność, internet, adres i mapa)
                foreach (['pokaz_pastor', 'pokaz_media', 'pokaz_adres'] as $pk) $h['odwiedz'][$pk] = !empty($_POST['odw_' . $pk]);
                $h['odwiedz']['media_tytul'] = mb_substr(trim(strip_tags((string)($_POST['odw_media_tytul'] ?? ''))), 0, 120);
                $typy = ['fb', 'yt', 'ig', 'sp', 'ap', 'www'];
                $rows = [];
                foreach ((array)($_POST['odw_m_nazwa'] ?? []) as $i => $nz) {
                    $nz = mb_substr(trim(strip_tags((string)$nz)), 0, 80);
                    $ln = trim((string)($_POST['odw_m_link'][$i] ?? ''));
                    if (!empty($_POST['odw_m_usun'][$i]) || ($nz === '' && $ln === '')) continue;
                    if ($ln !== '' && !preg_match('~^(https?://|/)~i', $ln)) $ln = 'https://' . ltrim($ln, '/');
                    $ty = (string)($_POST['odw_m_typ'][$i] ?? 'www');
                    $rows[] = ['k' => (float)($_POST['odw_m_kol'][$i] ?? $i), 'i' => $i, 'v' => ['typ' => in_array($ty, $typy, true) ? $ty : 'www', 'nazwa' => $nz, 'opis' => mb_substr(trim(strip_tags((string)($_POST['odw_m_opis'][$i] ?? ''))), 0, 160), 'link' => mb_substr($ln, 0, 400)]];
                }
                usort($rows, fn($a, $b) => [$a['k'], $a['i']] <=> [$b['k'], $b['i']]);
                $h['odwiedz']['media'] = array_column($rows, 'v');
                $adr = preg_split('/\r?\n/', trim(strip_tags(str_ireplace(['<br>', '<br/>', '<br />'], "\n", (string)($_POST['odw_adres'] ?? '')))));
                $h['odwiedz']['adres'] = implode('<br>', array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 160), $adr), 'strlen'));
                $mapa = trim((string)($_POST['odw_mapa'] ?? ''));
                if (preg_match('~src=["\']([^"\']+)~i', $mapa, $mm)) $mapa = html_entity_decode($mm[1]);
                if ($mapa !== '' && !preg_match('~^https://(www\.)?(google\.[a-z.]+/maps|maps\.google\.[a-z.]+)/~i', $mapa)) { $errors[] = 'Mapa: wklej link „Umieść mapę” z Map Google (adres zaczyna się od https://www.google.com/maps/embed…) albo cały kod <iframe>.'; }
                else $h['odwiedz']['mapa'] = $mapa;
            }
            if (!$errors) {
                try { $this->zapiszGalerieStrony($h, dirname($file)); } catch (\DomainException $e) { $errors[] = $e->getMessage(); }
            }
            if (!$errors) {
                if ($this->isGrupyPage($rel, $h)) $h = $this->saveGrupyFields($h);
                $h['zmienione_przez'] = $this->user->username;
                $this->writeMd($file, $h, $content);
                $this->poZapisie('strona/' . $rel, 'strony', 'Zapisano stronę „' . $t . '”.');
            }
        }
        if ($errors && $this->chceAjax()) $this->bladJson($errors);
        $o = '<form method="post" enctype="multipart/form-data" class="card form form-cards" novalidate>' . $this->tok();
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $grupyPage = $this->isGrupyPage($rel, $h);
        $h['_dir'] = dirname($file);
        $heroPole = $this->imageField($h['zdjecie'] ?? '', 'strona', $h, 'Zdjęcie w nagłówku strony',
            $grupyPage
                ? 'To zdjęcie jest tłem u góry strony „' . (string)($h['title'] ?? '') . '”, za okruszkami, tytułem i przyciskami. Wgraj nowe z dysku („Wgraj z dysku”) albo kliknij „Wybierz z galerii” i wskaż zdjęcie ze wspólnej galerii (tam też możesz wgrać plik z dysku). Najlepiej poziome, min. 1920×800 px (JPG, PNG, WEBP). Duże zdjęcia strona sama zmniejszy. Zmiana pojawi się po zapisaniu.'
                : 'Gdy wyżej włączone jest „Zdjęcie jako tło nagłówka”, to zdjęcie wypełnia całą szerokość u góry strony, za tytułem (najlepiej poziome, min. 1920×800 px). Gdy wyłączone – zdjęcie pokazuje się pod tytułem. Wgraj nowe z dysku („Wgraj z dysku”) albo kliknij „Wybierz z galerii” i wskaż zdjęcie ze wspólnej galerii. Duże zdjęcia strona sama zmniejszy. Zmiana pojawi się po zapisaniu.',
            $grupyPage ? 'Usuń obecne zdjęcie (wróci zdjęcie domyślne)' : 'Usuń obecne zdjęcie');
        $toc = [['naglowek', 'Nagłówek']];
        if ($grupyPage) $toc[] = ['grupy', 'Lista grup'];
        $toc[] = ['tresc', $grupyPage ? 'Treść' : 'Treść strony'];
        if (is_array($h['odwiedz'] ?? null)) { $toc[] = ['pastor', 'Zaproszenie pastora']; $toc[] = ['internet', 'Internet']; $toc[] = ['adres', 'Adres i mapa']; }
        $toc[] = ['galeria-strony', 'Galeria zdjęć'];
        $o .= $this->formToc($toc);
        $o .= $this->formCard('naglowek', 'Nagłówek', 'Tytuł, mały napis i wstęp widoczne u góry strony.', '#7a6a9e',
            $this->field('tytul', 'Tytuł strony', '<input id="tytul" name="tytul" required value="' . $this->h((string)($h['title'] ?? '')) . '">')
            . ($grupyPage ? '' : '<input type="hidden" name="naglowek_tlo_pole" value="1">'
            . $this->switchField('naglowek_tlo', 'Zdjęcie jako tło nagłówka (jak „Poznaj nas”)', ($h['naglowek'] ?? '') === 'tlo', 'Zdjęcie strony wypełnia całą szerokość u góry, przyciemnione, z okruszkami, nadtytułem i tytułem na zdjęciu. Wymień je w polu „Zdjęcie w nagłówku strony” poniżej (najlepiej poziome, min. 1920×800 px). Wyłączone = zdjęcie pod tytułem.'))
            . '<input type="hidden" name="ukryj_tytul_pole" value="1">'
            . $this->switchField('ukryj_tytul', 'Ukryj tytuł na stronie', !empty($h['ukryj_tytul']), 'Nazwa nadal będzie widoczna w menu, pasku sekcji i panelu — zniknie tylko duży nagłówek na samej stronie, np. gdy wystarczy logo.')
            . $this->field('nadtytul', 'Mały napis nad tytułem', '<input id="nadtytul" name="nadtytul" value="' . $this->h((string)($h['nadtytul'] ?? '')) . '">', 'Np. „Co robimy” albo „Poznaj nas”.', 'fld-short')
            . $this->emojiField('wstep', 'Wstęp (nieobowiązkowy)', (string)($h['wstep'] ?? ''), 'Krótki tekst pod tytułem (zwykły tekst, można dodać emoji).', 2)
            . $this->zbiorczaPole($rel, $h)
            . $this->field('sekcja_tlo', 'Tło sekcji na stronie zbiorczej', $this->selectOpts('sekcja_tlo', ['' => 'Automatycznie (naprzemiennie)', 'cream' => 'Jasnokremowe', 'white' => 'Białe', 'dark' => 'Ciemne'], in_array((string)($h['sekcja_tlo'] ?? ''), ['cream', 'white', 'dark'], true) ? (string)$h['sekcja_tlo'] : ''), 'Np. „Białe”, gdy logo z ciemnym napisem ginie na ciemnym tle.', 'fld-short')
            . '<input type="hidden" name="widocznosc_pole" value="1">'
            . $this->switchField('widoczna', 'Widoczna na stronie', !array_key_exists('published', $h) || !empty($h['published']), 'Wyłącz, żeby ukryć stronę: zniknie spod swojego adresu i ze strony zbiorczej (pozostałe sekcje przenumerują się same). Na tej liście w panelu zostaje z etykietą „Ukryta”.')
            . $heroPole, '✎');
        if ($grupyPage) $o .= $this->formCard('grupy', 'Lista grup', 'Poszczególne grupy: nazwa, opis i dane kontaktowe.', '#6b4f9a', $this->grupyFormFields($h), '◎');
        $o .= $this->formCard('tresc', $grupyPage ? 'Treść' : 'Treść strony', $grupyPage ? 'Dodatkowy tekst pod listą grup (zwykle pusty).' : 'Główny tekst strony. Zdjęcie strony jest w karcie „Nagłówek” powyżej.', '#8a6d1f',
            $this->richField('tresc', $grupyPage ? 'Tekst dodatkowy (zwykle pusty — lista jest w polach powyżej)' : 'Treść strony', $content, (!empty($h['odwiedz']) ? 'Pod tą treścią strona sama dokłada pasy: cytat pastora, kafelki „Nasza obecność w internecie” oraz adres z mapą – edytujesz je niżej w kartach „Zaproszenie pastora”, „Nasza obecność w internecie” i „Adres i mapa”, nie wklejaj ich tutaj. ' : '') . 'Pisz jak w edytorze tekstu: pogrubienie, kolory tekstu i tła (ikony A i marker), emoji (buźka), listy, linki, zdjęcia i tabele. Zmiany widać po zapisaniu.', 'full', $this->base() . '/obraz/strona/' . implode('/', array_map('rawurlencode', explode('/', $rel))))
            , '🖼');
        if (is_array($h['odwiedz'] ?? null)) {
            $O = $h['odwiedz'];
            $o .= $this->formCard('pastor', 'Zaproszenie pastora', 'Ciemny pas z cytatem i zdjęciem pastora pod treścią strony.', '#3a3a3a', $this->switchField('odw_pokaz_pastor', 'Pokaż ten pas', ($O['pokaz_pastor'] ?? true) !== false, '') . $this->pastorPola($O, dirname($file)), '☺');
            $o .= $this->formCard('internet', 'Nasza obecność w internecie', 'Kafelki z linkami do Facebooka, YouTube, Instagrama, podcastów itd.', '#2f5d62', $this->odwMediaPola($O), '↗');
            $o .= $this->formCard('adres', 'Adres i mapa', 'Ciemny pas na dole strony: adres i mapa Google.', '#1f2a33', $this->odwAdresPola($O), '⌂');
        }
        $o .= $this->formCard('galeria-strony', 'Galeria zdjęć', 'Kilka zdjęć na stronie: pokaz slajdów z przejściami albo siatka zdjęć obok siebie.', '#3f6f5a', $this->galeriaStronyEdytor($h, dirname($file)), '▦');
        $o .= $this->saveBar('Zapisz zmiany', $this->base() . '/strony') . '</form>';
        $zbSl = $this->sekcjaZbiorcza(preg_replace('/^\d+\./', '', basename($rel)), $h);
        $this->render('Edycja strony: ' . ($h['title'] ?? ''), $this->previewShell($o, 'strona', ['rel' => $rel, 'zbiorcza' => ($zbSl !== '' && $zbSl !== 'brak') ? $zbSl : '']));
    }

    /* ---------------------------- podgląd na żywo i wskazówka na telefon ---------------------------- */

    private function phoneHint(): string
    {
        if (!$this->user) return '';
        return '<aside class="phone-hint" data-phone-hint><button type="button" aria-label="Zamknij wskazówkę">×</button>'
            . '<p>Edycja na telefonie jest niezalecana z powodu grubych paluchów i nieskoordynowanych ruchów 🙂</p>'
            . '<p>Lepiej usiądź do komputera, ale jeśli musisz — dasz radę.</p></aside>';
    }

    /** Opakowuje formularz edycji: po lewej pola, po prawej (na telefonie po przycisku „Podgląd”) ramka z niezapisanej treści. */
    private function previewShell(string $form, string $typ, array $meta = []): string
    {
        $data = '';
        foreach ($meta as $k => $v) if ($v !== '' && $v !== null) $data .= ' data-pv-' . $k . '="' . $this->h((string)$v) . '"';
        $views = '';
        if ($typ === 'aktualnosc') {
            $views = '<div class="ed-prev-views" role="tablist" aria-label="Rodzaj podglądu">'
                . '<button type="button" class="chip-btn" data-pv-widok="artykul" aria-pressed="true">Wpis</button>'
                . '<button type="button" class="chip-btn" data-pv-widok="karta" aria-pressed="false" title="Prawdziwa strona główna z niezapisanymi zmianami tego wpisu; inne wpisy jak są zapisane">Strona główna (na żywo)</button>'
                . '</div>'
                . '<div class="ed-prev-views pv-warianty" data-pv-warianty hidden role="group" aria-label="Porównaj tło wyróżnienia (bez zapisu)"><small>Tło:</small>'
                . '<button type="button" class="chip-btn" data-pv-wariant="rozmyte">Rozmyte</button><button type="button" class="chip-btn" data-pv-wariant="kolor">Wybrany kolor</button>'
                . '<button type="button" class="chip-btn" data-pv-wariant="grafika">Własna grafika</button><button type="button" class="chip-btn" data-pv-wariant="brak">Brak</button></div>';
        } elseif ($typ === 'strona' && !empty($meta['zbiorcza'])) {
            $views = '<div class="ed-prev-views" role="tablist" aria-label="Rodzaj podglądu">'
                . '<button type="button" class="chip-btn" data-pv-widok="strona" aria-pressed="true">Ta strona</button>'
                . '<button type="button" class="chip-btn" data-pv-widok="zbiorcza" aria-pressed="false">Strona zbiorcza</button>'
                . '</div>';
        }
        $this->pageKind = 'edycja';
        return '<div class="ed-split tab-form" data-podglad data-pv-typ="' . $this->h($typ) . '"' . $data . '>'
            . '<div class="ed-tools">'
            . '<button type="button" class="btn small ghost ed-toggle" data-pv-toggle aria-pressed="true" title="Pokaż albo ukryj podgląd na żywo. Ustawienie zostanie zapamiętane."><span class="sw" aria-hidden="true"></span><span class="lbl">Podgląd: włączony</span></button>'
            . '<div class="ed-tabs" role="tablist" aria-label="Formularz albo podgląd"><button type="button" role="tab" data-pv-tab="form" aria-selected="true">Formularz</button><button type="button" role="tab" data-pv-tab="prev" aria-selected="false">Podgląd</button></div>'
            . '</div>'
            . $form
            . '<div class="ed-gutter" role="separator" aria-orientation="vertical" aria-label="Szerokość formularza i podglądu. Strzałki w lewo i w prawo zmieniają szerokość, Enter przywraca domyślną." tabindex="0" title="Przeciągnij, aby zmienić szerokość. Dwuklik przywraca domyślną." data-pv-gutter></div>'
            . '<aside class="ed-prev" data-pv-pane>'
            . '<div class="ed-prev-bar"><div><p class="ed-prev-h">Podgląd</p><p class="hint">Kliknij w sekcję na podglądzie, żeby przejść do jej edycji. Zmiany na stronie pojawią się po „Zapisz zmiany”.</p></div>'
            . $views
            . '<div class="ed-prev-dev" role="group" aria-label="Urządzenie w podglądzie">'
            . '<button type="button" class="chip-btn" data-pv-dev="390" aria-pressed="false" title="Telefon (390 px)"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><rect x="7" y="2.5" width="10" height="19" rx="2.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M11 18.5h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><span>Telefon</span></button>'
            . '<button type="button" class="chip-btn" data-pv-dev="820" aria-pressed="false" title="Tablet (820 px)"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><rect x="4" y="3" width="16" height="18" rx="2.2" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M11 18h2" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><span>Tablet</span></button>'
            . '<button type="button" class="chip-btn" data-pv-dev="1366" aria-pressed="true" title="Komputer (1366 px)"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true"><rect x="3" y="4.5" width="18" height="12" rx="1.8" fill="none" stroke="currentColor" stroke-width="1.8"/><path d="M8 20h8M12 16.5V20" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg><span>Komputer</span></button>'
            . '</div>'
            . '</div>'
            . '<div class="ed-prev-stage" data-pv-stage><iframe class="ed-prev-frame" title="Podgląd strony" sandbox="allow-same-origin allow-scripts allow-popups allow-popups-to-escape-sandbox" referrerpolicy="same-origin"></iframe></div>'
            . '<p class="ed-prev-status hint" data-pv-status aria-live="polite"></p>'
            . '</aside></div>';
    }

    /** POST /panel/podglad – HTML podglądu z niezapisanych pól (nic nie zapisuje, nic nie zostaje na dysku). */
    private function preview(string $method): void
    {
        if ($method !== 'POST') { http_response_code(405); echo 'Podgląd jest dostępny tylko z formularza edycji.'; exit; }
        if (!$this->checkCsrf()) { http_response_code(403); echo 'Formularz był otwarty zbyt długo. Odśwież stronę i spróbuj jeszcze raz.'; exit; }
        require_once __DIR__ . '/classes/Podglad.php';
        $html = (new \Grav\Plugin\Panel\Podglad($this->grav, [
            'pagesRoot' => $this->pagesRoot(),
            'pagesUrl' => $this->pagesUrl(),
            'itemFile' => fn(string $t, string $s) => $this->itemFile($t, $s),
            'readMd' => fn(string $f) => $this->readMd($f),
            'saveHtml' => fn(string $h, ?string $d) => $this->saveHtml($h, $d),
            'inlineHtml' => fn(string $h) => $this->inlineHtml($h),
            'isGrupyPage' => fn(string $r, array $h) => $this->isGrupyPage($r, $h),
            'grupyFromPost' => fn(array $h) => $this->saveGrupyFields($h),
            'editablePages' => fn() => $this->editablePages(),
            'homeFiles' => fn() => $this->homeFiles(),
            'galeria' => $this->galeria(),
        ]))->render($_POST);
        while (ob_get_level() > 0) @ob_end_clean();
        echo $html;
        exit;
    }

    /* ---------------------------- widok ---------------------------- */

    private function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    private function tok(): string { return '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">'; }


    /* ---------------------------- historia zmian (tylko panel.historia) ---------------------------- */

    private function mozeHistorie(): bool
    {
        return Historia::moze($this->user);
    }

    private function requireHistoria(): void
    {
        if ($this->mozeHistorie()) return;
        http_response_code(403);
        $this->render('Brak dostępu', '<p class="lead">Ten dział jest dostępny tylko dla opiekuna historii zmian. <a href="' . $this->h($this->base()) . '">Wróć do panelu</a>.</p>');
        exit;
    }

    private function historiaDir(): string
    {
        return Historia::katalog($this->grav);
    }

    private function historiaLista(): void
    {
        $dir = $this->historiaDir();
        $kto = trim((string)($_GET['kto'] ?? ''));
        $od = trim((string)($_GET['od'] ?? ''));
        $do = trim((string)($_GET['do'] ?? ''));
        if ($od !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $od)) $od = '';
        if ($do !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $do)) $do = '';
        $lista = Historia::lista($dir, ['kto' => $kto, 'od' => $od, 'do' => $do]);
        $strona = max(1, (int)($_GET['strona'] ?? 1));
        $naStronie = 30;
        $razem = count($lista);
        $stron = max(1, (int)ceil($razem / $naStronie));
        if ($strona > $stron) $strona = $stron;
        $wycinek = array_slice($lista, ($strona - 1) * $naStronie, $naStronie);
        $b = $this->h($this->base());
        $qs = static function (array $extra) use ($kto, $od, $do): string {
            $q = array_filter(['kto' => $kto, 'od' => $od, 'do' => $do] + $extra, fn($v) => $v !== '' && $v !== null);
            return $q ? ('?' . http_build_query($q)) : '';
        };
        $autorzy = Historia::autorzy($dir);
        $filt = '<form method="get" class="hist-filtry" action="' . $b . '/historia">'
            . '<label>Redaktor <select name="kto"><option value="">Wszyscy</option>';
        foreach ($autorzy as $id => $nazwa) {
            $filt .= '<option value="' . $this->h($id) . '"' . ($kto === $id ? ' selected' : '') . '>' . $this->h($nazwa) . ($nazwa !== $id ? ' (' . $this->h($id) . ')' : '') . '</option>';
        }
        $filt .= '</select></label>'
            . '<label>Od <input type="date" name="od" value="' . $this->h($od) . '"></label>'
            . '<label>Do <input type="date" name="do" value="' . $this->h($do) . '"></label>'
            . '<button class="btn small" type="submit">Filtruj</button>'
            . (($kto || $od || $do) ? '<a class="btn small ghost" href="' . $b . '/historia">Wyczyść</a>' : '')
            . '</form>';
        $o = '<p class="lead">Każda zmiana w panelu: kto ją zrobił, kiedy (czas warszawski) i czego dotyczyła. Możesz porównać wersje i przywrócić poprzednią.</p>' . $filt;
        if (!$lista) {
            $o .= '<p class="hint">Brak wpisów spełniających wybrane filtry. Historia zaczyna się od zmian zapisanych po włączeniu tej funkcji.</p>';
        } else {
            $o .= '<p class="hint">Pokazuję ' . (($strona - 1) * $naStronie + 1) . '–' . min($strona * $naStronie, $razem) . ' z ' . $razem . '.</p>';
            $o .= '<div class="hist-tab-wrap"><table class="hist-tab"><thead><tr><th>Kiedy</th><th>Kto</th><th>Czynność</th><th>Co</th><th>Pola</th><th></th></tr></thead><tbody>';
            foreach ($wycinek as $w) {
                $akcje = Historia::AKCJE;
                $akcja = $akcje[$w['akcja'] ?? ''] ?? ($w['akcja'] ?? '');
                $typ = Historia::typNazwa((string)($w['typ'] ?? ''));
                $tytul = (string)($w['tytul'] ?? $w['pozycja'] ?? '');
                $pola = $w['pola'] ?? [];
                $polaTxt = $pola ? implode(', ', array_slice($pola, 0, 8)) . (count($pola) > 8 ? '…' : '') : '—';
                $o .= '<tr>'
                    . '<td>' . $this->h($this->plDate((string)($w['kiedy'] ?? ''))) . '</td>'
                    . '<td>' . $this->h((string)($w['kto_nazwa'] ?? $w['kto'] ?? '')) . '</td>'
                    . '<td>' . $this->h($akcja) . '</td>'
                    . '<td><a class="ttl" href="' . $b . '/historia/wpis/' . $this->h((string)$w['id']) . '">' . $this->h($tytul) . '</a><small>' . $this->h($typ) . '</small></td>'
                    . '<td>' . $this->h($polaTxt) . '</td>'
                    . '<td><a class="btn small" href="' . $b . '/historia/wpis/' . $this->h((string)$w['id']) . '">Szczegóły</a></td>'
                    . '</tr>';
            }
            $o .= '</tbody></table></div>';
            if ($stron > 1) {
                $o .= '<nav class="hist-strony" aria-label="Strony historii">';
                for ($i = 1; $i <= $stron; $i++) {
                    if ($i === $strona) $o .= '<span class="jest" aria-current="page">' . $i . '</span>';
                    else $o .= '<a href="' . $b . '/historia' . $this->h($qs(['strona' => $i])) . '">' . $i . '</a>';
                }
                $o .= '</nav>';
            }
        }
        $this->render('Historia zmian', $o);
    }

    private function historiaWpis(string $id): void
    {
        $wpis = Historia::czytaj($this->historiaDir(), $id);
        if (!$wpis) {
            http_response_code(404);
            $this->render('Nie ma takiego wpisu', '<p class="lead">Ten wpis historii już nie istnieje. <a href="' . $this->h($this->base()) . '/historia">Wróć do historii</a>.</p>');
            return;
        }
        $akcje = Historia::AKCJE;
        $akcja = $akcje[$wpis['akcja'] ?? ''] ?? ($wpis['akcja'] ?? '');
        $typ = Historia::typNazwa((string)($wpis['typ'] ?? ''));
        $roznice = Historia::roznice($wpis['przed'] ?? null, $wpis['po'] ?? null);
        $o = '<p class="lead"><b>' . $this->h((string)($wpis['tytul'] ?? '')) . '</b> · ' . $this->h($typ) . ' · ' . $this->h($akcja)
            . '<br><small>' . $this->h($this->plDate((string)($wpis['kiedy'] ?? ''))) . ' · ' . $this->h((string)($wpis['kto_nazwa'] ?? $wpis['kto'] ?? ''))
            . ' · ' . $this->h((string)($wpis['plik'] ?? '')) . '</small></p>';
        if (!$roznice) {
            $o .= '<p class="hint">Brak różnicy w polach (np. wgranie pliku albo usunięcie całego wpisu bez porównania treści).</p>';
        } else {
            $o .= '<div class="hist-tab-wrap"><table class="hist-tab hist-diff"><thead><tr><th>Pole</th><th>Było</th><th>Jest</th></tr></thead><tbody>';
            foreach ($roznice as $r) {
                $o .= '<tr><th>' . $this->h($r['pole']) . '</th>'
                    . '<td class="hist-przed">' . $this->histWartosc($r['przed']) . '</td>'
                    . '<td class="hist-po">' . $this->histWartosc($r['po']) . '</td></tr>';
            }
            $o .= '</tbody></table></div>';
        }
        $mozna = !empty($wpis['przed']) && !empty($wpis['plik']) && ($wpis['akcja'] ?? '') !== 'utworzenie';
        if ($mozna) {
            $o .= '<form method="post" action="' . $this->h($this->base()) . '/historia/przywroc" class="card hist-przywroc" onsubmit="return confirm(\'Przywrócić poprzednią wersję tego wpisu?\');">'
                . $this->tok() . '<input type="hidden" name="id" value="' . $this->h((string)$wpis['id']) . '">'
                . '<p>Przywróć stan <b>sprzed</b> tej zmiany. Aktualna treść na stronie zostanie zastąpiona poprzednią wersją (zostanie to też zapisane w historii).</p>'
                . '<button class="btn big" type="submit">Przywróć poprzednią wersję</button></form>';
        } elseif (($wpis['akcja'] ?? '') === 'utworzenie') {
            $o .= '<p class="hint">To utworzenie nowego wpisu — nie ma wcześniejszej wersji do przywrócenia. Jeśli trzeba go usunąć, zrób to z listy w panelu.</p>';
        }
        $o .= '<p><a href="' . $this->h($this->base()) . '/historia">← Wróć do historii</a></p>';
        $this->render('Zmiana: ' . (string)($wpis['tytul'] ?? 'wpis'), $o);
    }

    private function histWartosc($v): string
    {
        if ($v === null || $v === '') return '<span class="mut">—</span>';
        $s = (string)$v;
        if (mb_strlen($s) > 4000) $s = mb_substr($s, 0, 4000) . '…';
        return '<pre>' . $this->h($s) . '</pre>';
    }

    private function historiaPrzywroc(): void
    {
        if (!$this->checkCsrf()) $this->redirect('historia', '');
        $id = (string)($_POST['id'] ?? '');
        $wpis = Historia::czytaj($this->historiaDir(), $id);
        if (!$wpis || empty($wpis['przed']) || empty($wpis['plik'])) {
            $this->msg[] = ['err', 'Nie da się przywrócić tej zmiany.'];
            $this->historiaLista();
            return;
        }
        if (($wpis['akcja'] ?? '') === 'utworzenie') {
            $this->msg[] = ['err', 'Utworzenia nowego wpisu nie da się cofnąć z historii. Usuń wpis z listy w panelu.'];
            $this->historiaWpis($id);
            return;
        }
        $rel = str_replace('\\', '/', (string)$wpis['plik']);
        if ($rel === '' || str_contains($rel, '..') || str_starts_with($rel, '/') || str_contains($rel, "\0")) {
            $this->msg[] = ['err', 'Ścieżka wpisu jest nieprawidłowa.'];
            $this->historiaLista();
            return;
        }
        $root = $this->pagesRoot();
        $file = $root . '/' . $rel;
        $rootR = realpath($root);
        $rodzic = dirname($file);
        if (!is_dir($rodzic) && !@mkdir($rodzic, 0755, true)) {
            $this->msg[] = ['err', 'Nie udało się odtworzyć katalogu wpisu.'];
            $this->historiaWpis($id);
            return;
        }
        $rodzicR = realpath($rodzic);
        if (!$rootR || !$rodzicR || !str_starts_with($rodzicR, rtrim($rootR, '/') . '/')) {
            $this->msg[] = ['err', 'Ścieżka wpisu jest poza stroną.'];
            $this->historiaLista();
            return;
        }
        $h = (array)($wpis['przed']['naglowek'] ?? []);
        $c = (string)($wpis['przed']['tresc'] ?? '');
        $this->historiaAkcja = 'przywrocenie';
        $this->writeMd($file, $h, $c);
        $this->redirect('historia/wpis/' . $id, 'Przywrócono poprzednią wersję „' . (string)($wpis['tytul'] ?? 'wpisu') . '”.');
    }

    /** Zegar i kalendarz w górnej belce (czas Europe/Warsaw liczony w przeglądarce; bez zapytań do serwera). */
    private function clockHtml(): string
    {
        return '<div class="clk" data-clk>'
            . '<button type="button" class="clk-btn" aria-haspopup="dialog" aria-expanded="false" aria-controls="clk-pop" title="Pokaż kalendarz (sprawdź dzień tygodnia)">'
            . '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>'
            . '<span class="clk-date" data-clk-date></span><span class="clk-sep" aria-hidden="true">·</span><span class="clk-time" data-clk-time></span></button>'
            . '<div class="clk-pop" id="clk-pop" role="dialog" aria-label="Kalendarz" hidden>'
            . '<div class="clk-head"><button type="button" class="clk-nav" data-clk-prev aria-label="Poprzedni miesiąc" title="Poprzedni miesiąc">‹</button><b data-clk-title aria-live="polite"></b><button type="button" class="clk-nav" data-clk-next aria-label="Następny miesiąc" title="Następny miesiąc">›</button></div>'
            . '<div class="clk-grid" data-clk-grid role="grid"></div>'
            . '<p class="clk-sel" data-clk-sel aria-live="polite"></p>'
            . '<button type="button" class="btn small ghost clk-today" data-clk-today>Dzisiaj</button>'
            . '</div></div>';
    }




    private function zapiszKolejnoscBlokow(array &$h): void
    {
        if (!isset($_POST['blok_id']) || !is_array($_POST['blok_id']) || !class_exists(\Grav\Theme\Schpulawska\Tresci::class)) return;
        $pokaz = $_POST['blok_pokaz'] ?? [];
        $istniejace = [];
        foreach (\Grav\Theme\Schpulawska\Tresci::blokiGlownej($h, false) as $b) $istniejace[$b['id']] = !empty($b['pokaz']);
        $out = [];
        $seen = [];
        foreach ($_POST['blok_id'] as $id) {
            $id = (string)$id;
            if (!isset(\Grav\Theme\Schpulawska\Tresci::BLOKI_GLOWNEJ[$id]) || isset($seen[$id])) continue;
            if (is_array($pokaz) && array_key_exists($id, $pokaz)) {
                $on = !empty($pokaz[$id]) && (string)$pokaz[$id] !== '0';
            } else {
                $on = $istniejace[$id] ?? true;
            }
            $out[] = ['id' => $id, 'pokaz' => $on];
            $seen[$id] = true;
            if ($id === 'grupy') { if (!isset($h['pas_grupy']) || !is_array($h['pas_grupy'])) $h['pas_grupy'] = []; $h['pas_grupy']['pokaz'] = $on; }
            if ($id === 'rodzina') { if (!isset($h['rodzina']) || !is_array($h['rodzina'])) $h['rodzina'] = []; $h['rodzina']['pokaz'] = $on; }
        }
        if ($out) { $h['kolejnosc_blokow'] = $out; $h['audyt_kontakt'] = true; }
    }
    private function zapiszTransmisje(array &$h, callable $in, callable $flag, ?callable $ml = null): void
    {
        $TR = (array)($h['transmisja'] ?? []);
        $typ = $in('tr_typ', 20);
        $TR['typ'] = $typ === 'jednorazowy' ? 'jednorazowy' : 'tygodniowy';
        $dz = (string)($_POST['tr_dzien'] ?? '0');
        $TR['dzien'] = preg_match('/^[0-6]$/', $dz) ? $dz : '0';
        $TR['od'] = $in('tr_od', 5) ?: '10:00';
        $TR['do'] = $in('tr_do', 5) ?: '12:00';
        $data = str_replace('T', ' ', $in('tr_data', 16));
        $TR['data'] = $data;
        $TR['po_jednorazowym'] = (($_POST['tr_po'] ?? '') === 'ukryj') ? 'ukryj' : 'tygodniowy';
        foreach (['nadtytul' => 60, 'tytul_czekanie' => 120, 'tytul_na_zywo' => 120, 'tekst_czekanie' => 400, 'tekst_na_zywo' => 400, 'przycisk_tekst' => 60, 'przycisk_link' => 200] as $k => $max) {
            $TR[$k] = ($ml && in_array($k, ['tekst_czekanie', 'tekst_na_zywo'], true)) ? $ml('tr_' . $k, $max) : $in('tr_' . $k, $max);
        }
        $TR['pokaz_dni'] = $flag('tr_pokaz_dni');
        $TR['pokaz_godziny'] = $flag('tr_pokaz_godziny');
        $TR['pokaz_minuty'] = $flag('tr_pokaz_minuty');
        $TR['pokaz_sekundy'] = $flag('tr_pokaz_sekundy');
        $st = $in('tr_styl', 20);
        $TR['styl'] = in_array($st, ['klapkowy', 'cyfrowy', 'minimalny', 'kafelki'], true) ? $st : 'minimalny';
        $h['transmisja'] = $TR;
    }
    /** t330: lista zdjęć sekcji „O nas i kontakt” – o_nas.zdjecia, a gdy jej nie ma, dotychczasowe pojedyncze o_nas.zdjecie. */
    private function oNasZdjecia(array $O): array
    {
        $out = [];
        if (isset($O['zdjecia']) && is_array($O['zdjecia'])) {
            foreach ($O['zdjecia'] as $z) {
                $plik = basename(trim((string)(is_array($z) ? ($z['plik'] ?? '') : $z)));
                if ($plik === '') continue;
                $out[] = ['plik' => $plik, 'opis' => is_array($z) ? (string)($z['opis'] ?? '') : ''];
            }
            return $out;
        }
        $z = basename(trim((string)($O['zdjecie'] ?? '')));
        if ($z !== '') $out[] = ['plik' => $z, 'opis' => (string)($O['zdjecie_opis'] ?? '')];
        return $out;
    }

    /** t359u/t360u: galeria zdjęć na podstronie – lista zdjęć (kolejność, podpisy) i ustawienia układu/przejść. */
    private function galeriaStronyEdytor(array $h, string $dir): string
    {
        $base = rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $this->relDir($dir)))) . '/';
        $o = '<input type="hidden" name="galeria_edytowana" value="1"><div class="fld"><span class="lbl">Zdjęcia galerii</span><p class="hint">Kolejność zmienisz strzałkami. Podpis pojawi się pod zdjęciem w siatce i posłuży jako opis dla osób niewidomych.</p></div>';
        $o .= '<div class="hero-slides-ed" data-hero-ed data-galeria-ed>';
        foreach ((array)($h['galeria'] ?? []) as $i => $z) {
            $plik = (string)(is_array($z) ? ($z['plik'] ?? '') : $z);
            if ($plik === '') continue;
            $url = is_file($dir . '/' . $plik) ? $base . rawurlencode($plik) : '';
            $o .= '<div class="hero-slide-ed" data-hero-slide><input type="hidden" name="gs_plik[]" value="' . $this->h($plik) . '">'
                . '<div class="focal" style="--pos:50% 50%;cursor:default;' . ($url ? 'background-image:url(\'' . $this->h($url) . '\')' : '') . '"></div>'
                . '<div>' . $this->field('gs_opis_' . $i, 'Podpis / co jest na zdjęciu', '<input name="gs_opis[]" maxlength="160" value="' . $this->h((string)(is_array($z) ? ($z['opis'] ?? '') : '')) . '">') . '</div>'
                . '<div class="blok-acts"><button type="button" class="btn small ghost" data-tlo-up aria-label="Wyżej">↑</button><button type="button" class="btn small ghost" data-tlo-down aria-label="Niżej">↓</button><button type="button" class="btn small ghost" data-tlo-del>Usuń</button></div></div>';
        }
        $o .= '</div><div class="fld"><label for="gs_zdjecia">Dodaj zdjęcia (możesz kilka naraz)</label>'
            . $this->imagePickerControl('gs_zdjecia', 'gs_zdjecia[]', ['multiple' => true, 'galName' => 'gs_galeria[]'])
            . '<p class="hint">Wgraj zdjęcia z dysku albo wybierz z galerii (możesz kilka naraz). Duże zdjęcia strona sama zmniejszy.</p></div>';
        $uk = in_array((string)($h['galeria_uklad'] ?? ''), ['slajdy', 'siatka'], true) ? (string)$h['galeria_uklad'] : 'slajdy';
        $ef = in_array((string)($h['galeria_efekt'] ?? ''), ['crossfade', 'zoom', 'slide', 'none'], true) ? (string)$h['galeria_efekt'] : 'crossfade';
        $po = (string)($h['galeria_polozenie'] ?? '') === 'nad' ? 'nad' : 'pod';
        $o .= $this->formSub('Układ i położenie',
            $this->field('galeria_uklad', 'Układ galerii', $this->selectOpts('galeria_uklad', ['slajdy' => 'Pokaz slajdów (z przejściami)', 'siatka' => 'Siatka zdjęć (obok siebie)'], $uk), 'Siatka: 2 zdjęcia obok siebie na komputerze, jedno pod drugim na telefonie.', 'fld-short')
            . $this->field('galeria_polozenie', 'Położenie galerii na stronie', $this->selectOpts('galeria_polozenie', ['pod' => 'Pod treścią', 'nad' => 'Nad treścią'], $po), '', 'fld-short'))
            . '<div data-gs-slajdy' . ($uk === 'siatka' ? ' hidden' : '') . '>' . $this->formSub('Ustawienia pokazu slajdów',
            $this->field('galeria_efekt', 'Efekt przejścia', $this->selectOpts('galeria_efekt', ['crossfade' => 'Płynne przenikanie', 'zoom' => 'Powolne przybliżanie', 'slide' => 'Przesuwanie', 'none' => 'Bez efektu'], $ef), '', 'fld-short')
            . $this->field('galeria_czas', 'Czas wyświetlania zdjęcia (sekundy)', '<input id="galeria_czas" name="galeria_czas" type="number" min="2" max="30" step="0.5" value="' . $this->h((string)($h['galeria_czas'] ?? '6')) . '">', '', 'fld-num')
            . $this->field('galeria_przejscie', 'Czas przejścia (sekundy)', '<input id="galeria_przejscie" name="galeria_przejscie" type="number" min="0.2" max="5" step="0.1" value="' . $this->h((string)($h['galeria_przejscie'] ?? '1')) . '">', '', 'fld-num')) . '</div>';
        return $o;
    }

    private function zapiszGalerieStrony(array &$h, string $dir): void
    {
        if (empty($_POST['galeria_edytowana'])) return;
        $pliki = $_POST['gs_plik'] ?? []; $opisy = $_POST['gs_opis'] ?? [];
        $lista = [];
        if (is_array($pliki)) foreach ($pliki as $i => $plik) {
            $plik = basename(trim((string)$plik));
            if ($plik === '' || !preg_match('/\.(jpe?g|png|webp|gif)$/i', $plik)) continue;
            $lista[] = ['plik' => $plik, 'opis' => mb_substr(trim(strip_tags((string)(is_array($opisy) ? ($opisy[$i] ?? '') : ''))), 0, 160)];
        }
        foreach ($this->filesList('gs_zdjecia') as $f) { $s = $this->uploadOne($f, $dir); if ($s !== '') $lista[] = ['plik' => $s, 'opis' => '']; }
        $gal = $_POST['gs_galeria'] ?? [];
        if (is_array($gal)) foreach ($gal as $g) { $c = $this->copyFromGallery((string)$g, $dir); if ($c !== '') $lista[] = ['plik' => $c, 'opis' => '']; }
        $w = []; $lista = array_values(array_filter($lista, function ($z) use (&$w) { if (isset($w[$z['plik']])) return false; return $w[$z['plik']] = true; }));
        foreach (['galeria', 'galeria_uklad', 'galeria_efekt', 'galeria_czas', 'galeria_przejscie', 'galeria_polozenie'] as $k) unset($h[$k]);
        if (!$lista) return;
        $h['galeria'] = array_map(fn($z) => $z['opis'] !== '' ? $z : ['plik' => $z['plik']], $lista);
        $uk = (string)($_POST['galeria_uklad'] ?? 'slajdy'); $h['galeria_uklad'] = $uk === 'siatka' ? 'siatka' : 'slajdy';
        $ef = (string)($_POST['galeria_efekt'] ?? 'crossfade'); $h['galeria_efekt'] = in_array($ef, ['crossfade', 'zoom', 'slide', 'none'], true) ? $ef : 'crossfade';
        $h['galeria_czas'] = round(max(2, min(30, (float)str_replace(',', '.', (string)($_POST['galeria_czas'] ?? 6)))), 1);
        $h['galeria_przejscie'] = round(max(0.2, min(5, (float)str_replace(',', '.', (string)($_POST['galeria_przejscie'] ?? 1)))), 1);
        $h['galeria_polozenie'] = ($_POST['galeria_polozenie'] ?? '') === 'nad' ? 'nad' : 'pod';
    }

    private function oNasZdjeciaEdytor(array $O, string $dir): string
    {
        $lista = $this->oNasZdjecia($O);
        $base = rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/pages/' . implode('/', array_map('rawurlencode', explode('/', $this->relDir($dir)))) . '/';
        $o = '<div class="fld"><span class="lbl">Zdjęcia obok opisu (lewa kolumna)</span><p class="hint">Jedno lub kilka zdjęć wyświetla się w lewej kolumnie sekcji „O nas i kontakt” jako czysty prostokąt 3:2 bez nakładki na zdjęciu. Kilka zdjęć zmienia się jako pokaz slajdów według ustawień poniżej. Kolejność zmienisz strzałkami.</p>';
        $o .= '<div class="hero-slides-ed" data-hero-ed data-onas-ed>';
        foreach ($lista as $i => $z) {
            $plik = $z['plik'];
            $url = is_file($dir . '/' . $plik) ? $base . rawurlencode($plik) : '';
            $o .= '<div class="hero-slide-ed" data-hero-slide><input type="hidden" name="o_nas_plik[]" value="' . $this->h($plik) . '">'
                . '<div class="focal" style="--pos:50% 50%;cursor:default;' . ($url ? 'background-image:url(\'' . $this->h($url) . '\')' : '') . '"></div>'
                . '<div>' . $this->field('o_nas_opis_' . $i, 'Co jest na zdjęciu', '<input name="o_nas_opis_zdj[]" maxlength="160" value="' . $this->h($z['opis']) . '">', 'Dla osób niewidomych.') . '</div>'
                . '<div class="blok-acts"><button type="button" class="btn small ghost" data-tlo-up aria-label="Wyżej">↑</button><button type="button" class="btn small ghost" data-tlo-down aria-label="Niżej">↓</button><button type="button" class="btn small ghost" data-tlo-del>Usuń</button></div></div>';
        }
        $o .= '</div><input type="hidden" name="o_nas_zdjecia_edytowane" value="1">'
            . '<label for="o_nas_zdjecia">Dodaj zdjęcia (możesz kilka naraz)</label>'
            . $this->imagePickerControl('o_nas_zdjecia', 'o_nas_zdjecia[]', ['multiple' => true, 'galName' => 'o_nas_galeria[]'])
            . '<p class="hint">Wgraj zdjęcia z dysku albo wybierz z galerii (możesz kilka naraz). Duże zdjęcia strona sama zmniejszy.</p></div>';
        // t335: ustawienia pokazu slajdów
        $pk = (array)($O['pokaz'] ?? []);
        $ef = in_array((string)($pk['efekt'] ?? ''), ['przenikanie', 'przesuniecie', 'zoom', 'brak'], true) ? (string)$pk['efekt'] : 'przenikanie';
        $zm = in_array((string)($pk['zoom'] ?? ''), ['brak', 'delikatny', 'mocny'], true) ? (string)$pk['zoom'] : 'brak';
        $cz = is_numeric($pk['czas'] ?? null) ? (float)$pk['czas'] : 5.5;
        $pz = is_numeric($pk['przejscie'] ?? null) ? (float)$pk['przejscie'] : 1.0;
        $fmt = fn($v) => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
        $o .= $this->formSub('Pokaz slajdów', '<div class="onas-pokaz">'
            . $this->field('o_nas_pokaz_efekt', 'Efekt przejścia', $this->selectOpts('o_nas_pokaz_efekt', ['przenikanie' => 'Przenikanie', 'przesuniecie' => 'Przesunięcie', 'zoom' => 'Zoom z przenikaniem', 'brak' => 'Brak (natychmiastowa zmiana)'], $ef))
            . $this->field('o_nas_pokaz_czas', 'Czas wyświetlania zdjęcia (sekundy)', '<input id="o_nas_pokaz_czas" name="o_nas_pokaz_czas" type="number" min="3" max="15" step="0.5" value="' . $fmt($cz) . '">', 'Od 3 do 15 s. Domyślnie 5,5 s.', 'fld-num')
            . $this->field('o_nas_pokaz_przejscie', 'Czas przejścia (sekundy)', '<input id="o_nas_pokaz_przejscie" name="o_nas_pokaz_przejscie" type="number" min="0.3" max="3" step="0.1" value="' . $fmt($pz) . '">', 'Od 0,3 do 3 s. Domyślnie 1 s.', 'fld-num')
            . $this->field('o_nas_pokaz_zoom', 'Powolny zoom (Ken Burns)', $this->selectOpts('o_nas_pokaz_zoom', ['brak' => 'Wyłączony', 'delikatny' => 'Delikatny', 'mocny' => 'Mocny'], $zm))
            . '</div><p class="hint">Dotyczy sekcji z więcej niż jednym zdjęciem. Osoby z wyłączonymi animacjami w systemie widzą tylko pierwsze zdjęcie.</p>');
        return $o;
    }

    /** t330: wybór kilku zdjęć z galerii (pola wyboru zamiast jednego przycisku). */
    private function galleryPickerWiele(string $name, string $summary = 'Wybierz z galerii (wspólna dla Mokotowa i Ursynowa)', string $hint = 'Zaznacz jedno lub kilka zdjęć i zapisz formularz – zostaną dodane na końcu listy (kopia, oryginał zostaje).', array $juz = []): string
    {
        $G = $this->galeria();
        $idx = $G->indeks();
        $o = '<details class="gal-pick" data-galfilter><summary>' . $this->h($summary) . '</summary>';
        if (!$idx) return $o . '<p class="hint">Galeria jest na razie pusta. Zdjęcia wgrywa się w <a href="' . $this->h($this->base()) . '/galeria">Galerii</a>.</p></details>';
        $all = $G->wszystkieTagi();
        $o .= '<p class="hint">' . $this->h($hint) . '</p>';
        $o .= $this->galleryFilterBar($all, true, $G->policzKategorie($idx));
        $o .= '<div class="gal-grid">';
        foreach ($idx as $z) {
            $kat = (string)($z['kat'] ?? Galeria::KAT_ZDJECIE);
            $jj = isset($juz[$z['id']]);
            $o .= '<label class="gal-item' . ($jj ? ' gal-juz' : '') . '" data-gi data-kat="' . $this->h($kat) . '" data-tags="' . $this->h(implode('|', $z['tagi'])) . '" data-q="' . $this->h($this->galleryQ($z)) . '" data-src="' . ($z['galeria'] ? 'gal' : 'uz') . '" data-or="' . $this->h(Galeria::orientacja((int)$z['w'], (int)$z['h'])) . '"' . ($jj ? ' title="To zdjęcie już jest w tle"' : '') . '><input type="checkbox" name="' . $this->h($name) . '" value="' . $this->h($z['id']) . '"' . ($jj ? ' disabled' : '') . '>' . ($jj ? '<span class="gal-juz-badge">Już w tle</span>' : '') . '<img src="' . $this->h($this->thumbUrl($z['id'])) . '" alt="' . $this->h($z['etykieta']) . '" loading="lazy" width="120" height="120"><span class="gal-kat-badge ' . $this->h($kat) . '">' . ($kat === Galeria::KAT_GRAFIKA ? 'Grafika' : 'Zdjęcie') . '</span><span class="nm">' . $this->h($z['etykieta']) . '</span>' . $this->galleryDims($z) . $this->tagChips($z['tagi']) . '</label>';
        }
        $o .= '</div><p class="cal-empty hint" data-gf-empty hidden>Nic nie pasuje do tego wyszukiwania.</p>' . $this->tagDatalist($all) . '</details>';
        return $o;
    }

    /** t330: zapis listy zdjęć sekcji „O nas i kontakt” (kolejność, usuwanie, nowe pliki, galeria). */
    private function zapiszZdjeciaONas(array &$h, string $dir): void
    {
        if (empty($_POST['o_nas_zdjecia_edytowane'])) return;
        $O = (array)($h['o_nas'] ?? []);
        $pliki = $_POST['o_nas_plik'] ?? [];
        $opisy = $_POST['o_nas_opis_zdj'] ?? [];
        $lista = [];
        if (is_array($pliki)) {
            foreach ($pliki as $i => $plik) {
                $plik = basename(trim((string)$plik));
                if ($plik === '' || !preg_match('/\.(jpe?g|png|webp|gif)$/i', $plik)) continue;
                $lista[] = ['plik' => $plik, 'opis' => mb_substr(trim(strip_tags((string)(is_array($opisy) ? ($opisy[$i] ?? '') : ''))), 0, 160)];
            }
        }
        foreach ($this->filesList('o_nas_zdjecia') as $f) {
            $saved = $this->uploadOne($f, $dir);
            if ($saved !== '') $lista[] = ['plik' => $saved, 'opis' => ''];
        }
        $gal = $_POST['o_nas_galeria'] ?? [];
        if (is_array($gal)) foreach ($gal as $g) { $c = $this->copyFromGallery((string)$g, $dir); if ($c !== '') $lista[] = ['plik' => $c, 'opis' => '']; }
        $widziane = [];
        $lista = array_values(array_filter($lista, function ($z) use (&$widziane) { if (isset($widziane[$z['plik']])) return false; $widziane[$z['plik']] = true; return true; }));
        $O['zdjecia'] = array_map(fn($z) => $z['opis'] !== '' ? $z : ['plik' => $z['plik']], $lista);
        if (isset($_POST['o_nas_krycie_panelu']) && is_numeric($_POST['o_nas_krycie_panelu'])) $O['krycie_panelu'] = max(20, min(90, (int)$_POST['o_nas_krycie_panelu'])); // t366u
        // t335: ustawienia pokazu slajdów
        if (isset($_POST['o_nas_pokaz_efekt']) || isset($_POST['o_nas_pokaz_czas'])) {
            $ef = (string)($_POST['o_nas_pokaz_efekt'] ?? 'przenikanie');
            $zm = (string)($_POST['o_nas_pokaz_zoom'] ?? 'brak');
            $cz = str_replace(',', '.', (string)($_POST['o_nas_pokaz_czas'] ?? '5.5'));
            $pz = str_replace(',', '.', (string)($_POST['o_nas_pokaz_przejscie'] ?? '1'));
            $O['pokaz'] = [
                'efekt' => in_array($ef, ['przenikanie', 'przesuniecie', 'zoom', 'brak'], true) ? $ef : 'przenikanie',
                'czas' => round(max(3, min(15, is_numeric($cz) ? (float)$cz : 5.5)), 1),
                'przejscie' => round(max(0.3, min(3, is_numeric($pz) ? (float)$pz : 1)), 1),
                'zoom' => in_array($zm, ['brak', 'delikatny', 'mocny'], true) ? $zm : 'brak',
            ];
        }
        // zgodność wstecz: pojedyncze o_nas.zdjecie = pierwsze zdjęcie z listy
        if ($lista) {
            $O['zdjecie'] = $lista[0]['plik'];
            if ($lista[0]['opis'] !== '') $O['zdjecie_opis'] = $lista[0]['opis'];
        } else {
            unset($O['zdjecie']);
        }
        $h['o_nas'] = $O;
    }

    private int $tloDup = 0;

    /** Galeria: id zdjęć, które już są w tle (id galerii = początek md5 pliku). */
    private function tloIdy(array $tla, string $dir): array
    {
        $out = [];
        foreach ($tla as $s) { $f = $dir . '/' . basename((string)($s['plik'] ?? '')); if (is_file($f)) $out[substr((string)md5_file($f), 0, 16)] = true; }
        return $out;
    }

    /** Zdjęcia z galerii → nowe slajdy tła (kopia do katalogu strony; duplikaty pomijane). Zwraca [nowe, ileDuplikatów]. */
    private function tlaZGalerii(array $ids, array $tla, string $dir, int $czas): array
    {
        $juz = $this->tloIdy($tla, $dir); $nowe = []; $dup = 0;
        foreach ($ids as $id) {
            $id = trim((string)$id); if ($id === '') continue;
            $z = $this->galeria()->znajdz($id); $src = $z ? $this->galeria()->sciezka($z) : '';
            if ($src !== '' && is_file($src) && isset($juz[substr((string)md5_file($src), 0, 16)])) { $dup++; continue; }
            $c = $this->copyFromGallery($id, $dir); if ($c === '') continue;
            $k = substr((string)md5_file($dir . '/' . $c), 0, 16);
            if (isset($juz[$k])) { $dup++; continue; }
            $juz[$k] = true;
            $nowe[] = ['plik' => $c, 'czas' => $czas ?: 8, 'punkt' => '45% 40%', 'opis' => ''];
        }
        return [$nowe, $dup];
    }

    /** Galeria → „Dodaj jako tło”: dopisuje zdjęcia na początek pokazu na stronie lokalizacji. */
    private function dodajTloZGalerii(string $name, array $ids): array
    {
        $file = $this->homeFiles()[$name] ?? '';
        if ($file === '') return [0, 0];
        [$h, $content] = $this->readMd($file);
        $H = (array)($h['hero'] ?? []); $dir = dirname($file);
        $tla = (array)($H['tla'] ?? []);
        if (!$tla && !empty($H['zdjecie'])) $tla = [['plik' => (string)$H['zdjecie'], 'czas' => $H['tlo_czas'] ?? 8, 'punkt' => $H['tlo_punkt'] ?? '45% 40%', 'opis' => (string)($H['zdjecie_opis'] ?? '')]];
        [$nowe, $dup] = $this->tlaZGalerii($ids, $tla, $dir, (int)($H['tlo_czas'] ?? 8));
        if ($nowe) {
            $tla = array_merge($nowe, $tla);
            $H['tla'] = $tla; $H['zdjecie'] = $tla[0]['plik'];
            $h['hero'] = $H;
            $this->writeMd($file, $h, $content);
        }
        return [count($nowe), $dup];
    }

    private function zapiszTloHero(array &$h, string $dir): void
    {
        $H = (array)($h['hero'] ?? []);
        $ef = (string)($_POST['tlo_efekt'] ?? 'crossfade');
        $H['tlo_efekt'] = in_array($ef, ['crossfade', 'zoom', 'slide', 'none'], true) ? $ef : 'crossfade';
        $H['tlo_przejscie'] = max(0.2, min(5, (float)($_POST['tlo_przejscie'] ?? 1.2)));
        $H['tlo_czas'] = max(2, min(30, (int)($_POST['tlo_czas'] ?? 8)));
        if (isset($_POST['filtr_preset'])) { // t431u
            $F = ['preset' => (string)$_POST['filtr_preset']];
            foreach (['p', 'j', 'k', 'n', 'c'] as $k) if (isset($_POST['filtr_' . $k])) $F[$k] = (int)$_POST['filtr_' . $k];
            $H['filtr'] = \Grav\Theme\Schpulawska\HeroZestawy::filtr($F);
        }
        $pliki = $_POST['tlo_plik'] ?? [];
        $czasy = $_POST['tlo_slajd_czas'] ?? [];
        $punkty = $_POST['tlo_punkt'] ?? [];
        $opisy = $_POST['tlo_opis'] ?? [];
        $tla = [];
        if (is_array($pliki)) {
            foreach ($pliki as $i => $plik) {
                $plik = basename((string)$plik);
                if ($plik === '' || preg_match('/[\\\\\/]/', $plik)) continue;
                $tla[] = [
                    'plik' => $plik,
                    'czas' => max(2, min(30, (int)($czasy[$i] ?? $H['tlo_czas']))),
                    'punkt' => preg_match('/^\d{1,3}% \d{1,3}%$/', (string)($punkty[$i] ?? '')) ? (string)$punkty[$i] : '45% 40%',
                    'opis' => mb_substr(trim(strip_tags((string)($opisy[$i] ?? ''))), 0, 160),
                ];
            }
        }
        // nowe wgrane pliki – audyt 12/2026: nowe zdjęcia idą na początek (od razu widoczne jako pierwsze tło)
        $nowe = [];
        if (!empty($_FILES['hero_tla']['name']) && is_array($_FILES['hero_tla']['name'])) {
            foreach ($_FILES['hero_tla']['name'] as $i => $nm) {
                $f = ['name' => $nm, 'type' => $_FILES['hero_tla']['type'][$i] ?? '', 'tmp_name' => $_FILES['hero_tla']['tmp_name'][$i] ?? '', 'error' => $_FILES['hero_tla']['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $_FILES['hero_tla']['size'][$i] ?? 0];
                try {
                    $saved = $this->uploadOne($f, $dir);
                    if ($saved !== '') $nowe[] = ['plik' => $saved, 'czas' => $H['tlo_czas'], 'punkt' => '45% 40%', 'opis' => ''];
                } catch (\DomainException $e) {
                    throw $e;
                }
            }
        }
        $galIds = array_merge(is_array($_POST['tlo_galeria'] ?? null) ? $_POST['tlo_galeria'] : [], [(string)($_POST['galeria_plik'] ?? '')]);
        [$zGal, $this->tloDup] = $this->tlaZGalerii($galIds, $tla, $dir, (int)$H['tlo_czas']);
        $nowe = array_merge($nowe, $zGal);
        if ($nowe) $tla = array_merge($nowe, $tla);
        if ($tla) {
            $H['tla'] = $tla;
            $H['zdjecie'] = $tla[0]['plik'];
            if (!empty($tla[0]['opis'])) $H['zdjecie_opis'] = $tla[0]['opis'];
        } elseif (!empty($_POST['tlo_edytowane']) && empty($_FILES['hero_tla']['name'])) {
            $H['tla'] = [];
        }
        $h['hero'] = $H;
    }

    private function selectOpts(string $name, array $opts, string $cur): string
    {
        $o = '<select id="' . $name . '" name="' . $name . '">';
        foreach ($opts as $k => $l) $o .= '<option value="' . $this->h((string)$k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . $this->h($l) . '</option>';
        return $o . '</select>';
    }
    private function stylOpt(string $val, string $lab, string $hint, string $cur): string
    {
        return '<label><input type="radio" name="tr_styl" value="' . $this->h($val) . '"' . ($cur === $val ? ' checked' : '') . '> ' . $this->h($lab) . '<small class="hint">' . $this->h($hint) . '</small></label>';
    }

    private bool $zsPoAkcji = false;

    /** audyt 12/2026: edytor zestawów napisów hero (okazje) */
    private function zestawyEdytor(array $H, array $LOK, string $dir): string
    {
        $HZ = \Grav\Theme\Schpulawska\HeroZestawy::class;
        $zs = $HZ::zestawy($H, $LOK);
        $teraz = $HZ::biezacy(array_diff_key($H, ['_pv_zestaw' => 1]), $LOK);
        $akt = (string)($H['zestaw_aktywny'] ?? ($zs[0]['id'] ?? ''));
        $e = fn($v) => $this->h((string)$v);
        $sel = function (string $name, array $opts, string $cur) use ($e) { $o = '<select name="' . $e($name) . '">'; foreach ($opts as $k => $v) $o .= '<option value="' . $e($k) . '"' . ((string)$k === $cur ? ' selected' : '') . '>' . $e(is_array($v) ? $v[0] : $v) . '</option>'; return $o . '</select>'; };
        $chk = fn(string $name, string $lab, bool $on) => '<label class="zs-chk"><input type="hidden" name="' . $e($name) . '" value="0"><input type="checkbox" name="' . $e($name) . '" value="1"' . ($on ? ' checked' : '') . '> ' . $e($lab) . '</label>';
        $fld = fn(string $lab, string $ctl, string $cls = '') => '<label class="zs-f ' . $cls . '"><span>' . $e($lab) . '</span>' . $ctl . '</label>';
        $o = '<p class="hint">Zestaw to komplet napisu na górze strony (linie, kroje, kolory, efekty) na daną okazję. Na stronie jest teraz: <b>' . $e($teraz['nazwa']) . '</b>. '
           . 'Zestaw z ustawionym okresem „od–do” włącza się sam w tych dniach (sprawdzane codziennie), poza nim działa zestaw oznaczony jako aktywny. „Podgląd” pokazuje zestaw po prawej, bez zapisywania.</p>'
           . '<input type="hidden" name="pv_zestaw" value="" data-pv-zestaw>';
        foreach ($zs as $i => $z) {
            $p = 'zs[' . $i . ']';
            $stan = $z['id'] === $teraz['id'] ? '<span class="fcard-stan on">na stronie teraz</span>' : '';
            $o .= '<details class="zs"' . ($z['id'] === $teraz['id'] ? ' open' : '') . ' data-zs="' . $i . '" data-zs-id="' . $e($z['id']) . '"><summary><b>' . $e($z['nazwa']) . '</b>' . $stan
               . ($z['od'] && $z['do'] ? ' <small>' . $e($z['od']) . ' – ' . $e($z['do']) . ($z['co_roku'] ? ' (co roku)' : '') . '</small>' : '') . '</summary>'
               . '<input type="hidden" name="' . $p . '[id]" value="' . $e($z['id']) . '">'
               . '<div class="zs-row">' . $fld('Nazwa zestawu', '<input name="' . $p . '[nazwa]" maxlength="60" value="' . $e($z['nazwa']) . '">', 'w2')
               . '<label class="zs-chk"><input type="radio" name="zs_aktywny" value="' . $e($z['id']) . '"' . ($z['id'] === $akt ? ' checked' : '') . '> Aktywny (domyślny)</label>'
               . '<button type="button" class="btn small" data-zs-podglad="' . $e($z['id']) . '">Podgląd</button>'
               . '<button type="submit" class="btn small ghost" name="zs_akcja" value="dup:' . $i . '">Duplikuj</button>'
               . $chk($p . '[usun]', 'Usuń zestaw', false) . '</div>'
               . '<div class="zs-row">' . $fld('Włącz sam od', '<input type="date" name="' . $p . '[od]" value="' . $e($z['od']) . '">') . $fld('do', '<input type="date" name="' . $p . '[do]" value="' . $e($z['do']) . '">')
               . $chk($p . '[co_roku]', 'co roku w tych dniach', $z['co_roku'])
               . '</div><div class="zs-row">' . $fld('Położenie napisu na zdjęciu', $this->siatkaPozycji($p, $z['pion'] ?? 'bottom', $z['wyrownanie']))
               . $fld('Wyrównanie linii w napisie', $sel($p . '[tekst_wyr]', ['' => 'Jak położenie', 'left' => 'Do lewej', 'center' => 'Do środka', 'right' => 'Do prawej'], $z['tekst_wyr'] ?? ''))
               . $fld('Odsunięcie od krawędzi', '<input type="range" min="0" max="20" step="1" name="' . $p . '[margines]" value="' . (int)($z['margines'] ?? 0) . '" oninput="this.nextElementSibling.value=this.value+\' %\'"><output>' . (int)($z['margines'] ?? 0) . ' %</output>')
               . $chk($p . '[kenburns]', 'Tło: wolne przybliżanie (Ken Burns)', $z['kenburns'])
               . $fld('Filtr zdjęcia w tym zestawie', $sel($p . '[filtr]', ['' => 'Jak w „Zdjęcia w tle”'] + array_map(fn($d) => $d[0], \Grav\Theme\Schpulawska\HeroZestawy::FILTRY), $z['filtr'] ?? '')) . '</div>';
            foreach ($z['linie'] as $j => $l) {
                $q = $p . '[l][' . $j . ']';
                $o .= '<fieldset class="zs-linia"><legend>Linia ' . ($j + 1) . '</legend>'
                    . '<div class="zs-row">' . $fld('Tekst', '<textarea class="zs-tekst" name="' . $q . '[tekst]" rows="1" maxlength="160">' . $e($l['tekst']) . '</textarea><small class="zs-pod">Shift+Enter (lub Enter) = nowy wiersz w tej linii; inny styl → „+ Dodaj linię”.</small>', 'w3') . $chk($q . '[usun]', 'Usuń linię', false) . '</div>'
                    . '<div class="zs-row">' . $fld('Krój', $sel($q . '[kroj]', $HZ::KROJE, $l['kroj'])) . $fld('Wielkość', $sel($q . '[rozmiar]', array_combine(array_keys($HZ::ROZMIARY), array_keys($HZ::ROZMIARY)), $l['rozmiar']))
                    . $fld('Grubość', $sel($q . '[waga]', $HZ::WAGI, (string)$l['waga'])) . $chk($q . '[kursywa]', 'Kursywa', $l['kursywa']) . $chk($q . '[wielkie]', 'WIELKIE LITERY', $l['wielkie']) . '</div>'
                    . '<div class="zs-row">' . $fld('Odstęp liter (em)', '<input type="number" step="0.01" min="-0.08" max="0.4" name="' . $q . '[odstep]" value="' . $e($l['odstep']) . '">')
                    . $fld('Wysokość linii', '<input type="number" step="0.05" min="0.75" max="1.6" name="' . $q . '[wysokosc]" value="' . $e($l['wysokosc']) . '">')
                    . $fld('Kolor', '<input type="color" list="hn-kolory" name="' . $q . '[kolor]" value="' . $e($l['kolor']) . '">')
                    . $fld('Gradient do (puste = bez)', '<input name="' . $q . '[kolor2]" maxlength="7" placeholder="#RRGGBB" value="' . $e($l['kolor2']) . '" pattern="#[0-9a-fA-F]{6}">') . '</div>'
                    . '<div class="zs-row">' . $fld('Efekt', $sel($q . '[efekt]', $HZ::EFEKTY, $l['efekt']))
                    . $fld('Czas efektu (s)', '<input type="number" step="0.1" min="0.2" max="12" name="' . $q . '[szybkosc]" value="' . $e($l['szybkosc']) . '">')
                    . $fld('Opóźnienie (s)', '<input type="number" step="0.1" min="0" max="10" name="' . $q . '[opoznienie]" value="' . $e($l['opoznienie']) . '">')
                    . $fld('Kolor efektu', '<input type="color" list="hn-kolory" name="' . $q . '[efekt_kolor]" value="' . $e($l['efekt_kolor']) . '">')
                    . $chk($q . '[powtarzaj]', 'Powtarzaj', $l['powtarzaj']) . '</div></fieldset>';
            }
            $o .= '<div class="zs-row">' . (count($z['linie']) < 6 ? '<button type="submit" class="btn small ghost" name="zs_akcja" value="linia:' . $i . '">+ Dodaj linię</button>' : '') . '</div>'
                . '<fieldset class="zs-linia"><legend>Grafika zamiast napisu</legend><div class="zs-row">'
                . $chk($p . '[grafika_wl]', 'Pokaż grafikę zamiast napisu', $z['grafika_wl'] && $z['grafika'] !== '')
                . ($z['grafika'] !== '' ? '<span class="hint">Obecna: ' . $e($z['grafika']) . '</span>' . $chk($p . '[grafika_usun]', 'Usuń grafikę', false) : '')
                . $fld('Grafika (z dysku lub z galerii)', '<div class="preview preview-sm" data-img-preview>' . ($z['grafika'] !== '' ? '<p class="hint">Obecna: <b>' . $e($z['grafika']) . '</b></p>' : '') . '</div>' . $this->imagePickerControl('zs_grafika_' . $i, 'zs_grafika[' . $i . ']', ['accept' => 'image/jpeg,image/png,image/webp', 'galName' => 'zs_galeria[' . $i . ']']), 'w2')
                . $fld('Tekst alternatywny', '<input name="' . $p . '[grafika_alt]" maxlength="160" value="' . $e($z['grafika_alt']) . '">', 'w2')
                . $fld('Maks. szerokość (%)', '<input type="number" min="10" max="100" name="' . $p . '[grafika_szer]" value="' . $e($z['grafika_szer']) . '">') . '</div></fieldset></details>';
        }
        $szab = $HZ::szablony();
        $o .= '<div class="zs-row zs-add"><span>Dodaj zestaw z gotowego szablonu:</span>';
        foreach ($szab as $k => $sz) $o .= '<button type="submit" class="btn small ghost" name="zs_akcja" value="szablon:' . $e($k) . '">' . $e($sz['nazwa']) . '</button>';
        $o .= '</div><datalist id="hn-kolory"><option value="#FFFFFF"><option value="#E31B1B"><option value="#0A5CA3"><option value="#7CC0F2"><option value="#F6E7C1"></datalist>';
        return $this->formSub('Napis na zdjęciu – zestawy na okazje', $o);
    }

    /** audyt 12/2026: karty strony lokalizacji w kolejności sekcji na stronie, z numerem, opisem miejsca i stanem widoczności */
    private function kartyPoKolei(string $o, array $bloki, ?array $kolW = null): string
    {
        $kol = $kolW ?? ['kolejnosc' => [0, null, 'Ustawienia: które pasma widać i w jakiej kolejności'], 'haslo' => [1, 'hero', 'Na stronie: duży napis na zdjęciu na samej górze'], 'tlo' => [2, 'hero', 'Na stronie: zdjęcia za napisem na górze'],
            'odliczanie' => [3, 'transmisja', 'Na stronie: ciemny pas z licznikiem do transmisji'], 'aktualnosci' => [4, 'aktualnosci', 'Na stronie: pas z aktualnościami i wydarzeniami'], 'nauczanie' => [5, 'kazania', 'Na stronie: najnowsze kazanie'],
            'grupy' => [6, 'grupy', 'Na stronie: pas „Małe grupy”'], 'rodzina' => [7, 'rodzina', 'Na stronie: „Dla najmłodszych” i „Wesprzyj nas”'], 'kontakt' => [8, 'kontakt', 'Na stronie: ciemne pasmo „O nas i kontakt” i pastorzy'], 'wyglad' => [9, null, 'Dotyczy całej strony (kolory, styl)']];
        $vis = []; foreach ($bloki as $b) $vis[$b['id']] = !empty($b['pokaz']);
        $parts = preg_split('/(?=<section class="fcard" id="karta-)/', $o);
        $head = array_shift($parts); $cards = []; $rest = [];
        foreach ($parts as $p) {
            if (!preg_match('/^<section class="fcard" id="karta-([a-z0-9_-]+)"/', $p, $m) || !isset($kol[$m[1]])) { $rest[] = $p; continue; }
            [$nr, $blok, $gdzie] = $kol[$m[1]];
            $stan = $blok === null ? '' : ((!empty($vis[$blok])) ? '<span class="fcard-stan on">widoczna</span>' : '<span class="fcard-stan off">ukryta</span>');
            $p = preg_replace('/<span class="fcard-tit"><b>/', '<span class="fcard-tit"><b><span class="fcard-nr">' . $nr . '</span> ', $p, 1);
            $p = preg_replace('/<\/b>(<small>)?/', '</b>' . $stan . '<small class="fcard-gdzie">' . $this->h($gdzie) . '</small>$1', $p, 1);
            $p = str_replace('<section class="fcard" id="karta-' . $m[1] . '"', '<section class="fcard" data-pv-card="' . $m[1] . '" id="karta-' . $m[1] . '"', $p);
            $cards[$nr] = $p;
        }
        ksort($cards);
        return $head . implode('', $cards) . implode('', $rest);
    }

    private function formCard(string $id, string $title, string $desc, string $accent, string $inner, string $icon = '●'): string
    {
        return '<section class="fcard" id="karta-' . $this->h($id) . '" data-fcard="' . $this->h($id) . '" style="--fc-acc:' . $accent . '">'
            . '<button type="button" class="fcard-h" data-fcard-toggle aria-expanded="true" aria-controls="karta-' . $this->h($id) . '-b">'
            . '<span class="fcard-ico" aria-hidden="true">' . $icon . '</span>'
            . '<span class="fcard-tit"><b>' . $this->h($title) . '</b>' . ($desc !== '' ? '<small>' . $this->h($desc) . '</small>' : '') . '</span>'
            . '<span class="fcard-chev" aria-hidden="true"></span></button>'
            . '<div class="fcard-b" id="karta-' . $this->h($id) . '-b">' . $inner . '</div></section>';
    }
    /** t497u: „Cytat biblijny” w „9. Wygląd całej strony” – jeden wygląd dla wszystkich cytatów (user/data/redakcja/cytat.json). */
    /** t499u: animowane tło świąteczne panelu – auto (1.12–6.01) / on / off; user/data/redakcja/panel-swieta.json */
    private function swietaPlik(): string { return (string)$this->grav['locator']->findResource('user://data', true) . '/redakcja/panel-swieta.json'; }
    private function swietaTryb(): string
    {
        $c = json_decode((string)@file_get_contents($this->swietaPlik()), true);
        $t = is_array($c) ? (string)($c['tryb'] ?? 'auto') : 'auto';
        return in_array($t, ['auto', 'on', 'off'], true) ? $t : 'auto';
    }
    private function swietaZapisz(string $t): void
    {
        if (!in_array($t, ['auto', 'on', 'off'], true)) $t = 'auto';
        $f = $this->swietaPlik(); if (!is_dir(dirname($f))) @mkdir(dirname($f), 0775, true);
        @file_put_contents($f, json_encode(['tryb' => $t]));
    }
    private function swietaAktywne(): bool
    {
        $t = $this->swietaTryb(); if ($t !== 'auto') return $t === 'on';
        $md = (int)date('md'); return $md >= 1201 || $md <= 106;
    }
    private function swietaForm(): string
    {
        $t = $this->swietaTryb(); $o = '';
        foreach (['auto' => 'Automatycznie (1 grudnia – 6 stycznia)', 'on' => 'Zawsze włączone', 'off' => 'Wyłączone'] as $k => $l) $o .= '<option value="' . $k . '"' . ($t === $k ? ' selected' : '') . '>' . $l . '</option>';
        return '<label class="field"><span>Świąteczne tło panelu</span><select name="panel_swieta">' . $o . '</select><small class="hint">Delikatnie padający śnieg i światełka w tle panelu redaktora (tylko panel, nie strona). Przy ustawieniu „ogranicz ruch” w systemie tło jest nieruchome.</small></label>';
    }

    private function cytatForm(): string
    {
        $C = '\\Grav\\Theme\\Schpulawska\\Cytat';
        if (!class_exists($C)) return '';
        $c = $C::wczytaj();
        $col = function (string $k, string $lbl, string $def) use ($c) {
            $on = $c[$k] !== '';
            return '<div class="fld fld-short"><label class="ch"><input type="checkbox" name="cyt_' . $k . '_wl" value="1"' . ($on ? ' checked' : '') . ' data-cyt><span>' . $this->h($lbl) . '</span></label>'
                . '<input type="color" name="cyt_' . $k . '" value="' . $this->h($on ? $c[$k] : $def) . '" data-cyt aria-label="' . $this->h($lbl) . '"></div>';
        };
        $chk = fn(string $n, string $lbl, bool $v) => '<label class="ch"><input type="checkbox" name="' . $n . '" value="1"' . ($v ? ' checked' : '') . ' data-cyt><span>' . $this->h($lbl) . '</span></label>';
        $in = '<input type="hidden" name="cyt_pole" value="1">'
            . '<p class="hint">Jedno ustawienie dla wszystkich cytatów na całej stronie (Mokotów i Ursynów) i w podglądzie edytora. Cytat wstawiasz w edytorze przyciskiem „Cytat biblijny”. Niezaznaczony kolor = kolor z palety.</p>'
            . '<div class="row3">'
            . $this->field('cyt_kroj', 'Krój pisma', $this->selectOpts('cyt_kroj', ['serif' => 'Szeryfowy (domyślnie)', 'sans' => 'Bezszeryfowy jak tekst', 'display' => 'Jak nagłówki'], $c['kroj']), '', 'fld-short')
            . $this->field('cyt_rozmiar', 'Wielkość (%)', '<input id="cyt_rozmiar" name="cyt_rozmiar" type="number" min="80" max="160" step="5" value="' . (int)$c['rozmiar'] . '" data-cyt>', '100 = jak tekst', 'fld-num')
            . $this->field('cyt_wyrownanie', 'Wyrównanie', $this->selectOpts('cyt_wyrownanie', ['left' => 'Do lewej (domyślnie)', 'center' => 'Do środka'], $c['wyrownanie']), '', 'fld-short')
            . $this->field('cyt_pasek_gr', 'Grubość paska z boku (px)', '<input id="cyt_pasek_gr" name="cyt_pasek_gr" type="number" min="0" max="12" value="' . (int)$c['pasek_gr'] . '" data-cyt>', '0 = bez paska', 'fld-num')
            . '</div><div class="row3">'
            . $col('kolor', 'Własny kolor tekstu', '#2b2b2b') . $col('pasek', 'Własny kolor paska', '#0a5ca3') . $col('tlo', 'Tło cytatu', '#f4f1ea') . $col('ref_kolor', 'Własny kolor odnośnika', '#0a5ca3')
            . '</div><div class="choice">'
            . $chk('cyt_kursywa', 'Treść kursywą', $c['kursywa']) . $chk('cyt_ref_wersaliki', 'Odnośnik WERSALIKAMI', $c['ref_wersaliki']) . $chk('cyt_ref_kursywa', 'Odnośnik kursywą', $c['ref_kursywa'])
            . '</div>'
            . '<div class="cyt-pv" data-cyt-pv><blockquote><p>Każdy niech da według tego, jak postanowił w sercu, nie z żalem albo z przymusu, bo Bóg miłuje ochotnego dawcę.</p><cite>2 List do Koryntian 9,7</cite></blockquote></div>';
        return $this->formSub('Cytat biblijny (wspólny dla całej strony)', $in);
    }

    private function formSub(string $title, string $inner): string
    {
        return '<div class="fsub"><h3 class="fsub-h">' . $this->h($title) . '</h3>' . $inner . '</div>';
    }
    private function formToc(array $items): string
    {
        $o = '<nav class="ftoc" data-ftoc aria-label="Sekcje formularza"><b>Na tej stronie</b><ul>';
        foreach ($items as $it) $o .= '<li><a href="#karta-' . $this->h($it[0]) . '">' . $this->h($it[1]) . '</a></li>';
        return $o . '</ul></nav>';
    }
    private function saveBar(string $primary, string $cancelHref): string
    {
        return '<div class="savebar" data-savebar>'
            . '<button class="btn big" type="submit" data-save-stay>' . $this->h($primary) . '</button>'
            . '<button class="btn big ghost" type="submit" name="_wroc" value="1">Zapisz i wróć</button>'
            . '<a class="btn ghost big" href="' . $this->h($cancelHref) . '">Anuluj</a></div>';
    }
    private function chceAjax(): bool
    {
        return !empty($_POST['_ajax']) || str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json');
    }
    private function bladJson(array $errors): void
    {
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');
        echo json_encode(['ok' => false, 'errors' => array_values($errors)], JSON_UNESCAPED_UNICODE);
        exit;
    }
    /** Po udanym zapisie: zostań na formularzu (albo JSON), albo wróć do listy gdy _wroc. */
    private function poZapisie(string $zostan, string $wroc, string $flash = '', array $extra = []): void
    {
        $toast = 'Zapisano · ' . (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Warsaw')))->format('H:i');
        if ($this->tloDup) $toast .= ' · pominięto zdjęcia, które już są w tle: ' . $this->tloDup;
        if (!empty($_POST['_wroc'])) $this->redirect($wroc, $flash !== '' ? $flash : $toast);
        $url = $this->base() . ($zostan !== '' ? '/' . ltrim($zostan, '/') : '');
        if ($this->chceAjax()) {
            while (ob_get_level() > 0) @ob_end_clean();
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, private');
            echo json_encode(['ok' => true, 'toast' => $toast, 'url' => $url] + $extra, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        $this->sset('panel_toast', $toast);
        $this->redirect($zostan, '');
    }

    /** t353u: górna nawigacja panelu z podziałem na Kalendarz i aktualności / Kazania / Strony / Narzędzia */
    private function panelNav(): string
    {
        $b = $this->base();
        $path = rtrim((string)$this->grav['uri']->path(), '/');
        $cur = function (array $prefixes) use ($b, $path): string {
            foreach ($prefixes as $px) {
                $full = rtrim($b . $px, '/');
                if ($path === $full || ($px !== '' && $px !== '/kalendarz' && str_starts_with($path, $full . '/'))) return ' aria-current="page"';
            }
            return '';
        };
        $lnk = fn(string $href, string $lbl, array $px) => '<a class="pnav-a" href="' . $this->h($b . $href) . '"' . $cur($px) . '>' . $this->h($lbl) . '</a>';
        $narz = $lnk('/galeria', 'Galeria', ['/galeria']);
        if ($this->mozeHistorie()) $narz .= $lnk('/historia', 'Historia', ['/historia']);
        return '<nav class="panel-nav" aria-label="Sekcje panelu"><div class="panel-nav-in">'
            . '<div class="pnav-grp"><span class="pnav-lbl">Kalendarz i aktualności</span><div class="pnav-btns">'
            . $lnk('/#sekcja-aktualnosci', 'Aktualności', ['/dodaj/aktualnosc', '/edytuj/aktualnosc'])
            . $lnk('/#sekcja-wydarzenie', 'Wydarzenia', ['/dodaj/wydarzenie', '/edytuj/wydarzenie'])
            . $lnk('/kalendarz', 'Kalendarz', ['/kalendarz'])
            . $lnk('/kalendarz/kolory', 'Kolory', ['/kalendarz/kolory'])
            . '</div></div>'
            . '<div class="pnav-grp"><span class="pnav-lbl">Kazania</span><div class="pnav-btns">'
            . $lnk('/kazania', 'Kazania i serie', ['/kazania', '/dodaj/seria', '/edytuj/seria'])
            . '</div></div>'
            . '<div class="pnav-grp"><span class="pnav-lbl">Strony</span><div class="pnav-btns">'
            . $lnk('/strona-glowna', 'Strona główna', ['/strona-glowna'])
            . $lnk('/co-robimy', 'Co robimy', ['/co-robimy'])
            . $lnk('/strony', 'Strony', ['/strony', '/strona'])
            . $lnk('/strona-tytulowa', 'Tytułowa', ['/strona-tytulowa'])
            . $lnk('/post', 'Post 2027', ['/post'])
            . '</div></div>'
            . '<div class="pnav-grp pnav-admin"><span class="pnav-lbl">Narzędzia</span><div class="pnav-btns">' . $narz . '</div></div>'
            . '</div></nav>';
    }

    /** t361u: adres linku „← Wróć” – z edycji do listy nadrzędnej, z głównych zakładek do pulpitu.
     *  SZC-53: to tylko adres zapasowy (data-wroc-zapas). panel.js prowadzi „← Wróć” do działu, z którego
     *  użytkownik przyszedł (stos nawigacji w sessionStorage), a po zapisie nie wraca na tę samą stronę edycji. */
    private function wrocUrl(): string
    {
        $base = rtrim($this->base(), '/');
        $path = rtrim((string)$this->grav['uri']->path(), '/');
        if (!str_starts_with($path, $base)) return $base ?: '/panel';
        $rel = substr($path, strlen($base)); // np. /strona/10.mokotow/…
        if ($rel === '' || $rel === '/') return $base ?: '/panel';
        if (str_starts_with($rel, '/strona/') || $rel === '/strony') return ($rel === '/strony' ? $base : $base . '/strony');
        if (preg_match('~^/(dodaj|edytuj|usun|tagi)/(aktualnosc)(/|$)~', $rel)) return $base . '/#sekcja-aktualnosci';
        if (preg_match('~^/(dodaj|edytuj|usun|tagi)/(wydarzenie)(/|$)~', $rel)) return $base . '/#sekcja-wydarzenie';
        if (preg_match('~^/edytuj/kazanie/([^/]+)/~', $rel, $m)) return $base . '/edytuj/seria/' . rawurlencode($m[1]);
        if (preg_match('~^/(dodaj|edytuj|usun)/(seria)(/|$)~', $rel) || str_starts_with($rel, '/kazanie')) return $base . '/kazania';
        if (str_starts_with($rel, '/post/')) return $base . '/post';
        if (str_starts_with($rel, '/kazania/')) return $base . '/kazania';
        if (str_starts_with($rel, '/co-robimy/')) return $base . '/co-robimy';
        if (str_starts_with($rel, '/kalendarz/')) return $base . '/kalendarz';
        if (str_starts_with($rel, '/historia/')) return $base . '/historia';
        if ($rel === '/kazania') return $base;
        return $base;
    }

    private function render(string $title, string $body, bool $logged = true): void
    {
        $base = $this->h($this->base());
        $assets = $this->h(rtrim($this->grav['uri']->rootUrl(false), '/') . '/user/plugins/panel/assets');
        $ver = (int)@filemtime(__DIR__ . '/assets/panel.css') . (int)@filemtime(__DIR__ . '/assets/panel.js');
        $msgs = '';
        $fe = $this->sget('panel_flash_err'); if ($fe) { $this->sset('panel_flash_err', null); array_unshift($this->msg, ['err', (string)$fe]); }
        foreach ($this->msg as [$k, $m]) $msgs .= '<p class="msg ' . $k . '" role="' . ($k === 'err' ? 'alert' : 'status') . '">' . $this->h($m) . '</p>';
        $toast = $this->sget('panel_toast'); if ($toast) { $this->sset('panel_toast', null); $msgs .= '<div class="toast" data-toast role="status">' . $this->h((string)$toast) . '</div>'; }
        $hist = ($logged && $this->user && $this->mozeHistorie()) ? '<a class="hist-nav" href="' . $base . '/historia">Historia zmian</a>' : '';
        $who = $logged && $this->user ? '<div class="who">' . $hist . '<span>' . $this->h((string)($this->user->get('fullname') ?: $this->user->username)) . '</span><form method="post" action="' . $base . '/wyloguj">' . $this->tok() . '<button class="btn small ghost" type="submit">Wyloguj</button></form></div>' : '';
        $home = $logged && $this->user && !$this->isHome ? '<a class="home" href="' . $this->h($this->wrocUrl()) . '" data-wroc data-wroc-zapas="' . $this->h($this->wrocUrl()) . '">← Wróć</a>' : '';
        $site = $this->h(rtrim($this->grav['uri']->rootUrl(false), '/') . '/mokotow');
        echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex, nofollow"><meta name="panel-base" content="' . $this->h($this->base()) . '">' . ($this->editor && class_exists(\Grav\Theme\Schpulawska\Cytat::class) ? '<meta name="cyt-css" content="' . $this->h('body{' . \Grav\Theme\Schpulawska\Cytat::zmienne() . '}') . '">' : '')
            . '<title>' . $this->h($title) . ' – Panel redaktora</title><link rel="stylesheet" href="' . $assets . '/panel.css?v=' . $ver . '"></head><body class="' . $this->h($this->pageKind) . '"' . ($this->swietaAktywne() ? ' data-swieta="1"' : '') . '>'
            . '<header class="bar"><a class="brand" href="' . $base . '"><img src="' . $this->h(rtrim($this->grav['uri']->rootUrl(false), '/')) . '/user/themes/schpulawska/img/logo-pulawska.png" alt="" width="120" height="31"><span>Panel redaktora</span></a>' . ($logged && $this->user ? $this->clockHtml() : '') . $who . '</header>'
            . ($logged && $this->user ? $this->panelNav() : '')
            . '<main class="wrap">' . $home . $this->phoneHint() . '<h1>' . $this->h($title) . '</h1>' . $msgs . $body . '</main>'
            . '<footer class="foot"><a href="' . $site . '" target="_blank" rel="noopener">Zobacz stronę Mokotowa</a><span class="foot-sep" aria-hidden="true">·</span><span class="foot-okate">Projekt i wykonanie: <a href="https://okate.art" rel="noopener">OKATE.ART</a></span></footer>'
            . ($this->editor ? '<script src="' . $assets . '/tinymce/tinymce.min.js?v=6.8.5"></script>' : '')
            . '<script src="' . $assets . '/panel.js?v=' . $ver . '" data-assets="' . $assets . '" data-token="' . $this->h($this->csrf()) . '" data-upload-max="' . $this->limitUploadu() . '"></script></body></html>';
    }

    /* ---------------------------- galeria ---------------------------- */

    private $galeriaObj = null;

    private function galeria(): Galeria
    {
        if (!$this->galeriaObj) $this->galeriaObj = new Galeria($this->pagesRoot(), (string)$this->grav['locator']->findResource('user://data', true));
        return $this->galeriaObj;
    }

    private function galleryDir(): string { return $this->galeria()->katalogGalerii(); }

    /** GET /panel/galeria/mini/<id> – miniatura (tylko dla zalogowanych). */
    private function galleryThumb(string $id): void
    {
        $m = $this->galeria()->mini($id);
        if (!$m || !is_file($m[0])) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Brak miniatury.'; exit; }
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: ' . $m[1]);
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . filesize($m[0]));
        readfile($m[0]);
        exit;
    }

    /** GET /panel/galeria/pelny/<id> – oryginał do powiększenia (tylko dla zalogowanych). */
    private function galleryFull(string $id): void
    {
        $z = $this->galeria()->znajdz($id);
        $f = $z ? $this->galeria()->sciezka($z) : '';
        $info = $f && is_file($f) ? @getimagesize($f) : false;
        if (!$info) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Brak zdjęcia.'; exit; }
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: ' . $info['mime']);
        header('Cache-Control: private, max-age=3600');
        header('Content-Length: ' . filesize($f));
        readfile($f);
        exit;
    }

    private function fullUrl(string $id): string { return $this->base() . '/galeria/pelny/' . rawurlencode($id); }

    /** Linia pod miniaturą: ikona orientacji + 1920×1080 · 16:9 · 420 KB. */
    private function galleryDims(array $z): string
    {
        $w = (int)($z['w'] ?? 0); $h = (int)($z['h'] ?? 0);
        if ($w <= 0 || $h <= 0) return '<small class="dim">' . $this->h(Galeria::rozmiarTxt((int)($z['rozmiar'] ?? 0))) . '</small>';
        $or = Galeria::orientacja($w, $h);
        $ico = ['poziome' => '<rect x="2" y="6" width="20" height="12" rx="2"/>', 'pionowe' => '<rect x="6" y="2" width="12" height="20" rx="2"/>', 'kwadratowe' => '<rect x="4" y="4" width="16" height="16" rx="2"/>'][$or];
        return '<small class="dim" title="' . $this->h(ucfirst($or) . ', ' . $w . '×' . $h . ' px') . '"><svg viewBox="0 0 24 24" width="12" height="12" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2.4">' . $ico . '</svg> <span>' . $w . '×' . $h . ' · ' . $this->h(Galeria::proporcje($w, $h)) . ' · ' . $this->h(Galeria::rozmiarTxt((int)($z['rozmiar'] ?? 0))) . '</span></small>';
    }

    private function galleryInfoText(array $z): string
    {
        $w = (int)($z['w'] ?? 0); $h = (int)($z['h'] ?? 0);
        return $z['etykieta'] . ($w ? ' · ' . $w . '×' . $h . ' px · ' . Galeria::proporcje($w, $h) . ' · ' : ' · ') . Galeria::rozmiarTxt((int)($z['rozmiar'] ?? 0));
    }

    /** t365u / t485u: GET /panel/galeria/lista – wspólna galeria (indeks Galeria) jako JSON dla modalu wyboru i edytora tekstu. */
    private function galleryJson(): void
    {
        $G = $this->galeria();
        $out = [];
        foreach ($G->indeks() as $z) {
            $w = (int)($z['w'] ?? 0);
            $hh = (int)($z['h'] ?? 0);
            $out[] = [
                'id' => $z['id'],
                'nazwa' => (string)$z['etykieta'],
                'mini' => $this->thumbUrl($z['id']),
                'pelny' => $this->fullUrl($z['id']),
                'w' => $w,
                'h' => $hh,
                'proporcje' => ($w > 0 && $hh > 0) ? Galeria::proporcje($w, $hh) : '',
                'rozmiar' => Galeria::rozmiarTxt((int)($z['rozmiar'] ?? 0)),
                'tagi' => array_values((array)$z['tagi']),
                'kat' => (string)($z['kat'] ?? Galeria::KAT_ZDJECIE),
                'q' => $this->galleryQ($z),
            ];
        }
        $tagi = [];
        foreach ($G->wszystkieTagi() as $t => $cnt) $tagi[] = ['nazwa' => (string)$t, 'ile' => (int)$cnt];
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo json_encode(['zdjecia' => $out, 'tagi' => $tagi, 'adres' => $this->base() . '/galeria'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    /** t375u: POST /panel/galeria/kategoria – szybkie przełączenie elementu między Zdjęciami i Grafikami (AJAX). */
    private function galleryKatAjax(string $method): void
    {
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        if ($method !== 'POST' || !$this->checkCsrf()) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'blad' => 'Odśwież stronę i spróbuj jeszcze raz.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $id = trim((string)($_POST['id'] ?? ''));
        $kat = trim((string)($_POST['kat'] ?? ''));
        $G = $this->galeria();
        if (!$G->ustawKategorie($id, $kat)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'blad' => 'Nie udało się zmienić kategorii.'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(['ok' => true, 'id' => $id, 'kat' => $kat, 'counts' => $G->policzKategorie()], JSON_UNESCAPED_UNICODE);
        exit;
    }

    /** Kopiuje plik wgrany w edytorze do wspólnej galerii (90.wspolne/00.galeria), jeśli nie ma go jeszcze w indeksie. */
    private function dodajPlikDoGalerii(string $srcPath, string $origName): void
    {
        if (!is_file($srcPath)) return;
        try {
            $G = $this->galeria();
            $md5 = @md5_file($srcPath);
            if (!$md5 || $G->istniejeSkrot($md5)) return;
            $gDir = $this->galleryDir();
            if (!is_dir($gDir)) @mkdir($gDir, 0755, true);
            $safe = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($origName)) ?: basename($srcPath);
            $dst = $gDir . '/' . $safe;
            if (is_file($dst)) {
                if (@md5_file($dst) === $md5) { $G->odswiez(); return; }
                $safe = pathinfo($safe, PATHINFO_FILENAME) . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.' . pathinfo($safe, PATHINFO_EXTENSION);
                $dst = $gDir . '/' . $safe;
            }
            if (@copy($srcPath, $dst)) {
                @chmod($dst, 0644);
                Redakcja::chron($this->grav, $dst);
                $G->odswiez();
            }
        } catch (Throwable $e) {}
    }

    /** t523u: POST /panel/galeria/wgraj – wgranie pliku do wspólnej galerii wprost z okna wyboru galerii (AJAX). */
    private function galleryUploadAjax(string $method): void
    {
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: private, no-store');
        if ($method !== 'POST') { http_response_code(405); echo json_encode(['ok' => false, 'blad' => 'Metoda niedozwolona.'], JSON_UNESCAPED_UNICODE); exit; }
        if (!$this->checkCsrf()) { http_response_code(400); echo json_encode(['ok' => false, 'blad' => 'Formularz był otwarty zbyt długo. Odśwież stronę i spróbuj jeszcze raz.'], JSON_UNESCAPED_UNICODE); exit; }
        $G = $this->galeria();
        $dir = $this->galleryDir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $files = $this->filesList('pliki');
        if (!$files) $files = $this->filesList('file');
        $files = array_values(array_filter($files, fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
        if (!$files) { http_response_code(400); echo json_encode(['ok' => false, 'blad' => 'Wybierz plik (JPG, PNG, WebP lub GIF).'], JSON_UNESCAPED_UNICODE); exit; }
        $wybKat = trim((string)($_POST['kategoria'] ?? 'auto'));
        $nowe = []; $dup = 0; $errors = [];
        foreach ($files as $f) {
            $nm = (string)($f['name'] ?? '');
            try {
                $md5 = (($f['error'] ?? 0) === UPLOAD_ERR_OK && is_file((string)($f['tmp_name'] ?? ''))) ? (string)@md5_file((string)$f['tmp_name']) : '';
                $ist = $md5 !== '' ? $G->istniejeSkrot($md5) : null;
                if ($ist) { $nowe[$ist] = true; $dup++; continue; }
                $saved = $this->uploadOne($f, $dir);
                if ($saved === '') continue;
                $hash = (string)@md5_file($dir . '/' . $saved);
                $sid = substr($hash, 0, 16);
                $ist2 = $hash !== '' ? $G->istniejeSkrot($hash) : null;
                if ($ist2 && $ist2 !== $sid) { @unlink($dir . '/' . $saved); $nowe[$ist2] = true; $dup++; continue; }
                $G->odswiez();
                if ($md5 !== '') $G->zapamietajOryginal($md5, $sid);
                $nowe[$sid] = true;
            } catch (\DomainException $e) {
                $errors[] = ($nm !== '' ? $nm . ': ' : '') . $e->getMessage();
            }
        }
        $G->odswiez();
        if ($nowe && in_array($wybKat, [Galeria::KAT_ZDJECIE, Galeria::KAT_GRAFIKA], true)) {
            $G->ustawKategorieWiele(array_keys($nowe), $wybKat);
        }
        $dodane = [];
        foreach (array_keys($nowe) as $id) {
            $z = $G->znajdz($id);
            if (!$z) continue;
            $w = (int)($z['w'] ?? 0); $hh = (int)($z['h'] ?? 0);
            $dodane[] = [
                'id' => $z['id'],
                'nazwa' => (string)$z['etykieta'],
                'mini' => $this->thumbUrl($z['id']),
                'pelny' => $this->fullUrl($z['id']),
                'w' => $w,
                'h' => $hh,
                'proporcje' => ($w > 0 && $hh > 0) ? Galeria::proporcje($w, $hh) : '',
                'rozmiar' => Galeria::rozmiarTxt((int)($z['rozmiar'] ?? 0)),
                'tagi' => array_values((array)$z['tagi']),
                'kat' => (string)($z['kat'] ?? Galeria::KAT_ZDJECIE),
                'q' => $this->galleryQ($z),
            ];
        }
        if (!$dodane && $errors) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'blad' => implode(' ', $errors)], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode(['ok' => true, 'dodane' => $dodane, 'duplikaty' => $dup, 'uwagi' => $errors], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
    private function thumbUrl(string $id): string { return $this->base() . '/galeria/mini/' . rawurlencode($id); }

    /** Kopiuje wybrane zdjęcie z galerii (po identyfikatorze) do katalogu wpisu. Zwraca nazwę pliku albo ''. */
    private function copyFromGallery(string $val, string $destDir): string
    {
        $val = trim(str_replace("\0", '', $val));
        if ($val === '') return '';
        $z = $this->galeria()->znajdz($val) ?? $this->galeria()->poNazwie(basename($val));
        if (!$z) return '';
        $src = $this->galeria()->sciezka($z);
        if (!is_file($src)) return '';
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', basename($src)) ?: ('zdjecie.' . pathinfo($src, PATHINFO_EXTENSION));
        if (!preg_match('/\.(jpe?g|png|webp|gif)$/i', $name)) return '';
        if (!is_dir($destDir)) @mkdir($destDir, 0755, true);
        $dest = $destDir . '/' . $name;
        if (is_file($dest)) {
            if (md5_file($dest) === md5_file($src)) return $name;
            $name = pathinfo($name, PATHINFO_FILENAME) . '-' . substr(bin2hex(random_bytes(3)), 0, 6) . '.' . pathinfo($name, PATHINFO_EXTENSION);
            $dest = $destDir . '/' . $name;
        }
        if (!@copy($src, $dest)) return '';
        Redakcja::chron($this->grav, $dest);
        return $name;
    }


    /** Zaznacz wszystkie widoczne wpisy w tej liście (poza zwiniętymi szczegółami). */
    private function bulkTagToolbar(string $type, string $powrot): string
    {
        return '<div class="bulk-tools"><label class="bulk-all"><input type="checkbox" data-bulk-all><span>Zaznacz wszystkie widoczne</span></label></div>';
    }

    /** Pasek zbiorczego dodawania i usuwania tagów (pola wyboru są poza formularzem, powiązane atrybutem form=). */
    private function bulkTagBar(string $type, string $powrot, string $aktTab = ''): string
    {
        $id = 'bulk-' . $type;
        $akcje = '';
        if ($type === 'aktualnosc' && $aktTab !== '') {
            // Zbiorcze akcje aktualności: ten sam formularz (pola wyboru są z nim powiązane), inny adres przez formaction.
            $fa = ' formaction="' . $this->h($this->base()) . '/zbiorczo/aktualnosc"';
            $akcje = '<div class="bk-akt" data-bulk-akt>';
            if ($aktTab === 'archiwum') {
                $akcje .= '<button class="btn small" type="submit" name="akcja" value="przywroc"' . $fa . ' data-bulk-label="Przywróć zaznaczone z archiwum">Przywróć zaznaczone z archiwum</button>';
            } else {
                $akcje .= '<button class="btn small" type="submit" name="akcja" value="archiwum"' . $fa . ' data-bulk-label="Przenieś zaznaczone do archiwum">Przenieś zaznaczone do archiwum</button>';
            }
            if ($aktTab === 'dzialania' || $aktTab === 'archiwum') {
                $akcje .= '<button class="btn small ghost" type="submit" name="akcja" value="do_aktualnosci"' . $fa . ' data-bulk-label="Przenieś zaznaczone do Aktualności">Przenieś zaznaczone do Aktualności</button>';
            }
            if ($aktTab !== 'dzialania') {
                $akcje .= '<button class="btn small ghost" type="submit" name="akcja" value="do_dzialan"' . $fa . ' data-bulk-label="Przenieś zaznaczone do Stałych inicjatyw">Przenieś zaznaczone do Stałych inicjatyw</button>';
            }
            $akcje .= '<button class="btn small danger" type="submit" name="akcja" value="usun"' . $fa . ' data-bulk-label="Usuń zaznaczone" data-bulk-usun>Usuń zaznaczone</button></div>';
        }
        $o = '<form method="post" class="bulk-bar" id="' . $this->h($id) . '" data-bulk-bar hidden action="' . $this->h($this->base()) . '/tagi/' . $this->h($type) . '">'
            . $this->tok()
            . '<input type="hidden" name="powrot" value="' . $this->h($powrot) . '">'
            . '<span class="cnt" data-bulk-cnt>Zaznaczono: 0</span>'
            . '<div class="bk-tag"><input type="text" name="tagi" list="wpis-tags-' . $this->h($type) . '" maxlength="80" placeholder="Tag, np. adwent" aria-label="Tag dla zaznaczonych wpisów" autocomplete="off" enterkeyhint="done">'
            . '<button class="btn small" type="submit" name="akcja" value="dodaj_tag">Dodaj tag</button>'
            . '<button class="btn small ghost" type="submit" name="akcja" value="usun_tag">Usuń tag</button></div>' . $akcje . '</form>'
            . $this->tagDatalist($this->wszystkieTagiWpisow($type), 'wpis-tags-' . $type);
        return $o;
    }

    /**
     * Zbiorcze akcje na aktualnościach: do archiwum, przywrócenie z archiwum, usunięcie (do kosza).
     * Ten sam mechanizm co przy pojedynczym wpisie: archiwum = pole nagłówka `archiwum: true`,
     * usunięcie = przeniesienie katalogu wpisu do user/data/panel-kosz/.
     */
    private function zbiorczoAktualnosci(string $method): void
    {
        $powrot = $this->bezpiecznyPowrot((string)($_POST['powrot'] ?? ''));
        if ($method !== 'POST') { $this->redirect(ltrim($powrot, '/'), ''); return; }
        if (!$this->checkCsrf()) { $this->redirect(ltrim($powrot, '/'), 'Formularz był otwarty zbyt długo. Spróbuj jeszcze raz.'); return; }
        $akcja = (string)($_POST['akcja'] ?? '');
        if (!in_array($akcja, ['archiwum', 'przywroc', 'usun', 'do_dzialan', 'do_aktualnosci'], true)) { $this->redirect(ltrim($powrot, '/'), 'Wybierz działanie dla zaznaczonych wpisów.'); return; }
        $slugs = $_POST['wpisy'] ?? [];
        if (!is_array($slugs)) $slugs = [];
        $slugs = array_values(array_unique(array_filter(array_map(fn($s) => is_string($s) ? $s : '', $slugs), fn($s) => (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $s))));
        if (!$slugs) { $this->redirect(ltrim($powrot, '/'), 'Najpierw zaznacz wpisy.'); return; }
        $ok = 0; $bez = 0;
        $pomin = [];
        $this->ciszaCache = true;
        try {
            foreach ($slugs as $slug) {
                $file = $this->itemFile('aktualnosc', $slug);
                if (!$file) { $pomin[] = $slug . ' (nie znaleziono)'; continue; }
                [$h, $c] = $this->readMd($file);
                $tytul = (string)($h['title'] ?? $slug);
                if ($akcja === 'usun') {
                    if (($h['autor'] ?? '') !== $this->user->username && !$this->user->authorize('admin.super')) { $pomin[] = $tytul . ' (usuwać można tylko swoje wpisy)'; continue; }
                    try { Historia::zapisz($this->grav, $this->user, 'usuniecie', $file, [$h, $c], null); } catch (\Throwable $e) {}
                    $kosz = $this->trashDir();
                    if (!is_dir($kosz)) @mkdir($kosz, 0755, true);
                    $dst = $kosz . '/' . date('Ymd-His') . '-aktualnosc-' . $slug;
                    $n = 2;
                    while (file_exists($dst)) { $dst = $kosz . '/' . date('Ymd-His') . '-aktualnosc-' . $slug . '-' . $n++; }
                    Redakcja::usun($this->grav, dirname($file));
                    if (!@rename(dirname($file), $dst)) { $pomin[] = $tytul . ' (nie udało się przenieść do kosza)'; continue; }
                    @touch(dirname(dirname($file)));
                    $ok++;
                    continue;
                }
                if ($akcja === 'do_dzialan' || $akcja === 'do_aktualnosci') {
                    $jest = (($h['rodzaj'] ?? '') === 'dzialanie');
                    if ($akcja === 'do_dzialan') {
                        if ($jest) { $bez++; continue; }
                        $h['rodzaj'] = 'dzialanie';
                    } else {
                        if (!$jest) { $bez++; continue; }
                        unset($h['rodzaj']);
                    }
                    $this->writeMd($file, $h, $c);
                    $ok++;
                    continue;
                }
                $arch = !empty($h['archiwum']);
                if ($akcja === 'archiwum') {
                    if ($arch) { $bez++; continue; }
                    $h['archiwum'] = true;
                } else {
                    if (!$arch) { $bez++; continue; }
                    unset($h['archiwum']);
                }
                $this->writeMd($file, $h, $c);
                $ok++;
            }
        } finally {
            $this->ciszaCache = false;
            $this->clearAllCache('standard');
        }
        $wpisow = fn(int $n) => $n . ' ' . ($n === 1 ? 'wpis' : ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14) ? 'wpisy' : 'wpisów'));
        if ($akcja === 'archiwum') $msg = 'Przeniesiono do archiwum: ' . $ok . '.' . ($ok ? ' Te wpisy nie pokazują się już na stronie.' : '');
        elseif ($akcja === 'przywroc') $msg = 'Przywrócono z archiwum: ' . $ok . '.' . ($ok ? ' Te wpisy znów są na stronie.' : '');
        elseif ($akcja === 'do_dzialan') $msg = 'Przeniesiono do Stałych inicjatyw: ' . $ok . '.' . ($ok ? ' Na stronie są teraz w sekcji „Stałe inicjatywy”.' : '');
        elseif ($akcja === 'do_aktualnosci') $msg = 'Przeniesiono do Aktualności: ' . $ok . '.' . ($ok ? ' Na stronie są teraz w siatce aktualności.' : '');
        else $msg = 'Usunięto: ' . $ok . '.' . ($ok ? ' Wpisy są w koszu i można je przywrócić.' : '');
        if ($bez) $msg .= ' Bez zmian: ' . $wpisow($bez) . ($akcja === 'archiwum' ? ' (już w archiwum).' : ($akcja === 'przywroc' ? ' (nie były w archiwum).' : ($akcja === 'do_dzialan' ? ' (już w Stałych inicjatywach).' : ($akcja === 'do_aktualnosci' ? ' (już w Aktualnościach).' : ''))));
        if ($pomin) $msg .= ' Pominięto ' . count($pomin) . ': ' . implode('; ', array_slice($pomin, 0, 8)) . (count($pomin) > 8 ? '…' : '') . '.';
        $this->sset('panel_flash', $msg);
        if ($akcja === 'przywroc') $powrot = '/?akt=archiwum#aktualnosci-lista';
        elseif ($akcja === 'archiwum') $powrot = '/?akt=aktualne#aktualnosci-lista';
        elseif ($powrot === '') $powrot = '/?akt=aktualne#aktualnosci-lista';
        $this->redirect(ltrim($powrot, '/'), '');
    }

    /** Tagi ze wszystkich typów wpisów (albo jednego) – do podpowiedzi. */
    private function wszystkieTagiWpisow(?string $type = null): array
    {
        $c = [];
        $types = $type ? [$type] : array_keys(self::TYPES);
        foreach ($types as $t) {
            if (!isset(self::TYPES[$t])) continue;
            foreach ($this->items($t) as $i) {
                foreach ((array)($i['tagi'] ?? []) as $tag) $c[$tag] = ($c[$tag] ?? 0) + 1;
            }
        }
        arsort($c);
        return $c;
    }

    private function bezpiecznyPowrot(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '/') return '';
        if (preg_match('~^/\?akt=(aktualne|archiwum)(#aktualnosci-lista)?$~', $raw)) return $raw;
        if ($raw === '/#aktualnosci-lista') return $raw;
        return '';
    }

    private function zbiorczeTagi(string $type, string $method): void
    {
        $powrot = $this->bezpiecznyPowrot((string)($_POST['powrot'] ?? ''));
        if ($method !== 'POST') { $this->redirect('', ''); return; }
        if (!$this->checkCsrf()) { $this->redirect('', 'Formularz był otwarty zbyt długo. Spróbuj jeszcze raz.'); return; }
        $akcja = (string)($_POST['akcja'] ?? '');
        if (!in_array($akcja, ['dodaj_tag', 'usun_tag'], true)) { $this->redirect('', 'Wybierz „Dodaj tag” albo „Usuń tag”.'); return; }
        $tagi = \Grav\Plugin\Panel\Galeria::parsujTagi($_POST['tagi'] ?? '');
        if (!$tagi) { $this->redirect('', 'Wpisz tag, który mam dodać albo usunąć.'); return; }
        $slugs = $_POST['wpisy'] ?? [];
        if (!is_array($slugs)) $slugs = [];
        $slugs = array_values(array_unique(array_filter(array_map('strval', $slugs), fn($s) => (bool)preg_match('/^[a-z0-9][a-z0-9-]{0,120}$/', $s))));
        if (!$slugs) { $this->redirect('', 'Zaznacz wpisy, których tagi chcesz zmienić.'); return; }
        $ok = 0;
        $pomin = [];
        $this->ciszaCache = true;
        try {
            foreach ($slugs as $slug) {
                $file = $this->itemFile($type, $slug);
                if (!$file) { $pomin[] = $slug . ' (nie znaleziono)'; continue; }
                [$h, $c] = $this->readMd($file);
                $tytul = (string)($h['title'] ?? $slug);
                if (!$this->mozeEdytowacWpis($h)) { $pomin[] = $tytul . ' (brak uprawnień)'; continue; }
                $stare = \Grav\Plugin\Panel\Galeria::parsujTagi($h['tagi'] ?? []);
                $nowe = $stare;
                if ($akcja === 'dodaj_tag') {
                    foreach ($tagi as $tg) if (!in_array($tg, $nowe, true)) $nowe[] = $tg;
                    $nowe = array_slice($nowe, 0, 20);
                } else {
                    $nowe = array_values(array_filter($stare, fn($x) => !in_array($x, $tagi, true)));
                }
                if ($nowe === $stare) continue;
                if ($nowe) $h['tagi'] = $nowe; else unset($h['tagi']);
                $this->writeMd($file, $h, $c);
                $ok++;
            }
        } finally {
            $this->ciszaCache = false;
            $this->clearAllCache('standard');
        }
        $etyk = implode(', ', $tagi);
        if ($akcja === 'dodaj_tag') $msg = $ok ? ('Dodano tag „' . $etyk . '” do ' . $ok . ' ' . ($ok === 1 ? 'wpisu' : 'wpisów') . '.') : 'Żaden zaznaczony wpis nie wymagał zmiany (ten tag już tam był albo wpis pominięto).';
        else $msg = $ok ? ('Usunięto tag „' . $etyk . '” z ' . $ok . ' ' . ($ok === 1 ? 'wpisu' : 'wpisów') . '.') : 'Żaden zaznaczony wpis nie miał tego tagu (albo wpis pominięto).';
        if ($pomin) $msg .= ' Pominięto ' . count($pomin) . ': ' . implode('; ', array_slice($pomin, 0, 8)) . (count($pomin) > 8 ? '…' : '') . '.';
        $this->sset('panel_flash', $msg);
        $this->redirect(ltrim($powrot, '/'), '');
    }

    /** Redaktor może edytować każdy wpis (usuwać — tylko własne). */
    /**
     * Kto może usunąć wpis. Aktualności i serie: autor albo opiekun (admin.super).
     * Wydarzenia: każdy redaktor panelu – stałe wydarzenia z importu nie mają pola „autor”,
     * więc wcześniej nikt poza opiekunem nie mógł ich usunąć, a przycisk „Usuń” był ukryty.
     */
    private function mozeUsunacWpis(string $type, array $h): bool
    {
        if ($type === 'wydarzenie') return $this->canUse($this->user);
        return (($h['autor'] ?? '') === $this->user->username) || (bool)$this->user->authorize('admin.super');
    }

    /** Terminy cyklu wydarzenia z nagłówka (bez uwzględniania pominięć i zawieszeń), od $od do $do – ta sama logika co na stronie. */
    private function terminyCyklu(array $h, string $slug, int $od, int $do): array
    {
        $f = dirname(__DIR__, 2) . '/themes/schpulawska/classes/Wybor.php';
        if (!class_exists('\Grav\Theme\Schpulawska\Wybor') && is_file($f)) require_once $f;
        $start = strtotime((string)($h['poczatek'] ?? ''));
        if (!$start) return [];
        $rep = (string)($h['powtarzaj'] ?? 'nie');
        $until = !empty($h['powtarzaj_do']) ? strtotime(date('Y-m-d', strtotime((string)$h['powtarzaj_do'])) . ' 23:59:59') : $do;
        $until = min($until, $do);
        $W = '\Grav\Theme\Schpulawska\Wybor';
        $days = class_exists($W) ? array_values(array_filter(array_map(fn($d) => (int)(array_search($d, $W::DNI, true) + 1), $W::dni($h['dni'] ?? [])))) : [];
        $days = array_values(array_unique($days));
        $out = [];
        if (in_array($rep, ['tydzien', '2tygodnie'], true) && count($days) > 0) {
            $interval = $rep === '2tygodnie' ? 2 : 1;
            $hm = date('H:i:s', $start);
            $mon = strtotime(date('Y-m-d', strtotime('monday this week', $start)) . ' ' . $hm);
            sort($days);
            for ($w = 0, $guard = 0; $guard++ < 600; $w += $interval) {
                $weekMon = strtotime("+$w weeks", $mon);
                if ($weekMon > $until) break;
                foreach ($days as $n) {
                    $t = strtotime('+' . ($n - 1) . ' days', $weekMon);
                    if ($t < $start || $t > $until || $t < $od) continue;
                    $out[] = date('Y-m-d', $t);
                }
            }
        } else {
            $t = $start;
            $step = ['tydzien' => '+1 week', '2tygodnie' => '+2 weeks', 'miesiac' => '+1 month'][$rep] ?? null;
            for ($guard = 0; $t <= $until && $guard < 2000; $guard++) {
                if ($t >= $od) $out[] = date('Y-m-d', $t);
                if (!$step) break;
                $t = strtotime($step, $t);
            }
        }
        $out = array_values(array_unique($out)); sort($out);
        return $out;
    }

    private static function dataPl(string $d): string
    {
        $dni = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
        $t = strtotime($d);
        return $dni[(int)date('w', $t)] . ', ' . date('d.m.Y', $t);
    }

    private function listaDat($v): array
    {
        $out = [];
        foreach ((array)$v as $d) { $d = is_array($d) ? ($d['data'] ?? '') : $d; if (is_string($d) && $d !== '' && ($t = strtotime($d))) $out[date('Y-m-d', $t)] = 1; }
        $out = array_keys($out); sort($out);
        return $out;
    }

    /** Sekcja „Wyjątki w cyklu” w formularzu wydarzenia cyklicznego. */
    private function wyjatkiCard(array $h, string $slug): string
    {
        $pomin = $this->listaDat($h['pomin'] ?? []);
        $pauzy = [];
        foreach ((array)($h['zawieszone'] ?? []) as $z) {
            if (!is_array($z) || empty($z['od'])) continue;
            $od = date('Y-m-d', strtotime((string)$z['od']));
            $doo = !empty($z['do']) ? date('Y-m-d', strtotime((string)$z['do'])) : $od;
            $pauzy[] = [$od, max($od, $doo)];
        }
        $od = strtotime(date('Y-m-d 00:00:00', strtotime('-1 month')));
        $term = $this->terminyCyklu($h, $slug, $od, strtotime('+18 months'));
        $przyszle = array_values(array_filter($term, fn($d) => $d >= date('Y-m-d')));
        $x = '<input type="hidden" name="wyjatki_form" value="1">';
        // 1. odwołaj termin
        $x .= '<div class="wyj-blok"><h3>Odwołaj ten termin</h3><p class="hint">Wybierz termin, który jednorazowo się nie odbędzie, np. gdy zastępuje go inne spotkanie. Pozostałe terminy zostają bez zmian.</p>';
        $opts = '';
        foreach ($przyszle as $d) if (!in_array($d, $pomin, true)) $opts .= '<option value="' . $d . '">' . $this->h(self::dataPl($d)) . '</option>';
        $x .= '<div class="wyj-row"><label class="vh" for="pomin_dodaj">Termin do odwołania</label><select id="pomin_dodaj" name="pomin_dodaj"><option value="">– wybierz termin –</option>' . $opts . '</select>'
            . '<span class="hint">albo inna data:</span><input type="date" name="pomin_inna" aria-label="Inna data do odwołania"></div>';
        $x .= '<p class="wyj-lbl">Odwołane terminy:</p>';
        if (!$pomin) $x .= '<p class="hint">Brak odwołanych terminów.</p>';
        else {
            $x .= '<ul class="wyj-lista">';
            foreach ($pomin as $d) $x .= '<li><input type="hidden" name="pomin[]" value="' . $d . '"><span>' . $this->h(self::dataPl($d)) . '</span>'
                . '<button type="button" class="wyj-x" data-wyj-usun aria-label="Przywróć termin ' . $this->h(self::dataPl($d)) . '" title="Przywróć ten termin">×</button></li>';
            $x .= '</ul>';
        }
        $x .= '</div>';
        // 2. zawieś
        $x .= '<div class="wyj-blok"><h3>Zawieś od–do</h3><p class="hint">Spotkania w tym okresie (włącznie z obiema datami) nie będą pokazywane. Po końcu przerwy cykl wraca sam.</p>'
            . '<div class="wyj-row"><label for="zawies_od">Od</label><input id="zawies_od" type="date" name="zawies_od"><label for="zawies_do">Do</label><input id="zawies_do" type="date" name="zawies_do"></div>';
        $x .= '<p class="wyj-lbl">Zawieszenia:</p>';
        if (!$pauzy) $x .= '<p class="hint">Brak zawieszeń.</p>';
        else {
            $x .= '<ul class="wyj-lista">';
            foreach ($pauzy as [$a, $b]) $x .= '<li><input type="hidden" name="zaw_od[]" value="' . $a . '"><input type="hidden" name="zaw_do[]" value="' . $b . '"><span>' . date('d.m.Y', strtotime($a)) . ' – ' . date('d.m.Y', strtotime($b)) . '</span>'
                . '<button type="button" class="wyj-x" data-wyj-usun aria-label="Usuń zawieszenie ' . date('d.m.Y', strtotime($a)) . ' – ' . date('d.m.Y', strtotime($b)) . '" title="Usuń to zawieszenie">×</button></li>';
            $x .= '</ul>';
        }
        $x .= '</div>';
        // 3. zakończ cykl
        $koniec = !empty($h['powtarzaj_do']) ? date('Y-m-d', strtotime((string)$h['powtarzaj_do'])) : '';
        $x .= '<div class="wyj-blok"><h3>Zakończ cykl od daty</h3><p class="hint">Od wybranej daty wydarzenie przestanie się pojawiać. Obecnie: ' . ($koniec !== '' ? 'ostatni dzień cyklu to ' . date('d.m.Y', strtotime($koniec)) : 'cykl bez końca') . '.</p>'
            . '<div class="wyj-row"><label class="vh" for="zakoncz_od">Data zakończenia cyklu</label><input id="zakoncz_od" type="date" name="zakoncz_od">';
        $x .= '</div></div>';
        $x .= '<p class="hint wyj-zapisz"><b>Zmiany w tej sekcji zapisują się razem z formularzem</b> – kliknij „Zapisz zmiany” na dole.</p>';
        $x .= '<p class="hint">To samo możesz wyklikać szybciej w zakładce <a href="' . $this->h($this->base()) . '/kalendarz">Kalendarz</a> – bez wchodzenia w edycję wydarzenia.</p>';
        return $this->formCard('wyjatki', 'Wyjątki w cyklu', 'Odwołaj jeden termin, zawieś spotkania na jakiś czas albo zakończ cykl od wybranej daty.', '#7a6a9e', $x, '✋');
    }

    /** Zapis wyjątków z formularza (tylko gdy formularz zawierał sekcję wyjątków). */
    private function zapiszWyjatki(array &$nh, array &$errors, string $start, string $until): void
    {
        $ok = fn($d) => is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int)substr($d, 5, 2), (int)substr($d, 8, 2), (int)substr($d, 0, 4));
        $pomin = $this->listaDat($_POST['pomin'] ?? []);
        $nowy = trim((string)($_POST['pomin_dodaj'] ?? ''));
        $inna = trim((string)($_POST['pomin_inna'] ?? ''));
        if ($inna !== '') $nowy = $inna;
        if ($nowy !== '') {
            if (!$ok($nowy)) $errors[] = 'Data odwołanego terminu ma zły format.';
            else $pomin = $this->listaDat(array_merge($pomin, [$nowy]));
        }
        if (($nh['powtarzaj'] ?? 'nie') === 'nie') return;
        if ($pomin) $nh['pomin'] = array_map(fn($d) => ['data' => $d], $pomin); else unset($nh['pomin']);
        $zo = (array)($_POST['zaw_od'] ?? []); $zd = (array)($_POST['zaw_do'] ?? []);
        $pauzy = [];
        foreach ($zo as $i => $a) {
            $b = $zd[$i] ?? $a;
            if ($ok($a) && $ok($b)) $pauzy[] = ['od' => min($a, $b), 'do' => max($a, $b)];
        }
        $a = trim((string)($_POST['zawies_od'] ?? '')); $b = trim((string)($_POST['zawies_do'] ?? ''));
        if ($a !== '' || $b !== '') {
            if ($a === '') $a = $b;
            if ($b === '') $b = $a;
            if (!$ok($a) || !$ok($b)) $errors[] = 'Daty zawieszenia mają zły format.';
            else $pauzy[] = ['od' => min($a, $b), 'do' => max($a, $b)];
        }
        usort($pauzy, fn($p, $q) => strcmp($p['od'], $q['od']));
        if ($pauzy) $nh['zawieszone'] = $pauzy; else unset($nh['zawieszone']);
        $k = trim((string)($_POST['zakoncz_od'] ?? ''));
        if ($k !== '') {
            if (!$ok($k)) $errors[] = 'Data zakończenia cyklu ma zły format.';
            elseif ($k <= $start) $errors[] = 'Data „zakończ cykl od” musi być późniejsza niż pierwszy termin wydarzenia.';
            else $nh['powtarzaj_do'] = date('Y-m-d', strtotime($k . ' -1 day'));
        }
    }

    private function eventTrashItems(): array
    {
        $out = [];
        foreach (glob($this->trashDir() . '/*-wydarzenie-*', GLOB_ONLYDIR) ?: [] as $d) {
            $f = $d . '/' . self::TYPES['wydarzenie']['template'] . '.md';
            if (!is_file($f)) continue;
            [$h] = $this->readMd($f);
            $name = basename($d);
            $kiedy = \DateTime::createFromFormat('Ymd-His', substr($name, 0, 15), new \DateTimeZone('Europe/Warsaw'));
            $out[] = ['dir' => $name, 'tytul' => (string)($h['title'] ?? $name), 'kiedy' => $kiedy ? $kiedy->getTimestamp() : (int)filemtime($d)];
        }
        usort($out, fn($a, $b) => $b['kiedy'] <=> $a['kiedy']);
        return $out;
    }

    private function eventTrashHtml(): string
    {
        $k = $this->eventTrashItems();
        if (!$k) return '';
        $b = $this->h($this->base());
        $o = '<details class="kosz-wyd"><summary>Kosz wydarzeń (' . count($k) . ')</summary><ul class="items">';
        foreach ($k as $i) {
            $o .= '<li><span class="it"><b class="ttl">' . $this->h($i['tytul']) . '</b><small>usunięto ' . date('d.m.Y H:i', $i['kiedy']) . '</small></span>'
                . '<span class="acts"><form method="post" class="inl" action="' . $b . '/kosz/przywroc/' . rawurlencode($i['dir']) . '">' . $this->tok() . '<button class="btn small">Przywróć</button></form></span></li>';
        }
        return $o . '</ul></details>';
    }

    private function restoreEventTrash(string $dir, string $method): void
    {
        if ($method !== 'POST' || !$this->checkCsrf() || !$this->canUse($this->user)) $this->redirect('', 'Spróbuj jeszcze raz.');
        $src = $this->trashDir() . '/' . $dir;
        if (!is_dir($src) || !is_file($src . '/' . self::TYPES['wydarzenie']['template'] . '.md')) $this->redirect('', 'Tego wydarzenia nie ma już w koszu.');
        $slug = preg_replace('/^\d{8}-\d{6}-wydarzenie-/', '', $dir);
        $base = $this->typeDir('wydarzenie');
        $dst = $base . '/' . $slug; $n = 2;
        while (file_exists($dst)) { $dst = $base . '/' . $slug . '-' . $n++; }
        if (!@rename($src, $dst)) $this->redirect('', 'Nie udało się przywrócić wydarzenia.');
        [$h] = $this->readMd($dst . '/' . self::TYPES['wydarzenie']['template'] . '.md');
        @touch($base);
        $this->sset('panel_flash', 'Przywrócono wydarzenie „' . ($h['title'] ?? $slug) . '” z kosza.');
        $this->redirect('', '');
    }

    private function mozeEdytowacWpis(array $h): bool
    {
        return $this->canUse($this->user);
    }

    private function czystaIkonaFaktu(string $raw, string $poprzednia = ''): string
    {
        $id = strtolower(trim($raw));
        if ($id === '' || $id === '__brak') return '';
        if (class_exists(Ikony::class) && Ikony::czyZnana($id)) return $id;
        if ($poprzednia !== '' && $id === $poprzednia) return $poprzednia;
        return '';
    }

    private function ikonaFaktuPole(string $name, string $label, string $cur): string
    {
        $zestaw = class_exists(Ikony::class) ? Ikony::zestaw() : [];
        if ($cur !== '' && !isset($zestaw[$cur])) {
            $zestaw = [$cur => ['label' => 'Dotychczasowa ikona', 'path' => '']] + $zestaw;
        }
        $o = '<fieldset class="fld ikon-pick-wrap"><legend>' . $this->h($label) . '</legend>';
        $o .= '<p class="hint">Obecna ikona zostaje, jeśli nic nie zmienisz. „Bez ikony” chowa znaczek na kafelku.</p>';
        $o .= '<div class="ikon-pick" role="radiogroup" aria-label="' . $this->h($label) . '">';
        $brak = ($cur === '') ? ' checked' : '';
        $o .= '<label class="ikon-opt"><input type="radio" name="' . $this->h($name) . '" value=""' . $brak . '><span class="ikon-brak" aria-hidden="true">—</span><span>Bez ikony</span></label>';
        foreach ($zestaw as $id => $info) {
            $sel = ($cur !== '' && $cur === $id) ? ' checked' : '';
            $svg = class_exists(Ikony::class) ? Ikony::svg($id) : '';
            if ($svg === '' && ($info['path'] ?? '') !== '') $svg = '<svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor">' . $info['path'] . '</svg>';
            $o .= '<label class="ikon-opt"><input type="radio" name="' . $this->h($name) . '" value="' . $this->h($id) . '"' . $sel . '>' . $svg . '<span>' . $this->h((string)$info['label']) . '</span></label>';
        }
        return $o . '</div></fieldset>';
    }

    private function tagChips(array $tags): string
    {
        if (!$tags) return '';
        $o = '<span class="tg">';
        foreach ($tags as $t) $o .= '<span class="tg-chip">' . $this->h($t) . '</span>';
        return $o . '</span>';
    }

    /** Edytor tagów: chipsy z możliwością usunięcia + pole z podpowiedziami (datalist #gal-tags). */
    private function tagEditor(array $tags, string $name = 'tagi', string $label = 'Tagi', string $hint = '', string $listId = 'gal-tags'): string
    {
        $o = '<div class="fld tagedit" data-tagedit><span class="lab">' . $this->h($label) . '</span>';
        $o .= '<div class="te-chips" data-te-chips>';
        foreach ($tags as $t) $o .= '<span class="tg-chip x" data-tag="' . $this->h($t) . '">' . $this->h($t) . ' <button type="button" aria-label="Usuń tag ' . $this->h($t) . '" data-te-del>×</button></span>';
        $o .= '</div>';
        $o .= '<div class="chip-add"><input type="text" data-te-in list="' . $this->h($listId) . '" maxlength="40" autocomplete="off" enterkeyhint="done" placeholder="Wpisz tag, np. szabat" aria-label="Nowy tag"><button type="button" class="btn small ghost" data-te-add>Dodaj</button></div>';
        $o .= '<input type="hidden" name="' . $this->h($name) . '" data-te-val value="' . $this->h(implode(',', $tags)) . '">';
        if ($hint !== '') $o .= '<p class="hint">' . $this->h($hint) . '</p>';
        return $o . '</div>';
    }

    private function tagDatalist(array $all, string $id = 'gal-tags'): string
    {
        $o = '<datalist id="' . $this->h($id) . '">';
        foreach (array_keys($all) as $t) $o .= '<option value="' . $this->h((string)$t) . '">';
        return $o . '</datalist>';
    }

    /** Wyszukiwarka + zakładki Zdjęcia/Grafiki + filtr tagów (działa w przeglądarce, bez przeładowania). */
    private function galleryFilterBar(array $all, bool $source, ?array $counts = null): string
    {
        $o = '<div class="gf-bar">';
        if ($counts !== null) {
            $o .= '<div class="gf-tabs" role="group" aria-label="Podział galerii">'
                . '<button type="button" class="gf-tab" data-gf-kat="" aria-pressed="true">Wszystkie <small data-kat-cnt="wszystkie">' . (int)($counts['wszystkie'] ?? 0) . '</small></button>'
                . '<button type="button" class="gf-tab" data-gf-kat="zdjecie" aria-pressed="false">Zdjęcia <small data-kat-cnt="zdjecie">' . (int)($counts[Galeria::KAT_ZDJECIE] ?? 0) . '</small></button>'
                . '<button type="button" class="gf-tab" data-gf-kat="grafika" aria-pressed="false">Grafiki <small data-kat-cnt="grafika">' . (int)($counts[Galeria::KAT_GRAFIKA] ?? 0) . '</small></button>'
                . '</div>';
        }
        $o .= '<label class="sr-only" for="gf-q-' . ($source ? 'g' : 'p') . '">Szukaj w galerii</label><input type="search" id="gf-q-' . ($source ? 'g' : 'p') . '" data-gf-q placeholder="Szukaj po nazwie, tagu lub wpisie…" autocomplete="off">';
        $o .= '<div class="chip-opts gf-tags" role="group" aria-label="Filtr tagów">';
        if ($source) {
            $o .= '<button type="button" class="chip-btn" data-gf-src="gal" aria-pressed="false">Wgrane do galerii</button><button type="button" class="chip-btn" data-gf-src="uz" aria-pressed="false">Użyte na stronie</button>';
        }
        $o .= '<span class="gf-or" role="group" aria-label="Kształt zdjęcia"><button type="button" class="chip-btn" data-gf-or="poziome" aria-pressed="false">Poziome</button><button type="button" class="chip-btn" data-gf-or="pionowe" aria-pressed="false">Pionowe</button><button type="button" class="chip-btn" data-gf-or="kwadratowe" aria-pressed="false">Kwadratowe</button></span>';
        foreach ($all as $t => $n) $o .= '<button type="button" class="chip-btn" data-gf-tag="' . $this->h((string)$t) . '" aria-pressed="false">' . $this->h((string)$t) . ' <small>' . (int)$n . '</small></button>';
        $o .= '<button type="button" class="chip-btn" data-gf-tag="__brak" aria-pressed="false">bez tagów</button>';
        $o .= '</div><p class="hint" data-gf-count aria-live="polite"></p></div>';
        return $o;
    }

    private function galleryUsedText(array $z, int $max = 2): string
    {
        $u = $z['uzyte'];
        if (!$u) return 'Tylko w galerii';
        $parts = [];
        foreach (array_slice($u, 0, $max) as $x) $parts[] = $x['rodzaj'] . ': ' . $x['tytul'];
        $s = 'Użyte: ' . implode('; ', $parts);
        if (count($u) > $max) $s .= ' (+' . (count($u) - $max) . ')';
        return $s;
    }

    private function galleryQ(array $z): string
    {
        $q = [$z['plik'], $z['etykieta'], implode(' ', $z['tagi'])];
        foreach ($z['uzyte'] as $u) { $q[] = $u['rodzaj']; $q[] = $u['tytul']; }
        return mb_strtolower(implode(' ', $q), 'UTF-8');
    }

    private function galleryPicker(): string
    {
        $G = $this->galeria();
        $idx = $G->indeks();
        $o = '<details class="gal-pick" data-galfilter><summary>Wybierz z galerii (wspólna dla Mokotowa i Ursynowa)</summary>';
        if (!$idx) {
            $o .= '<p class="hint">Galeria jest na razie pusta. Zdjęcia wgrywa się w <a href="' . $this->h($this->base()) . '/galeria">Galerii</a>.</p></details>';
            return $o;
        }
        $all = $G->wszystkieTagi();
        $o .= '<p class="hint">Przełącz między Zdjęciami i Grafikami, wyszukaj albo wybierz tag, zaznacz miniaturę i zapisz formularz – plik zostanie dołączony do wpisu (kopia, oryginał zostaje). Nowe pliki dodasz w <a href="' . $this->h($this->base()) . '/galeria">Galerii</a>.</p>';
        $o .= $this->galleryFilterBar($all, true, $G->policzKategorie($idx));
        $o .= '<div class="gal-grid">';
        foreach ($idx as $z) {
            $kat = (string)($z['kat'] ?? Galeria::KAT_ZDJECIE);
            $o .= '<label class="gal-item" data-gi data-kat="' . $this->h($kat) . '" data-tags="' . $this->h(implode('|', $z['tagi'])) . '" data-q="' . $this->h($this->galleryQ($z)) . '" data-src="' . ($z['galeria'] ? 'gal' : 'uz') . '" data-or="' . $this->h(Galeria::orientacja((int)$z['w'], (int)$z['h'])) . '"><input type="radio" name="galeria_plik" value="' . $this->h($z['id']) . '"><img src="' . $this->h($this->thumbUrl($z['id'])) . '" alt="' . $this->h($z['etykieta']) . '" loading="lazy" width="120" height="120"><span class="gal-kat-badge ' . $this->h($kat) . '">' . ($kat === Galeria::KAT_GRAFIKA ? 'Grafika' : 'Zdjęcie') . '</span><span class="nm">' . $this->h($z['etykieta']) . '</span>' . $this->galleryDims($z) . $this->tagChips($z['tagi']) . '</label>';
        }
        $o .= '</div><p class="cal-empty hint" data-gf-empty hidden>Nic nie pasuje do tego wyszukiwania.</p>' . $this->tagDatalist($all) . '</details>';
        return $o;
    }

    /** Tablica $_FILES[$field] (multiple) → lista pojedynczych wpisów. */
    private function filesList(string $field): array
    {
        $f = $_FILES[$field] ?? null;
        if (!$f || !is_array($f['name'] ?? null)) return $f && ($f['name'] ?? '') !== '' ? [$f] : [];
        $out = [];
        foreach ($f['name'] as $i => $n) {
            $out[] = ['name' => $n, 'type' => $f['type'][$i] ?? '', 'tmp_name' => $f['tmp_name'][$i] ?? '', 'error' => $f['error'][$i] ?? UPLOAD_ERR_NO_FILE, 'size' => $f['size'][$i] ?? 0];
        }
        return $out;
    }

    private function gallery(string $method): void
    {
        $G = $this->galeria();
        $dir = $this->galleryDir();
        if (!is_dir($dir)) @mkdir($dir, 0755, true);
        $errors = [];
        $flash = '';
        if ($method === 'POST') {
            $akcja = (string)($_POST['akcja'] ?? '');
            $ids = array_values(array_filter(array_map('strval', (array)($_POST['ids'] ?? [])), fn($i) => preg_match('/^[a-f0-9]{16}$/', $i)));
            $tagi = Galeria::parsujTagi($_POST['tagi'] ?? '');
            if (!$this->checkCsrf()) $errors[] = 'Formularz był otwarty zbyt długo. Spróbuj jeszcze raz.';
            elseif (preg_match('/^tlo:([a-z0-9_-]+):([a-f0-9]{16})?$/', $akcja, $tm)) {
                $tIds = !empty($tm[2]) ? [$tm[2]] : $ids;
                $miejsca = $this->homeFiles();
                if (!isset($miejsca[$tm[1]])) $errors[] = 'Nie znalazłem tej strony.';
                elseif (!$tIds) $errors[] = 'Zaznacz zdjęcia, które mam dodać jako tło.';
                else {
                    [$n, $dup] = $this->dodajTloZGalerii($tm[1], $tIds);
                    $nazwa = self::PORTAL_LOK[$tm[1]] ?? ucfirst($tm[1]);
                    $flash = $n ? 'Dodano jako tło na stronie ' . $nazwa . ' (na początek pokazu): ' . $n . '.' : 'Nic nie dodano.';
                    if ($dup) $flash .= ' ' . ($dup === 1 && $n === 0 ? 'To zdjęcie już jest' : 'Zdjęć, które już są') . ' w tle na stronie ' . $nazwa . ($dup > 1 || $n ? ': ' . $dup : '') . '.';
                }
            }
            elseif ($akcja === 'usun') {
                if (!$ids) $errors[] = 'Zaznacz zdjęcia, które chcesz usunąć.';
                else {
                    $del = 0; $skip = 0;
                    foreach ($ids as $id) { if ($G->usun($id)) $del++; else $skip++; }
                    $flash = $del ? 'Usunięto z galerii: ' . $del . '.' : 'Nic nie usunięto.';
                    if ($skip) $flash .= ' Zdjęć użytych na stronie nie usuwa się stąd (' . $skip . ') – zostają przy swoich wpisach.';
                }
            } elseif ($akcja === 'dodaj_tag') {
                if (!$ids) $errors[] = 'Zaznacz zdjęcia, którym chcesz dodać tag.';
                elseif (!$tagi) $errors[] = 'Wpisz tag, który mam dodać.';
                else $flash = 'Dodano tag „' . implode(', ', $tagi) . '” (' . $G->dodajTagi($ids, $tagi) . ' zdjęć).';
            } elseif ($akcja === 'kat_zdjecie' || $akcja === 'kat_grafika') {
                if (!$ids) $errors[] = 'Najpierw zaznacz pliki, które chcesz przenieść.';
                else {
                    $kat = $akcja === 'kat_grafika' ? Galeria::KAT_GRAFIKA : Galeria::KAT_ZDJECIE;
                    $n = $G->ustawKategorieWiele($ids, $kat);
                    $flash = 'Przeniesiono do ' . ($kat === Galeria::KAT_GRAFIKA ? 'Grafik' : 'Zdjęć') . ': ' . $n . '.';
                }
            } elseif ($akcja === 'tagi') {
                $id = (string)($_POST['id'] ?? '');
                $kat = trim((string)($_POST['kategoria'] ?? ''));
                if (!$G->ustawTagi($id, $tagi)) $errors[] = 'Nie znalazłem tego pliku.';
                else {
                    if (in_array($kat, [Galeria::KAT_ZDJECIE, Galeria::KAT_GRAFIKA], true)) $G->ustawKategorie($id, $kat);
                    $flash = 'Zapisano zmiany.';
                }
            } elseif ($akcja === 'podpowiedzi') {
                $flash = 'Dodano podpowiedziane tagi do plików bez tagów: ' . $G->zastosujPodpowiedzi() . '.';
            } else {
                $files = $this->filesList('zdjecia');
                $files = array_values(array_filter($files, fn($f) => ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE));
                $wybKat = trim((string)($_POST['kategoria'] ?? 'auto'));
                if (!$files) $errors[] = 'Wybierz jeden lub kilka plików (JPG, PNG lub WebP).';
                else {
                    $nowe = []; $dup = 0;
                    foreach ($files as $f) {
                        $nm = (string)$f['name'];
                        try {
                            $md5 = ($f['error'] === UPLOAD_ERR_OK && is_file((string)$f['tmp_name'])) ? md5_file((string)$f['tmp_name']) : '';
                            $ist = $md5 !== '' ? $G->istniejeSkrot($md5) : null;
                            if ($ist) { $nowe[$ist] = true; $dup++; continue; }
                            $saved = $this->uploadOne($f, $dir);
                            if ($saved === '') continue;
                            $sid = substr(md5_file($dir . '/' . $saved), 0, 16);
                            $ist2 = $G->istniejeSkrot(md5_file($dir . '/' . $saved));
                            if ($ist2 && $ist2 !== $sid) { @unlink($dir . '/' . $saved); $nowe[$ist2] = true; $dup++; continue; }
                            $G->odswiez();
                            if ($md5 !== '') $G->zapamietajOryginal($md5, $sid);
                            $nowe[$sid] = true;
                        } catch (\DomainException $e) { $errors[] = ($nm !== '' ? $nm . ': ' : '') . $e->getMessage(); }
                    }
                    $G->odswiez();
                    if ($nowe && in_array($wybKat, [Galeria::KAT_ZDJECIE, Galeria::KAT_GRAFIKA], true)) {
                        $G->ustawKategorieWiele(array_keys($nowe), $wybKat);
                    }
                    if ($tagi && $nowe) $G->dodajTagi(array_keys($nowe), $tagi);
                    $n = count($nowe);
                    if ($n) {
                        $katTxt = $wybKat === Galeria::KAT_GRAFIKA ? ' → Grafiki' : ($wybKat === Galeria::KAT_ZDJECIE ? ' → Zdjęcia' : '');
                        $flash = 'Nowych plików w galerii: ' . ($n - $dup) . $katTxt . ($tagi ? ' (tagi: ' . implode(', ', $tagi) . ')' : '') . '.';
                        if ($dup) $flash .= ' Plików, które już były w galerii albo na stronie: ' . $dup . ' – nie dublowałem plików.';
                    }
                }
            }
            if (!$errors && $flash !== '') $this->redirect('galeria', $flash);
            if ($flash !== '') $this->msg[] = ['ok', $flash];
        }
        $G->odswiez();
        $idx = $G->indeks();
        $all = $G->wszystkieTagi();
        $nGal = 0; $nSug = 0;
        $tloMiejsca = []; $tloJuz = [];
        foreach ($this->homeFiles() as $mn => $mf) { [$mh] = $this->readMd($mf); $mH = (array)($mh['hero'] ?? []); $mt = (array)($mH['tla'] ?? []); if (!$mt && !empty($mH['zdjecie'])) $mt = [['plik' => $mH['zdjecie']]]; $tloMiejsca[$mn] = self::PORTAL_LOK[$mn] ?? ucfirst($mn); $tloJuz[$mn] = $this->tloIdy($mt, dirname($mf)); }
        foreach ($idx as $z) { if ($z['galeria']) $nGal++; if (!$z['tagi'] && $z['sugestie']) $nSug++; }

        $o = '';
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $counts = $G->policzKategorie($idx);
        $o .= '<p class="lead">Wspólna galeria dla Mokotowa i Ursynowa, podzielona na <b>Zdjęcia</b> (fotografie) i <b>Grafiki</b> (plakaty, okładki, logo, banery). Każdy plik możesz jednym kliknięciem przełączyć między Zdjęciami i Grafikami bez zmiany jego adresu na stronie.</p>';

        $o .= '<form method="post" enctype="multipart/form-data" class="card form" data-gal-upload>' . $this->tok() . '<input type="hidden" name="akcja" value="wgraj">';
        $o .= '<h2 class="sub">Dodaj zdjęcia lub grafiki</h2>';
        $o .= $this->field('zdjecia', 'Pliki (możesz wybrać kilka naraz)', $this->imagePickerControl('zdjecia', 'zdjecia[]', ['multiple' => true]), 'JPG, PNG lub WebP, do 20 plików naraz. Duże pliki strona sama zmniejszy. Plik, który już jest na stronie, nie zostanie zdublowany.');
        $o .= '<fieldset class="grp"><legend>Kategoria wgrywanych plików</legend><div class="choice">'
            . '<label class="ch"><input type="radio" name="kategoria" value="auto" checked><span>Automatycznie <small>(PNG/logo/plakat → Grafiki, JPG → Zdjęcia)</small></span></label>'
            . '<label class="ch"><input type="radio" name="kategoria" value="zdjecie"><span>Zdjęcia</span></label>'
            . '<label class="ch"><input type="radio" name="kategoria" value="grafika"><span>Grafiki</span></label>'
            . '</div></fieldset>';
        $o .= $this->tagEditor([], 'tagi', 'Tagi dla wszystkich wgrywanych plików', 'Np. „szabat”, „święta”, „młodzież”. Tagi ułatwiają potem znalezienie plików.');
        $o .= '<div class="actions"><button class="btn big" type="submit">Wgraj do galerii</button></div></form>';

        $o .= '<form method="post" class="card form gal-main" data-galfilter data-kat-url="' . $this->h($this->base()) . '/galeria/kategoria" style="margin-top:1.2rem">' . $this->tok();
        $o .= '<h2 class="sub">Galeria (' . (int)$counts['wszystkie'] . ' — ' . (int)$counts[Galeria::KAT_ZDJECIE] . ' zdjęć, ' . (int)$counts[Galeria::KAT_GRAFIKA] . ' grafik)</h2>';
        if (!$idx) $o .= '<p class="hint">Na razie nic tu nie ma.</p>';
        else {
            $o .= $this->galleryFilterBar($all, true, $counts);
            if ($nSug) $o .= '<p class="hint">Mam podpowiedzi tagów dla ' . $nSug . ' plików bez tagów (z rodzaju wpisu i tytułu). <button type="submit" class="btn small ghost" name="akcja" value="podpowiedzi">Dodaj podpowiedziane tagi</button></p>';
            $o .= '<div class="gal-grid" data-gal-grid>';
            foreach ($idx as $z) {
                $kat = (string)($z['kat'] ?? Galeria::KAT_ZDJECIE);
                $isGraf = $kat === Galeria::KAT_GRAFIKA;
                $o .= '<div class="gal-item" data-gi data-id="' . $this->h($z['id']) . '" data-kat="' . $this->h($kat) . '" data-label="' . $this->h($z['etykieta']) . '" data-tags="' . $this->h(implode('|', $z['tagi'])) . '" data-sug="' . $this->h(implode('|', $z['sugestie'])) . '" data-q="' . $this->h($this->galleryQ($z)) . '" data-src="' . ($z['galeria'] ? 'gal' : 'uz') . '" data-or="' . $this->h(Galeria::orientacja((int)$z['w'], (int)$z['h'])) . '" data-full="' . $this->h($this->fullUrl($z['id'])) . '" data-info="' . $this->h($this->galleryInfoText($z)) . '">'
                    . '<label class="sel"><input type="checkbox" name="ids[]" value="' . $this->h($z['id']) . '" data-gal-sel><img src="' . $this->h($this->thumbUrl($z['id'])) . '" alt="' . $this->h($z['etykieta']) . '" loading="lazy" width="120" height="120" draggable="false"></label>'
                    . '<button type="button" class="gal-eye" data-gal-zoom aria-label="Powiększ podgląd: ' . $this->h($z['etykieta']) . '" title="Powiększ"><svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2"><path d="M1.5 12S5.5 5 12 5s10.5 7 10.5 7-4 7-10.5 7S1.5 12 1.5 12z"/><circle cx="12" cy="12" r="3"/></svg></button>'
                    . '<span class="gal-kat-badge ' . $this->h($kat) . '" data-gal-kat-badge>' . ($isGraf ? 'Grafika' : 'Zdjęcie') . '</span>'
                    . '<span class="nm">' . $this->h($z['etykieta']) . '</span>' . $this->galleryDims($z) . $this->tagChips($z['tagi'])
                    . '<small class="use">' . $this->h($this->galleryUsedText($z)) . '</small>'
                    . '<div class="gal-item-actions">' . ($kat === Galeria::KAT_GRAFIKA ? '' : implode('', array_map(fn($mn) => isset($tloJuz[$mn][$z['id']]) ? '<span class="gal-tlo-juz">W tle: ' . $this->h($tloMiejsca[$mn]) . '</span>' : '<button type="submit" class="btn small ghost" name="akcja" value="tlo:' . $this->h($mn) . ':' . $this->h($z['id']) . '" formnovalidate>Dodaj jako tło (' . $this->h($tloMiejsca[$mn]) . ')</button>', array_keys($tloMiejsca)))) . '<button type="button" class="btn small ghost" data-gal-edit>Tagi</button><button type="button" class="btn small ghost" data-gal-kat-toggle title="Przełącz kategorię między Zdjęciami i Grafikami">' . ($isGraf ? '→ Zdjęcia' : '→ Grafiki') . '</button></div></div>';
            }
            $o .= '</div><p class="cal-empty hint" data-gf-empty hidden>Nic nie pasuje do tego wyszukiwania.</p>';
            $o .= '<div class="gal-bulk" data-gal-bulk hidden><span class="cnt" data-gal-cnt>Zaznaczono: 0</span>'
                . '<div class="bk-tag"><input type="text" name="tagi" list="gal-tags" maxlength="40" placeholder="Tag dla zaznaczonych" aria-label="Tag dla zaznaczonych plików" autocomplete="off"><button class="btn small" type="submit" name="akcja" value="dodaj_tag">Dodaj tag</button></div>'
                . implode('', array_map(fn($mn) => '<button class="btn small ghost" type="submit" name="akcja" value="tlo:' . $this->h($mn) . ':">Dodaj zaznaczone jako tło (' . $this->h($tloMiejsca[$mn]) . ')</button>', array_keys($tloMiejsca)))
                . '<button class="btn small ghost" type="submit" name="akcja" value="kat_zdjecie">Przenieś do Zdjęć</button>'
                . '<button class="btn small ghost" type="submit" name="akcja" value="kat_grafika">Przenieś do Grafik</button>'
                . '<button class="btn small danger" type="submit" name="akcja" value="usun" data-gal-del data-n-gal="' . $nGal . '">Usuń zaznaczone z galerii</button></div>';
            $o .= '<p class="hint">Usunąć można tylko zdjęcia wgrane do galerii. Zdjęcia, które są na stronie (aktualność, wydarzenie, seria…), zostają przy swoich wpisach – zmienisz je w edycji tego wpisu. Wpisy, które wybrały zdjęcie z galerii, mają własną kopię.</p>';
        }
        $o .= '</form>';

        // okno edycji tagów jednego zdjęcia
        $o .= '<dialog class="gal-dlg" id="gal-dlg"><form method="post" class="form">' . $this->tok() . '<input type="hidden" name="akcja" value="tagi"><input type="hidden" name="id" value="" data-dlg-id>'
            . '<div class="dlg-head"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="" data-dlg-img width="120" height="120"><div><h2 class="sub" data-dlg-title>Tagi zdjęcia</h2><p class="hint" data-dlg-use></p></div></div>'
            . '<fieldset class="grp"><legend>Kategoria</legend><div class="choice"><label class="ch"><input type="radio" name="kategoria" value="zdjecie" data-dlg-kat="zdjecie"><span>Zdjęcie</span></label><label class="ch"><input type="radio" name="kategoria" value="grafika" data-dlg-kat="grafika"><span>Grafika</span></label></div></fieldset>'
            . $this->tagEditor([], 'tagi', 'Tagi', 'Wpisz tag i naciśnij Enter albo „Dodaj”. Zmienisz je tylko w tej galerii – nie ruszam wpisów na stronie.')
            . '<div class="fld" data-dlg-sug hidden><span class="lab">Podpowiedzi</span><div class="chip-opts" data-dlg-sug-list></div></div>'
            . '<div class="actions"><button class="btn big" type="submit">Zapisz tagi</button><button class="btn big ghost" type="button" data-dlg-close>Anuluj</button></div></form></dialog>';
        $o .= $this->tagDatalist($all);
        $this->render('Galeria', $o);
    }


    /* ---------------------------- t322: strona tytułowa (/) ---------------------------- */

    private const PORTAL_LOK = ['mokotow' => 'Mokotów', 'ursynow' => 'Ursynów'];
    private const PORTAL_POLA = [
        'badge' => ['Etykieta (plakietka)', 40], 'title' => ['Nagłówek', 80], 'day' => ['Dzień nabożeństwa', 40], 'hour' => ['Godzina', 20],
        'address' => ['Adres', 120], 'address_note' => ['Dopisek pod adresem (nieobowiązkowy)', 120],
        'link1_label' => ['Pierwszy link – tekst', 120], 'link1_url' => ['Pierwszy link – adres URL', 500],
        'link2_label' => ['Drugi link – tekst', 120], 'link2_url' => ['Drugi link – adres URL', 500],
        'button_label' => ['Przycisk – tekst', 60], 'button_url' => ['Przycisk – dokąd prowadzi', 500],
        'photo_label' => ['Opis zdjęcia w tle (dla czytników ekranu)', 160],
    ];
    private const PORTAL_URL = ['link1_url', 'link2_url', 'button_url'];

    private function portalFile(): string { return $this->pagesRoot() . '/01.home/default.md'; }

    private function portalUrlOk(string $u): bool
    {
        if ($u === '') return true;
        if (preg_match('~^(https?://[^\s]+|mailto:[^\s]+|tel:[^\s+0-9+()\s-]+|/[^/][^\s]*|/[^\s]*|#[^\s]*)$~i', $u)) {
            if (preg_match('~^\s*(javascript|data|vbscript):~i', $u)) return false;
            return true;
        }
        return false;
    }

    /** Wartości z formularza dla jednej lokalizacji (bez zdjęcia). */
    private function portalZPost(string $k, array $cur, array &$errors): array
    {
        $nazwa = self::PORTAL_LOK[$k];
        $out = $cur;
        foreach (self::PORTAL_POLA as $f => [$lbl, $max]) {
            if (!array_key_exists($k . '_' . $f, $_POST)) continue;
            $v = trim(preg_replace('/\s+/u', ' ', strip_tags((string)$_POST[$k . '_' . $f])));
            if (mb_strlen($v) > $max) $errors[] = $nazwa . ': „' . $lbl . '” jest za długie (najwyżej ' . $max . ' znaków).';
            if (in_array($f, self::PORTAL_URL, true) && !$this->portalUrlOk($v)) $errors[] = $nazwa . ': „' . $lbl . '” – wpisz pełny adres zaczynający się od https:// (albo adres wewnętrzny zaczynający się od /).';
            $out[$f] = mb_substr($v, 0, $max);
        }
        if (array_key_exists($k . '_kolor', $_POST)) {
            $c = trim((string)$_POST[$k . '_kolor']);
            if (!empty($_POST[$k . '_kolor_domyslny'])) $c = '';
            if ($c !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/', $c)) { $errors[] = $nazwa . ': kolor zabarwienia ma zły format (#rrggbb).'; $c = (string)($cur['kolor'] ?? ''); }
            $dom = ['mokotow' => '#e31b1b', 'ursynow' => '#0096f8'][$k];
            if ($c !== '' && (strtolower($c) !== $dom || !empty($cur['kolor']))) $out['kolor'] = strtolower($c); else unset($out['kolor']);
        }
        if (isset($_POST[$k . '_poz_x']) || isset($_POST[$k . '_poz_y'])) {
            $x = max(0, min(100, (int)($_POST[$k . '_poz_x'] ?? 50)));
            $y = max(0, min(100, (int)($_POST[$k . '_poz_y'] ?? 50)));
            $dpos = ['mokotow' => '45% 40%', 'ursynow' => '55% 50%'][$k];
            if (!empty($_POST[$k . '_poz_domyslne'])) unset($out['photo_pos']);
            elseif ($x . '% ' . $y . '%' !== $dpos || !empty($cur['photo_pos'])) $out['photo_pos'] = $x . '% ' . $y . '%';
        }
        return $out;
    }

    private function editPortal(string $method): void
    {
        $file = $this->portalFile();
        if (!is_file($file)) $this->redirect('', 'Nie znaleziono strony tytułowej.');
        [$h, $c] = $this->readMd($file);
        $P = (array)($h['portal'] ?? []);
        $errors = [];
        if ($method === 'POST') {
            if (!$this->checkCsrf()) $this->redirect('strona-tytulowa', 'Formularz był otwarty zbyt długo. Odśwież stronę i spróbuj jeszcze raz.');
            $nh = $h;
            $tyt = trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['tytul'] ?? ''))));
            if ($tyt === '') $errors[] = 'Tytuł strony (SEO) nie może być pusty.';
            elseif (mb_strlen($tyt) > 120) $errors[] = 'Tytuł strony (SEO) jest za długi (najwyżej 120 znaków).';
            else $nh['title'] = $tyt;
            $md = (array)($nh['metadata'] ?? []);
            $md['description'] = mb_substr(trim(preg_replace('/\s+/u', ' ', strip_tags((string)($_POST['opis_seo'] ?? '')))), 0, 300);
            if ($md['description'] === '') unset($md['description']);
            $nh['metadata'] = $md;
            $W = (array)($P['welcome'] ?? []);
            unset($W['eyebrow'], $W['hello']); // audyt 12/2026: te napisy usunięte ze strony
            foreach (['line_a' => 60, 'line_b' => 60, 'lead' => 400] as $f => $max) {
                if (array_key_exists('welcome_' . $f, $_POST)) $W[$f] = mb_substr(trim(preg_replace('/[ \t]+/u', ' ', strip_tags((string)$_POST['welcome_' . $f]))), 0, $max);
            }
            // t333: wyrównanie tekstu powitania
            if (array_key_exists('welcome_wyrownanie', $_POST)) {
                $wy = (string)$_POST['welcome_wyrownanie'];
                $W['wyrownanie'] = in_array($wy, ['left', 'right'], true) ? $wy : 'center';
            }
            $P['welcome'] = $W;
            if (array_key_exists('hint', $_POST)) $P['hint'] = mb_substr(trim(strip_tags((string)$_POST['hint'])), 0, 300);
            // t426u: odliczanie do transmisji
            if (class_exists(\Grav\Theme\Schpulawska\PortalOdliczanie::class)) $P['stream'] = \Grav\Theme\Schpulawska\PortalOdliczanie::zPost($_POST, (array)($P['stream'] ?? []));
            $dir = dirname($file);
            foreach (self::PORTAL_LOK as $k => $nazwa) {
                $cur = (array)($P[$k] ?? []);
                $L = $this->portalZPost($k, $cur, $errors);
                try {
                    $img = $this->uploadOne($_FILES[$k . '_zdjecie'] ?? null, $dir);
                    if ($img !== '') $L['photo'] = $img;
                    elseif ($gal = $this->copyFromGallery((string)($_POST[$k . '_galeria'] ?? ''), $dir)) $L['photo'] = $gal;
                    elseif (!empty($_POST[$k . '_usun_zdjecie'])) $L['photo'] = '';
                } catch (\DomainException $e) { $errors[] = $nazwa . ': ' . $e->getMessage(); }
                $P[$k] = $L;
            }
            if (!$errors) {
                $nh['portal'] = $P;
                $this->historiaAkcja = 'edycja';
                $this->writeMd($file, $nh, $c);
                $this->clearAllCache('all');
                $this->poZapisie('strona-tytulowa', '', 'Zapisano stronę tytułową.');
            }
            if ($this->chceAjax()) $this->bladJson($errors);
            $h = $nh;
        }
        $this->render('Strona tytułowa', $this->portalForm($h, $errors));
    }

    /** t426u: pola karty „Odliczanie do transmisji” na stronie tytułowej (puste = dotychczasowe wartości domyślne). */
    private function portalOdliczanieForm(array $S): string
    {
        $e = fn($v) => $this->h(is_scalar($v) ? (string)$v : '');
        $v = fn($k) => (string)($S[$k] ?? '');
        $on = fn($k) => ($S[$k] ?? '1') !== '0';
        $inp = fn($k, $lbl, $ph, $hint = '', $max = 120) => $this->field('st_' . $k, $lbl, '<input id="st_' . $k . '" name="st_' . $k . '" maxlength="' . $max . '" value="' . $e($v($k)) . '" placeholder="' . $e($ph) . '">', $hint);
        $x = '<input type="hidden" name="st_pokaz_tlo" value="1">';
        $x .= '<div class="switch-row">' . $this->switchField('st_pokaz', 'Pokaż odliczanie na stronie', $on('pokaz'), 'Wyłączone = cały ciemny pas z zegarem znika (zostaje w panelu do edycji).') . '</div>';
        $x .= '<p class="fsub-h">Napisy wokół zegara</p>';
        $x .= $inp('eyebrow', 'Mały napis nad tytułem', 'Transmisja online', 'Puste = „Transmisja online”.', 60);
        $x .= $inp('title_wait', 'Tytuł', 'Do niedzielnej transmisji zostało', 'Puste = „Do niedzielnej transmisji zostało”.');
        $x .= $this->field('st_text_wait', 'Tekst pod tytułem', '<textarea id="st_text_wait" name="st_text_wait" rows="3" maxlength="500" placeholder="Co niedzielę o 10:00 nabożeństwo jest transmitowane na naszym kanale YouTube. Nie musisz być w Warszawie, żeby być z nami.">' . $e($v('text_wait')) . '</textarea>', 'Enter = nowa linia na stronie. Puste = tekst domyślny.');
        $x .= '<div class="switch-row">' . $this->switchField('st_pokaz_start', 'Pokaż napis „Start: niedziela, 27 grudnia, godz. 10:00”', $on('pokaz_start'), 'Data i godzina wyliczają się same.')
            . $this->switchField('st_pokaz_przycisk', 'Pokaż przycisk YouTube', $on('pokaz_przycisk'), '') . '</div>';
        $x .= $inp('channel_button', 'Napis na przycisku', 'Zajrzyj na nasz kanał, zanim zaczniemy', 'Puste = tekst domyślny.', 80);
        $x .= $inp('channel_url', 'Link przycisku', 'https://www.youtube.com/…', 'Puste = kanał YouTube kościoła. Pełny adres https://… albo zaczynający się od /.', 300);
        $x .= '<div class="zs-row">';
        foreach (['d' => ['Podpis: dni', 'dni'], 'h' => ['godziny', 'godz.'], 'm' => ['minuty', 'min'], 's' => ['sekundy', 'sek.']] as $u => [$l, $ph])
            $x .= $this->field('st_u_' . $u, $l, '<input id="st_u_' . $u . '" name="st_u_' . $u . '" maxlength="20" value="' . $e($v('u_' . $u)) . '" placeholder="' . $ph . ' (odmiana sama)">', '', 'fld-short');
        $x .= '</div><p class="hint">Podpisy jednostek: puste = odmieniają się same (1 dzień, 2 dni, 5 dni…). Wpisany tekst jest stały.</p>';
        $x .= '<p class="fsub-h">Termin</p>';
        $wl = ($S['zrodlo'] ?? '') === 'wlasne';
        $x .= $this->field('st_zrodlo', 'Do kiedy liczy zegar', $this->selectOpts('st_zrodlo', ['mokotow' => 'Jak na stronie Mokotowa (karta „Odliczanie i transmisja”)', 'wlasne' => 'Własny dzień i godzina'], $wl ? 'wlasne' : 'mokotow'), 'Domyślnie zegar liczy do tej samej transmisji co Mokotów – zmienisz ją raz, w panelu Mokotowa.');
        $dni = ['0' => 'Niedziela', '1' => 'Poniedziałek', '2' => 'Wtorek', '3' => 'Środa', '4' => 'Czwartek', '5' => 'Piątek', '6' => 'Sobota'];
        $x .= '<div class="zs-row">' . $this->field('st_day', 'Dzień (własny)', $this->selectOpts('st_day', $dni, $v('day') !== '' ? $v('day') : '0'), '', 'fld-short')
            . $this->field('st_start_time', 'Początek', '<input type="time" id="st_start_time" name="st_start_time" value="' . $e($v('start_time') ?: '10:00') . '">', '', 'fld-short')
            . $this->field('st_end_time', 'Koniec', '<input type="time" id="st_end_time" name="st_end_time" value="' . $e($v('end_time') ?: '12:00') . '">', '', 'fld-short') . '</div>';
        $x .= '<p class="hint">Dzień i godziny działają tylko przy „Własny dzień i godzina”.</p>';
        $x .= '<p class="fsub-h">Wygląd</p><div class="zs-row">';
        $x .= $this->field('st_zegar', 'Zegar', $this->selectOpts('st_zegar', ['' => 'Kafelki (jak dotąd)', 'klapki' => 'Klapki (jak na Mokotowie)'], $v('zegar')), '', 'fld-short');
        $x .= $this->field('st_rozmiar', 'Wielkość tytułu', $this->selectOpts('st_rozmiar', ['' => 'Domyślna', 'S' => 'Mała', 'M' => 'Średnia', 'L' => 'Duża', 'XL' => 'Bardzo duża'], $v('rozmiar')), '', 'fld-short');
        $kr = ['' => 'Domyślny (Montserrat)']; foreach (\Grav\Theme\Schpulawska\HeroZestawy::KROJE as $k => $K) $kr[$k] = $K[0];
        $x .= $this->field('st_kroj', 'Krój tytułu', $this->selectOpts('st_kroj', $kr, $v('kroj')), '', 'fld-short');
        $x .= $this->field('st_wyrownanie', 'Wyrównanie', $this->selectOpts('st_wyrownanie', ['' => 'Do środka (jak dotąd)', 'left' => 'Do lewej'], $v('wyrownanie')), '', 'fld-short') . '</div><div class="zs-row">';
        foreach (['kolor_tytul' => ['Kolor tytułu', '#FFFFFF'], 'kolor_tekst' => ['Kolor tekstu', '#D3D3D3']] as $k => [$l, $d])
            $x .= '<div class="fld"><label for="st_' . $k . '">' . $l . '</label><input type="color" id="st_' . $k . '" name="st_' . $k . '" value="' . $e($v($k) ?: $d) . '"> <label class="inline"><input type="checkbox" name="st_' . $k . '_dom" value="1"' . ($v($k) === '' ? ' checked' : '') . '> domyślny (' . $d . ')</label></div>';
        return $x . '</div><p class="hint">Napisy w czasie transmisji („Transmisja trwa teraz”) zostają domyślne.</p>';
    }

    private function portalGaleria(string $k): string
    {
        $G = $this->galeria();
        $idx = $G->indeks();
        $o = '<details class="gal-pick" data-galfilter><summary>Wybierz z galerii (wspólna dla Mokotowa i Ursynowa)</summary>';
        if (!$idx) return $o . '<p class="hint">Galeria jest na razie pusta.</p></details>';
        $o .= '<p class="hint">Przełącz między Zdjęciami i Grafikami, zaznacz miniaturę i zapisz formularz.</p>';
        $o .= $this->galleryFilterBar($G->wszystkieTagi(), false, $G->policzKategorie($idx));
        $o .= '<div class="gal-grid">';
        foreach ($idx as $z) {
            $kat = (string)($z['kat'] ?? Galeria::KAT_ZDJECIE);
            $o .= '<label class="gal-item" data-gi data-kat="' . $this->h($kat) . '" data-tags="' . $this->h(implode('|', $z['tagi'])) . '" data-q="' . $this->h($this->galleryQ($z)) . '" data-src="' . ($z['galeria'] ? 'gal' : 'uz') . '" data-or="' . $this->h(Galeria::orientacja((int)$z['w'], (int)$z['h'])) . '"><input type="radio" name="' . $k . '_galeria" value="' . $this->h($z['id']) . '"><img src="' . $this->h($this->thumbUrl($z['id'])) . '" alt="' . $this->h($z['etykieta']) . '" loading="lazy" width="120" height="120"><span class="gal-kat-badge ' . $this->h($kat) . '">' . ($kat === Galeria::KAT_GRAFIKA ? 'Grafika' : 'Zdjęcie') . '</span><span class="nm">' . $this->h($z['etykieta']) . '</span></label>';
        }
        return $o . '</div><p class="cal-empty hint" data-gf-empty hidden>Nic nie pasuje do tego wyszukiwania.</p></details>';
    }

    private function portalForm(array $h, array $errors): string
    {
        $P = (array)($h['portal'] ?? []);
        $e = fn($v) => $this->h(is_scalar($v) ? (string)$v : '');
        $root = rtrim($this->grav['uri']->rootUrl(false), '/');
        $o = '<form method="post" enctype="multipart/form-data" class="card form form-cards" novalidate>' . $this->tok() . '<input type="hidden" name="typ" value="portal">';
        $o .= '<p class="lead">Strona wyboru lokalizacji pod adresem <a href="' . $this->h($root ?: '/') . '" target="_blank" rel="noopener">/</a>. Puste pole tekstowe oznacza wartość domyślną.</p>';
        if ($errors) $o .= '<div class="msg err" role="alert"><b>Nie zapisano. Popraw, proszę:</b><ul><li>' . implode('</li><li>', array_map([$this, 'h'], $errors)) . '</li></ul></div>';
        $W = (array)($P['welcome'] ?? []);
        $g = $this->field('tytul', 'Tytuł strony (SEO, w karcie przeglądarki)', '<input id="tytul" name="tytul" value="' . $e($h['title'] ?? '') . '">');
        $g .= $this->field('opis_seo', 'Opis strony (SEO)', '<textarea id="opis_seo" name="opis_seo" rows="2">' . $e(((array)($h['metadata'] ?? []))['description'] ?? '') . '</textarea>');
        $ph = ['line_a' => 'Jeden KOŚCIÓŁ', 'line_b' => 'dwie LOKALIZACJE', 'lead' => "Cieszymy się, że tu zajrzałeś/zajrzałaś.\nWybierz miejsce, które bardziej Ci odpowiada."];
        foreach (['line_a' => 'Nagłówek – pierwsza linia (czerwona)', 'line_b' => 'Nagłówek – druga linia (niebieska)', 'lead' => 'Tekst pod nagłówkiem'] as $f => $lbl) {
            $val = (string)($W[$f] ?? '');
            if (in_array($val, ['Jeden kościół,', 'dwie lokalizacje.', 'Cieszymy się, że tu zajrzałeś. W Warszawie działamy od 1948 roku, a naszym celem jest przybliżać ludzi do Chrystusa. Wybierz miejsce, które jest Ci bliższe.'], true) || ($f === 'lead' && (str_contains($val, 'od 1948 roku') || str_contains($val, 'jest Ci bliższe')))) $val = ''; // stare domyślne = puste (nowa domyślna)
            if ($val === '' || ($f === 'lead' && $val === "Cieszymy się, że tu zajrzałeś.\nWybierz miejsce, które bardziej Ci odpowiada.")) $val = $ph[$f]; // t498: pole wypełnione aktualnym tekstem (do edycji), nie samą podpowiedzią
            $ctl = $f === 'lead'
                ? '<textarea id="welcome_lead" name="welcome_lead" rows="3">' . $e($val) . '</textarea>'
                : '<input id="welcome_' . $f . '" name="welcome_' . $f . '" value="' . $e($val) . '">';
            $g .= $this->field('welcome_' . $f, $lbl, $ctl, $f === 'lead' ? 'Tekst widoczny na stronie – popraw go tutaj. Enter = nowa linia. Wyczyszczenie pola przywraca tekst domyślny.' : 'Tekst widoczny na stronie. Wielkość liter jest zachowywana dokładnie tak, jak wpiszesz. Wyczyszczenie pola przywraca „' . $ph[$f] . '”.');
        }
        // t332: pole „Tekst pod wyborem lokalizacji” usunięte – pasek nie jest już wyświetlany
        $wyr = in_array((string)($W['wyrownanie'] ?? ''), ['left', 'right'], true) ? (string)$W['wyrownanie'] : 'center';
        $g .= $this->field('welcome_wyrownanie', 'Wyrównanie tekstu powitania', $this->selectOpts('welcome_wyrownanie', ['left' => 'Do lewej', 'center' => 'Do środka', 'right' => 'Do prawej'], $wyr), 'Dotyczy dwuliniowego nagłówka i tekstu pod nim.', 'fld-short');
        $o .= $this->formCard('strona', 'Strona i powitanie', 'Tytuł i opis dla wyszukiwarek oraz powitanie nad wyborem lokalizacji.', '#4A433D', $g, '⌂');
        $dir = dirname($this->portalFile());
        $defs = ['mokotow' => ['#E31B1B', '45', '40'], 'ursynow' => ['#0096F8', '55', '50']];
        foreach (self::PORTAL_LOK as $k => $nazwa) {
            $L = (array)($P[$k] ?? []);
            $x = '';
            foreach (self::PORTAL_POLA as $f => [$lbl, $max]) {
                $type = in_array($f, self::PORTAL_URL, true) ? 'url' : 'text';
                $x .= $this->field($k . '_' . $f, $lbl, '<input id="' . $k . '_' . $f . '" name="' . $k . '_' . $f . '" type="' . ($type === 'url' ? 'text' : $type) . '" maxlength="' . $max . '" value="' . $e($L[$f] ?? '') . '">',
                    in_array($f, self::PORTAL_URL, true) ? 'Pełny adres, np. https://… albo adres wewnętrzny zaczynający się od /.' : '');
            }
            $ph = $L['photo'] ?? ''; $ph = is_array($ph) ? (string)reset($ph) : (string)$ph;
            $x .= '<div class="fld img"><label for="' . $k . '_zdjecie">Zdjęcie w tle</label>';
            $x .= '<div class="preview" data-img-preview>'
                . ($ph !== '' && is_file($dir . '/' . $ph)
                    ? '<img src="' . $this->h($root . '/user/pages/01.home/' . rawurlencode($ph)) . '" alt="Obecne zdjęcie"><p class="hint">Obecne zdjęcie: <b>' . $this->h($ph) . '</b></p>'
                    : '<p class="hint">Domyślne zdjęcie z motywu.</p>')
                . '</div>';
            $x .= $this->imagePickerControl($k . '_zdjecie', $k . '_zdjecie', ['galName' => $k . '_galeria', 'extraAttr' => 'data-portal-foto="' . $k . '"']);
            $x .= '<p class="hint">Wgraj zdjęcie z dysku albo wybierz gotowe ze wspólnej galerii.</p>';
            if ($ph !== '') $x .= '<label class="inline"><input type="checkbox" name="' . $k . '_usun_zdjecie" value="1"> Przywróć domyślne zdjęcie</label>';
            $x .= '</div>';
            $pos = (string)($L['photo_pos'] ?? '');
            [$dx, $dy] = $defs[$k][1] !== '' ? [$defs[$k][1], $defs[$k][2]] : ['50', '50'];
            $px = $dx; $py = $dy;
            if (preg_match('/^(\d{1,3})% (\d{1,3})%$/', $pos, $m)) { $px = $m[1]; $py = $m[2]; }
            $x .= '<div class="fld"><label for="' . $k . '_poz_x">Położenie zdjęcia – w poziomie (<output data-poz-out="' . $k . '_poz_x">' . (int)$px . '</output>%)</label><input id="' . $k . '_poz_x" name="' . $k . '_poz_x" type="range" min="0" max="100" value="' . (int)$px . '"></div>';
            $x .= '<div class="fld"><label for="' . $k . '_poz_y">Położenie zdjęcia – w pionie (<output data-poz-out="' . $k . '_poz_y">' . (int)$py . '</output>%)</label><input id="' . $k . '_poz_y" name="' . $k . '_poz_y" type="range" min="0" max="100" value="' . (int)$py . '"></div>';
            if ($pos !== '') $x .= '<label class="inline"><input type="checkbox" name="' . $k . '_poz_domyslne" value="1"> Przywróć domyślne położenie zdjęcia</label>';
            $kol = (string)($L['kolor'] ?? '');
            $x .= '<div class="fld"><label for="' . $k . '_kolor">Kolor zabarwienia</label><input id="' . $k . '_kolor" name="' . $k . '_kolor" type="color" value="' . $this->h($kol !== '' ? $kol : $defs[$k][0]) . '"> <span class="hint">Domyślnie ' . $defs[$k][0] . '.</span>';
            if ($kol !== '') $x .= '<label class="inline"><input type="checkbox" name="' . $k . '_kolor_domyslny" value="1"> Przywróć domyślny kolor</label>';
            $x .= '</div>';
            $o .= $this->formCard($k, $nazwa, 'Połówka „' . $nazwa . '” na stronie tytułowej.', $k === 'mokotow' ? '#b9707a' : '#5f86a6', $x, $k === 'mokotow' ? '🔴' : '🔵');
        }
        $o .= $this->formCard('odliczanie', 'Odliczanie do transmisji', 'Ciemny pas z zegarem pod wyborem lokalizacji: napisy wokół zegara, termin i wygląd.', '#2f5d62', $this->portalOdliczanieForm((array)($P['stream'] ?? [])), '⏱');
        $pokS = (($P['stream']['pokaz'] ?? '1') !== '0');
        $o = $this->kartyPoKolei($o, [['id' => 'powitanie', 'pokaz' => true], ['id' => 'lok', 'pokaz' => true], ['id' => 'transmisja', 'pokaz' => $pokS]], [
            'strona' => [1, 'powitanie', 'Na stronie: tytuł i powitanie na samej górze'], 'mokotow' => [2, 'lok', 'Na stronie: lewa (czerwona) połówka wyboru'],
            'ursynow' => [3, 'lok', 'Na stronie: prawa (niebieska) połówka wyboru'], 'odliczanie' => [4, 'transmisja', 'Na stronie: ciemny pas z zegarem pod wyborem lokalizacji']]);
        $o .= $this->saveBar('Zapisz zmiany', $this->base()) . '</form>';
        return $this->previewShell($o, 'portal');
    }

    /* ---------------------------- Post 2027 – DROGOWSKAZ (/panel/post) ---------------------------- */

    private function postRootDir(): string
    {
        return $this->pagesRoot() . '/20.post';
    }

    private function postDayFiles(): array
    {
        $root = $this->postRootDir();
        $out = [];
        if (!is_dir($root)) return $out;
        foreach (scandir($root) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') continue;
            $dir = $root . '/' . $entry;
            $md = $dir . '/post-dzien.md';
            if (!is_dir($dir) || !is_file($md)) continue;
            [$h, $body] = $this->readMd($md);
            $slug = preg_replace('/^\d+\./', '', $entry);
            $num = (int)($h['dzien'] ?? 0);
            if ($num <= 0 && preg_match('/(\d+)/', $slug, $m)) $num = (int)$m[1];
            $out[] = [
                'entry' => $entry,
                'slug' => $slug,
                'file' => $md,
                'dzien' => $num,
                'data' => is_int($h['data'] ?? null) ? gmdate('Y-m-d', $h['data']) : (string)($h['data'] ?? ''),
                'tytul' => (string)($h['tytul_dnia'] ?? ($h['title'] ?? '')),
                'przeczytaj' => (string)($h['przeczytaj'] ?? ''),
                'ma_snp' => trim((string)($h['cytat_snp'] ?? '')) !== '',
                'header' => $h,
                'body' => $body,
            ];
        }
        usort($out, fn($a, $b) => $a['dzien'] <=> $b['dzien']);
        return $out;
    }

    private function postEditor(string $method): void
    {
        $root = $this->postRootDir();
        $file = $root . '/post.md';
        if (!is_file($file)) {
            $this->render('Post 2027 – DROGOWSKAZ', '<p class="err">Nie znaleziono strony <code>user/pages/20.post/post.md</code>.</p>');
            return;
        }
        [$h, $body] = $this->readMd($file);
        $b = $this->base();

        if ($method === 'POST') {
            if (!$this->checkCsrf()) $this->redirect('post', 'Sesja wygasła – spróbuj zapisać jeszcze raz.');
            $h['title'] = trim((string)($_POST['title'] ?? ($h['title'] ?? 'Post 2027 – DROGOWSKAZ')));
            $h['tasma_tytul'] = trim((string)($_POST['tasma_tytul'] ?? 'Dni Postu i Modlitwy'));
            $h['tasma_daty'] = trim((string)($_POST['tasma_daty'] ?? '10–20 stycznia 2027'));
            $h['odblokuj_wszystkie'] = !empty($_POST['odblokuj_wszystkie']);
            // t549u: kolor tła przewodnika; puste = domyślna szarość
            $kt = trim((string)($_POST['kolor_tla'] ?? ''));
            if ($kt !== '' && $kt[0] !== '#') $kt = '#' . $kt;
            if ($kt !== '' && !preg_match('/^#([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $kt)) {
                $postKolorBlad = 'Kolor tła przewodnika ma zły format. Wpisz go jako #e9e9e9 albo zostaw puste, żeby wrócić do domyślnej szarości.';
                $kt = (string)($h['kolor_tla'] ?? '');
            }
            if ($kt !== '') $h['kolor_tla'] = strtolower($kt); else unset($h['kolor_tla']);
            $h['wstep_tytul'] = trim((string)($_POST['wstep_tytul'] ?? ''));
            $h['wskazowki_tytul'] = trim((string)($_POST['wskazowki_tytul'] ?? ''));
            $h['wskazowki'] = trim(str_replace("\r\n", "\n", (string)($_POST['wskazowki'] ?? '')));
            $h['zakonczenie_tytul'] = trim((string)($_POST['zakonczenie_tytul'] ?? ''));
            $h['zakonczenie'] = trim(str_replace("\r\n", "\n", (string)($_POST['zakonczenie'] ?? '')));
            foreach (['menu_wstep', 'menu_wskazowki', 'menu_podsumowanie', 'przycisk_kalendarz'] as $mk) {
                $h[$mk] = trim((string)($_POST[$mk] ?? ''));
            }
            $body = trim(str_replace("\r\n", "\n", (string)($_POST['wstep_tresc'] ?? '')));

            // Wydarzenia postu
            $evD = (array)($_POST['ev_data'] ?? []);
            $evT = (array)($_POST['ev_tytul'] ?? []);
            $evS = (array)($_POST['ev_szczegoly'] ?? []);
            $evM = (array)($_POST['ev_miesiac'] ?? []);
            $wyd = [];
            $cnt = max(count($evD), count($evT), count($evS));
            for ($i = 0; $i < $cnt; $i++) {
                $dt = trim((string)($evD[$i] ?? ''));
                $tt = trim((string)($evT[$i] ?? ''));
                $sz = trim(str_replace("\r\n", "\n", (string)($evS[$i] ?? '')));
                $ms = trim((string)($evM[$i] ?? '2027-01'));
                if ($dt === '' && $tt === '' && $sz === '') continue;
                $wyd[] = ['data' => $dt, 'tytul' => $tt, 'szczegoly' => $sz, 'kalendarz_miesiac' => $ms];
            }
            $h['wydarzenia'] = $wyd;

            // Opcjonalna podmiana grafiki tła nagłówka
            if (!empty($_POST['usun_hero_tlo']) && !empty($h['hero_tlo'])) {
                $old = $root . '/' . basename((string)$h['hero_tlo']);
                if (is_file($old)) @unlink($old);
                $h['hero_tlo'] = '';
            }
            if (!empty($_FILES['hero_tlo_plik']['tmp_name']) && (int)($_FILES['hero_tlo_plik']['error'] ?? 4) === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo((string)$_FILES['hero_tlo_plik']['name'], PATHINFO_EXTENSION));
                if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    $destName = 'hero-tlo.' . ($ext === 'jpeg' ? 'jpg' : $ext);
                    if (@move_uploaded_file($_FILES['hero_tlo_plik']['tmp_name'], $root . '/' . $destName)) {
                        $h['hero_tlo'] = $destName;
                    }
                }
            }

            $this->writeMd($file, $h, $body);
            $this->redirect('post', !empty($postKolorBlad) ? 'Zapisano ustawienia i treści przewodnika Post 2027. Uwaga: ' . $postKolorBlad . ' Został poprzedni kolor.' : 'Zapisano ustawienia i treści przewodnika Post 2027.');
        }

        $dni = $this->postDayFiles();
        $unlock = !empty($h['odblokuj_wszystkie']);
        $csrf = '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">';

        $o = '<p class="lead">Zarządzaj podstroną <a href="/post" target="_blank" rel="noopener" style="color:#b7dcff;text-decoration:underline">/post ↗</a> (Post 2027 – DROGOWSKAZ). Możesz tu edytować wstęp, praktyczne wskazówki, wydarzenia, blokadę dat oraz każdy z 11 dni (łącznie z cytatem z Biblii SNP).</p>';
        $o .= '<div class="crp-head">'
            . '<a class="btn" href="/post" target="_blank" rel="noopener">Podgląd strony /post ↗</a>'
            . '<a class="btn ghost" href="/mokotow/kalendarz?m=2027-01" target="_blank" rel="noopener">Kalendarz styczeń 2027 ↗</a>'
            . '</div>';

        // Lista 11 dni
        $o .= '<section class="card" style="margin-bottom:22px"><h2>Dni postu (' . count($dni) . ')</h2>'
            . '<p class="hint">Kliknij „Edytuj dzień”, aby zmienić tytuł, fragment Biblii, cytat z Biblii SNP, rozważanie, pytanie, modlitwę lub zastosowanie.</p>'
            . '<div style="display:grid;gap:8px;margin-top:12px">';
        foreach ($dni as $d) {
            $snpTag = $d['ma_snp'] ? '<span style="color:#2c5e3f;font-weight:700">✓ cytat SNP</span>' : '<span style="color:#9e2a2b">brak cytatu SNP</span>';
            $o .= '<div style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:10px 14px;border:1px solid #e1e4e8;border-radius:8px;background:#fff">'
                . '<div><strong>Dzień ' . $d['dzien'] . '</strong> <span style="color:#5c6570">(' . $this->h($d['data']) . ')</span> — ' . $this->h($d['tytul'])
                . '<div style="font-size:.85rem;color:#5c6570;margin-top:2px">' . $this->h($d['przeczytaj']) . ' · ' . $snpTag . '</div></div>'
                . '<div style="display:flex;gap:8px;flex-shrink:0">'
                . '<a class="btn small ghost" href="/post/' . rawurlencode($d['slug']) . '" target="_blank" rel="noopener">Podgląd ↗</a>'
                . '<a class="btn small" href="' . $b . '/post/dzien/' . rawurlencode($d['slug']) . '">Edytuj dzień</a>'
                . '</div></div>';
        }
        $o .= '</div></section>';

        // Formularz główny
        $o .= '<form method="post" action="' . $b . '/post" enctype="multipart/form-data" class="card">' . $csrf
            . '<h2>Ustawienia i teksty strony głównej /post</h2>';

        $o .= '<div class="fld sw"><label class="switch"><input type="checkbox" name="odblokuj_wszystkie" value="1"' . ($unlock ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">Odblokuj wszystkie dni (podgląd / po poście)</span></label>'
            . '<p class="hint">Gdy wyłączony, kolejne dni otwierają się automatycznie o północy (czasu polskiego) zgodnie z datą dnia (10–20 stycznia 2027). Włącz, aby móc podejrzeć wszystkie dni przed startem albo zostawić przewodnik otwarty po zakończeniu postu.</p></div>';

        $ktCur = trim((string)($h['kolor_tla'] ?? ''));
        $o .= $this->field('kolor_tla', 'Kolor tła przewodnika', '<div style="display:flex;gap:8px;align-items:center"><input type="color" aria-label="Wybierz kolor tła" value="' . $this->h(preg_match('/^#[0-9a-fA-F]{6}$/', $ktCur) ? $ktCur : '#e9e9e9') . '" oninput="document.getElementById(\'kolor_tla\').value=this.value" style="width:52px;height:38px;padding:2px"><input id="kolor_tla" name="kolor_tla" value="' . $this->h($ktCur) . '" placeholder="#e9e9e9" maxlength="7" style="max-width:140px"></div>', 'Tło strony /post i podstron dni, w odcieniach szarości. Domyślnie #e9e9e9. Wpisz inny kolor jako #rrggbb albo wybierz go próbnikiem. Puste pole = domyślna szarość. Kolory zielony, granatowy i czerwony (przyciski, paski) się nie zmieniają.');
        if (!empty($postKolorBlad)) $o .= '<p class="err" role="alert">' . $this->h($postKolorBlad) . '</p>';

        $o .= $this->field('title', 'Tytuł strony (w przeglądarce)', '<input id="title" name="title" value="' . $this->h((string)($h['title'] ?? '')) . '">', 'Wyświetlany w zakładce przeglądarki i wynikach wyszukiwania.');
        $o .= $this->field('tasma_tytul', 'Napis na jasnej taśmie (główny nagłówek)', '<input id="tasma_tytul" name="tasma_tytul" value="' . $this->h((string)($h['tasma_tytul'] ?? 'Dni Postu i Modlitwy')) . '">', 'Duży czarny napis na jasnej taśmie w nagłówku strony.');
        $o .= $this->field('tasma_daty', 'Napis na czarnej taśmie (daty)', '<input id="tasma_daty" name="tasma_daty" value="' . $this->h((string)($h['tasma_daty'] ?? '10–20 stycznia 2027')) . '">', 'Biały napis pod głównym tytułem, np. „10–20 stycznia 2027”.');

        $curBg = trim((string)($h['hero_tlo'] ?? ''));
        $bgHtml = '<input type="file" id="hero_tlo_plik" name="hero_tlo_plik" accept="image/jpeg,image/png,image/webp">';
        if ($curBg !== '') {
            $bgHtml .= '<div style="margin-top:6px"><label><input type="checkbox" name="usun_hero_tlo" value="1"> Usuń własne tło (<code>' . $this->h($curBg) . '</code>) i wróć do domyślnej grafiki plakatu</label></div>';
        }
        $o .= $this->field('hero_tlo_plik', 'Własna grafika tła nagłówka (opcjonalna)', $bgHtml, 'Domyślnie używana jest grafika z plakatu DROGOWSKAZ. Wgraj plik JPG/PNG/WEBP (16:9), jeśli chcesz podmienić tło.');

        $o .= '<hr style="margin:20px 0;border:0;border-top:1px solid #e1e4e8"><h3>Podmenu sekcji (pod nagłówkiem strony)</h3>'
            . '<p class="hint">Pasek z trzema przyciskami pod grafiką nagłówka, nad napisem „Przewodnik dzień po dniu” – taki sam jak pasek tematów na stronie „Poznaj nas”. Kliknięcie przewija do wybranej części, a przyklejony pasek podświetla część, którą czytelnik właśnie czyta. Te same napisy są też małym nadtytułem nad nagłówkiem każdej części. Puste pole = napis domyślny.</p>';
        $o .= '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:10px">';
        $o .= $this->field('menu_wstep', 'Przycisk 1: Słowo wstępne', '<input id="menu_wstep" name="menu_wstep" value="' . $this->h((string)($h['menu_wstep'] ?? '')) . '" placeholder="Słowo wstępne">', 'Prowadzi do wstępu (tekst poniżej w „Słowo wstępne”).');
        $o .= $this->field('menu_wskazowki', 'Przycisk 2: Jak dobrze przeżyć ten czas', '<input id="menu_wskazowki" name="menu_wskazowki" value="' . $this->h((string)($h['menu_wskazowki'] ?? '')) . '" placeholder="Jak dobrze przeżyć ten czas">', 'Prowadzi do praktycznych wskazówek. Przycisk znika, gdy wskazówki są puste.');
        $o .= $this->field('menu_podsumowanie', 'Przycisk 3: Podsumowanie', '<input id="menu_podsumowanie" name="menu_podsumowanie" value="' . $this->h((string)($h['menu_podsumowanie'] ?? '')) . '" placeholder="Podsumowanie">', 'Prowadzi do części „Gdy post się skończy”. Przycisk znika, gdy tekst podsumowania jest pusty.');
        $o .= '</div>';
        $o .= $this->field('przycisk_kalendarz', 'Napis na przycisku pod każdą częścią', '<input id="przycisk_kalendarz" name="przycisk_kalendarz" value="' . $this->h((string)($h['przycisk_kalendarz'] ?? '')) . '" placeholder="Przejdź do kalendarza dni ↑">', 'Zielony przycisk na końcu każdej z trzech części. Przewija stronę do kalendarza 11 dni.');

        $o .= '<hr style="margin:20px 0;border:0;border-top:1px solid #e1e4e8"><h3>Słowo wstępne</h3>';
        $o .= $this->field('wstep_tytul', 'Nagłówek wstępu', '<input id="wstep_tytul" name="wstep_tytul" value="' . $this->h((string)($h['wstep_tytul'] ?? '')) . '">', '');
        $o .= $this->field('wstep_tresc', 'Treść wstępu', '<textarea id="wstep_tresc" name="wstep_tresc" rows="10">' . $this->h(trim($body)) . '</textarea>', 'Akapity oddzielaj pustą linią.');

        $o .= '<hr style="margin:20px 0;border:0;border-top:1px solid #e1e4e8"><h3>Praktyczne wskazówki</h3>';
        $o .= $this->field('wskazowki_tytul', 'Nagłówek wskazówek', '<input id="wskazowki_tytul" name="wskazowki_tytul" value="' . $this->h((string)($h['wskazowki_tytul'] ?? '')) . '">', '');
        $o .= $this->field('wskazowki', 'Treść praktycznych wskazówek', '<textarea id="wskazowki" name="wskazowki" rows="12">' . $this->h((string)($h['wskazowki'] ?? '')) . '</textarea>', 'Podtytuły zaczynaj od ### (lub ####), punkty listy od myślnika (- ).');

        $o .= '<hr style="margin:20px 0;border:0;border-top:1px solid #e1e4e8"><h3>Gdy post się skończy</h3>';
        $o .= $this->field('zakonczenie_tytul', 'Nagłówek zakończenia', '<input id="zakonczenie_tytul" name="zakonczenie_tytul" value="' . $this->h((string)($h['zakonczenie_tytul'] ?? '')) . '">', '');
        $o .= $this->field('zakonczenie', 'Tekst podsumowania', '<textarea id="zakonczenie" name="zakonczenie" rows="8">' . $this->h((string)($h['zakonczenie'] ?? '')) . '</textarea>', 'Część „Podsumowanie” z podmenu. Punkty listy zaczynaj od myślnika (- ). Gdy pole jest puste, część i jej przycisk w podmenu są ukryte.');

        $o .= '<hr style="margin:20px 0;border:0;border-top:1px solid #e1e4e8"><h3>Kluczowe wydarzenia postu</h3>'
            . '<p class="hint">Wyświetlane w ciemnym pasie „Kalendarz postu” z linkiem do Kalendarza Kościoła.</p>';
        $wyd = (array)($h['wydarzenia'] ?? []);
        if (!$wyd) $wyd = [['data' => '', 'tytul' => '', 'szczegoly' => '', 'kalendarz_miesiac' => '2027-01']];
        foreach ($wyd as $idx => $ev) {
            $o .= '<div style="padding:12px;border:1px solid #e1e4e8;border-radius:8px;margin-bottom:10px;background:#fafbfc">'
                . '<div style="display:grid;grid-template-columns:1fr 2fr;gap:10px">'
                . '<div class="fld"><label>Data (np. 10 stycznia 2027)</label><input name="ev_data[]" value="' . $this->h((string)($ev['data'] ?? '')) . '"></div>'
                . '<div class="fld"><label>Nazwa wydarzenia</label><input name="ev_tytul[]" value="' . $this->h((string)($ev['tytul'] ?? '')) . '"></div>'
                . '</div>'
                . '<div class="fld"><label>Godziny i miejsce</label><textarea name="ev_szczegoly[]" rows="2">' . $this->h((string)($ev['szczegoly'] ?? '')) . '</textarea></div>'
                . '<input type="hidden" name="ev_miesiac[]" value="' . $this->h((string)($ev['kalendarz_miesiac'] ?? '2027-01')) . '">'
                . '</div>';
        }

        $o .= '<div class="bar"><button class="btn" type="submit">Zapisz zmiany</button></div></form>';
        $this->render('Post 2027 – DROGOWSKAZ', $o);
    }

    private function postDayEditor(string $slug, string $method): void
    {
        $dni = $this->postDayFiles();
        $found = null;
        $prev = null;
        $next = null;
        foreach ($dni as $i => $d) {
            if ($d['slug'] === $slug) {
                $found = $d;
                $prev = $dni[$i - 1] ?? null;
                $next = $dni[$i + 1] ?? null;
                break;
            }
        }
        if (!$found) {
            $this->redirect('post', 'Nie znaleziono takiego dnia postu.');
        }

        $file = $found['file'];
        $h = $found['header'];
        $body = $found['body'];
        $b = $this->base();

        if ($method === 'POST') {
            if (!$this->checkCsrf()) $this->redirect('post/dzien/' . $slug, 'Sesja wygasła – spróbuj zapisać jeszcze raz.');
            $dz = max(1, (int)($_POST['dzien'] ?? $found['dzien']));
            $tytulDnia = trim((string)($_POST['tytul_dnia'] ?? ''));
            $h['dzien'] = $dz;
            $h['data'] = trim((string)($_POST['data'] ?? ''));
            $h['tytul_dnia'] = $tytulDnia;
            $h['title'] = 'Dzień ' . $dz . ' – ' . $tytulDnia;
            $h['otworz_wczesniej'] = !empty($_POST['otworz_wczesniej']);
            $h['przeczytaj'] = trim((string)($_POST['przeczytaj'] ?? ''));
            $h['cytat_snp'] = trim(str_replace("\r\n", "\n", (string)($_POST['cytat_snp'] ?? '')));
            $h['przeczytaj_rowniez'] = trim((string)($_POST['przeczytaj_rowniez'] ?? ''));
            $h['pytanie'] = trim(str_replace("\r\n", "\n", (string)($_POST['pytanie'] ?? '')));
            $h['modlitwa'] = trim(str_replace("\r\n", "\n", (string)($_POST['modlitwa'] ?? '')));
            $h['zastosowanie'] = trim(str_replace("\r\n", "\n", (string)($_POST['zastosowanie'] ?? '')));
            $body = trim(str_replace("\r\n", "\n", (string)($_POST['rozwazanie'] ?? '')));

            $this->writeMd($file, $h, $body);
            $this->redirect('post/dzien/' . $slug, 'Zapisano Dzień ' . $dz . '.');
        }

        $csrf = '<input type="hidden" name="_t" value="' . $this->h($this->csrf()) . '">';
        $o = '<div class="crp-head">'
            . '<a class="btn ghost" href="' . $b . '/post">← Wszystkie dni postu</a>'
            . ($prev ? '<a class="btn ghost" href="' . $b . '/post/dzien/' . rawurlencode($prev['slug']) . '">← Dzień ' . $prev['dzien'] . '</a>' : '')
            . ($next ? '<a class="btn ghost" href="' . $b . '/post/dzien/' . rawurlencode($next['slug']) . '">Dzień ' . $next['dzien'] . ' →</a>' : '')
            . '<a class="btn" href="/post/' . rawurlencode($slug) . '" target="_blank" rel="noopener">Podgląd dnia ↗</a>'
            . '</div>';

        $o .= '<form method="post" action="' . $b . '/post/dzien/' . rawurlencode($slug) . '" class="card">' . $csrf
            . '<h2>Edycja: Dzień ' . $found['dzien'] . '</h2>';

        $o .= '<div style="display:grid;grid-template-columns:140px 200px 1fr;gap:12px">'
            . $this->field('dzien', 'Numer dnia', '<input type="number" id="dzien" name="dzien" min="1" max="40" value="' . (int)$found['dzien'] . '">', '')
            . $this->field('data', 'Data (RRRR-MM-DD)', '<input type="date" id="data" name="data" value="' . $this->h($found['data']) . '">', 'Otwiera się o północy tej daty.')
            . $this->field('tytul_dnia', 'Tytuł dnia', '<input id="tytul_dnia" name="tytul_dnia" value="' . $this->h((string)($h['tytul_dnia'] ?? '')) . '">', '')
            . '</div>';
        $o .= '<div class="fld sw"><label class="switch"><input type="checkbox" name="otworz_wczesniej" value="1"' . (!empty($h['otworz_wczesniej']) ? ' checked' : '') . '><span class="knob" aria-hidden="true"></span><span class="sl">Otwórz ten dzień już teraz (przed datą)</span></label>'
            . '<p class="hint">Dzień będzie widoczny dla wszystkich od razu, niezależnie od daty. Przydaje się do podglądu formatowania albo gdy chcesz udostępnić dzień wcześniej. Pozostałe dni zostają zablokowane.</p></div>';

        $o .= $this->field('przeczytaj', 'Przeczytaj (główny fragment Biblii)', '<input id="przeczytaj" name="przeczytaj" value="' . $this->h((string)($h['przeczytaj'] ?? '')) . '">', 'Np. Ewangelia Mateusza 4:18–19. Link do Biblii SNP na bible.com tworzy się automatycznie.');
        $o .= $this->field('cytat_snp', 'Cytat z Biblii (SNP)', '<textarea id="cytat_snp" name="cytat_snp" rows="6">' . $this->h((string)($h['cytat_snp'] ?? '')) . '</textarea>', 'Tekst fragmentu w przekładzie Słowo Nowego Przymierza (Biblia SNP), wyświetlany w ramce cytatu nad rozważaniem.');
        $o .= $this->field('rozwazanie', 'Rozważanie', '<textarea id="rozwazanie" name="rozwazanie" rows="12">' . $this->h(trim($body)) . '</textarea>', 'Główny tekst rozważania na ten dzień. Akapity oddzielaj pustą linią.');
        $o .= $this->field('przeczytaj_rowniez', 'Przeczytaj również', '<input id="przeczytaj_rowniez" name="przeczytaj_rowniez" value="' . $this->h((string)($h['przeczytaj_rowniez'] ?? '')) . '">', 'Rozdziel kolejne fragmenty średnikiem (;), np. Ewangelia Łukasza 19:10; 2 List do Koryntian 5:18–20. Każdy zamieni się w link do Biblii SNP.');
        $o .= $this->field('pytanie', 'Zastanów się i odpowiedz', '<textarea id="pytanie" name="pytanie" rows="3">' . $this->h((string)($h['pytanie'] ?? '')) . '</textarea>', 'Pytanie do osobistej refleksji (pod nim czytelnik ma pole na własną notatkę).');
        $o .= $this->field('modlitwa', 'Modlitwa', '<textarea id="modlitwa" name="modlitwa" rows="4">' . $this->h((string)($h['modlitwa'] ?? '')) . '</textarea>', 'Tekst modlitwy na ten dzień.');
        $o .= $this->field('zastosowanie', 'Zastosowanie', '<textarea id="zastosowanie" name="zastosowanie" rows="4">' . $this->h((string)($h['zastosowanie'] ?? '')) . '</textarea>', 'Konkretny krok na dziś (pod nim czytelnik ma pole na własne postanowienie).');

        $o .= '<div class="bar"><button class="btn" type="submit">Zapisz Dzień ' . $found['dzien'] . '</button></div></form>';
        $this->render('Edycja: Dzień ' . $found['dzien'] . ' – Post 2027', $o);
    }

}
