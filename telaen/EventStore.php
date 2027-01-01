<?php

/************************************************************************
Telaen is a GPL'ed software developed by

 - The Telaen Group
 - http://jimjag.github.io/telaen/

*************************************************************************/

namespace Telaen;

/**
 * EventStore - the calendar events of one .ics file
 *
 * Reads and writes only what Telaen itself stores: VEVENTs with a UID,
 * DTSTART, DTEND and DESCRIPTION. Times are floating local times.
 */
class EventStore
{
    private string $path;
    /** @var array<int, array{uid: string, dtstart: string, dtend: string, description: string}> */
    private array $events = [];

    public function __construct(string $path)
    {
        $this->path = $path;
        if (is_file($path)) {
            $text = file_get_contents($path);
            if ($text !== false) {
                $this->events = self::parse($text);
            }
        }
    }

    /**
     * @return array All events, in file order
     */
    public function all(): array
    {
        return $this->events;
    }

    /**
     * @return array Events that cover the given day, earliest start first
     */
    public function onDay(int $year, int $month, int $day): array
    {
        $ymd = sprintf('%04d%02d%02d', $year, $month, $day);
        $hits = [];
        foreach ($this->events as $e) {
            if (substr($e['dtstart'], 0, 8) <= $ymd && $ymd <= substr($e['dtend'], 0, 8)) {
                $hits[] = $e;
            }
        }
        usort($hits, fn ($a, $b) => strcmp($a['dtstart'], $b['dtstart']));

        return $hits;
    }

    /**
     * Add an event, or replace the one with the same uid
     * @return bool False when the uid is empty or a date is not valid
     */
    public function set(array $event): bool
    {
        $start = self::dateTime((string) ($event['dtstart'] ?? ''));
        $end = self::dateTime((string) ($event['dtend'] ?? ''));
        $uid = (string) ($event['uid'] ?? '');
        // parse() would drop such an event, so do not store it
        if ($uid === '' || $start === null || $end === null) {
            return false;
        }
        $event = [
            'uid' => $uid,
            'dtstart' => $start,
            'dtend' => $end,
            'description' => (string) ($event['description'] ?? ''),
        ];
        foreach ($this->events as $i => $e) {
            if ($e['uid'] === $event['uid']) {
                $this->events[$i] = $event;
                return true;
            }
        }
        $this->events[] = $event;

        return true;
    }

    public function delete(string $uid): bool
    {
        foreach ($this->events as $i => $e) {
            if ($e['uid'] === $uid) {
                array_splice($this->events, $i, 1);
                return true;
            }
        }

        return false;
    }

    public function save(int $dirperm = 0750): bool
    {
        $dir = dirname($this->path);
        if (!is_dir($dir) && !@mkdir($dir, $dirperm, true) && !is_dir($dir)) {
            return false;
        }
        // Write beside the target, then rename, so a reader never sees half a file.
        $tmp = $this->path.'.'.bin2hex(random_bytes(4)).'.tmp';
        if (file_put_contents($tmp, self::render($this->events), LOCK_EX) === false) {
            return false;
        }

        if (!rename($tmp, $this->path)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    public static function parse(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/\n[ \t]/', '', $text);
        $events = [];
        $cur = null;    // properties of the VEVENT being read
        $skip = [];     // components nested inside it (VALARM, ...)
        foreach (explode("\n", $text) as $line) {
            if (!preg_match('/^([A-Za-z0-9-]+)((?:;[^:"]*(?:"[^"]*"[^:"]*)*)?):(.*)$/s', $line, $m)) {
                continue;
            }
            $name = strtoupper($m[1]);
            $value = $m[3];
            if ($cur === null) {
                if ($name === 'BEGIN' && strtoupper(trim($value)) === 'VEVENT') {
                    $cur = [];
                }
                continue;
            }
            if ($name === 'BEGIN') {
                if (strtoupper(trim($value)) === 'VEVENT') {
                    // Events do not nest: the one before was cut short.
                    $cur = [];
                    $skip = [];
                } else {
                    $skip[] = strtoupper(trim($value));
                }
                continue;
            }
            if ($name === 'END') {
                $what = strtoupper(trim($value));
                if ($what !== 'VEVENT') {
                    if ($skip && end($skip) === $what) {
                        array_pop($skip);
                    } elseif (!in_array($what, $skip, true)) {
                        // the end of something outside the event: it was cut short
                        $cur = null;
                        $skip = [];
                    }
                    continue;
                }
                $skip = [];
                $start = self::dateTime($cur['DTSTART'] ?? '');
                $uid = self::unescape($cur['UID'] ?? '');
                if ($uid !== '' && $start !== null) {
                    $events[] = [
                        'uid' => $uid,
                        'dtstart' => $start,
                        'dtend' => self::dateTime($cur['DTEND'] ?? '') ?? $start,
                        'description' => self::unescape($cur['DESCRIPTION'] ?? ''),
                    ];
                }
                $cur = null;
                continue;
            }
            if (!$skip && !isset($cur[$name])) {
                $cur[$name] = $value;
            }
        }

        return $events;
    }

    public static function render(array $events): string
    {
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Telaen//NONSGML Telaen//EN'];
        $stamp = gmdate('Ymd\THis\Z');
        foreach ($events as $e) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:'.self::escape($e['uid']);
            $lines[] = 'DTSTAMP:'.$stamp;
            $lines[] = 'DESCRIPTION:'.self::escape($e['description']);
            $lines[] = 'DTSTART:'.$e['dtstart'];
            $lines[] = 'DTEND:'.$e['dtend'];
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map([self::class, 'fold'], $lines))."\r\n";
    }

    /**
     * @return string|null YYYYMMDDTHHMMSS, or null when $value is not a date
     */
    private static function dateTime(string $value): ?string
    {
        if (!preg_match('/^(\d{4})(\d\d)(\d\d)(?:T(\d\d)(\d\d)(\d\d)Z?)?$/D', trim($value, " \t"), $m)) {
            return null;
        }
        $m += [4 => '00', 5 => '00', 6 => '00'];
        if (!checkdate((int) $m[2], (int) $m[3], (int) $m[1]) || $m[4] > 23 || $m[5] > 59 || $m[6] > 60) {
            return null;
        }

        return $m[1].$m[2].$m[3].'T'.$m[4].$m[5].$m[6];
    }

    private static function escape(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return strtr($text, ['\\' => '\\\\', ';' => '\\;', ',' => '\\,', "\n" => '\\n']);
    }

    private static function unescape(string $text): string
    {
        return preg_replace_callback(
            '/\\\\(.)/s',
            fn ($m) => ($m[1] === 'n' || $m[1] === 'N') ? "\n" : $m[1],
            $text
        );
    }

    /**
     * Fold a content line at 75 octets without cutting a UTF-8 character
     */
    private static function fold(string $line): string
    {
        $out = [];
        $len = strlen($line);
        $pos = 0;
        $max = 75;
        while ($len - $pos > $max) {
            $cut = $max;
            while ($cut > 1 && (ord($line[$pos + $cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            $out[] = substr($line, $pos, $cut);
            $pos += $cut;
            $max = 74;  // continuation lines carry a leading space
        }
        $out[] = substr($line, $pos);

        return implode("\r\n ", $out);
    }
}
