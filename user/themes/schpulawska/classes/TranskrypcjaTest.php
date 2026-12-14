<?php
namespace Grav\Theme\Schpulawska;

/**
 * TYMCZASOWE – test diagnostyczny, do usunięcia po teście.
 *
 * /api-feed/transkrypcja-test?v=<id>&metoda=<nazwa>
 * Sprawdza z serwera, czy da się pobrać polskie napisy automatyczne z YouTube.
 * Tylko odczyt: nic nie zapisuje na dysku, zwraca wyłącznie JSON z diagnostyką.
 * Przyjmuje wyłącznie ID filmów kazań z Tresci::serie (brak dowolnych adresów).
 * Jedno żądanie = jedna metoda = najwyżej 2 zapytania do YouTube (np. strona + napisy).
 */
class TranskrypcjaTest
{
    public const METODY = ['watch-json3', 'watch-xml', 'innertube-web', 'innertube-android', 'innertube-ios', 'timedtext'];
    private const TIMEOUT = 15;
    private const UA = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    public static function obsluz(): void
    {
        while (ob_get_level() > 0) @ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        header('X-Robots-Tag: noindex, nofollow');

        $v = trim((string)($_GET['v'] ?? ''));
        if ($v === '') $v = 'GH2IYnIf39U';
        $metoda = trim((string)($_GET['metoda'] ?? ''));
        if ($metoda === '') $metoda = 'watch-json3';

        $dozwolone = self::idKazania();
        if (!preg_match('~^[A-Za-z0-9_-]{11}$~', $v) || !in_array($v, $dozwolone, true)) {
            http_response_code(400);
            echo json_encode(['blad' => 'Nieznane ID. Dozwolone są tylko ID kazań ze strony.', 'przyklad' => '/api-feed/transkrypcja-test?v=GH2IYnIf39U&metoda=watch-json3', 'metody' => self::METODY], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($metoda !== 'lista' && !in_array($metoda, self::METODY, true)) {
            http_response_code(400);
            echo json_encode(['blad' => 'Nieznana metoda.', 'metody' => self::METODY], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }

        $out = [
            'tymczasowe' => 'Test diagnostyczny pobierania napisów z YouTube. Nic nie zapisuje. Do usunięcia po teście.',
            'v' => $v,
            'czas' => date('c'),
            'php' => PHP_VERSION,
            'curl' => function_exists('curl_init'),
            'allow_url_fopen' => (bool)ini_get('allow_url_fopen'),
            'ip_serwera' => $_SERVER['SERVER_ADDR'] ?? null,
            'metody' => self::METODY,
        ];
        if ($metoda === 'lista') {
            $out['uwaga'] = 'Podaj ?metoda=..., aby wykonać test (jedna metoda na żądanie).';
        } else {
            $out['metoda'] = $metoda;
            $out['wynik'] = self::test($metoda, $v);
        }
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRETTY_PRINT);
        exit;
    }

    /** ID filmów wszystkich kazań widocznych na stronie (obie lokalizacje). */
    private static function idKazania(): array
    {
        $ids = [];
        foreach (['mokotow', 'ursynow'] as $key) {
            try {
                foreach (Tresci::serie($key) as $s) {
                    foreach (($s['sermons'] ?? []) as $e) {
                        $vid = (string)($e['video'] ?? '');
                        if (strlen($vid) === 11) $ids[$vid] = true;
                    }
                }
            } catch (\Throwable $e) { /* brak danych serii */ }
        }
        // Stała lista zapasowa (kazania znane z testów), gdyby lista serii była niedostępna.
        foreach (['GH2IYnIf39U', '-pCili8WMHk', 'hGO36ALAJb0'] as $vid) $ids[$vid] = true;
        return array_keys($ids);
    }

    private static function pobierz(string $url, ?string $body = null, array $headers = []): array
    {
        $headers = array_merge(['Accept-Language: pl-PL,pl;q=0.9'], $headers);
        $code = 0; $resp = ''; $err = null; $eff = null;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 3,
                CURLOPT_CONNECTTIMEOUT => self::TIMEOUT, CURLOPT_TIMEOUT => self::TIMEOUT,
                CURLOPT_USERAGENT => self::UA, CURLOPT_HTTPHEADER => $headers, CURLOPT_ENCODING => '',
            ]);
            if ($body !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, $body); }
            $r = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $eff = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            if ($r === false) $err = curl_error($ch);
            else $resp = (string)$r;
            curl_close($ch);
        } else {
            $h = implode("\r\n", array_merge(['User-Agent: ' . self::UA], $headers));
            $opts = ['http' => ['method' => $body !== null ? 'POST' : 'GET', 'header' => $h, 'timeout' => self::TIMEOUT, 'ignore_errors' => true]];
            if ($body !== null) $opts['http']['content'] = $body;
            $r = @file_get_contents($url, false, stream_context_create($opts));
            if ($r === false) $err = 'file_get_contents nie powiodło się';
            else $resp = (string)$r;
            foreach (($http_response_header ?? []) as $line) if (preg_match('~^HTTP/\S+\s+(\d{3})~', $line, $m)) $code = (int)$m[1];
        }
        return ['kod' => $code, 'tresc' => $resp, 'blad' => $err, 'adres_koncowy' => $eff];
    }

    private static function sygnaly(array $r): array
    {
        $t = $r['tresc'];
        $host = $r['adres_koncowy'] ? (parse_url($r['adres_koncowy'], PHP_URL_HOST) ?: '') : '';
        return [
            'kod_http' => $r['kod'],
            'rozmiar' => strlen($t),
            'blad_polaczenia' => $r['blad'],
            'http_429' => $r['kod'] === 429,
            'bot_check' => (bool)preg_match('~(confirm (that )?you.{0,20}not a bot|potwierdzić, że nie jesteś botem|Sign in to confirm)~iu', $t),
            // tylko przekierowanie na consent.* albo <title> strony zgody (zwykła strona filmu zawiera te teksty w konfiguracji)
            'strona_zgody' => (stripos($host, 'consent.') !== false) || (bool)preg_match('~<title[^>]*>\s*(Before you continue|Zanim przejdziesz|Avant de continuer)~iu', $t),
        ];
    }

    /** Wyciąga obiekt JSON stojący po znaczniku (z uwzględnieniem napisów i zagnieżdżeń). */
    private static function jsonPo(string $html, string $znacznik): ?array
    {
        $p = strpos($html, $znacznik);
        if ($p === false) return null;
        $p = strpos($html, '{', $p);
        if ($p === false) return null;
        $depth = 0; $inStr = false; $esc = false; $n = strlen($html);
        for ($i = $p; $i < $n; $i++) {
            $c = $html[$i];
            if ($inStr) {
                if ($esc) $esc = false;
                elseif ($c === '\\') $esc = true;
                elseif ($c === '"') $inStr = false;
                continue;
            }
            if ($c === '"') $inStr = true;
            elseif ($c === '{') $depth++;
            elseif ($c === '}') { $depth--; if ($depth === 0) { $d = json_decode(substr($html, $p, $i - $p + 1), true); return is_array($d) ? $d : null; } }
        }
        return null;
    }

    private static function sciezki(?array $player): array
    {
        $tr = $player['captions']['playerCaptionsTracklistRenderer']['captionTracks'] ?? [];
        $lista = [];
        foreach ((array)$tr as $t) $lista[] = ['jezyk' => $t['languageCode'] ?? null, 'rodzaj' => $t['kind'] ?? 'reczne', 'vssId' => $t['vssId'] ?? null];
        $pl = null;
        foreach ((array)$tr as $t) {
            if (str_starts_with((string)($t['languageCode'] ?? ''), 'pl') && ($t['kind'] ?? '') === 'asr') { $pl = $t; break; }
        }
        if (!$pl) foreach ((array)$tr as $t) if (str_starts_with((string)($t['languageCode'] ?? ''), 'pl')) { $pl = $t; break; }
        return [$lista, $pl];
    }

    private static function analizujNapisy(array $r, string $format): array
    {
        $w = self::sygnaly($r);
        $t = $r['tresc'];
        $seg = [];
        // format rozpoznajemy po treści: niektórzy klienci dostają XML mimo fmt=json3
        $format = ltrim($t) !== '' && ltrim($t)[0] === '{' ? 'json3' : (ltrim($t) !== '' && ltrim($t)[0] === '<' ? 'xml' : (trim($t) === '' ? 'pusta odpowiedź' : $format));
        $w['format_wykryty'] = $format;
        if ($format === 'json3') {
            $d = json_decode($t, true);
            foreach ((array)($d['events'] ?? []) as $e) {
                if (!empty($e['aAppend'])) continue;
                $s = '';
                foreach ((array)($e['segs'] ?? []) as $x) $s .= (string)($x['utf8'] ?? '');
                $s = trim(preg_replace('~\s+~u', ' ', $s));
                if ($s !== '') $seg[] = $s;
            }
        } else {
            if (preg_match_all('~<(?:text|p)\b[^>]*>(.*?)</(?:text|p)>~su', $t, $m)) {
                foreach ($m[1] as $x) {
                    $s = trim(preg_replace('~\s+~u', ' ', html_entity_decode(strip_tags($x), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                    if ($s !== '') $seg[] = $s;
                }
            }
        }
        $w['segmenty'] = count($seg);
        $w['poczatek_tekstu'] = $seg ? mb_substr(implode(' ', array_slice($seg, 0, 12)), 0, 200) : null;
        return $w;
    }

    private static function pobierzNapisy(array $track, string $format): array
    {
        $url = (string)($track['baseUrl'] ?? '');
        $host = parse_url($url, PHP_URL_HOST) ?: '';
        if (!preg_match('~(^|\.)youtube\.com$~', $host)) return ['blad' => 'Adres napisów spoza youtube.com – pominięto'];
        if ($format === 'json3') $url .= '&fmt=json3';
        $r = self::pobierz($url);
        $w = self::analizujNapisy($r, $format);
        $w['format'] = $format;
        return $w;
    }

    private static function test(string $metoda, string $v): array
    {
        if ($metoda === 'watch-json3' || $metoda === 'watch-xml') {
            $r = self::pobierz('https://www.youtube.com/watch?v=' . rawurlencode($v) . '&hl=pl');
            $w = ['strona' => self::sygnaly($r)];
            $player = self::jsonPo($r['tresc'], 'ytInitialPlayerResponse');
            $w['strona']['znaleziono_ytInitialPlayerResponse'] = $player !== null;
            $w['strona']['status_odtwarzania'] = $player['playabilityStatus']['status'] ?? null;
            $w['strona']['powod'] = $player['playabilityStatus']['reason'] ?? null;
            [$lista, $pl] = self::sciezki($player);
            $w['sciezki_napisow'] = $lista;
            $w['znaleziono_pl'] = $pl !== null;
            $w['napisy'] = $pl ? self::pobierzNapisy($pl, $metoda === 'watch-json3' ? 'json3' : 'xml') : null;
            return $w;
        }
        if (str_starts_with($metoda, 'innertube-')) {
            $klient = substr($metoda, 10);
            $clients = [
                'web' => [['clientName' => 'WEB', 'clientVersion' => '2.20251210.01.00', 'hl' => 'pl'], 'WEB'],
                'android' => [['clientName' => 'ANDROID', 'clientVersion' => '20.10.38', 'androidSdkVersion' => 30, 'hl' => 'pl'], '3'],
                'ios' => [['clientName' => 'IOS', 'clientVersion' => '20.10.4', 'deviceModel' => 'iPhone16,2', 'hl' => 'pl'], '5'],
            ];
            [$ctx, $cid] = $clients[$klient];
            $r = self::pobierz('https://www.youtube.com/youtubei/v1/player?prettyPrint=false',
                json_encode(['context' => ['client' => $ctx], 'videoId' => $v]),
                ['Content-Type: application/json', 'X-YouTube-Client-Name: ' . $cid, 'X-YouTube-Client-Version: ' . $ctx['clientVersion']]);
            $w = ['odpowiedz' => self::sygnaly($r)];
            $player = json_decode($r['tresc'], true);
            $w['odpowiedz']['status_odtwarzania'] = is_array($player) ? ($player['playabilityStatus']['status'] ?? null) : null;
            $w['odpowiedz']['powod'] = is_array($player) ? ($player['playabilityStatus']['reason'] ?? null) : null;
            [$lista, $pl] = self::sciezki(is_array($player) ? $player : null);
            $w['sciezki_napisow'] = $lista;
            $w['znaleziono_pl'] = $pl !== null;
            $w['napisy'] = $pl ? self::pobierzNapisy($pl, 'json3') : null;
            return $w;
        }
        // timedtext bezpośrednio
        $r = self::pobierz('https://www.youtube.com/api/timedtext?v=' . rawurlencode($v) . '&lang=pl&kind=asr&fmt=json3');
        $w = ['napisy' => self::analizujNapisy($r, 'json3')];
        $w['napisy']['format'] = 'json3';
        $w['uwaga'] = 'Bez podpisu z odtwarzacza YouTube często zwraca pustą odpowiedź.';
        return $w;
    }
}
