<?php
namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Telaen\Telaen;

/** Telaen's list, read, move and delete calls against a real IMAP and POP3 server */
class MailStoreTest extends MailTestCase
{
    #[DataProvider('protocols')]
    public function testReadingShowsTheRightMessageAndLeavesItOnTheServer(int $p): void
    {
        $t = $this->open($p, [], true);
        $mail = self::bySubject($t);
        $this->assertSame(['Mail 1', 'Mail 2', 'Mail 3', 'Mail 4', 'Mail 5'], array_keys($mail));
        foreach ([4, 2] as $n) {
            $this->assertStringContainsString("Text of mail $n", $this->text($t, $mail["Mail $n"]));
        }
        $this->assertSame("file2.txt", $t->tdb->getAttachments($mail['Mail 2'])[0]['name']);
        self::close($t);
        $this->assertCount(5, $this->onServer());
        $this->assertSame(5, $this->open($p)->tdb->folders['inbox']['count']);
    }

    #[DataProvider('protocols')]
    public function testDeletingOneAfterAnotherRemovesTheRightMessages(int $p): void
    {
        $t = $this->open($p, [], true);
        self::bySubject($t);
        self::close($t);
        // each delete is a request of its own; the listing is not refreshed in between
        foreach (['Mail 1', 'Mail 2', 'Mail 4'] as $subject) {
            $t = $this->open($p);
            $msg = self::bySubject($t)[$subject];
            $this->assertTrue($t->mailDeleteMsg($msg));
            $t->mailExpunge();
            self::close($t);
        }
        $this->assertSame(['Mail 3', 'Mail 5'], $this->onServer());
        $t = $this->open($p);
        $this->assertSame(['Mail 3', 'Mail 5'], array_keys(self::bySubject($t)));
        $trash = self::bySubject($t, 'trash');
        $this->assertEqualsCanonicalizing(['Mail 1', 'Mail 2', 'Mail 4'], array_keys($trash));
        $this->assertStringContainsString('Text of mail 2', $this->text($t, $trash['Mail 2']));
        $this->assertSame([2, 3], [$t->tdb->folders['inbox']['count'], $t->tdb->folders['trash']['count']]);
    }

    #[DataProvider('protocols')]
    public function testMailRemovedElsewhereDoesNotShiftOurs(int $p): void
    {
        $t = $this->open($p, [], true);
        $mail = self::bySubject($t);
        self::close($t);
        $this->server->setFlag('INBOX', 1, 'deleted', true);
        $this->server->expunge('INBOX', [1]);

        $t = $this->open($p);
        $get = fn ($n) => $t->tdb->getMessage($mail["Mail $n"]['uidl'], 'inbox');
        $this->assertStringContainsString('Text of mail 3', $this->text($t, $get(3)));
        $gone = $get(1);
        $this->assertFalse($t->mailRetrMsg($gone, false));
        $four = $get(4);
        $this->assertTrue($t->mailDeleteMsg($four));
        $t->mailExpunge();
        self::close($t);
        $this->assertSame(['Mail 2', 'Mail 3', 'Mail 5'], $this->onServer());
    }

    #[DataProvider('protocols')]
    public function testDeletingForGoodLeavesNothingBehind(int $p): void
    {
        $t = $this->open($p, ['send_to_trash' => false], true);
        $msg = self::bySubject($t)['Mail 3'];
        $this->text($t, $msg);
        $this->assertCount(3, $this->files());
        $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
        $this->assertTrue($t->mailDeleteMsg($msg));
        $t->mailExpunge();
        $this->assertSame([], $this->files());
        $this->assertSame([], $t->tdb->getAttachments($msg));
        self::close($t);
        $this->assertSame(['Mail 1', 'Mail 2', 'Mail 4', 'Mail 5'], $this->onServer());
    }

