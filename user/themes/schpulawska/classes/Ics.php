<?php
namespace Grav\Theme\Schpulawska;

/**
 * Plik .ics i link do Google Kalendarza dla wydarzeń i aktualności z terminem.
 * Czas: Europe/Warsaw (VTIMEZONE) albo przekierowanie do Google z ctz=Europe/Warsaw.
 */
class Ics
{
    public const TZ = 'Europe/Warsaw';
    public const UID_HOST = 'schpulawska.pl';
    public const PRODID = '-//SCH Pulawska//Kalendarz//PL';

    public static function hasTime(?string $raw): bool
    {
        return is_string($raw) && preg_match('/\d{1,2}:\d{2}/', $raw) === 1;
    }

    /** Adresy obu lokalizacji (z nagłówków stron). */
    public static function adresy(): array
    {
        $out = ['mokotow' => '', 'ursynow' => ''];
        foreach (array_keys(Tresci::NAZWY) as $k) {
            $p = Tresci::locByKey($k);
            if (!$p) continue;
            $h = (array)$p->header();
            $out[$k] = trim((string)($h['lokalizacja']['adres'] ?? ''));
        }
        return $out;
    }

    /** Linia LOCATION: miejsce + adres właściwej lokalizacji. */
    public static function locationLine(string $place, string $scope): string
    {
        $adr = self::adresy();
        $a = $adr['mokotow'];
        if ($scope === 'ursynow') $a = $adr['ursynow'];
        elseif ($scope === 'mokotow') $a = $adr['mokotow'];
        elseif ($scope === 'razem') {
            $parts = [];
            if ($adr['mokotow'] !== '') $parts[] = 'Mokotów: ' . $adr['mokotow'];
            if ($adr['ursynow'] !== '') $parts[] = 'Ursynów: ' . $adr['ursynow'];
            $a = implode('; ', $parts);
        }
        $place = trim($place);
        if ($place !== '' && $a !== '') return $place . ', ' . $a;
        return $place !== '' ? $place : $a;
    }

    public static function icsPath(string $locKey): string
    {
        $loc = Tresci::locByKey($locKey);
        $base = $loc ? rtrim((string)$loc->url(false), '/') : '/' . $locKey;
        return $base . '/kalendarz/ics';
    }

    public static function icsUrl(string $locKey, string $id, string $typ = 'wydarzenie', ?string $day = null): string
    {
        $q = ['id' => $id];
        if ($typ !== 'wydarzenie') $q['typ'] = $typ;
        if ($day) $q['d'] = $day;
        return self::icsPath($locKey) . '?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    public static function googleUrlFromIcs(string $icsUrl): string
    {
        return $icsUrl . (str_contains($icsUrl, '?') ? '&' : '?') . 'dest=google';
    }

    /**
     * Dane do VEVENT / szablonu Google.
     * Klucze: uid, start, end, title, location, description, url, rrule, exdates (int[]), stamp, filename.
     */
    public static function payload(array $p): array
    {
        $start = (int)$p['start'];
        $end = (int)$p['end'];
        if ($end <= $start) $end = $start + 7200;
        $id = preg_replace('~[^a-z0-9-]+~', '-', strtolower((string)$p['id'])) ?: 'wpis';
        $day = date('Y-m-d', $start);
        $repeat = (string)($p['repeat'] ?? 'nie');
        $until = isset($p['until']) && $p['until'] ? (int)$p['until'] : null;
        $ex = [];
        foreach ((array)($p['skip'] ?? []) as $k => $v) {
            $ds = is_int($k) ? (is_string($v) ? $v : '') : (string)$k;
            if ($ds === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $ds)) continue;
            $t = strtotime($ds . ' ' . date('H:i:s', $start));
            if ($t && $t >= $start && (!$until || $t <= $until)) $ex[] = $t;
        }
        $series = in_array($repeat, ['tydzien', '2tygodnie', 'miesiac'], true);
        // zawieszenia cyklu (zawieszone: [{od, do}]) → EXDATE dla terminów w tych zakresach
        if ($series && !empty($p['pauzy'])) {
            $defP = ['start' => $start0 = (int)($p['start0'] ?? $start), 'dur' => $end - $start, 'repeat' => $repeat, 'days' => $p['days'] ?? [], 'until' => $until, 'skip' => [], 'pauzy' => []];
            foreach ((array)$p['pauzy'] as $z) {
                if (!is_array($z) || count($z) < 2) continue;
                foreach (Tresci::wystapienia([$defP], strtotime($z[0] . ' 00:00:00'), strtotime($z[1] . ' 23:59:59')) as $o) $ex[] = $o[1];
            }
            $ex = array_values(array_unique($ex));
        }
        $uid = 'sch-' . ($p['typ'] ?? 'wydarzenie') . '-' . $id . ($series ? '' : '-' . str_replace('-', '', $day)) . '@' . self::UID_HOST;
        $rrule = null;
        if ($series) {
            $rrule = $repeat === 'miesiac' ? 'FREQ=MONTHLY' : ('FREQ=WEEKLY' . ($repeat === '2tygodnie' ? ';INTERVAL=2' : ''));
            if ($repeat !== 'miesiac' && !empty($p['days'])) {
                $codes = [];
                foreach ((array)$p['days'] as $n) { $c = array_values(Wybor::BYDAY)[(int)$n - 1] ?? null; if ($c) $codes[] = $c; }
                if (count($codes) > 1) $rrule .= ';BYDAY=' . implode(',', $codes);
            }
            if ($until) $rrule .= ';UNTIL=' . gmdate('Ymd\THis\Z', $until);
        }
        $title = trim((string)$p['title']);
        $desc = trim((string)($p['description'] ?? ''));
        $url = trim((string)($p['url'] ?? ''));
        if ($url !== '' && $desc !== '' && !str_contains($desc, $url)) $desc .= "\n\n" . $url;
        elseif ($url !== '' && $desc === '') $desc = $url;
        $fn = $id . ((!$series && !str_contains($id, $day)) ? '-' . $day : '') . '.ics';
        return [
            'uid' => $uid,
            'start' => $start,
            'end' => $end,
            'title' => $title,
            'location' => (string)($p['location'] ?? ''),
            'description' => $desc,
            'url' => $url,
            'rrule' => $rrule,
            'exdates' => $ex,
            'stamp' => time(),
            'filename' => $fn,
        ];
    }

