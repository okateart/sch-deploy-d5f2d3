<?php
namespace Grav\Plugin\Panel;

use Grav\Theme\Schpulawska\Transkrypcje;
use Grav\Theme\Schpulawska\Tresci;

/**
 * Automatyczne transkrypcje najnowszych kazań z YouTube przez Gemini API (REST)
 * oraz tłumaczenia (domyślnie en + ru; dostępne też uk / be) w formacie user/data/transkrypcje/<vid>.<lang>.json.
 *
 * Konfiguracja i log żyją w user/data/redakcja/ (poza Gitem – nie giną przy deployu i nigdy nie trafiają do repo).
 */
class TranskrypcjeGemini
{
    public const DEFAULT_MODEL = 'gemini-3.5-flash-lite';
    public const MODELE = [
        'gemini-flash-latest' => 'Gemini Flash Latest (automatycznie najnowszy model Flash)',
        'gemini-3.5-flash' => 'Gemini 3.5 Flash',
        'gemini-3.5-flash-lite' => 'Gemini 3.5 Flash Lite (zalecany – szybki, obsługuje linki YouTube)',
        'gemini-pro-latest' => 'Gemini Pro Latest (wyższa jakość, wolniejszy i droższy)',
    ];
    public const TLUMACZENIA = ['en' => 'English (EN)', 'ru' => 'Русский (RU)', 'uk' => 'Українська (UK)', 'be' => 'Беларуская (BE)'];
    /** Domyślne tłumaczenia, gdy w konfiguracji nie zapisano jeszcze listy języków: angielski i rosyjski. */
    public const TLUMACZENIA_DOMYSLNE = ['en', 'ru'];

    private string $redakcjaDir;
    private string $transDir;
    private string $cacheDir;

    public function __construct(string $redakcjaDir, string $transDir, string $cacheDir)
    {
        $this->redakcjaDir = rtrim($redakcjaDir, '/');
        $this->transDir = rtrim($transDir, '/');
        $this->cacheDir = rtrim($cacheDir, '/');
    }

    public static function fromGrav(): self
    {
        $loc = Tresci::grav()['locator'];
        $user = rtrim((string)$loc->findResource('user://', true), '/');
        $cache = rtrim((string)$loc->findResource('cache://', true), '/');
        return new self($user . '/data/redakcja', $user . '/data/transkrypcje', $cache . '/transkrypcje');
    }

    public function configPlik(): string { return $this->redakcjaDir . '/transkrypcje-gemini.json'; }
    public function logPlik(): string { return $this->redakcjaDir . '/transkrypcje-gemini-log.json'; }
    /** Dziennik błędów (dopisywany), user/data/redakcja/transkrypcje-gemini-bledy.log – poza Gitem. */
    public function bledyPlik(): string { return $this->redakcjaDir . '/transkrypcje-gemini-bledy.log'; }

