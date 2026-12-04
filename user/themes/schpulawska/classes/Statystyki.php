<?php
namespace Grav\Theme\Schpulawska;

/**
 * Statystyki Nauczania w banerze. WSZYSTKO liczone na bieżąco przy renderowaniu strony z aktualnych serii i kazań
 * (nic wpisanego na stałe): dodanie kazania w panelu zmienia liczby od razu, a wartości zależne od roku
 * („lat nauczania”, „kazań w roku …”) liczą się z date('Y'), więc nie wymagają corocznej poprawki.
 * Dane ze Spotify (publiczny kanał RSS podcastu + publiczna strona programu) są pobierane po stronie serwera
 * i trzymane w pamięci podręcznej (domyślnie 24 h); gdy Spotify jest niedostępne, kafelek po prostu się nie pokazuje.
 * Liczb odsłuchań/słuchaczy nie ma w żadnym publicznym źródle (to dane właściciela w Spotify for Creators) – nie są używane.
 */
class Statystyki
{
    /** Sekundy z „34:52”, „1:02:03” albo „00:34:52”. */
    public static function sekundy(string $d): int
    {
        $d = trim($d);
        if ($d === '') return 0;
        if (preg_match('/^\d+$/', $d)) return (int)$d;
        $p = array_map('intval', explode(':', $d));
        if (count($p) === 3) return $p[0] * 3600 + $p[1] * 60 + $p[2];
        if (count($p) === 2) return $p[0] * 60 + $p[1];
        return 0;
    }

    private static function pl(int $n, string $a, string $b, string $c): string
    {
        if ($n === 1) return $a;
        return ($n % 10 >= 2 && $n % 10 <= 4 && ($n % 100 < 12 || $n % 100 > 14)) ? $b : $c;
    }

    private static function liczba(int $n): string { return number_format($n, 0, '', "\u{00A0}"); }

    /** Klucz mówcy bez tytułu („Pastor Zbyszek Tarkowski” = „Zbyszek Tarkowski”). */
    private static function mowca(string $s): string
    {
        $s = trim(preg_replace('/^(pastor|prezbiter|starszy zboru|starszy|brat|dr)\s+/iu', '', trim($s)));
        return mb_strtolower($s);
    }

