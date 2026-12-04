<?php
namespace Grav\Theme\Schpulawska;

/**
 * Słowniki i normalizacja pól wielokrotnego wyboru (małe grupy, wydarzenia).
 * Wartości w plikach trzymamy jako listy; na stronie łączymy je po polsku („wtorek i czwartek”).
 */
class Wybor
{
    public const DNI = ['Poniedziałek', 'Wtorek', 'Środa', 'Czwartek', 'Piątek', 'Sobota', 'Niedziela'];

    public const CZESTOTLIWOSC_GRUPY = [
        'Co tydzień',
        'Co 2 tygodnie',
        '2 razy w miesiącu',
        'Raz w miesiącu',
    ];

    public const DLA_KOGO_GRUPY = [
        'Kobiety',
        'Mężczyźni',
        'Małżeństwa',
        'Młode małżeństwa',
        'Młodzi dorośli',
        'Rodziny z dziećmi',
        'Seniorzy',
        'Wszyscy',
    ];

    public const POWTARZAJ = [
        'nie' => 'Nie, to jednorazowe wydarzenie',
        'tydzien' => 'Tak, co tydzień',
        '2tygodnie' => 'Tak, co dwa tygodnie',
        'miesiac' => 'Tak, co miesiąc',
    ];

    public const DLA_KOGO_WYDARZENIA = [
        'Nabożeństwo',
        'Modlitwa',
        'Szabat',
        'Święta',
        'Młoda Generacja',
        'Seniorzy',
        'Rodziny',
        'Dzieci',
        'Konferencja',
        'Teatr',
        'Wspólnota',
        'Język białoruski',
        'Wszyscy',
    ];

    /** @var array<string,string> ISO-ish → Polish day */
    private const DNI_MAP = [
        'poniedzialek' => 'Poniedziałek', 'poniedziałek' => 'Poniedziałek', 'pon' => 'Poniedziałek', 'pn' => 'Poniedziałek',
        'wtorek' => 'Wtorek', 'wt' => 'Wtorek',
        'sroda' => 'Środa', 'środa' => 'Środa', 'sr' => 'Środa', 'śr' => 'Środa',
        'czwartek' => 'Czwartek', 'czw' => 'Czwartek', 'cz' => 'Czwartek',
        'piatek' => 'Piątek', 'piątek' => 'Piątek', 'pt' => 'Piątek',
        'sobota' => 'Sobota', 'sob' => 'Sobota', 'sb' => 'Sobota',
        'niedziela' => 'Niedziela', 'ndz' => 'Niedziela', 'nd' => 'Niedziela', 'nie' => 'Niedziela',
    ];

    /** @var array<string,string> */
    private const CZEST_MAP = [
        'raz na tydzień' => 'Co tydzień',
        'raz w tygodniu' => 'Co tydzień',
        'co tydzień' => 'Co tydzień',
        'co tydzien' => 'Co tydzień',
        'tygodniowo' => 'Co tydzień',
        'raz na dwa tygodnie' => 'Co 2 tygodnie',
        'co dwa tygodnie' => 'Co 2 tygodnie',
        'co 2 tygodnie' => 'Co 2 tygodnie',
        'co 2 tyg' => 'Co 2 tygodnie',
        'dwa razy w miesiącu' => '2 razy w miesiącu',
        '2 razy w miesiącu' => '2 razy w miesiącu',
        'dwa razy w miesiacu' => '2 razy w miesiącu',
        'raz w miesiącu' => 'Raz w miesiącu',
        'raz na miesiąc' => 'Raz w miesiącu',
        'raz w miesiacu' => 'Raz w miesiącu',
        'miesięcznie' => 'Raz w miesiącu',
    ];

    /** @var array<string,string> */
    private const DLA_KOGO_MAP = [
        'kobiet' => 'Kobiety', 'kobiety' => 'Kobiety', 'dla kobiet' => 'Kobiety',
        'mężczyzn' => 'Mężczyźni', 'mezczyzn' => 'Mężczyźni', 'mężczyźni' => 'Mężczyźni',
        'mezczyzni' => 'Mężczyźni', 'dla mężczyzn' => 'Mężczyźni', 'dla mezczyzn' => 'Mężczyźni',
        'małżeństw' => 'Małżeństwa', 'malzenstw' => 'Małżeństwa', 'małżeństwa' => 'Małżeństwa',
        'malzenstwa' => 'Małżeństwa', 'dla małżeństw' => 'Małżeństwa',
        'młodych-dorosłych' => 'Młodzi dorośli', 'młodych dorosłych' => 'Młodzi dorośli',
        'mlodych-doroslych' => 'Młodzi dorośli', 'młodzi dorośli' => 'Młodzi dorośli',
        'mlodzi dorosli' => 'Młodzi dorośli', 'młodych' => 'Młodzi dorośli', 'młodzi' => 'Młodzi dorośli',
        'seniorów' => 'Seniorzy', 'seniorow' => 'Seniorzy', 'seniorzy' => 'Seniorzy', 'dla seniorów' => 'Seniorzy',
        'młodych małżeństw' => 'Młode małżeństwa', 'młode małżeństwa' => 'Młode małżeństwa',
        'mlodych malzenstw' => 'Młode małżeństwa', 'młode malzenstwa' => 'Młode małżeństwa',
        'małżeństw z dziećmi' => 'Rodziny z dziećmi', 'małżeństwa z dziećmi' => 'Rodziny z dziećmi',
        'malzenstw z dziecmi' => 'Rodziny z dziećmi', 'rodzin z dziećmi' => 'Rodziny z dziećmi',
        'rodzin z dziecmi' => 'Rodziny z dziećmi', 'rodziny z dziećmi' => 'Rodziny z dziećmi',
        'dzieci' => 'Rodziny z dziećmi', 'wszyscy' => 'Wszyscy', 'dla wszystkich' => 'Wszyscy',
    ];