    #[DataProvider('protocols')]
    public function testMoveToAFolder(int $p): void
    {
        $t = $this->open($p, [], true);
        $this->assertTrue($t->mailCreateBox('Été 2020'));
        $this->assertFalse($t->mailCreateBox('Été 2020'));
        $msg = self::bySubject($t)['Mail 2'];
        $this->text($t, $msg);
        $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
        $this->assertTrue($t->mailMoveMsg($msg, 'Été 2020'));
        $t->mailExpunge();
        self::close($t);
        $t = $this->open($p);
        $this->assertArrayNotHasKey('Mail 2', self::bySubject($t));
        $moved = self::bySubject($t, 'Été 2020');
        $this->assertSame(['Mail 2'], array_keys($moved));
        $this->assertStringContainsString('Text of mail 2', $this->text($t, $moved['Mail 2']));
        $this->assertSame('file2.txt', $t->tdb->getAttachments($moved['Mail 2'])[0]['name']);
        $this->assertTrue($t->mailDeleteBox('Été 2020'));
        $this->assertArrayNotHasKey('Été 2020', $t->tdb->folders);
    }

    #[DataProvider('protocols')]
    public function testWithoutKeepOnServerMailIsKeptHereOnce(int $p): void
    {
        $off = ['keep_on_server' => false];
        $t = $this->open($p, $off, true);
        $this->text($t, self::bySubject($t)['Mail 2']);
        $t->mailExpunge();
        self::close($t);
        $this->assertSame(['Mail 1', 'Mail 3', 'Mail 4', 'Mail 5'], $this->onServer());

        // turning the setting on later must not throw the only copy away
        $t = $this->open($p, [], true);
        $mail = self::bySubject($t);
        $this->assertCount(5, $mail);
        $this->assertStringContainsString('Text of mail 2', $this->text($t, $mail['Mail 2']));
        $two = $t->tdb->getMessage($mail['Mail 2']['uidl'], 'inbox');
        $this->assertTrue($t->mailDeleteMsg($two));
        self::close($t);
        $this->assertCount(4, $this->onServer());
    }

    #[DataProvider('protocols')]
    public function testSecondLoginAfterTheCacheIsCleared(int $p): void
    {
        $t = $this->open($p, [], true);
        $this->text($t, self::bySubject($t)['Mail 5']);
        $t->cleanupDirs($t->userfolder, true);
        self::close($t);
        $this->assertSame([], $this->files());
        $this->assertCount(5, $this->onServer());
        $t = $this->open($p, [], true);
        $this->assertStringContainsString('Text of mail 5', $this->text($t, self::bySubject($t)['Mail 5']));
    }

    #[DataProvider('protocols')]
    public function testSenderCannotChooseTheMessageId(int $p): void
    {
        $t = $this->open($p, [], true);
        $mail = self::bySubject($t);
        $this->assertCount(5, $mail);
        $this->assertNotSame(md5('forged'), $mail['Mail 4']['uidl']);
        $this->assertStringContainsString('Text of mail 4', $this->text($t, $mail['Mail 4']));
    }

    #[DataProvider('protocols')]
    public function testTls(int $p): void
    {
        foreach (['ssl', 'starttls'] as $mode) {
            $t = $this->open($p, [], false, $mode);
            $this->assertCount(5, self::bySubject($t));
            self::close($t);
        }
        $t = new Telaen();
        $t->config = ['capa_override' => [], 'log_debug' => false] + $t->config;
        [$t->mail_protocol, $t->mail_server, $t->mail_security, $t->mail_user, $t->mail_pass]
            = [$p, '127.0.0.1', 'starttls', $this->user, 'secret'];
        $t->mail_port = self::$dvPort + ($p == POP3 ? 2 : 0);
        $t->capabilities = ['STLS' => 1];
        $this->assertFalse(@$t->mailConnect() && @$t->mailAuth(), 'accepted a self-signed certificate');
    }

