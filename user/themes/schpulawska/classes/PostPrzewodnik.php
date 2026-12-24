<?php
namespace Grav\Theme\Schpulawska;

use Grav\Common\Page\Interfaces\PageInterface;

/**
 * Pomocnik podstrony „Post 2027 – DROGOWSKAZ” (/post i /post/dzien-1..11):
 * - lista dni z datami i stanem odblokowania (północ Europe/Warsaw lub ręczne odblokowanie w panelu),
 * - mapowanie polskich odnośników biblijnych na linki do Biblii SNP na bible.com (wersja 2095),
 * - bezpieczne formatowanie prostego Markdownu (wskazówki, zakończenie).
 */
class PostPrzewodnik
{
    private const BIBLE_VERSION = 2095;

    private const BOOKS = [
        // Stary Testament (częstsze)
        'księga rodzaju' => 'GEN', 'rodzaju' => 'GEN', 'rdz' => 'GEN',
        'księga wyjścia' => 'EXO', 'wyjścia' => 'EXO', 'wj' => 'EXO',
        'księga nehemiasza' => 'NEH', 'nehemiasza' => 'NEH', 'ne' => 'NEH', 'neh' => 'NEH',
        'księga estery' => 'EST', 'estery' => 'EST', 'est' => 'EST',
        'księga psalmów' => 'PSA', 'psalm' => 'PSA', 'ps' => 'PSA',
        'księga przysłów' => 'PRO', 'przysłów' => 'PRO', 'prz' => 'PRO',
        'księga izajasza' => 'ISA', 'izajasza' => 'ISA', 'iz' => 'ISA',
        'księga jeremiasza' => 'JER', 'jeremiasza' => 'JER', 'jr' => 'JER',
        'księga daniela' => 'DAN', 'daniela' => 'DAN', 'dn' => 'DAN',
        // Nowy Testament
        'ewangelia mateusza' => 'MAT', 'ewangelia wg św. mateusza' => 'MAT', 'mateusza' => 'MAT', 'mt' => 'MAT',
        'ewangelia marka' => 'MRK', 'ewangelia wg św. marka' => 'MRK', 'marka' => 'MRK', 'mk' => 'MRK',
        'ewangelia łukasza' => 'LUK', 'ewangelia wg św. łukasza' => 'LUK', 'łukasza' => 'LUK', 'łk' => 'LUK',
        'ewangelia jana' => 'JHN', 'ewangelia wg św. jana' => 'JHN', 'jana' => 'JHN', 'j' => 'JHN',
        'dzieje apostolskie' => 'ACT', 'dzieje' => 'ACT', 'dz' => 'ACT',
        'list do rzymian' => 'ROM', 'rzymian' => 'ROM', 'rz' => 'ROM',
        '1 list do koryntian' => '1CO', '1 koryntian' => '1CO', '1 kor' => '1CO', '1kor' => '1CO',
        '2 list do koryntian' => '2CO', '2 koryntian' => '2CO', '2 kor' => '2CO', '2kor' => '2CO',
        'list do galacjan' => 'GAL', 'list do galatów' => 'GAL', 'galacjan' => 'GAL', 'ga' => 'GAL',
        'list do efezjan' => 'EPH', 'efezjan' => 'EPH', 'ef' => 'EPH',
        'list do filipian' => 'PHP', 'filipian' => 'PHP', 'flp' => 'PHP',
        'list do kolosan' => 'COL', 'kolosan' => 'COL', 'kol' => 'COL',
        '1 list do tesaloniczan' => '1TH', '1 tesaloniczan' => '1TH', '1 tes' => '1TH',
        '2 list do tesaloniczan' => '2TH', '2 tesaloniczan' => '2TH', '2 tes' => '2TH',
        '1 list do tymoteusza' => '1TI', '1 tymoteusza' => '1TI', '1 tm' => '1TI', '1tm' => '1TI',
        '2 list do tymoteusza' => '2TI', '2 tymoteusza' => '2TI', '2 tm' => '2TI', '2tm' => '2TI',
        'list do tytusa' => 'TIT', 'tytusa' => 'TIT', 'tt' => 'TIT',
        'list do filemona' => 'PHM', 'filemona' => 'PHM', 'flm' => 'PHM',
        'list do hebrajczyków' => 'HEB', 'hebrajczyków' => 'HEB', 'hbr' => 'HEB',
        'list jakuba' => 'JAS', 'jakuba' => 'JAS', 'jk' => 'JAS',
        '1 list piotra' => '1PE', '1 list św. piotra' => '1PE', '1 piotra' => '1PE', '1 p' => '1PE', '1p' => '1PE',
        '2 list piotra' => '2PE', '2 list św. piotra' => '2PE', '2 piotra' => '2PE', '2 p' => '2PE', '2p' => '2PE',
        '1 list jana' => '1JN', '1 jana' => '1JN', '1 j' => '1JN',
        '2 list jana' => '2JN', '2 jana' => '2JN', '2 j' => '2JN',
        '3 list jana' => '3JN', '3 jana' => '3JN', '3 j' => '3JN',
        'list judy' => 'JUD', 'judy' => 'JUD', 'jud' => 'JUD',
        'objawienie jana' => 'REV', 'apokalipsa' => 'REV', 'apokalipsa św. jana' => 'REV', 'obj' => 'REV', 'ap' => 'REV',
    ];

