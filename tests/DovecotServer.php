<?php

namespace Telaen\Tests;

/** Starts tests/smoke/dovecot.sh once per test class; skips when Dovecot is missing */
trait DovecotServer
{
    protected static string $dvDir = '';
    protected static int $dvPort = 0;

    private static function startDovecot(string $fixtures): void
    {
        if (!is_executable('/opt/local/sbin/dovecot') && !trim((string) shell_exec('command -v dovecot'))) {
            self::markTestSkipped('Dovecot is not installed');
        }
        self::$dvDir = self::makeTempDir('dv');
        do {    // four free ports in a row
            self::$dvPort = random_int(5000, 12000) * 4;
            $free = array_filter(range(0, 3), function ($n) {
                $s = @stream_socket_server('tcp://127.0.0.1:'.(self::$dvPort + $n));
                return $s && fclose($s);
            });
        } while (count($free) < 4);
        exec(sprintf('%s start %s %d %s 2>&1', __DIR__.'/smoke/dovecot.sh', escapeshellarg(self::$dvDir),
            self::$dvPort, escapeshellarg($fixtures)), $out, $code);
        if ($code !== 0) {
            self::fail("Dovecot did not start:\n".implode("\n", $out));
        }
    }

    private static function stopDovecot(): void
    {
        if (self::$dvDir !== '') {
            exec(__DIR__.'/smoke/dovecot.sh stop '.escapeshellarg(self::$dvDir));
            // it goes on removing its own sockets for a moment
            for ($i = 0; $i < 20 && is_file(self::$dvDir.'/dv/run/master.pid'); $i++) {
                usleep(100000);
            }
            @self::removeTree(self::$dvDir);
        }
    }
}
