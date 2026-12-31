<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\ImapClient;

/** What is sent to servers that can do more after login than they said before it */
class ImapExpungeTest extends TestCase
{
    use TempDir;

    private const LATE = ['IMAP4rev1', 'IMAP4rev1 UIDPLUS LIST-EXTENDED LIST-STATUS SPECIAL-USE'];

    private string $dir;
    private $server = null;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('sim');
    }

    protected function tearDown(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        self::removeTree($this->dir);
    }

    private function connect(string $before, string $after, string $mode = ''): ImapClient
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $this->server = proc_open([PHP_BINARY, __DIR__.'/smoke/imapsim.php', (string) $port, "$this->dir/log",
            $before, $after, $mode], [], $pipes);
        for ($i = 0; $i < 50 && !($s = @stream_socket_client("tcp://127.0.0.1:$port")); $i++) {
            usleep(50000);
        }
        fclose($s);
        $c = new ImapClient(['host' => '127.0.0.1', 'port' => $port]);
        $this->assertTrue($c->connect('bob', 'secret'), $c->error());

        return $c;
    }

    /** @return string[] the commands sent since login, or since the last call */
    private function sent(): array
    {
        $sent = file("$this->dir/log", FILE_IGNORE_NEW_LINES);
        file_put_contents("$this->dir/log", '');
        $login = array_key_last(preg_grep('/^(LOGIN|AUTHENTICATE) /', $sent));

        return $login === null ? $sent : array_slice($sent, $login + 1);
    }

    public static function servers(): array
    {
        $late = 'IMAP4rev1 UIDPLUS';

        return [
            'UIDPLUS only after login' => ['IMAP4rev1', $late, '', true, ['CAPABILITY', 'SELECT INBOX', 'UID EXPUNGE 2,5:7']],
            'the same, AUTHENTICATE PLAIN' => ['IMAP4rev1 AUTH=PLAIN SASL-IR', $late, '', true,
                ['CAPABILITY', 'SELECT INBOX', 'UID EXPUNGE 2,5:7']],
            'UIDPLUS in the login reply' => ['IMAP4rev1', $late, 'announce', true, ['SELECT INBOX', 'UID EXPUNGE 2,5:7']],
            'no UIDPLUS' => ['IMAP4rev1', 'IMAP4rev1', '', true, ['CAPABILITY', 'SELECT INBOX', 'EXPUNGE']],
            'does not tell' => ['IMAP4rev1', $late, 'refuse', false, ['CAPABILITY']],
            'refuses UID EXPUNGE' => ['IMAP4rev1', $late, 'keep', false, ['CAPABILITY', 'SELECT INBOX', 'UID EXPUNGE 2,5:7']],
            'read-only folder' => ['IMAP4rev1', $late, 'readonly', false, ['CAPABILITY', 'SELECT INBOX']],
        ];
    }

    #[DataProvider('servers')]
    public function testExpungeOfSomeMessages(string $before, string $after, string $mode, bool $ok, array $commands): void
    {
        $c = $this->connect($before, $after, $mode);
        $this->assertSame($ok, $c->expunge('inbox', [2, 5, 6, 7]), $c->error());
        $this->assertSame($commands, $this->sent());
    }

    public function testExpungeOfAllDeletedMessagesDoesNotAsk(): void
    {
        $c = $this->connect(...self::LATE);
        $this->assertTrue($c->expunge('inbox'));
        $this->assertSame(['SELECT INBOX', 'EXPUNGE'], $this->sent());
    }

    public function testCopyDoesNotAskForCopyuid(): void
    {
        $c = $this->connect(...self::LATE);
        $this->assertTrue($c->copy('inbox', 2, 'Trash'), $c->error());
        $this->assertSame(['SELECT INBOX', 'UID FETCH 2 (UID)', 'UID COPY 2 Trash'], $this->sent());
    }

    public function testMovingTwiceOnOneConnection(): void
    {
        $c = $this->connect(...self::LATE);
        for ($i = 0; $i < 2; $i++) {
            $this->assertTrue($c->copy('inbox', 2, 'Trash'), $c->error());
            $this->assertTrue($c->setFlag('inbox', 2, 'deleted', true), $c->error());
            $this->assertTrue($c->expunge('inbox', [2]), $c->error());
            $this->assertSame(['SELECT INBOX', 'UID FETCH 2 (UID)', 'UID COPY 2 Trash',
                'UID STORE 2 +FLAGS.SILENT (\\Deleted)', 'CAPABILITY', 'UID EXPUNGE 2'], $this->sent());
        }
    }

    public function testSpecialFoldersAreFoundTheSameWayAfterAnExpunge(): void
    {
        $c = $this->connect(...self::LATE);
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(['trash' => 'Trash'], $c->systemFolders());
            $this->assertSame(['LIST "" "*"', 'LIST "" "*"'], $this->sent());
            $this->assertTrue($c->expunge('inbox', [2]), $c->error());
            $this->sent();
        }
    }
}
