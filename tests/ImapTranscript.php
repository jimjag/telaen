<?php

namespace Telaen\Tests;

use Telaen\ImapClient;

/** Runs one of ImapScenarios against tests/smoke/imapscript.php and writes down what happened */
class ImapTranscript
{
    public const DIR = __DIR__.'/fixtures/imap';

    public static function file(string $name): string
    {
        return self::DIR."/$name.txt";
    }

    /**
     * What the server heard (C) and said (S), and after each call what Telaen
     * got: the result, error() and connected() when they changed, PHP messages.
     * "imap->x" calls x() of the class that ImapClient uses.
     */
    public static function play(array $scenario): string
    {
        if (!empty($scenario['trusted'])) {
            return self::playTrusted($scenario);
        }
        $server = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', __DIR__.'/smoke/imapscript.php'],
            [['pipe', 'r'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], base64_encode(serialize($scenario['server']))."\n");
        $port = (int) fgets($pipes[1]);
        try {
            $events = $port ? self::call($scenario, $port) : [];
        } finally {
            fclose($pipes[0]);
            $log = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $code = proc_close($server);
        }
        $log = $code === 0 ? unserialize($log, ['allowed_classes' => false]) : false;
        if (!$port || !is_array($log)) {
            throw new \RuntimeException("The scripted server failed ($code)");
        }

        // hrtime() is one clock for both processes, and a call that sent something waits for the answer
        $last = 0;
        foreach ($log as [$time, $connection, $who, $bytes]) {
            $text = $connection === $last ? '' : "-- connection $connection\n";
            $last = $connection;
            $events[] = [$time, $text.self::lines("$who: ", $bytes)];
        }
        usort($events, fn ($a, $b) => $a[0] <=> $b[0]);

        return str_replace(":$port", ':<port>', implode('', array_column($events, 1)));
    }

    /** For replies that may cause an endless loop, which can only be ended from outside */
    public static function playLimited(array $scenario, int $seconds): string
    {
        $code = 'require $argv[1]; echo '.self::class.'::play(unserialize(base64_decode($argv[2])));';
        $child = proc_open([PHP_BINARY, '-d', "max_execution_time=$seconds", '-d', 'display_errors=stdout', '-d', 'log_errors=0',
            '-r', $code, dirname(__DIR__).'/vendor/autoload.php', base64_encode(serialize($scenario))], [1 => ['pipe', 'w']], $pipes);
        $text = stream_get_contents($pipes[1]);
        $exit = proc_close($child);
        if ($exit !== 0) {
            throw new \RuntimeException("The client failed ($exit): $text");
        }

        return $text;
    }

    /** openssl.cafile can only be set when PHP starts */
    private static function playTrusted(array $scenario): string
    {
        $pem = tempnam(sys_get_temp_dir(), 'tln_pem');
        $scenario['trusted'] = false;
        $scenario['server']['pem'] = $pem;
        $code = 'require $argv[1]; echo '.self::class.'::play(unserialize(base64_decode($argv[2])));';
        $child = proc_open([PHP_BINARY, '-d', "openssl.cafile=$pem", '-d', 'display_errors=stderr',
            '-r', $code, dirname(__DIR__).'/vendor/autoload.php',
            base64_encode(serialize($scenario))], [1 => ['pipe', 'w']], $pipes);
        $text = stream_get_contents($pipes[1]);
        $exit = proc_close($child);
        unlink($pem);
        if ($exit !== 0) {
            throw new \RuntimeException("The client failed ($exit): $text");
        }

        return $text;
    }

    /** @return list<array{int, string}> */
    private static function call(array $scenario, int $port): array
    {
        $events = [];
        $notes = [];
        $level = error_reporting(E_ALL);    // PHPUnit turns most of it off
        set_error_handler(function (int $level, string $message) use (&$notes) {
            // PHP 8.6 adds that message, 8.2 and 8.3 do not have it
            if (error_reporting() & $level && !str_starts_with($message, 'Using null as an array offset')) {
                $notes[] = "   PHP: $message\n";
            }

            return true;
        });
        try {
            $client = new ImapClient($scenario['client'] + ['host' => '127.0.0.1', 'port' => $port]);
            $error = '';
            $connected = false;
            foreach ($scenario['calls'] as $call) {
                $method = array_shift($call);
                $text = "== $method(".implode(', ', array_map([self::class, 'show'], $call)).")\n";
                $notes = [];
                $before = hrtime(true);
                try {
                    [$on, $name] = str_starts_with($method, 'imap->')
                        ? [(new \ReflectionProperty($client, 'imap'))->getValue($client), substr($method, 6)] : [$client, $method];
                    $result = '=> '.self::show($on->$name(...$call))."\n";
                } catch (\Throwable $e) {
                    $result = '=> throws '.get_class($e)."\n";
                }
                if ($client->error() !== $error) {
                    $error = $client->error();
                    $result .= '   error: '.self::show($error)."\n";
                }
                if ($client->connected() !== $connected) {
                    $connected = $client->connected();
                    $result .= '   '.($connected ? 'connected' : 'not connected')."\n";
                }
                $events[] = [$before, $text];
                $events[] = [hrtime(true), implode('', $notes).$result];
            }
        } finally {
            restore_error_handler();
            error_reporting($level);
        }

        return $events;
    }

    private static function lines(string $mark, string $bytes): string
    {
        if (strlen($bytes) > 2000) {
            return sprintf("%s(%d bytes, sha1 %s)\n", $mark, strlen($bytes), sha1($bytes));
        }
        $text = '';
        foreach (preg_split('/(?<=\r\n)/', $bytes, -1, PREG_SPLIT_NO_EMPTY) as $line) {
            $whole = str_ends_with($line, "\r\n") || preg_match('/^\([a-zA-Z ]+\)$/', $line);
            $text .= $mark.self::escape(preg_replace('/\r\n$/', '', $line)).($whole ? '' : ' <no line end>')."\n";
        }

        return $text;
    }

    private static function show(mixed $value): string
    {
        if (is_string($value)) {
            return strlen($value) > 2000 ? sprintf('(%d bytes, sha1 %s)', strlen($value), sha1($value))
                : '"'.self::escape($value).'"';
        }
        if (is_array($value)) {
            $items = [];
            foreach ($value as $k => $v) {
                $items[] = (array_is_list($value) ? '' : self::show($k).': ').self::show($v);
            }

            return '['.implode(', ', $items).']';
        }

        return json_encode($value);
    }

    private static function escape(string $s): string
    {
        return preg_replace_callback('/[^ -~]/', fn ($m) => sprintf('<%02X>', ord($m[0])), $s);
    }
}