    public function zapiszBlad(string $tekst): void
    {
        if (!is_dir($this->redakcjaDir)) @mkdir($this->redakcjaDir, 0755, true);
        $f = $this->bledyPlik();
        if (is_file($f) && filesize($f) > 512 * 1024) { // nie pozwól dziennikowi rosnąć bez końca
            $tail = (string)@file_get_contents($f, false, null, 256 * 1024);
            @file_put_contents($f, $tail, LOCK_EX);
        }
        @file_put_contents($f, '[' . date('Y-m-d H:i:s') . '] ' . str_replace(["
", "
"], ' ', $tekst) . "
", FILE_APPEND | LOCK_EX);
    }

    /** Ostatnie wpisy dziennika błędów (najnowsze na końcu). */
    public function ostatnieBledy(int $ile = 3): array
    {
        $f = $this->bledyPlik();
        if (!is_file($f)) return [];
        $lines = array_values(array_filter(array_map('trim', explode("
", (string)@file_get_contents($f)))));
        return array_slice($lines, -$ile);
    }
    public function lockPlik(): string { return $this->redakcjaDir . '/transkrypcje-gemini.lock'; }
    public function probyPlik(): string { return $this->redakcjaDir . '/transkrypcje-gemini-proby.json'; }

    /** Nieudane próby tłumaczeń: ["<vid>.<lang>" => ['n' => liczba, 'czas' => unix]]. Po 3 nieudanych próbach CRON pomija dane tłumaczenie. */
    public function wczytajProby(): array
    {
        $f = $this->probyPlik();
        if (!is_file($f)) return [];
        $d = json_decode((string)@file_get_contents($f), true);
        return is_array($d) ? $d : [];
    }

    public function zapiszProbe(string $videoId, string $lang, bool $sukces): void
    {
        $d = $this->wczytajProby();
        $k = $videoId . '.' . $lang;
        if ($sukces) unset($d[$k]);
        else $d[$k] = ['n' => (int)($d[$k]['n'] ?? 0) + 1, 'czas' => time()];
        if (!is_dir($this->redakcjaDir)) @mkdir($this->redakcjaDir, 0755, true);
        @file_put_contents($this->probyPlik(), json_encode($d, JSON_PRETTY_PRINT), LOCK_EX);
    }

    public function pominieteTlumaczenie(string $videoId, string $lang, int $maxProb = 3): bool
    {
        $d = $this->wczytajProby();
        return (int)($d[$videoId . '.' . $lang]['n'] ?? 0) >= $maxProb;
    }


    public function wczytajConfig(): array
    {
        $def = ['api_key' => '', 'model' => self::DEFAULT_MODEL, 'wlaczone' => false, 'tlumacz_jezyki' => self::TLUMACZENIA_DOMYSLNE];
        $f = $this->configPlik();
        if (!is_file($f)) return $def;
        $d = json_decode((string)@file_get_contents($f), true);
        if (!is_array($d)) return $def;
        $model = (string)($d['model'] ?? self::DEFAULT_MODEL);
        if (!isset(self::MODELE[$model])) $model = self::DEFAULT_MODEL;
        $tl = array_key_exists('tlumacz_jezyki', $d) && is_array($d['tlumacz_jezyki'])
            ? array_values(array_intersect(array_keys(self::TLUMACZENIA), array_map('strval', $d['tlumacz_jezyki'])))
            : self::TLUMACZENIA_DOMYSLNE;
        return [
            'api_key' => trim((string)($d['api_key'] ?? '')),
            'model' => $model,
            'wlaczone' => !empty($d['wlaczone']),
            'tlumacz_jezyki' => $tl,
        ];
    }

    public function zapiszConfig(array $cfg): void
    {
        if (!is_dir($this->redakcjaDir)) @mkdir($this->redakcjaDir, 0755, true);
        $model = (string)($cfg['model'] ?? self::DEFAULT_MODEL);
        if (!isset(self::MODELE[$model])) $model = self::DEFAULT_MODEL;
        $tl = array_values(array_intersect(array_keys(self::TLUMACZENIA), array_map('strval', (array)($cfg['tlumacz_jezyki'] ?? []))));
        $save = [
            'api_key' => trim((string)($cfg['api_key'] ?? '')),
            'model' => $model,
            'wlaczone' => !empty($cfg['wlaczone']),
            'tlumacz_jezyki' => $tl,
        ];
        $f = $this->configPlik();
        $tmp = $f . '.tmp.' . getmypid();
        @file_put_contents($tmp, json_encode($save, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @chmod($tmp, 0600);
        @rename($tmp, $f);
    }

    public function kluczApi(?array $cfg = null): string
    {
        $cfg = $cfg ?? $this->wczytajConfig();
        $k = trim((string)($cfg['api_key'] ?? ''));
        if ($k !== '') return $k;
        if (PHP_SAPI === 'cli') {
            $env = getenv('GEMINI_API_KEY');
            if (is_string($env) && trim($env) !== '') return trim($env);
        }
        return '';
    }

    public function wczytajLog(): ?array
    {
        $f = $this->logPlik();
        if (!is_file($f)) return null;
        $d = json_decode((string)@file_get_contents($f), true);
        return is_array($d) ? $d : null;
    }

    public function zapiszLog(array $wpis): void
    {
        if (!is_dir($this->redakcjaDir)) @mkdir($this->redakcjaDir, 0755, true);
        unset($wpis['api_key']);
        $wpis['data'] = date('Y-m-d H:i:s');
        $f = $this->logPlik();
        $tmp = $f . '.tmp.' . getmypid();
        @file_put_contents($tmp, json_encode($wpis, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
        @rename($tmp, $f);
    }

    /** Wszystkie unikalne kazania z YouTube ze wszystkich lokalizacji, posortowane od najnowszej daty. */
    public function wszystkieKazaniaYT(): array
    {
        $loks = [];
        try {
            $loks = (array)Tresci::grav()['config']->get('plugins.panel.lokalizacje', ['/mokotow']);
        } catch (\Throwable $e) {
            $loks = ['/mokotow'];
        }
        $byVid = [];
        foreach ($loks as $route) {
            $key = trim((string)$route, '/');
            if ($key === '') continue;
            foreach (Tresci::odtwarzacz($key) as $it) {
                $vid = (string)($it['video'] ?? '');
                if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $vid)) continue;
                $date = (string)($it['date'] ?? '');
                if (!isset($byVid[$vid]) || strcmp($date, (string)$byVid[$vid]['date']) > 0) {
                    $byVid[$vid] = [
                        'video' => $vid,
                        'title' => (string)($it['title'] ?? ''),
                        'series' => (string)($it['series'] ?? ''),
                        'seriesTitle' => (string)($it['seriesTitle'] ?? ''),
                        'preacher' => (string)($it['preacher'] ?? ''),
                        'date' => $date,
                        'dateText' => (string)($it['dateText'] ?? ''),
                    ];
                }
            }
        }
        $list = array_values($byVid);
        usort($list, fn($a, $b) => strcmp($b['date'], $a['date']) ?: strcmp($b['video'], $a['video']));
        return $list;
    }

    /** Statystyka pokrycia: ile kazań YT ma już transkrypcję PL, a ilu brakuje; dodatkowo liczba tłumaczeń w każdym języku. */
    public function statystyka(): array
    {
        $all = $this->wszystkieKazaniaYT();
        $ma = 0; $brak = 0; $tl = array_fill_keys(array_keys(self::TLUMACZENIA), 0);
        foreach ($all as $k) {
            if (is_file($this->transDir . '/' . $k['video'] . '.pl.json')) {
                $ma++;
                foreach ($tl as $lang => $n) if (is_file($this->transDir . '/' . $k['video'] . '.' . $lang . '.json')) $tl[$lang]++;
            } else $brak++;
        }
        return ['razem' => count($all), 'ma' => $ma, 'brakuje' => $brak, 'tlumaczenia' => $tl];
    }

    /**
     * Brakujące tłumaczenia: kazania z YouTube, które mają już transkrypcję PL, ale nie mają pliku <vid>.<lang>.json
     * dla któregoś z języków $jezyki. Kolejność: od najnowszego kazania, w obrębie kazania wg kolejności $jezyki.
     * Zwraca listę ['video' => ..., 'title' => ..., 'date' => ..., 'lang' => ...].
     */
    public function znajdzBrakujaceTlumaczenia(array $jezyki, int $limit = 50): array
    {
        $jezyki = array_values(array_intersect(array_keys(self::TLUMACZENIA), array_map('strval', $jezyki)));
        $out = [];
        if (!$jezyki) return $out;
        foreach ($this->wszystkieKazaniaYT() as $k) {
            if (!is_file($this->transDir . '/' . $k['video'] . '.pl.json')) continue;
            foreach ($jezyki as $lang) {
                if (is_file($this->transDir . '/' . $k['video'] . '.' . $lang . '.json')) continue;
                $out[] = ['video' => $k['video'], 'title' => $k['title'], 'date' => $k['date'], 'lang' => $lang];
                if (count($out) >= $limit) return $out;
            }
        }
        return $out;
    }

    /** Zwraca do $limit najnowszych kazań z YouTube, dla których brakuje <vid>.pl.json. */
    public function znajdzBrakujace(int $limit = 10): array
    {
        $out = [];
        foreach ($this->wszystkieKazaniaYT() as $k) {
            if (is_file($this->transDir . '/' . $k['video'] . '.pl.json')) continue;
            $out[] = $k;
            if (count($out) >= $limit) break;
        }
        return $out;
    }

    /** Wywołanie z blokadą pliku (lockfile), żeby dwa CRON-y nie pracowały jednocześnie. */
    public function zBlokada(callable $fn)
    {
        if (!is_dir($this->redakcjaDir)) @mkdir($this->redakcjaDir, 0755, true);
        $fh = @fopen($this->lockPlik(), 'c');
        if (!$fh) return ['ok' => false, 'blad' => 'Nie można otworzyć pliku blokady.'];
        if (!flock($fh, LOCK_EX | LOCK_NB)) {
            fclose($fh);
            return ['ok' => false, 'blad' => 'Inne generowanie transkrypcji już trwa – spróbuj za chwilę.'];
        }
        try {
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }

    /**
     * Generuje transkrypcję PL dla filmu YouTube przez Gemini API i zapisuje atomowo user/data/transkrypcje/<vid>.pl.json.
     * Zwraca ['ok' => true, 'video' => ..., 'akapity' => N, 'zdania' => M, 'dlugosc' => float, 'czas_s' => float, 'plik' => ...]
     * albo ['ok' => false, 'video' => ..., 'blad' => ..., 'czas_s' => float].
     */
    public function generujPL(string $videoId, ?string $apiKey = null, ?string $model = null, bool $zapiszLog = true): array
    {
        $t0 = microtime(true);
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId)) {
            return ['ok' => false, 'video' => $videoId, 'blad' => 'Nieprawidłowe ID filmu YouTube.', 'czas_s' => 0.0];
        }
        $cfg = $this->wczytajConfig();
        $key = trim((string)($apiKey ?? $this->kluczApi($cfg)));
        $mod = trim((string)($model ?? $cfg['model'] ?? self::DEFAULT_MODEL)) ?: self::DEFAULT_MODEL;
        if ($key === '') {
            $res = ['ok' => false, 'video' => $videoId, 'blad' => 'Brak klucza API Gemini.', 'czas_s' => 0.0];
            if ($zapiszLog) $this->zapiszLog(['video' => $videoId, 'jezyk' => 'pl', 'status' => 'blad', 'blad' => $res['blad'], 'czas_s' => 0.0, 'zdania' => 0]);
            return $res;
        }

        $prompt = "Przygotuj kompletną, wierną transkrypcję całej mówionej części kazania (nauczania) po polsku z podanego nagrania YouTube.\n"
            . "Zasady:\n"
            . "- Przepisz CAŁĄ wypowiedź mówcy od początku do końca, bez streszczania i bez pomijania fragmentów kazania.\n"
            . "- Jeśli w nagraniu przed kazaniem lub po nim są pieśni uwielbienia, pomiń tekst śpiewanych pieśni, ale zachowaj całą część mówioną (w tym czytanie Biblii, modlitwę i kazanie).\n"
            . "- Podziel tekst na naturalne akapity (zwykle 3–6 zdań na akapit), a każdy akapit na pojedyncze zdania.\n"
            . "- Dla każdego zdania podaj czas rozpoczęcia `t` w sekundach od początku filmu YouTube (liczba, rosnąco, np. 124.5).\n"
            . "- Zadbaj o poprawną polską interpunkcję, wielkie litery i czytelny zapis (usuń jedynie zbędne zająknięcia typu 'yyy').\n"
            . "- W polu `wideo_dlugosc` podaj długość filmu w sekundach.\n"
            . "- Zwróć wyłącznie poprawny JSON zgodny ze schematem.";

        $payload = [
            'contents' => [[
                'parts' => [
                    ['fileData' => ['fileUri' => 'https://www.youtube.com/watch?v=' . $videoId]],
                    ['text' => $prompt],
                ],
            ]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'wideo_dlugosc' => ['type' => 'NUMBER'],
                        'akapity' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'ARRAY',
                                'items' => [
                                    'type' => 'OBJECT',
                                    'properties' => [
                                        't' => ['type' => 'NUMBER'],
                                        's' => ['type' => 'STRING'],
                                    ],
                                    'required' => ['t', 's'],
                                ],
                            ],
                        ],
                    ],
                    'required' => ['akapity'],
                ],
                'temperature' => 0.1,
                'maxOutputTokens' => 65536,
            ],
        ];

        $call = $this->wywolajGemini($mod, $key, $payload, 240);
        $czas = round(microtime(true) - $t0, 2);
        if (!$call['ok']) {
            if ($zapiszLog) $this->zapiszLog(['video' => $videoId, 'jezyk' => 'pl', 'status' => 'blad', 'blad' => $call['blad'], 'czas_s' => $czas, 'zdania' => 0]);
            return ['ok' => false, 'video' => $videoId, 'blad' => $call['blad'], 'czas_s' => $czas];
        }

        $norm = self::normalizujWynik($videoId, 'pl', $call['data'], 'gemini');
        if (!$norm['ok']) {
            if ($zapiszLog) $this->zapiszLog(['video' => $videoId, 'jezyk' => 'pl', 'status' => 'blad', 'blad' => $norm['blad'], 'czas_s' => $czas, 'zdania' => 0]);
            return ['ok' => false, 'video' => $videoId, 'blad' => $norm['blad'], 'czas_s' => $czas];
        }

        $plik = $this->zapiszTranskrypcje($videoId, 'pl', $norm['doc']);
        if ($zapiszLog) {
            $this->zapiszLog([
                'video' => $videoId,
                'jezyk' => 'pl',
                'status' => 'ok',
                'czas_s' => $czas,
                'akapity' => $norm['akapity'],
                'zdania' => $norm['zdania'],
                'dlugosc' => $norm['doc']['dlugosc'],
                'model' => $mod,
            ]);
        }
        return [
            'ok' => true,
            'video' => $videoId,
            'plik' => $plik,
            'akapity' => $norm['akapity'],
            'zdania' => $norm['zdania'],
            'dlugosc' => $norm['doc']['dlugosc'],
            'czas_s' => $czas,
            'finishReason' => $call['finishReason'] ?? '',
        ];
    }

    /** Tłumaczy istniejącą transkrypcję PL (<vid>.pl.json) na język $lang (en / ru / uk / be) z zachowaniem znaczników czasu. */
    public function tlumacz(string $videoId, string $lang, ?string $apiKey = null, ?string $model = null): array
    {
        $t0 = microtime(true);
        if (!preg_match('/^[A-Za-z0-9_-]{11}$/', $videoId) || !isset(self::TLUMACZENIA[$lang])) {
            return ['ok' => false, 'video' => $videoId, 'blad' => 'Nieprawidłowe ID filmu lub język tłumaczenia.'];
        }
        $srcFile = $this->transDir . '/' . $videoId . '.pl.json';
        if (!is_file($srcFile)) {
            return ['ok' => false, 'video' => $videoId, 'blad' => 'Najpierw wygeneruj polską transkrypcję (PL).'];
        }
        $src = json_decode((string)@file_get_contents($srcFile), true);
        if (!is_array($src) || empty($src['akapity'])) {
            return ['ok' => false, 'video' => $videoId, 'blad' => 'Polski plik transkrypcji jest pusty lub uszkodzony.'];
        }
        $cfg = $this->wczytajConfig();
        $key = trim((string)($apiKey ?? $this->kluczApi($cfg)));
        $mod = trim((string)($model ?? $cfg['model'] ?? self::DEFAULT_MODEL)) ?: self::DEFAULT_MODEL;
        if ($key === '') return ['ok' => false, 'video' => $videoId, 'blad' => 'Brak klucza API Gemini.'];

        $nazwaJez = ['en' => 'angielski (English)', 'ru' => 'rosyjski (Русский)', 'uk' => 'ukraiński (Українська)', 'be' => 'białoruski (Беларуская)'][$lang];
        // Ponumerowane zdania: model zwraca tłumaczenie z tym samym numerem i, więc wynik zawsze da się złożyć
        // w dokładnie tę samą strukturę akapitów i z tymi samymi czasami co PL.
        $srcAk = [];
        $wej = [];
        $nr = 0;
        foreach ($src['akapity'] as $ak) {
            $row = [];
            foreach ((array)$ak as $z) {
                $txt = trim((string)($z[1] ?? ''));
                if ($txt === '') continue;
                $nr++;
                $row[] = [(float)($z[0] ?? 0), $txt];
                $wej[] = ['i' => $nr, 's' => $txt];
            }
            if ($row) $srcAk[] = $row;
        }
        $ile = count($wej);
        $prompt = "Przetłumacz poniższe ponumerowane zdania transkrypcji kazania z języka polskiego na język {$nazwaJez}.\n"
            . "Zasady:\n"
            . "- Zwróć DOKŁADNIE {$ile} pozycji: dla każdego numeru i od 1 do {$ile} jedno tłumaczenie s tego zdania.\n"
            . "- Nie łącz, nie dziel, nie pomijaj i nie dodawaj zdań – każde zdanie tłumacz osobno, zachowując jego numer i.\n"
            . "- Jeśli zdanie jest urwane lub jest fragmentem, przetłumacz je jako fragment.\n"
            . "- Tłumacz naturalnie, z szacunkiem dla terminologii biblijnej i teologicznej.\n"
            . "- Zwróć wyłącznie JSON zgodny ze schematem.\n\n"
            . json_encode(['zdania' => $wej], JSON_UNESCAPED_UNICODE);

        $payload = [
            'contents' => [['parts' => [['text' => $prompt]]]],
            'generationConfig' => [
                'responseMimeType' => 'application/json',
                'responseSchema' => [
                    'type' => 'OBJECT',
                    'properties' => [
                        'zdania' => [
                            'type' => 'ARRAY',
                            'items' => [
                                'type' => 'OBJECT',
                                'properties' => ['i' => ['type' => 'INTEGER'], 's' => ['type' => 'STRING']],
                                'required' => ['i', 's'],
                            ],
                        ],
                    ],
                    'required' => ['zdania'],
                ],
                'temperature' => 0.1,
                'maxOutputTokens' => 65536,
            ],
        ];
        $norm = ['ok' => false, 'blad' => ''];
        $call = ['ok' => false, 'blad' => ''];
        for ($proba = 1; $proba <= 2; $proba++) {
            $call = $this->wywolajGemini($mod, $key, $payload, 240);
            if (!$call['ok']) { $norm = ['ok' => false, 'blad' => $call['blad']]; break; }
            $norm = self::zlozTlumaczenie($videoId, $lang, $src, $srcAk, $call['data']);
            if ($norm['ok'] || !str_contains((string)$norm['blad'], 'inną strukturę')) break;
        }
        $czas = round(microtime(true) - $t0, 2);
        if (!$norm['ok']) return ['ok' => false, 'video' => $videoId, 'jezyk' => $lang, 'blad' => $norm['blad'], 'czas_s' => $czas];
        $plik = $this->zapiszTranskrypcje($videoId, $lang, $norm['doc']);
        return ['ok' => true, 'video' => $videoId, 'jezyk' => $lang, 'plik' => $plik, 'akapity' => $norm['akapity'], 'zdania' => $norm['zdania'], 'czas_s' => $czas];
    }

    /** Wywołanie REST API Gemini z kluczem wyłącznie w nagłówku x-goog-api-key. */
    private function wywolajGemini(string $model, string $apiKey, array $payload, int $timeout = 240): array
    {
        if (!function_exists('curl_init')) return ['ok' => false, 'blad' => 'Brak rozszerzenia PHP cURL na serwerze.'];
        $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent';
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $apiKey,
            ],
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if (($code === 503 || $code === 429) && $body !== false) {
            sleep(3);
            $body = curl_exec($ch);
            $err = curl_error($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        }
        curl_close($ch);

        if ($body === false) return ['ok' => false, 'blad' => 'Błąd połączenia z Gemini API: ' . $err];
        $json = json_decode((string)$body, true);
        if ($code !== 200 || !is_array($json)) {
            $msg = is_array($json) ? (string)($json['error']['message'] ?? '') : '';
            return ['ok' => false, 'blad' => 'Gemini API HTTP ' . $code . ($msg !== '' ? ': ' . mb_substr($msg, 0, 220) : '')];
        }
        $cand = $json['candidates'][0] ?? null;
        if (!is_array($cand)) {
            $blk = (string)($json['promptFeedback']['blockReason'] ?? 'brak odpowiedzi');
            return ['ok' => false, 'blad' => 'Gemini nie zwrócił odpowiedzi (' . $blk . ').'];
        }
        $txt = '';
        foreach ((array)($cand['content']['parts'] ?? []) as $part) {
            if (isset($part['text']) && is_string($part['text'])) $txt .= $part['text'];
        }
        $txt = trim($txt);
        if (str_starts_with($txt, '```')) {
            $txt = preg_replace('/^```(?:json)?\s*|\s*```$/s', '', $txt) ?? $txt;
        }
        $parsed = json_decode($txt, true);
        if (!is_array($parsed)) {
            return ['ok' => false, 'blad' => 'Gemini zwrócił niepoprawny JSON (finishReason=' . (string)($cand['finishReason'] ?? '?') . ').'];
        }
        return ['ok' => true, 'data' => $parsed, 'finishReason' => (string)($cand['finishReason'] ?? '')];
    }

    /** Konwertuje liczbę albo zapis „MM:SS” / „H:MM:SS” na sekundy (float >= 0). */
    public static function sekundy($v): float
    {
        if (is_int($v) || is_float($v)) return max(0.0, round((float)$v, 1));
        $s = trim((string)$v);
        if ($s === '') return 0.0;
        if (is_numeric(str_replace(',', '.', $s))) return max(0.0, round((float)str_replace(',', '.', $s), 1));
        if (preg_match('/^(?:(\d+):)?(\d{1,2}):(\d{1,2}(?:[.,]\d+)?)$/', $s, $m)) {
            $h = $m[1] !== '' ? (int)$m[1] : 0;
            $min = (int)$m[2];
            $sec = (float)str_replace(',', '.', $m[3]);
            return max(0.0, round($h * 3600 + $min * 60 + $sec, 1));
        }
        return 0.0;
    }

    /**
     * Tłumaczenie ma mieć dokładnie te same akapity i zdania co PL – wtedy przepisuje czasy `t` z PL (1:1),
     * żeby kliknięcie w zdanie przewijało w to samo miejsce. Przy innej strukturze odrzuca wynik – kolejne
     * uruchomienie CRON spróbuje ponownie (przesunięte czasy przewijałyby w złe miejsce nagrania).
     */
    /** Składa tłumaczenie ponumerowanych zdań w strukturę PL (te same akapity i czasy). Brakujące numery = błąd struktury. */
    public static function zlozTlumaczenie(string $videoId, string $lang, array $src, array $srcAk, array $data): array
    {
        $out = $data['zdania'] ?? null;
        if (!is_array($out)) return ['ok' => false, 'blad' => 'Brak zdań w odpowiedzi Gemini (tłumaczenie).'];
        $map = [];
        foreach ($out as $z) {
            if (!is_array($z)) continue;
            $i = (int)($z['i'] ?? 0);
            $txt = trim(preg_replace('/\s+/u', ' ', (string)($z['s'] ?? '')) ?? '');
            if ($i > 0 && $txt !== '' && !isset($map[$i])) $map[$i] = $txt;
        }
        $ile = array_sum(array_map('count', $srcAk));
        $brak = [];
        for ($i = 1; $i <= $ile; $i++) if (!isset($map[$i])) $brak[] = $i;
        if ($brak) {
            return ['ok' => false, 'blad' => 'Tłumaczenie ma inną strukturę niż PL (brak ' . count($brak) . ' z ' . $ile . ' zdań) – pominięte, ponowna próba przy kolejnym uruchomieniu.'];
        }
        $akapity = [];
        $n = 0;
        $lastT = 0.0;
        foreach ($srcAk as $ak) {
            $row = [];
            foreach ($ak as $z) {
                $n++;
                $row[] = [(float)$z[0], $map[$n]];
                $lastT = (float)$z[0];
            }
            $akapity[] = $row;
        }
        $doc = [
            'v' => $videoId,
            'jezyk' => $lang,
            'zrodlo' => 'gemini',
            'automatyczna' => true,
            'dlugosc' => (float)($src['dlugosc'] ?? $lastT),
            'wideo_dlugosc' => (float)($src['wideo_dlugosc'] ?? $src['dlugosc'] ?? $lastT),
            'akapity' => $akapity,
        ];
        return ['ok' => true, 'doc' => $doc, 'akapity' => count($akapity), 'zdania' => $n];
    }

    public static function wyrownajCzasy(array $src, array $norm): array
    {
        $srcAk = array_values(array_filter((array)($src['akapity'] ?? []), fn($a) => is_array($a) && $a));
        $dstAk = $norm['doc']['akapity'];
        $srcN = array_sum(array_map('count', $srcAk));
        $dstN = (int)$norm['zdania'];
        $same = count($srcAk) === count($dstAk);
        if ($same) foreach ($srcAk as $i => $a) if (count($a) !== count($dstAk[$i])) { $same = false; break; }
        if ($same) {
            foreach ($srcAk as $i => $a) {
                $a = array_values($a);
                foreach ($a as $j => $z) $dstAk[$i][$j][0] = (float)$z[0];
            }
            $norm['doc']['akapity'] = $dstAk;
            $norm['doc']['dlugosc'] = (float)($src['dlugosc'] ?? $norm['doc']['dlugosc']);
            $norm['wyrownane'] = true;
            return $norm;
        }
        return ['ok' => false, 'blad' => 'Tłumaczenie ma inną strukturę niż PL (' . $dstN . ' zdań zamiast ' . $srcN . ') – pominięte, ponowna próba przy kolejnym uruchomieniu.'];
    }

    /** Waliduje i normalizuje odpowiedź Gemini do dokładnego schematu Transkrypcje (<vid>.<lang>.json). */
    public static function normalizujWynik(string $videoId, string $lang, array $data, string $zrodlo = 'gemini', float $wideoDl = 0.0): array
    {
        $rawAk = $data['akapity'] ?? null;
        if (!is_array($rawAk) || !$rawAk) return ['ok' => false, 'blad' => 'Brak akapitów w odpowiedzi Gemini.'];
        $akapity = [];
        $zdania = 0;
        $lastT = 0.0;
        foreach ($rawAk as $ak) {
            if (!is_array($ak)) continue;
            $row = [];
            foreach ($ak as $z) {
                if (!is_array($z)) continue;
                $tRaw = array_key_exists('t', $z) ? $z['t'] : ($z[0] ?? 0);
                $sRaw = array_key_exists('s', $z) ? $z['s'] : ($z[1] ?? '');
                $txt = trim(preg_replace('/\s+/u', ' ', (string)$sRaw) ?? (string)$sRaw);
                if ($txt === '') continue;
                $t = self::sekundy($tRaw);
                if ($t < $lastT) $t = $lastT;
                $lastT = $t;
                $row[] = [$t, $txt];
                $zdania++;
            }
            if ($row) $akapity[] = $row;
        }
        if ($zdania < 5) return ['ok' => false, 'blad' => 'Zbyt krótka transkrypcja (' . $zdania . ' zdań).'];
        $wd = $wideoDl > 0 ? $wideoDl : self::sekundy($data['wideo_dlugosc'] ?? 0);
        if ($wd < $lastT) $wd = $lastT;
        $doc = [
            'v' => $videoId,
            'jezyk' => $lang,
            'zrodlo' => $zrodlo,
            'automatyczna' => true,
            'dlugosc' => round($lastT, 1),
            'wideo_dlugosc' => round($wd, 1),
            'akapity' => $akapity,
        ];
        return ['ok' => true, 'doc' => $doc, 'akapity' => count($akapity), 'zdania' => $zdania];
    }

    /** Atomowy zapis pliku transkrypcji + wyczyszczenie cache indeksu wyszukiwania. */
    public function zapiszTranskrypcje(string $videoId, string $lang, array $doc): string
    {
        if (!is_dir($this->transDir)) @mkdir($this->transDir, 0755, true);
        $plik = $this->transDir . '/' . $videoId . '.' . $lang . '.json';
        $tmp = $plik . '.tmp.' . getmypid();
        @file_put_contents($tmp, json_encode($doc, JSON_UNESCAPED_UNICODE));
        @rename($tmp, $plik);
        $szukajCache = $this->cacheDir . '/szukaj.php';
        if (is_file($szukajCache)) @unlink($szukajCache);
        return $plik;
    }
}