    /** BYDAY kody iCala (RFC 5545). */
    public const BYDAY = [
        'Poniedziałek' => 'MO',
        'Wtorek' => 'TU',
        'Środa' => 'WE',
        'Czwartek' => 'TH',
        'Piątek' => 'FR',
        'Sobota' => 'SA',
        'Niedziela' => 'SU',
    ];

    /** Zamienia string, listę albo wartość pustą na listę niepustych stringów (bez normalizacji). */
    public static function jakoLista($v): array
    {
        if ($v === null || $v === '' || $v === []) return [];
        if (is_array($v)) {
            $out = [];
            foreach ($v as $item) {
                if (is_array($item)) $item = (string)($item['name'] ?? $item['tekst'] ?? reset($item) ?: '');
                $item = trim((string)$item);
                if ($item !== '') $out[] = $item;
            }
            return array_values($out);
        }
        $s = trim((string)$v);
        if ($s === '') return [];
        $parts = preg_split('/\s*,\s*/', $s) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim((string)$p);
            if ($p !== '') $out[] = $p;
        }
        return $out;
    }

    /** „A i B” / „A, B i C”. $male=true zamienia pierwszy znak na małą literę (dni tygodnia w zdaniu). */
    public static function złącz(array $items, bool $male = false): string
    {
        $items = array_values(array_filter(array_map('trim', $items), fn($s) => $s !== ''));
        if ($male) $items = array_map([self::class, 'naMałe'], $items);
        $n = count($items);
        if ($n === 0) return '';
        if ($n === 1) return $items[0];
        if ($n === 2) return $items[0] . ' i ' . $items[1];
        $ostatni = array_pop($items);
        return implode(', ', $items) . ' i ' . $ostatni;
    }

    /** Zdanie o powtarzaniu: „co tydzień, wtorek i czwartek”; pusty string dla wydarzeń jednorazowych. */
    public static function rytm(string $powtarzaj, $dni = []): string
    {
        $dni = self::dni($dni);
        if ($powtarzaj === 'miesiac') return 'co miesiąc';
        if ($powtarzaj !== 'tydzien' && $powtarzaj !== '2tygodnie') return '';
        $s = $powtarzaj === 'tydzien' ? 'co tydzień' : 'co 2 tygodnie';
        if (count($dni) > 1) $s .= ', ' . self::złącz($dni, true);
        return $s;
    }

    public static function naMałe(string $s): string
    {
        if ($s === '') return $s;
        $first = mb_substr($s, 0, 1, 'UTF-8');
        return mb_strtolower($first, 'UTF-8') . mb_substr($s, 1, null, 'UTF-8');
    }

    public static function klucz(string $s): string
    {
        $s = trim(mb_strtolower($s, 'UTF-8'));
        $s = strtr($s, ['ą'=>'a','ć'=>'c','ę'=>'e','ł'=>'l','ń'=>'n','ó'=>'o','ś'=>'s','ź'=>'z','ż'=>'z']);
        $s = preg_replace('/\s+/', ' ', $s) ?? $s;
        return $s;
    }

    /** Szuka w mapie po znormalizowanym kluczu (bez ogonków, małe litery). */
    private static function zMapy(array $mapa, string $s): ?string
    {
        $k = self::klucz($s);
        foreach ($mapa as $from => $to) {
            if (self::klucz((string)$from) === $k) return $to;
        }
        return null;
    }

    public static function dzien(string $s): string
    {
        $s = trim($s);
        if ($s === '') return '';
        if (in_array($s, self::DNI, true)) return $s;
        return self::zMapy(self::DNI_MAP, $s) ?? self::zMapy(self::DNI_MAP, str_replace(['.', ' '], '', $s)) ?? $s;
    }

    public static function dni($v): array
    {
        $out = [];
        foreach (self::jakoLista($v) as $d) {
            $n = self::dzien($d);
            if ($n !== '' && !in_array($n, $out, true)) $out[] = $n;
        }
        // kolejność tygodnia
        $ord = array_flip(self::DNI);
        usort($out, fn($a, $b) => ($ord[$a] ?? 99) <=> ($ord[$b] ?? 99));
        return $out;
    }

    public static function czestotliwosc(string $s): string
    {
        $s = trim($s);
        if ($s === '') return '';
        if (in_array($s, self::CZESTOTLIWOSC_GRUPY, true)) return $s;
        return self::zMapy(self::CZEST_MAP, $s) ?? $s;
    }

    public static function czestotliwosci($v): array
    {
        $out = [];
        foreach (self::jakoLista($v) as $c) {
            $n = self::czestotliwosc($c);
            if ($n !== '' && !in_array($n, $out, true)) $out[] = $n;
        }
        return $out;
    }

    public static function dlaKogoJedno(string $s): string
    {
        $s = trim($s);
        if ($s === '') return '';
        if (in_array($s, self::DLA_KOGO_GRUPY, true) || in_array($s, self::DLA_KOGO_WYDARZENIA, true)) return $s;
        $got = self::zMapy(self::DLA_KOGO_MAP, $s);
        if ($got !== null) return $got;
        $k = preg_replace('/^dla\s+/', '', self::klucz($s)) ?? self::klucz($s);
        return self::zMapy(self::DLA_KOGO_MAP, $k) ?? self::zMapy(self::DLA_KOGO_MAP, str_replace(['-', '–'], ' ', $k)) ?? $s;
    }

    public static function dlaKogo($v): array
    {
        $out = [];
        foreach (self::jakoLista($v) as $c) {
            $n = self::dlaKogoJedno($c);
            if ($n !== '' && !in_array($n, $out, true)) $out[] = $n;
        }
        return $out;
    }

    /** Opcje do formularza: kanoniczne + dodatkowe już używane w danych (np. dopisane przez „Inne”). */
    public static function opcje(array $kanoniczne, array $uzyte = []): array
    {
        $out = $kanoniczne;
        foreach ($uzyte as $u) {
            $u = trim((string)$u);
            if ($u !== '' && !in_array($u, $out, true)) $out[] = $u;
        }
        return $out;
    }

    public static function dzienZDaty(string $ymd): string
    {
        $t = strtotime(substr($ymd, 0, 10));
        if (!$t) return '';
        $w = (int)date('N', $t); // 1=pon
        return self::DNI[$w - 1] ?? '';
    }

    /** Kategorie wydarzenia z tytułu (do migracji i podpowiedzi). */
    public static function kategorieZTytulu(string $tytul): array
    {
        $t = mb_strtolower($tytul, 'UTF-8');
        $out = [];
        $add = function (string $x) use (&$out) { if (!in_array($x, $out, true)) $out[] = $x; };
        if (str_contains($t, 'nabożeńst') || str_contains($t, 'nabozenst')) $add('Nabożeństwo');
        if (str_contains($t, 'modlitew')) $add('Modlitwa');
        if (str_contains($t, 'szabat')) $add('Szabat');
        if (str_contains($t, 'chanuk') || str_contains($t, 'kolęd') || str_contains($t, 'koled') || str_contains($t, 'bożonarodzen') || str_contains($t, 'bozonarodzen') || str_contains($t, 'świątecz') || str_contains($t, 'swiatecz') || str_contains($t, 'wigilia')) $add('Święta');
        if (str_contains($t, 'młoda generacj') || str_contains($t, 'mloda generacj') || str_contains($t, 'młodej generacj') || str_contains($t, 'mlodej generacj')) $add('Młoda Generacja');
        if (str_contains($t, 'wiecznie młod') || str_contains($t, 'wiecznie mlod') || str_contains($t, 'senior')) $add('Seniorzy');
        if (str_contains($t, 'rodzin')) $add('Rodziny');
        if (str_contains($t, 'dzieci') || str_contains($t, 'teatr') || str_contains($t, 'spektakl') || str_contains($t, 'cieni')) {
            if (str_contains($t, 'teatr') || str_contains($t, 'spektakl') || str_contains($t, 'cieni')) $add('Teatr');
            if (str_contains($t, 'dzieci') || str_contains($t, 'cieni') || str_contains($t, 'spektakl')) $add('Dzieci');
        }
        if (str_contains($t, 'konferenc')) $add('Konferencja');
        if (str_contains($t, 'wspólnot') || str_contains($t, 'wspolnot')) $add('Wspólnota');
        if (str_contains($t, 'białorus') || str_contains($t, 'bialorus')) $add('Język białoruski');
        if (str_contains($t, 'wdzięcz') || str_contains($t, 'wdziecz')) $add('Nabożeństwo');
        return $out;
    }
}