    /**
     * @param array $serie  wynik Tresci::serie()
     * @param ?int  $rok    bieżący rok (domyślnie date('Y')); parametr pozwala to przetestować dla innego roku
     * @return array{kafelki: array, dane: array}
     */
    public static function policz(array $serie, ?int $rok = null): array
    {
        $rok = $rok ?? (int)date('Y');
        $nSerii = 0; $nKazan = 0; $sek = 0; $zCzasem = 0; $wideo = 0; $wRoku = 0; $najnowsze = '';
        $mowcy = []; $lataLicz = [];
        foreach ($serie as $s) {
            if (($s['kind'] ?? 'seria') !== 'pojedyncze') $nSerii++;
            foreach ((array)($s['sermons'] ?? []) as $e) {
                $nKazan++;
                if (($e['kind'] ?? '') === 'video') $wideo++;
                $d = (string)($e['date'] ?? '');
                if ($d !== '') {
                    $y = (int)substr($d, 0, 4);
                    $lataLicz[$y] = ($lataLicz[$y] ?? 0) + 1;
                    if ($y === $rok) $wRoku++;
                    if ($d > $najnowsze) $najnowsze = $d;
                }
                $c = self::sekundy((string)($e['dur'] ?? ''));
                if ($c > 0) { $sek += $c; $zCzasem++; }
                $m = self::mowca((string)($e['preacher'] ?? ''));
                if ($m !== '') $mowcy[$m] = true;
            }
        }
        // „od roku”: pierwszy rok, w którym archiwum ma co najmniej 5 kazań (pojedyncze starsze nagrania nie wydłużają „historii”)
        ksort($lataLicz);
        $od = 0;
        foreach ($lataLicz as $y => $n) { if ($n >= 5) { $od = (int)$y; break; } }
        if ($od === 0 && $lataLicz) $od = (int)array_key_first($lataLicz);
        $lat = $od ? max(0, $rok - $od) : 0;
        $godz = (int)round($sek / 3600);

        $k = [];
        $k[] = ['n' => $nSerii, 'wartosc' => self::liczba($nSerii), 'etykieta' => self::pl($nSerii, 'seria nauczania', 'serie nauczania', 'serii nauczania'),
                'tytul' => 'Liczba serii kazań w archiwum (bez zbiorów nauczania bez serii).'];
        $k[] = ['n' => $nKazan, 'wartosc' => self::liczba($nKazan), 'etykieta' => self::pl($nKazan, 'kazanie w archiwum', 'kazania w archiwum', 'kazań w archiwum'),
                'tytul' => 'Kazania widoczne w archiwum (gdy nagrania audio są ukryte — tylko filmy z YouTube), także nauczanie bez serii.'];
        if ($mowcy) $k[] = ['n' => count($mowcy), 'wartosc' => self::liczba(count($mowcy)), 'etykieta' => self::pl(count($mowcy), 'mówca', 'mówców', 'mówców'),
                'tytul' => 'Liczba różnych osób, które głosiły kazania z archiwum.'];
        if ($godz > 0) $k[] = ['n' => $godz, 'wartosc' => self::liczba($godz), 'etykieta' => self::pl($godz, 'godzina nagrań', 'godziny nagrań', 'godzin nagrań'),
                'tytul' => "Suma długości widocznych kazań, dla których znamy czas trwania ($zCzasem z $nKazan)."];
        if ($lat > 0) $k[] = ['n' => $lat, 'wartosc' => self::liczba($lat), 'etykieta' => self::pl($lat, 'rok nauczania', 'lata nauczania', 'lat nauczania') . ' · od ' . $od,
                'tytul' => "Od $od roku archiwum ma regularne nagrania; liczone do bieżącego roku ($rok)."];
        if ($wRoku > 0) $k[] = ['n' => $wRoku, 'wartosc' => self::liczba($wRoku), 'etykieta' => self::pl($wRoku, 'kazanie', 'kazania', 'kazań') . " w $rok roku",
                'tytul' => "Kazania z bieżącego roku ($rok); co roku liczone od nowa."];
        return ['kafelki' => $k, 'dane' => ['serii' => $nSerii, 'kazan' => $nKazan, 'mowcow' => count($mowcy), 'sekund' => $sek, 'godzin' => $godz, 'lat' => $lat,
                'od_roku' => $od, 'rok' => $rok, 'w_roku' => $wRoku, 'wideo' => $wideo, 'najnowsze' => $najnowsze]];
    }

    /* ------------------------------ Spotify ------------------------------ */

