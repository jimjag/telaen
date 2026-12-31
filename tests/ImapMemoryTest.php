<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\ImapClient;

/** A big mail must fit in memory_limit: reading a reply takes twice its size, not three times */
class ImapMemoryTest extends TestCase
{
    private const LINE = "0123456789 some line of text\r\n";
    private const LINES = 300000;

    #[DataProvider('bigReplies')]
    public function testBigReplyIsNotCopiedTwice(array $call, string $command, string $start, string $line, string $end, int $length): void
    {
        $ok = "%t OK done\r\n";
        $server = proc_open([PHP_BINARY, '-d', 'memory_limit=-1', '-d', 'display_errors=stderr', __DIR__.'/smoke/imapscript.php'],
            [['pipe', 'r'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], base64_encode(serialize([
            'greeting' => "* OK ready\r\n",
            'on' => [$command => [$start.str_repeat($line, self::LINES).$end.$ok]] + [
                'CAPABILITY' => ["* CAPABILITY IMAP4rev1\r\n$ok"],
                'LOGIN' => ["%t OK [CAPABILITY IMAP4rev1] in\r\n"],
                'SELECT' => ["* 3 EXISTS\r\n%t OK [READ-WRITE] done\r\n"],
            ],
        ]))."\n");
        try {
            $client = new ImapClient(['host' => '127.0.0.1', 'port' => (int) fgets($pipes[1])]);
            $this->assertTrue($client->connect('bob', 'secret'), $client->error());
            $before = memory_get_usage();
            memory_reset_peak_usage();
            $result = $client->{array_shift($call)}(...$call);
            $peak = memory_get_peak_usage() - $before;
            $this->assertSame($length, is_string($result) ? strlen($result) : count($result));
            $client->close();
        } finally {
            fclose($pipes[0]);
            stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            proc_close($server);
        }
        $size = strlen($line) * self::LINES;
        $this->assertGreaterThan($size, $peak);
        $this->assertLessThan(2.4 * $size, $peak);
    }

    public static function bigReplies(): array
    {
        $size = strlen(self::LINE) * self::LINES;

        return [
            'message' => [['message', 'inbox', 2], 'UID FETCH', "* 1 FETCH (UID 2 BODY[] {{$size}}\r\n", self::LINE, ")\r\n", $size],
            'lines before the end of a command' => [['folders'], 'LIST', "* LIST () \"/\" INBOX\r\n", "* OK still busy with the folders\r\n", '', 1],
        ];
    }
}