    public static function calendar(array $p): string
    {
        $p = isset($p['uid']) ? $p : self::payload($p);
        $lines = [
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:' . self::PRODID,
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-TIMEZONE:' . self::TZ,
        ];
        $lines = array_merge($lines, self::vtimezone());
        $lines[] = 'BEGIN:VEVENT';
        $lines[] = 'UID:' . self::esc($p['uid']);
        $lines[] = 'DTSTAMP:' . gmdate('Ymd\THis\Z', (int)$p['stamp']);
        $lines[] = 'DTSTART;TZID=' . self::TZ . ':' . self::local($p['start']);
        $lines[] = 'DTEND;TZID=' . self::TZ . ':' . self::local($p['end']);
        $lines[] = 'SUMMARY:' . self::esc($p['title']);
        if ($p['location'] !== '') $lines[] = 'LOCATION:' . self::esc($p['location']);
        if ($p['description'] !== '') $lines[] = 'DESCRIPTION:' . self::esc($p['description']);
        if ($p['url'] !== '') $lines[] = 'URL:' . self::esc($p['url']);
        if (!empty($p['rrule'])) $lines[] = 'RRULE:' . $p['rrule'];
        foreach ($p['exdates'] as $t) $lines[] = 'EXDATE;TZID=' . self::TZ . ':' . self::local($t);
        $lines[] = 'END:VEVENT';
        $lines[] = 'END:VCALENDAR';
        $out = '';
        foreach ($lines as $line) $out .= self::fold($line) . "\r\n";
        return $out;
    }

    public static function googleUrl(array $p): string
    {
        $p = isset($p['uid']) ? $p : self::payload($p);
        $q = [
            'action' => 'TEMPLATE',
            'text' => $p['title'],
            'dates' => self::local($p['start']) . '/' . self::local($p['end']),
            'ctz' => self::TZ,
        ];
        if ($p['location'] !== '') $q['location'] = $p['location'];
        if ($p['description'] !== '') $q['details'] = $p['description'];
        if (!empty($p['rrule'])) $q['recur'] = 'RRULE:' . $p['rrule'];
        return 'https://calendar.google.com/calendar/render?' . http_build_query($q, '', '&', PHP_QUERY_RFC3986);
    }

    public static function local(int $t): string
    {
        $tz = new \DateTimeZone(self::TZ);
        return (new \DateTime('@' . $t))->setTimezone($tz)->format('Ymd\THis');
    }