    #[DataProvider('protocols')]
    public function testFiltersActOnceOnArrivingMail(int $p): void
    {
        $t = $this->open($p, [], true);
        $t->mailCreateBox('Lists');
        $t->saveFilters([
            ['type' => FL_TYPE_DELETE, 'field' => FL_FIELD_FROM, 'match' => 'N1@example.org', 'moveto' => ''],
            ['type' => FL_TYPE_DELETE, 'field' => FL_FIELD_FROM, 'match' => '2@example.org', 'moveto' => ''],
            ['type' => FL_TYPE_DELETE, 'field' => FL_FIELD_FROM, 'match' => 'a1@example.org', 'moveto' => ''],
            ['type' => FL_TYPE_MOVE, 'field' => FL_FIELD_SUBJECT, 'match' => 'new 3', 'moveto' => 'Lists'],
            ['type' => FL_TYPE_MOVE, 'field' => FL_FIELD_SUBJECT, 'match' => 'New 4', 'moveto' => 'No such folder'],
            ['type' => FL_TYPE_MARK_READ, 'field' => FL_FIELD_TO, 'match' => 'bob@', 'moveto' => ''],
        ]);
        $old = ['Mail 1', 'Mail 2', 'Mail 3', 'Mail 4', 'Mail 5'];
        $this->assertSame($old, array_keys(self::bySubject($t)), 'a filter acted on old mail');
        self::close($t);
        foreach ([1, 2, 3, 4] as $i) {
            $this->server->append('INBOX', "From: n$i@example.org\r\nTo: bob@example.com\r\nSubject: New $i\r\n"
                ."Date: Tue, 03 Mar 2020 10:00:00 +0000\r\nMessage-ID: <n$i@x>\r\n\r\ntext\r\n");
        }
        // a new login, so everything is listed again
        $t = $this->open($p, ['st_only_read' => true], true);   // must not make a filter delete for good
        $mail = self::bySubject($t);
        // "2@example.org" is an address of its own, not the end of n2@example.org
        $this->assertSame([...$old, 'New 2', 'New 4'], array_keys($mail));
        $this->assertSame([1, 0, 0], array_map(fn ($s) => (int) $mail[$s]['unread'], ['Mail 1', 'New 2', 'New 4']));
        $this->assertSame(['New 1'], array_keys(self::bySubject($t, 'trash')));
        $this->assertSame(['New 3'], array_keys(self::bySubject($t, 'Lists')));
        $this->assertTrue($t->mailSetFlag($mail['New 4'], 'seen', '-'));
        if ($p == IMAP) {
            $msg = self::bySubject($t, 'trash')['New 1'];
            $this->assertTrue($t->mailMoveMsg($msg, 'inbox'));
        }
        self::close($t);

        $t = $this->open($p, [], true);
        $mail = self::bySubject($t);
        $this->assertSame($p == IMAP, isset($mail['New 1']), 'taken from the trash, and put back there');
        if ($p == IMAP) {
            $this->assertSame(1, (int) $mail['New 4']['unread'], 'filtered twice');
        }
    }

    #[DataProvider('protocols')]
    public function testEmptyFolder(int $p): void
    {
        $t = $this->open($p, [], true);
        $msg = self::bySubject($t)['Mail 1'];
        $t->mailDeleteMsg($msg);
        $t->mailExpunge();
        $this->assertCount(1, $t->mailListMsgs('trash'));
        $this->assertTrue($t->emptyFolder('trash'));
        $this->assertSame([], $t->mailListMsgs('trash'));
        $this->assertCount(4, $t->mailListMsgs('inbox'));
    }

    #[DataProvider('protocols')]
    public function testDeletingAFolderRemovesItsDirectory(int $p): void
    {
        $t = $this->open($p, [], true);
        $this->assertTrue($t->mailCreateBox('Lists'));
        $dir = $t->userfolder.$t->getBoxDir('Lists');
        mkdir("$dir/sub");
        file_put_contents("$dir/sub/x", 'x');
        file_put_contents("$dir/0", 'x');
        $this->assertTrue($t->mailDeleteBox('Lists'));
        clearstatcache();
        $this->assertDirectoryDoesNotExist($dir);
        self::close($t);
    }

