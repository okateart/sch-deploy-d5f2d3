<?php
namespace Grav\Plugin\Panel;

/**
 * SZC-51: dłuższe logowanie do /panel.
 *
 * 1) Sesja panelu: 8 godzin bezczynności (zamiast 30 minut Grava).
 *    Stan logowania jest zapisany po stronie serwera w pliku
 *    user/data/panel-remember/s-<sha256(token)>.json, a przeglądarka dostaje
 *    własny token w ciasteczku sch-panel-sesja (HttpOnly, SameSite=Lax,
 *    Secure na HTTPS). Dzięki temu logowanie nie zależy od tego, kiedy PHP
 *    na hostingu współdzielonym skasuje plik sesji (session.gc_maxlifetime,
 *    zwykle 24 min) ani od 30-minutowego ciasteczka sesji Grava.
 *
 * 2) „Zapamiętaj mnie”: token selector:validator w ciasteczku
 *    sch-panel-pamietaj (HttpOnly, SameSite=Lax, Secure na HTTPS, 30 dni).
 *    Na serwerze jest tylko sha256(validator). Validator zmienia się przy
 *    każdym użyciu; poprzedni jest akceptowany jeszcze przez 60 s (równoległe
 *    karty). Użycie starego validatora po tym czasie = podejrzenie kradzieży:
 *    kasowane są wszystkie tokeny tego konta.
 */
class PanelLogowanie
{
    public const SESJA_CZAS = 8 * 3600;
    public const PAMIETAJ_CZAS = 30 * 86400;
    public const CIASTKO_SESJA = 'sch-panel-sesja';
    public const CIASTKO_PAMIETAJ = 'sch-panel-pamietaj';
    private const LASKA = 60;

    private string $dir;
    private string $path;
    private bool $secure;
    private ?string $sesjaToken = null;   // token sesji panelu tej przeglądarki (z ciasteczka lub nowo wydany)
    private bool $sprzatniete = false;

    public function __construct($grav)
    {
        $this->dir = rtrim((string)$grav['locator']->findResource('user://data', true), '/') . '/panel-remember';
        $root = rtrim((string)$grav['uri']->rootUrl(false), '/');
        $this->path = $root === '' ? '/' : $root . '/';
        $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
            || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
        $this->secure = $https;
    }

    public function katalog(): string { return $this->dir; }

