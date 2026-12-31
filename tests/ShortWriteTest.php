<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/** A download that does not fit on disk must leave the message on the server */
class ShortWriteTest extends MailTestCase
{
    public static function cases(): array
    {
        $cases = [];
        foreach (['IMAP open' => [IMAP, 'open'], 'POP3 open' => [POP3, 'open'], 'POP3 delete' => [POP3, 'delete']] as $name => [$p, $action]) {
            foreach (['room for it', 'disk full', 'no temp dir'] as $disk) {
                $cases["$name, $disk"] = [$p, $action, $disk];
            }
        }

        return $cases;
    }

    #[DataProvider('cases')]
    public function testMessageStaysOnTheServerUnlessStoredWhole(int $p, string $action, string $disk): void
    {
        $body = str_repeat(str_repeat('a', 98)."\r\n", 10000)."THE END\r\n";
        $this->assertTrue($this->server->append('INBOX', "From: x@example.org\r\nSubject: Big\r\n"
            ."Date: Mon, 02 Mar 2020 12:00:00 +0000\r\nMessage-ID: <big@x>\r\nContent-Type: text/plain\r\n\r\n$body"));
        $t = $this->open($p, [], true);
        self::bySubject($t);
        self::close($t);

        // a request of its own, so that it can be given a disk that fills up
        $shell = $disk == 'disk full' ? "trap '' XFSZ; ulimit -f 512; exec " : 'exec ';
        $php = escapeshellarg(PHP_BINARY).($disk == 'no temp dir' ? ' -d sys_temp_dir=/nonexistent' : '');
        $args = array_map('escapeshellarg', [__DIR__.'/shortwrite-child.php', $p, self::$dvPort, $this->user, $this->home, $action]);
        $out = shell_exec('/bin/bash -c '.escapeshellarg($shell.$php.' '.implode(' ', $args)).' 2>&1');

        $whole = $disk == 'room for it';
        $this->assertStringContainsString('result: '.var_export($whole, true), (string) $out);
        $this->assertSame(!$whole, in_array('Big', $this->onServer(), true));
        $stored = $this->files('/\.eml$/');
        $this->assertCount($whole ? 1 : 0, $stored);
        if ($whole) {
            $this->assertStringContainsString('THE END', file_get_contents($this->home.$stored[0]));
        }
    }
}
