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

    private static function czas(int $s): string
    {
        $h = intdiv($s, 3600); $m = intdiv($s % 3600, 60);
        return $h > 0 ? sprintf('%d:%02d h', $h, $m) : $m . ' min';
    }

    private static function dec(float $x): string { return rtrim(rtrim(number_format($x, 1, ',', ''), '0'), ','); }

    /**
     * Fakty do rotujących slajdów baneru Nauczania. Każdy fakt jest liczony tylko z widocznych kazań wideo
     * (te same dane co reszta strony), więc nic nie jest wpisane na stałe. Fakt, którego nie da się policzyć, jest pomijany.
     * Zwraca listę ['id','eyebrow','big','unit','sub','seria'?,'btn'?] (bez okładek i kolorów – dobiera je szablon/funkcja).
     *
     * @param array   $serie      wynik Tresci::serie()
     * @param ?int    $rok        bieżący rok (domyślnie date('Y'))
     * @param ?string $pominSerie id serii, która jest już pokazana na pierwszym slajdzie (nie powtarzamy jej jako „najnowszej”)
     */
    public static function fakty(array $serie, ?int $rok = null, ?string $pominSerie = null): array
    {
        $rok = $rok ?? (int)date('Y');
        $nSerii = 0; $nKazan = 0; $sek = 0; $zCzasem = 0; $min = null; $max = null;
        $lata = []; $mow = []; $nazwy = []; $naj = null; $najn = null;
        foreach ($serie as $s) {
            $wid = array_values(array_filter((array)($s['sermons'] ?? []), fn($e) => ($e['kind'] ?? '') === 'video'));
            if (!$wid) continue;
            $jestSeria = ($s['kind'] ?? 'seria') !== 'pojedyncze';
            if ($jestSeria) {
                $nSerii++;
                $ile = count($wid);
                $last = ''; foreach ($wid as $e) if ((string)($e['date'] ?? '') > $last) $last = (string)$e['date'];
                if (!$naj || $ile > $naj['n'] || ($ile === $naj['n'] && $last > $naj['last'])) $naj = ['s' => $s, 'n' => $ile, 'last' => $last];
                if ($last !== '' && (!$najn || $last > $najn['last'])) $najn = ['s' => $s, 'last' => $last];
            }
            foreach ($wid as $e) {
                $nKazan++;
                $d = (string)($e['date'] ?? '');
                if ($d !== '') { $y = (int)substr($d, 0, 4); $lata[$y] = ($lata[$y] ?? 0) + 1; }
                $c = self::sekundy((string)($e['dur'] ?? ''));
                if ($c > 0) { $sek += $c; $zCzasem++; $min = $min === null ? $c : min($min, $c); $max = $max === null ? $c : max($max, $c); }
                $raw = trim((string)($e['preacher'] ?? ''));
                if ($raw !== '') {
                    $k = self::mowca($raw);
                    $mow[$k] = ($mow[$k] ?? 0) + 1;
                    $nazwy[$k][$raw] = ($nazwy[$k][$raw] ?? 0) + 1;
                }
            }
        }
        if ($nKazan === 0) return [];
        $nazwa = function (string $k) use ($nazwy): string { $a = $nazwy[$k]; arsort($a); return (string)array_key_first($a); };
        $f = [];
        $baza = ['btn' => ['Przeglądaj serie', '#serie']];

        if ($nSerii > 0) $f[] = ['id' => 'serie', 'eyebrow' => 'Biblioteka nauczania', 'big' => self::liczba($nSerii),
            'unit' => self::pl($nSerii, 'seria nauczania', 'serie nauczania', 'serii nauczania'),
            'sub' => self::liczba($nKazan) . ' ' . self::pl($nKazan, 'kazanie', 'kazania', 'kazań') . ' do obejrzenia – szukaj po tytule, mówcy albo fragmencie Biblii.'] + $baza;

        if ($naj && $naj['n'] > 1) $f[] = ['id' => 'najdluzsza', 'eyebrow' => 'Najdłuższa seria', 'big' => self::liczba($naj['n']),
            'unit' => self::pl($naj['n'], 'kazanie', 'kazania', 'kazań') . ' w serii',
            'sub' => '„' . $naj['s']['title'] . '” to największa seria w archiwum.', 'seria' => $naj['s']['id'], 'btn' => ['Zobacz serię', null]];

        if ($mow) {
            arsort($mow);
            $k1 = (string)array_key_first($mow); $n1 = $mow[$k1];
            $f[] = ['id' => 'mowca', 'eyebrow' => 'Najczęstszy mówca', 'big' => $nazwa($k1), 'unit' => '',
                    'sub' => self::liczba($n1) . ' ' . self::pl($n1, 'kazanie', 'kazania', 'kazań') . ' – to ' . round($n1 / $nKazan * 100) . '% wszystkich kazań w archiwum.'] + $baza;
            $top = array_slice(array_keys($mow), 0, 3);
            $im = array_map(fn($k) => $nazwa($k), $top);
            $lm = count($mow);
            $f[] = ['id' => 'mowcy', 'eyebrow' => 'Mówcy', 'big' => self::liczba($lm), 'unit' => self::pl($lm, 'mówca', 'mówców', 'mówców'),
                    'sub' => 'Tyle różnych osób głosiło w archiwum. Najwięcej kazań wygłosili: ' . (count($im) > 1 ? implode(', ', array_slice($im, 0, -1)) . ' i ' . end($im) : $im[0]) . '.'] + $baza;
        }

        if ($sek >= 3600) {
            $g = (int)round($sek / 3600);
            $f[] = ['id' => 'godziny', 'eyebrow' => 'Czas nagrań', 'big' => self::liczba($g), 'unit' => self::pl($g, 'godzina nagrań', 'godziny nagrań', 'godzin nagrań'),
                    'sub' => 'To ok. ' . self::dec($sek / 86400) . ' doby nieprzerwanego słuchania (z ' . $zCzasem . ' ' . self::pl($zCzasem, 'kazania', 'kazań', 'kazań') . ', dla których znamy długość).'] + $baza;
        }

        if ($zCzasem > 0) {
            $sr = (int)round($sek / $zCzasem / 60);
            $f[] = ['id' => 'srednia', 'eyebrow' => 'Przeciętne kazanie', 'big' => (string)$sr, 'unit' => 'min',
                    'sub' => 'Tyle trwa średnie kazanie. Najkrótsze: ' . self::czas((int)$min) . ', najdłuższe: ' . self::czas((int)$max) . '.'] + $baza;
        }

        if (($lata[$rok] ?? 0) > 0) {
            $w = $lata[$rok]; $p = $lata[$rok - 1] ?? 0;
            $f[] = ['id' => 'rok', 'eyebrow' => 'W tym roku', 'big' => self::liczba($w), 'unit' => self::pl($w, 'kazanie', 'kazania', 'kazań') . " w $rok roku",
                    'sub' => $p > 0 ? 'W ' . ($rok - 1) . ' roku było ich ' . $p . '.' : 'Liczone od początku bieżącego roku.'] + $baza;
        }

        if ($lata) {
            $ymax = null; foreach ($lata as $y => $n) if ($ymax === null || $n > $lata[$ymax] || ($n === $lata[$ymax] && $y > $ymax)) $ymax = $y;
            $f[] = ['id' => 'najlepszy-rok', 'eyebrow' => 'Najbardziej pracowity rok', 'big' => (string)$ymax, 'unit' => '',
                    'sub' => self::liczba($lata[$ymax]) . ' ' . self::pl($lata[$ymax], 'kazanie', 'kazania', 'kazań') . ' w jednym roku – najwięcej w całym archiwum.'] + $baza;
        }

        // „Najnowsza seria” tylko gdy to naprawdę seria z najnowszym kazaniem; gdy pokazuje ją już pierwszy slajd – nie powtarzamy (i nie podstawiamy innej)
        if ($najn && $najn['s']['id'] !== $pominSerie) {
            $ostE = null; foreach ((array)$najn['s']['sermons'] as $e) if (($e['kind'] ?? '') === 'video' && (!$ostE || (string)$e['date'] > (string)$ostE['date'])) $ostE = $e;
            if (!$ostE || ($ostE['dateText'] ?? '') === '') $najn = null;
        }
        if ($najn && $najn['s']['id'] !== $pominSerie) {
            $f[] = ['id' => 'najnowsza', 'eyebrow' => 'Najnowsza seria', 'big' => $najn['s']['title'], 'unit' => '',
                    'sub' => 'Ostatnie kazanie: ' . ($ostE['dateText'] ?? '') . (($ostE['preacher'] ?? '') !== '' ? ' · ' . $ostE['preacher'] : '') . '.', 'seria' => $najn['s']['id'], 'btn' => ['Zobacz serię', null]];
        }
        return $f;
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

        $old = is_array($c) ? ($c['v'] ?? null) : null;
        $fh = @fopen(rtrim($cacheDir, '/') . '/.lock-spotify', 'c');
        if ($fh && !flock($fh, LOCK_EX | LOCK_NB)) { fclose($fh); return $old; }
        try {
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
        @file_put_contents($file, json_encode(['t' => $now, 'err' => 1, 'feed' => $rss ?: ($c['feed'] ?? ''), 'v' => $old], JSON_UNESCAPED_UNICODE));
        return $old;
        } finally { if ($fh) { flock($fh, LOCK_UN); fclose($fh); } }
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