    private function przygotuj(): bool
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0750, true) && !is_dir($this->dir)) return false;
        $ht = $this->dir . '/.htaccess';
        if (!is_file($ht)) {
            @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
        }
        if (!$this->sprzatniete && random_int(1, 20) === 1) { $this->sprzatniete = true; $this->sprzataj(); }
        return true;
    }

    /** Usuwa wygasłe tokeny „zapamiętaj mnie” i sesje panelu bezczynne dłużej niż 8 h. */
    public function sprzataj(): void
    {
        $now = time();
        foreach (glob($this->dir . '/[sp]-*.json') ?: [] as $f) {
            $d = json_decode((string)@file_get_contents($f), true);
            if (!is_array($d)) { if (@filemtime($f) < $now - 86400) @unlink($f); continue; }
            if ($f[strlen($this->dir) + 1] === 'p') { if ((int)($d['wygasa'] ?? 0) < $now) @unlink($f); }
            elseif ((int)($d['aktywnosc'] ?? 0) < $now - self::SESJA_CZAS) @unlink($f);
        }
    }

    private function ciasteczko(string $name, string $value, int $expires): void
    {
        if (headers_sent()) return;
        setcookie($name, $value, ['expires' => $expires, 'path' => $this->path, 'secure' => $this->secure, 'httponly' => true, 'samesite' => 'Lax']);
        if ($value === '') unset($_COOKIE[$name]); else $_COOKIE[$name] = $value;
    }

    private function plikSesji(string $token): string { return $this->dir . '/s-' . hash('sha256', $token) . '.json'; }
    private function plikPamietaj(string $selector): string { return $this->dir . '/p-' . $selector . '.json'; }

    private function czytaj(string $f): ?array
    {
        if (!is_file($f)) return null;
        $d = json_decode((string)@file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    private function zapisz(string $f, array $d): void
    {
        $tmp = $f . '.tmp.' . getmypid() . '.' . random_int(1000, 9999);
        if (@file_put_contents($tmp, json_encode($d), LOCK_EX) !== false) { @chmod($tmp, 0640); @rename($tmp, $f); }
    }

    /* ---------------------------- sesja panelu (8 h bezczynności) ---------------------------- */

    /** Token sesji panelu przysłany przez przeglądarkę (albo null). */
    private function tokenZCiastka(): ?string
    {
        $t = (string)($_COOKIE[self::CIASTKO_SESJA] ?? '');
        return preg_match('/^[a-f0-9]{64}$/', $t) ? $t : null;
    }

    /**
     * Sprawdza sesję panelu. Zwraca nazwę użytkownika, jeśli zapisana sesja panelu
     * była aktywna w ciągu ostatnich 8 h; inaczej null (i kasuje przeterminowaną).
     */
    public function sesjaUzytkownik(): ?string
    {
        $t = $this->tokenZCiastka();
        if ($t === null) return null;
        $this->sesjaToken = $t;
        $d = $this->czytaj($this->plikSesji($t));
        if (!$d) return null;
        if ((int)($d['aktywnosc'] ?? 0) < time() - self::SESJA_CZAS) { @unlink($this->plikSesji($t)); return null; }
        $u = (string)($d['user'] ?? '');
        return $u !== '' ? $u : null;
    }

    /** Czy przeglądarka ma ciasteczko sesji panelu, którego zapis już nie istnieje albo wygasł. */
    public function sesjaWygasla(): bool
    {
        $t = $this->tokenZCiastka();
        if ($t === null) return false;
        $d = $this->czytaj($this->plikSesji($t));
        return !$d || (int)($d['aktywnosc'] ?? 0) < time() - self::SESJA_CZAS;
    }

    /** Nowa sesja panelu po zalogowaniu (nowy token). */
    public function nowaSesja(string $user): void
    {
        if (!$this->przygotuj()) return;
        $stary = $this->tokenZCiastka();
        if ($stary !== null) @unlink($this->plikSesji($stary));
        $t = bin2hex(random_bytes(32));
        $this->sesjaToken = $t;
        $this->zapisz($this->plikSesji($t), ['user' => $user, 'utworzono' => time(), 'aktywnosc' => time()]);
        $this->ciasteczko(self::CIASTKO_SESJA, $t, time() + self::SESJA_CZAS);
    }

    /** Odnotowuje aktywność i przesuwa ważność ciasteczka o kolejne 8 h. */
    public function odswiezSesje(string $user): void
    {
        if (!$this->przygotuj()) return;
        $t = $this->sesjaToken ?? $this->tokenZCiastka();
        if ($t === null) { $this->nowaSesja($user); return; }
        $f = $this->plikSesji($t);
        $d = $this->czytaj($f) ?? ['user' => $user, 'utworzono' => time()];
        $d['user'] = $user;
        $d['aktywnosc'] = time();
        $this->zapisz($f, $d);
        $this->ciasteczko(self::CIASTKO_SESJA, $t, time() + self::SESJA_CZAS);
    }

    /** Kończy sesję panelu tej przeglądarki (bez „zapamiętaj mnie”). */
    public function zakonczSesje(): void
    {
        $t = $this->tokenZCiastka();
        if ($t !== null) @unlink($this->plikSesji($t));
        if (isset($_COOKIE[self::CIASTKO_SESJA])) $this->ciasteczko(self::CIASTKO_SESJA, '', time() - 42000);
        $this->sesjaToken = null;
    }

    /* ---------------------------- zapamiętaj mnie (30 dni) ---------------------------- */

    public function maCiastkoPamietaj(): bool { return isset($_COOKIE[self::CIASTKO_PAMIETAJ]); }

    /** Wystawia nowy token „zapamiętaj mnie” dla konta. */
    public function zapamietaj(string $user): void
    {
        if (!$this->przygotuj()) return;
        $this->zapomnij(); // poprzedni token tej przeglądarki
        $sel = bin2hex(random_bytes(16));
        $val = bin2hex(random_bytes(32));
        $this->zapisz($this->plikPamietaj($sel), ['user' => $user, 'hash' => hash('sha256', $val), 'utworzono' => time(), 'wygasa' => time() + self::PAMIETAJ_CZAS]);
        $this->ciasteczko(self::CIASTKO_PAMIETAJ, $sel . ':' . $val, time() + self::PAMIETAJ_CZAS);
    }

    /**
     * Sprawdza token z ciasteczka i obraca go. Zwraca nazwę konta albo null.
     * Nie sprawdza, czy konto nadal istnieje – to robi panel (canUse).
     */
    public function sprawdzPamietaj(): ?string
    {
        $c = (string)($_COOKIE[self::CIASTKO_PAMIETAJ] ?? '');
        if ($c === '') return null;
        if (!preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/', $c, $m)) { $this->ciasteczko(self::CIASTKO_PAMIETAJ, '', time() - 42000); return null; }
        [, $sel, $val] = $m;
        $f = $this->plikPamietaj($sel);
        $lock = @fopen($this->dir . '/.lock', 'c');
        if ($lock) flock($lock, LOCK_EX);
        try {
            $d = $this->czytaj($f);
            if (!$d) { $this->ciasteczko(self::CIASTKO_PAMIETAJ, '', time() - 42000); return null; }
            if ((int)($d['wygasa'] ?? 0) < time()) { @unlink($f); $this->ciasteczko(self::CIASTKO_PAMIETAJ, '', time() - 42000); return null; }
            $h = hash('sha256', $val);
            $ok = hash_equals((string)($d['hash'] ?? ''), $h);
            $poprzedni = !$ok && !empty($d['poprzedni']) && (int)($d['poprzedni_do'] ?? 0) >= time() && hash_equals((string)$d['poprzedni'], $h);
            if (!$ok && !$poprzedni) {
                // Selector się zgadza, validator nie: token mógł zostać skradziony. Kasujemy wszystkie tokeny konta.
                $this->usunTokenyKonta((string)($d['user'] ?? ''));
                @unlink($f);
                $this->ciasteczko(self::CIASTKO_PAMIETAJ, '', time() - 42000);
                return null;
            }
            $user = (string)($d['user'] ?? '');
            if ($ok) {
                $nowy = bin2hex(random_bytes(32));
                $d['poprzedni'] = $d['hash'];
                $d['poprzedni_do'] = time() + self::LASKA;
                $d['hash'] = hash('sha256', $nowy);
                $d['uzyto'] = time();
                $this->zapisz($f, $d);
                $this->ciasteczko(self::CIASTKO_PAMIETAJ, $sel . ':' . $nowy, (int)$d['wygasa']);
            }
            // $poprzedni: równoległa karta przyszła ze starym tokenem tuż po obrocie – nie obracamy ponownie,
            // żeby nie unieważnić ciasteczka, które dostała pierwsza karta.
            return $user !== '' ? $user : null;
        } finally {
            if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
        }
    }

    /** Usuwa token „zapamiętaj mnie” tej przeglądarki i jego ciasteczko. */
    public function zapomnij(): void
    {
        $c = (string)($_COOKIE[self::CIASTKO_PAMIETAJ] ?? '');
        if (preg_match('/^([a-f0-9]{32}):/', $c, $m)) @unlink($this->plikPamietaj($m[1]));
        if ($c !== '') $this->ciasteczko(self::CIASTKO_PAMIETAJ, '', time() - 42000);
    }

    public function usunTokenyKonta(string $user): void
    {
        if ($user === '') return;
        foreach (glob($this->dir . '/p-*.json') ?: [] as $f) {
            $d = json_decode((string)@file_get_contents($f), true);
            if (is_array($d) && (string)($d['user'] ?? '') === $user) @unlink($f);
        }
    }
}