    #[DataProvider('protocols')]
    public function testDeletingAFolderDoesNotFollowLinks(int $p): void
    {
        $t = $this->open($p, [], true);
        $this->assertTrue($t->mailCreateBox('Lists'));
        $dir = $t->userfolder.$t->getBoxDir('Lists');
        mkdir($outside = $t->userfolder.'outside');
        file_put_contents("$outside/keep", 'x');
        symlink($outside, "$dir/link");
        $this->assertTrue($t->mailDeleteBox('Lists'));
        clearstatcache();
        $this->assertFileExists("$outside/keep");
        $this->assertDirectoryDoesNotExist($dir);
        self::close($t);
    }

    public function testImapFollowsChangesMadeElsewhere(): void
    {
        $t = $this->open(IMAP, [], true);
        $mail = self::bySubject($t);
        $this->assertTrue($t->mailSetFlag($mail['Mail 1'], 'seen', '+'));
        self::close($t);
        $this->assertSame('\\SEEN', $this->server->messages('INBOX')[1]['flags']);
        $this->server->setFlag('INBOX', 1, 'seen', false);
        $this->server->setFlag('INBOX', 2, 'seen', true);
        $this->server->setFlag('INBOX', 5, 'deleted', true);
        $this->server->expunge('INBOX', [5]);
        $this->server->append('INBOX', "Subject: Mail 6\r\nDate: Mon, 02 Mar 2020 11:00:00 +0000\r\n\r\nnew\r\n");
        $this->server->createFolder('Elsewhere');

        $t = $this->open(IMAP);
        $t->makeStale('inbox');
        $mail = self::bySubject($t);
        $this->assertSame(['Mail 1', 'Mail 2', 'Mail 3', 'Mail 4', 'Mail 6'], array_keys($mail));
        $this->assertSame([1, 0], [(int) $mail['Mail 1']['unread'], (int) $mail['Mail 2']['unread']]);
        $this->assertSame([5, 4], [$t->tdb->folders['inbox']['count'], $t->tdb->folders['inbox']['unread']]);
        $this->assertArrayHasKey('Elsewhere', $t->mailListBoxes('*'));
    }

    public function testImapUsesTheServersOwnFolders(): void
    {
        $this->server->createFolder('Sent Items');
        $this->server->createFolder('Trash');
        $t = $this->open(IMAP, [], true);
        $this->assertTrue($t->mailSaveMessage('sent', "Subject: Out\r\nDate: Mon, 02 Mar 2020 11:00:00 +0000\r\n\r\nhi\r\n", '\\SEEN'));
        $msg = self::bySubject($t)['Mail 1'];
        $this->assertTrue($t->mailDeleteMsg($msg));
        $t->mailExpunge();
        $this->assertSame(['Out'], $this->onServer('Sent Items'));
        $this->assertSame(['Mail 1'], $this->onServer('Trash'));
        $this->assertNotContains('trash', $this->server->folders());
        $this->assertSame(['Out'], array_keys(self::bySubject($t, 'sent')));
        $this->assertArrayNotHasKey('Trash', $t->tdb->folders);
        // they hold mail from other programs too, so logging out leaves them alone
        $t->cleanupDirs($t->userfolder, true);
        $this->assertSame(['Mail 1'], $this->onServer('Trash'));
        // unless the user asked for it
        self::close($t);
        $t = $this->open(IMAP, ['empty_trash' => true]);
        $t->cleanupDirs($t->userfolder, true);
        $this->assertSame([], $this->onServer('Trash'));
    }

    public function testSavedPreferencesWithoutKeepOnServerGetTheDefault(): void
    {
        $t = $this->open(IMAP, [], true);
        $t->savePrefs(['rpp' => 50]);
        $t->loadPrefs('bob@example.com');
        $this->assertSame([50, true], [$t->prefs['rpp'], $t->prefs['keep_on_server']]);
    }
}
