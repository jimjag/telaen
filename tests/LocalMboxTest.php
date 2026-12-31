<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\LocalMbox;

class LocalMboxTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('mb').'/';
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    private function msg(string $uidl, int $mnum, array $more = []): array
    {
        return $more + [
            'uidl' => $uidl, 'folder' => 'inbox', 'mnum' => $mnum, 'size' => 100 * $mnum,
            'subject' => "Subject $mnum", 'date' => 1583144100 + $mnum, 'unread' => 1,
            'headers' => ['from' => "a$mnum@example.org", 'x' => ['y' => "Zoë's"]],
        ];
    }

    public function testFreshUserGetsDatabaseAndSystemFolders(): void
    {
        // first login: the user's directory does not exist yet
        $db = new LocalMbox($this->dir.'newuser/');
        $this->assertFileExists($this->dir.'newuser/_infos/mboxes.db');
        $this->assertSame(['inbox', 'spam', 'trash', 'drafts', 'sent'], array_keys($db->folders));
        $this->assertSame(
            ['inbox', 'spam', 'trash', 'drafts', 'sent', '_attachments', '_infos', '_tmp', '_upload'],
            array_keys($db->allfolders)
        );
        $inbox = $db->getFolder('inbox');
        $this->assertSame('inbox', $inbox['name']);
        $this->assertSame('inbox', $inbox['dirname']);
        $this->assertSame(1, $inbox['system']);
        $this->assertSame(0, $inbox['count']);
        $this->assertSame(0, $db->countMessages('inbox'));
    }

    public function testNewDirectoriesUseTheGivenPermissions(): void
    {
        $old = umask(0);
        try {
            new LocalMbox($this->dir.'shared/', false, 0750);
        } finally {
            umask($old);
        }
        $this->assertSame(0750, fileperms($this->dir.'shared') & 0777);
        $this->assertSame(0750, fileperms($this->dir.'shared/_infos') & 0777);
    }

    public function testAWriterKilledHalfWayLeavesTheDatabaseWhole(): void
    {
        $db = new LocalMbox($this->dir);
        for ($i = 1; $i <= 500; $i++) {
            $db->doMessage($this->msg("u$i", $i));
        }
        $this->assertTrue($db->syncMessages());
        $table = $db->folders['inbox']['table_name'];
        $db->close();

        // a small cache, so that pages reach the file before the commit
        $code = 'require $argv[1]; $db = new Telaen\LocalMbox($argv[2]); $db->exec("PRAGMA cache_size = 10");'
            .'$db->exec("BEGIN IMMEDIATE"); $db->exec("UPDATE {$argv[3]} SET size = size + 1, subject = subject || subject");'
            .'echo $db->changes(), "\n"; sleep(30);';
        $child = proc_open([PHP_BINARY, '-r', $code, dirname(__DIR__).'/vendor/autoload.php', $this->dir, $table],
            [1 => ['pipe', 'w']], $pipes);
        $changed = fgets($pipes[1]);
        proc_terminate($child, 9);
        proc_close($child);
        $this->assertSame("500\n", $changed);

        $db = new \SQLite3($this->dir.'_infos/mboxes.db');
        $this->assertSame('ok', @$db->querySingle('PRAGMA integrity_check'));
        $this->assertSame(0, $db->querySingle("SELECT COUNT(*) FROM $table WHERE size != 100 * mnum"), 'half a change');
        $db->close();
    }

    public function testFoldersSurviveReopen(): void
    {
        $db = new LocalMbox($this->dir);
        $this->assertTrue($db->newFolder(['name' => "Répertoire d'été"]));
        $db->close();

        $db = new LocalMbox($this->dir);
        $this->assertArrayHasKey("Répertoire d'été", $db->folders);
        $this->assertSame(0, $db->folders["Répertoire d'été"]['system']);
        $this->assertSame(0, $db->countMessages("Répertoire d'été"));
    }

    public function testMessagesRoundTrip(): void
    {
        $db = new LocalMbox($this->dir);
        $this->assertTrue($db->newMessage($this->msg('u1', 1)));
        $this->assertTrue($db->newMessage($this->msg('u2', 2, ['subject' => 'Quote " and \' and ; DROP'])));
        $this->assertSame(2, $db->countMessages('inbox', true));

        $all = $db->getMessages('inbox', true);
        $this->assertCount(2, $all);
        $this->assertSame('u1', $all[0]['uidl']);
        $this->assertSame('Subject 1', $all[0]['subject']);
        $this->assertSame(100, $all[0]['size']);
        $this->assertSame(1, $all[0]['unread']);
        $this->assertSame(0, $all[0]['idx']);
        $this->assertSame(['from' => 'a1@example.org', 'x' => ['y' => "Zoë's"]], $all[0]['headers']);
        $this->assertSame('Quote " and \' and ; DROP', $all[1]['subject']);
        // schema defaults
        $this->assertSame('text', $all[0]['type']);
        $this->assertSame('plain', $all[0]['subtype']);
        $this->assertSame(0, $all[0]['bparsed']);

        $one = $db->getMessage('u2', 'inbox');
        $this->assertSame(2, $one['mnum']);
        $this->assertTrue($db->messageExists(['uidl' => 'u2']));
        $this->assertFalse($db->messageExists(['uidl' => 'nope']));
    }

    public function testUpdateMessage(): void
    {
        $db = new LocalMbox($this->dir);
        $db->newMessage($this->msg('u1', 1));
        $db->newMessage($this->msg('u2', 2));
        $m = $db->getMessage('u1', 'inbox');
        $m['unread'] = 0;
        $m['subject'] = 'changed';
        $m['headers'] = ['k' => 'v'];
        $this->assertTrue($db->updateMessage($m, ['unread', 'subject', 'headers']));

        $all = $db->getMessages('inbox', true);
        $this->assertSame(0, $all[0]['unread']);
        $this->assertSame('changed', $all[0]['subject']);
        $this->assertSame(['k' => 'v'], $all[0]['headers']);
        $this->assertSame(1, $all[1]['unread']);
        $this->assertSame('Subject 2', $all[1]['subject']);
    }

    public function testChangingAMessageOfAnotherFolder(): void
    {
        $db = new LocalMbox($this->dir);
        $db->newFolder(['name' => 'work']);
        $db->doMessage($this->msg('u1', 1));
        $db->doMessage($this->msg('u2', 2));
        $msg = $db->getMessages('inbox')[1];
        $db->getMessages('work');
        $msg['subject'] = 'changed';
        $db->doMessage($msg, ['subject']);
        $db->getMessages('work');
        $db->delMessage($db->getMessage('u1', 'inbox'));
        $this->assertSame([['u2', 'changed']], array_map(fn ($m) => [$m['uidl'], $m['subject']], $db->getMessages('inbox', true)));
        $this->assertSame([], $db->getMessages('work', true));
        $this->assertSame(1, $db->folders['inbox']['count']);
    }

    public function testShiftMessages(): void
    {
        $db = new LocalMbox($this->dir);
        foreach ([1, 2, 3] as $n) {
            $db->newMessage($this->msg("u$n", $n));
        }
        $db->shiftMessages(1, 'inbox', true);
        $this->assertSame([1, 1, 2], array_column($db->getMessages('inbox', true), 'mnum'));
        $db->shiftMessages(1, 'inbox', false);
        $this->assertSame([1, 1, 3], array_column($db->getMessages('inbox', true), 'mnum'));
    }

    public function testDelFolder(): void
    {
        $db = new LocalMbox($this->dir);
        $db->newFolder(['name' => 'work']);
        $this->assertArrayHasKey('work', $db->getFolders());
        $db->delFolder('work');
        $this->assertArrayNotHasKey('work', $db->getFolders());
    }
}