    /** Escape TEXT (RFC 5545) – UTF-8, bez łamania polskich znaków. */
    public static function esc(string $s): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        $s = preg_replace("/\n{3,}/", "\n\n", $s) ?? $s;
        return str_replace(["\\", ";", ",", "\n"], ["\\\\", "\\;", "\\,", "\\n"], $s);
    }

    /** Łamanie linii na 75 oktetach, bez rozcinania znaków UTF-8. */
    public static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 75) {
            $cut = 75;
            while ($cut > 1 && (ord($line[$cut]) & 0xC0) === 0x80) $cut--;
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = substr($line, $cut);
        }
        return $out . $line;
    }

    private static function vtimezone(): array
    {
        return [
            'BEGIN:VTIMEZONE',
            'TZID:Europe/Warsaw',
            'X-LIC-LOCATION:Europe/Warsaw',
            'BEGIN:DAYLIGHT',
            'TZOFFSETFROM:+0100',
            'TZOFFSETTO:+0200',
            'TZNAME:CEST',
            'DTSTART:19700329T020000',
            'RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU',
            'END:DAYLIGHT',
            'BEGIN:STANDARD',
            'TZOFFSETFROM:+0200',
            'TZOFFSETTO:+0100',
            'TZNAME:CET',
            'DTSTART:19701025T030000',
            'RRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU',
            'END:STANDARD',
            'END:VTIMEZONE',
        ];
    }

    /** Znajdź wydarzenie albo aktualność i złóż payload; null, gdy brak terminu albo wpisu. */
    public static function resolve(string $locKey, string $typ, string $id, ?string $day): ?array
    {
        if (!isset(Tresci::NAZWY[$locKey])) return null;
        $id = rawurldecode($id);
        if (!preg_match('~^[a-z0-9][a-z0-9-]{0,80}$~', $id)) return null;
        $loc = Tresci::locByKey($locKey);
        $grav = Tresci::grav();
        $absBase = rtrim((string)$grav['uri']->rootUrl(true), '/');
        $rel = rtrim((string)$grav['uri']->rootUrl(false), '/');
        $abs = function (string $u) use ($absBase, $rel) {
            if ($u === '') return '';
            if (preg_match('~^(https?:)?//~', $u)) return $u;
            return $absBase . '/' . ltrim(preg_replace('~^' . preg_quote($rel, '~') . '~', '', $u), '/');
        };
        $locUrl = $loc ? $abs((string)$loc->url(false)) : $absBase . '/' . $locKey;

        if ($typ === 'aktualnosc') {
            foreach (Tresci::aktualnosci($locKey) as $a) {
                if ($a['id'] !== $id) continue;
                if (empty($a['termin'])) return null;
                $cel = Tresci::aktProsto($a, $loc ? (string)$loc->url(false) : '', false);
                $url = $cel !== '' ? $abs($cel) : $locUrl . '/aktualnosci?w=' . rawurlencode($a['id']);
                return self::payload([
                    'typ' => 'aktualnosc',
                    'id' => $a['id'],
                    'title' => $a['tytul'],
                    'start' => $a['termin'],
                    'end' => $a['termin_do'] ?: ($a['termin'] + 7200),
                    'location' => self::locationLine('', $a['gdzie'] ?? 'razem'),
                    'description' => Tresci::plainText(trim($a['wstep'] . "\n\n" . (string)($a['_page'] ? $a['_page']->content() : ''))),
                    'url' => $url,
                    'repeat' => 'nie',
                ]);
            }
            return null;
        }

        $defs = Tresci::wydarzeniaDef($locKey, Tresci::extraFor($loc));
        $def = null;
        foreach ($defs as $d) {
            if ($d['id'] === $id) { $def = $d; break; }
        }
        if (!$def) return null;
        $start0 = (int)$def['start'];
        $dur = (int)$def['dur'];
        $start = $start0;
        if ($day && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            $from = strtotime($day . ' 00:00:00');
            $to = strtotime($day . ' 23:59:59');
            $hit = null;
            foreach (Tresci::wystapienia([$def], $from, $to) as $o) $hit = $o;
            if (!$hit) return null;
            $start = $hit[1];
        } else {
            $from = time();
            $to = strtotime('+18 months', $from);
            $hit = null;
            foreach (Tresci::wystapienia([$def], $from, $to) as $o) { $hit = $o; break; }
            if ($hit) $start = $hit[1];
        }
        $url = (string)($def['link'] ?? '');
        if ($url === '' || !preg_match('~^https?://~', $url)) $url = $locUrl . '/kalendarz';
        else $url = $abs($url);
        return self::payload([
            'typ' => 'wydarzenie',
            'id' => $def['id'],
            'title' => $def['title'],
            'start' => $start,
            'end' => $start + $dur,
            'location' => self::locationLine((string)$def['place'], (string)$def['scope']),
            'description' => (string)$def['desc'],
            'url' => $url,
            'repeat' => (string)$def['repeat'],
            'until' => $def['until'],
            'days' => $def['days'] ?? [],
            'skip' => $def['skip'],
            'pauzy' => $def['pauzy'] ?? [],
            'start0' => $start0,
        ]);
    }
}