    private const MONTHS_GEN = [
        1 => 'stycznia', 2 => 'lutego', 3 => 'marca', 4 => 'kwietnia',
        5 => 'maja', 6 => 'czerwca', 7 => 'lipca', 8 => 'sierpnia',
        9 => 'września', 10 => 'października', 11 => 'listopada', 12 => 'grudnia',
    ];

    private const MONTHS_SHORT = [
        1 => 'sty', 2 => 'lut', 3 => 'mar', 4 => 'kwi',
        5 => 'maj', 6 => 'cze', 7 => 'lip', 8 => 'sie',
        9 => 'wrz', 10 => 'paź', 11 => 'lis', 12 => 'gru',
    ];

    private const WEEKDAYS = [
        1 => 'poniedziałek', 2 => 'wtorek', 3 => 'środa', 4 => 'czwartek',
        5 => 'piątek', 6 => 'sobota', 7 => 'niedziela',
    ];

    public static function dzisWarszawa(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Warsaw')))->format('Y-m-d');
    }

    public static function normalizeDate($val): string
    {
        if ($val instanceof \DateTimeInterface) return $val->format('Y-m-d');
        if (is_int($val) || (is_string($val) && preg_match('/^\d{9,11}$/', trim($val)))) {
            return gmdate('Y-m-d', (int)$val);
        }
        $s = trim((string)$val);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m)) return $m[1];
        return $s;
    }

    public static function formatDatePl($iso): array
    {
        $iso = self::normalizeDate($iso);
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $iso, $m)) {
            return ['day' => '', 'month_gen' => '', 'month_short' => '', 'day_month' => $iso, 'full' => $iso, 'weekday' => ''];
        }
        $y = (int)$m[1]; $mo = (int)$m[2]; $d = (int)$m[3];
        $dt = new \DateTimeImmutable(sprintf('%04d-%02d-%02d', $y, $mo, $d), new \DateTimeZone('Europe/Warsaw'));
        $wd = self::WEEKDAYS[(int)$dt->format('N')] ?? '';
        $mg = self::MONTHS_GEN[$mo] ?? '';
        $ms = self::MONTHS_SHORT[$mo] ?? '';
        return [
            'day' => (string)$d,
            'month_gen' => $mg,
            'month_short' => $ms,
            'day_month' => $d . ' ' . $mg,
            'full' => $d . ' ' . $mg . ' ' . $y,
            'weekday' => $wd,
        ];
    }

    /** Zamienia polski odnośnik biblijny (np. „Ewangelia Mateusza 4:18–19”) na URL Biblii SNP (wersja 2095). */
    public static function bibleUrl(string $ref): ?string
    {
        $s = trim(str_replace(['–', '—', '−', ','], ['-', '-', '-', ':'], $ref));
        $s = rtrim($s, '.;');
        if (!preg_match('/^(.+?)\s+(\d+)(?::(\d+(?:-\d+)?))?$/u', $s, $m)) {
            return null;
        }
        $bookRaw = mb_strtolower(preg_replace('/\s+/u', ' ', trim($m[1])), 'UTF-8');
        $bookRaw = rtrim($bookRaw, '.');
        $usfm = self::BOOKS[$bookRaw] ?? null;
        if (!$usfm) return null;
        $ch = $m[2];
        $vs = $m[3] ?? '';
        $target = $vs !== '' ? ($usfm . '.' . $ch . '.' . $vs) : ($usfm . '.' . $ch);
        return 'https://www.bible.com/pl/bible/' . self::BIBLE_VERSION . '/' . $target;
    }

    /** Dzieli listę odnośników rozdzielonych średnikiem na tablicę [['label' => ..., 'url' => ...], ...]. */
    public static function parseRefs(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\s*;\s*/u', trim($raw)) as $part) {
            $label = trim(rtrim($part, '.'));
            if ($label === '') continue;
            $out[] = ['label' => $label, 'url' => self::bibleUrl($label)];
        }
        return $out;
    }

    /** Zwraca posortowaną listę dni postu pod stroną /post. */
    public static function dni(?PageInterface $postPage): array
    {
        if (!$postPage) return [];
        $ph = (array)$postPage->header();
        $unlockAll = !empty($ph['odblokuj_wszystkie']);
        $today = self::dzisWarszawa();
        $items = [];
        foreach ($postPage->children() as $ch) {
            if ($ch->template() !== 'post-dzien') continue;
            $h = (array)$ch->header();
            $num = (int)($h['dzien'] ?? 0);
            if ($num <= 0 && preg_match('/(\d+)/', $ch->slug(), $m)) $num = (int)$m[1];
            $iso = self::normalizeDate($h['data'] ?? '');
            $df = self::formatDatePl($iso);
            $wczesniej = !empty($h['otworz_wczesniej']);
            $isUnlocked = $unlockAll || $wczesniej || $iso === '' || $iso <= $today;
            $isToday = ($iso !== '' && $iso === $today);
            $ref = trim((string)($h['przeczytaj'] ?? ''));
            $items[] = [
                'dzien' => $num,
                'slug' => $ch->slug(),
                'url' => $ch->url(),
                'data' => $iso,
                'data_pl' => $df,
                'tytul' => trim((string)($h['tytul_dnia'] ?? $ch->title())),
                'przeczytaj' => $ref,
                'przeczytaj_url' => self::bibleUrl($ref),
                'odblokowany' => $isUnlocked,
                'wczesniej' => $wczesniej,
                'dzis' => $isToday,
                'page' => $ch,
            ];
        }
        usort($items, fn($a, $b) => $a['dzien'] <=> $b['dzien']);
        return $items;
    }

    /** Prosty, bezpieczny renderer Markdownu dla pól wieloakapitowych (wskazówki, zakończenie). */
    public static function markdownHtml(string $md): string
    {
        $md = str_replace(["\r\n", "\r"], "\n", trim($md));
        if ($md === '') return '';
        $blocks = preg_split('/\n{2,}/', $md);
        $out = [];
        foreach ($blocks as $b) {
            $b = trim($b);
            if ($b === '') continue;
            if (preg_match('/^####\s+(.+)$/u', $b, $m)) {
                $out[] = '<h4>' . self::inlineMd($m[1]) . '</h4>';
            } elseif (preg_match('/^###\s+(.+)$/u', $b, $m)) {
                $out[] = '<h3>' . self::inlineMd($m[1]) . '</h3>';
            } elseif (preg_match('/^[-*•]\s+/u', $b)) {
                $lis = [];
                foreach (explode("\n", $b) as $line) {
                    $line = trim($line);
                    if ($line === '') continue;
                    $line = preg_replace('/^[-*•]\s+/u', '', $line);
                    $lis[] = '<li>' . self::inlineMd($line) . '</li>';
                }
                $out[] = '<ul>' . implode('', $lis) . '</ul>';
            } else {
                $out[] = '<p>' . nl2br(self::inlineMd($b), false) . '</p>';
            }
        }
        return implode("\n", $out);
    }

    private static function inlineMd(string $s): string
    {
        $e = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $e = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', $e);
        $e = preg_replace('/\*(.+?)\*/u', '<em>$1</em>', $e);
        return $e;
    }
}