    private static function http(string $url, int $timeout = 8): ?string
    {
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 4, CURLOPT_CONNECTTIMEOUT => 4,
                CURLOPT_TIMEOUT => $timeout, CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; SChPulawska-Grav/1.0)', CURLOPT_ENCODING => '', CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_HTTPHEADER => ['Accept-Language: pl']]);
            $body = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ($body !== false && $code === 200) ? (string)$body : null;
        }
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'user_agent' => 'SChPulawska-Grav/1.0', 'header' => "Accept-Language: pl\r\n"]]);
        $b = @file_get_contents($url, false, $ctx);
        return $b === false ? null : $b;
    }

    /** Parsuje kanał RSS podcastu. */
    public static function parsujRss(string $xml): ?array
    {
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string($xml);
        libxml_use_internal_errors($prev);
        if (!$x || !isset($x->channel)) return null;
        $n = 0; $sek = 0; $min = 0; $max = 0;
        foreach ($x->channel->item as $it) {
            $n++;
            $it_ = $it->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
            $sek += self::sekundy((string)$it_->duration);
            $t = strtotime((string)$it->pubDate);
            if ($t && (int)date('Y', $t) >= 2000) { $min = $min ? min($min, $t) : $t; $max = max($max, $t); }
        }
        if ($n === 0) return null;
        return ['odcinkow' => $n, 'sekund' => $sek, 'od_roku' => $min ? (int)date('Y', $min) : 0, 'ostatni' => $max ? date('Y-m-d', $max) : ''];
    }

    /** Ocena z publicznej strony programu na Spotify (jeśli jest): „5 gwiazdek, 2 oceny”. */
    public static function parsujOcene(string $html): ?array
    {
        if (preg_match('/aria-label="([0-9]+(?:[.,][0-9]+)?)\s+gwiazd\w*,\s*(\d+)\s+ocen\w*"/u', $html, $m)
            || preg_match('/aria-label="([0-9]+(?:[.,][0-9]+)?)\s+stars?,\s*(\d+)\s+ratings?"/u', $html, $m)) {
            return ['ocena' => (float)str_replace(',', '.', $m[1]), 'ocen' => (int)$m[2]];
        }
        return null;
    }

    /**
     * @param array $cfg  rss (opcjonalnie), apple_id, spotify_url, wlaczone, cache_godziny
     * @return ?array odcinkow, sekund, od_roku, ostatni, ocena?, ocen?, url
     */
    public static function spotify(array $cfg, string $cacheDir): ?array
    {
        if (isset($cfg['wlaczone']) && !$cfg['wlaczone']) return null;
        $ttl = max(3600, (int)($cfg['cache_godziny'] ?? 24) * 3600);
        if (!is_dir($cacheDir)) @mkdir($cacheDir, 0755, true);
        $file = rtrim($cacheDir, '/') . '/spotify.json';
        $c = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
        $now = time();
        if (is_array($c) && ($now - (int)($c['t'] ?? 0)) < (empty($c['err']) ? $ttl : 1800)) return $c['v'] ?? null;

        $rss = (string)($cfg['rss'] ?? ($c['feed'] ?? ''));
        if ($rss === '' && !empty($cfg['apple_id'])) {
            $j = self::http('https://itunes.apple.com/lookup?id=' . rawurlencode((string)$cfg['apple_id']) . '&country=pl', 6);
            $d = $j ? json_decode($j, true) : null;
            $rss = (string)($d['results'][0]['feedUrl'] ?? '');
        }
        $out = null;
        if ($rss !== '') {
            $xml = self::http($rss, 12);
            $out = $xml ? self::parsujRss($xml) : null;
        }
        if ($out) {
            $out['url'] = (string)($cfg['spotify_url'] ?? '');
            if ($out['url'] !== '') {
                $h = self::http($out['url'], 8);
                $r = $h ? self::parsujOcene($h) : null;
                if ($r && $r['ocen'] > 0) { $out['ocena'] = $r['ocena']; $out['ocen'] = $r['ocen']; }
            }
            @file_put_contents($file, json_encode(['t' => $now, 'feed' => $rss, 'v' => $out], JSON_UNESCAPED_UNICODE));
            return $out;
        }
        // błąd: zostaw ostatnie dobre dane i spróbuj ponownie za 30 min
        $old = is_array($c) ? ($c['v'] ?? null) : null;
        @file_put_contents($file, json_encode(['t' => $now, 'err' => 1, 'feed' => $rss ?: ($c['feed'] ?? ''), 'v' => $old], JSON_UNESCAPED_UNICODE));
        return $old;
    }

    /** Kafelek i linijka o podcaście na podstawie wyniku spotify(). */
    public static function kafelekSpotify(?array $sp): array
    {
        if (!$sp || empty($sp['odcinkow'])) return ['kafelek' => null, 'info' => ''];
        $n = (int)$sp['odcinkow'];
        $k = ['n' => $n, 'wartosc' => self::liczba($n), 'etykieta' => self::pl($n, 'odcinek podcastu', 'odcinki podcastu', 'odcinków podcastu') . ' na Spotify',
              'tytul' => 'Liczba odcinków w publicznym kanale RSS podcastu, odświeżana codziennie.'];
        $info = '';
        if (!empty($sp['ocena']) && !empty($sp['ocen'])) {
            $o = number_format((float)$sp['ocena'], 1, ',', '');
            $info = "Ocena podcastu na Spotify: $o / 5 (" . (int)$sp['ocen'] . ' ' . self::pl((int)$sp['ocen'], 'ocena', 'oceny', 'ocen') . ')';
        }
        return ['kafelek' => $k, 'info' => $info];
    }
}
