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
            // the test Dovecot sometimes closes a TLS connection right after login
            for ($try = 1; ; $try++) {
                $t = $this->open($p, [], false, $mode);
                $mail = self::bySubject($t);
                $dropped = !$mail && !$t->mailConnected();
                self::close($t);
                if (!$dropped || $try == 5) {
                    break;
                }
                usleep(200000 * $try);
            }
            $this->assertCount(5, $mail, "$mode, attempt $try");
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

    public const OLD = ['Mail 1', 'Mail 2', 'Mail 3', 'Mail 4', 'Mail 5'];
    public const SPAM = ['spamlevel' => 3];

    private function deliver(string $subject, string $extra = ''): void
    {
        $this->server->append('INBOX', "From: s@example.org\r\nTo: bob@example.com\r\nSubject: $subject\r\n"
            ."Date: Tue, 03 Mar 2020 10:00:00 +0000\r\nMessage-ID: <".md5($subject)."@x>\r\n$extra\r\ntext of $subject\r\n");
    }

    /** The mail that is there at the first login */
    private function firstLogin(int $p, array $prefs): void
    {
        $t = $this->open($p, $prefs, true);
        $this->assertSame(self::OLD, array_keys(self::bySubject($t)));
        self::close($t);
    }

    private function assertSubjects(array $expected, array $actual): void
    {
        sort($expected);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    #[DataProvider('protocols')]
    public function testSpamStaysInTheInboxUnlessALevelIsChosen(int $p): void
    {
        $this->firstLogin($p, []);
        $this->deliver('*****SPAM***** offer');
        $this->deliver('Scored', "X-Spam-Level: *********\r\n");

        $t = $this->open($p, [], true);
        $new = [...self::OLD, '*****SPAM***** offer', 'Scored'];
        $this->assertSubjects($new, array_keys(self::bySubject($t)));
        $this->assertSame([], self::bySubject($t, 'spam'));
        $this->assertFalse($t->havespam);
        self::close($t);
        $this->assertSubjects($new, $this->onServer());
    }

    public static function protocolsAndKeeping(): array
    {
        return ['IMAP' => [IMAP, true], 'POP3' => [POP3, true],
            'IMAP, not kept' => [IMAP, false], 'POP3, not kept' => [POP3, false]];
    }

    #[DataProvider('protocolsAndKeeping')]
    public function testArrivingSpamIsMovedOnce(int $p, bool $keep): void
    {
        $prefs = self::SPAM + ['keep_on_server' => $keep];
        $this->firstLogin($p, $prefs);
        $spam = ['*****SPAM***** offer', '*****virus***** file', 'Scored three', 'Plussed three'];
        $this->deliver($spam[0]);
        $this->deliver($spam[1]);
        $this->deliver($spam[2], "X-Spam-Level: ***\r\n");
        $this->deliver('Scored two', "X-Spam-Level: **\r\n");
        $this->deliver('Re: *****SPAM***** talk');
        $this->deliver($spam[3], "X-Spam-Level: +++\r\n");
        $this->deliver('Plussed two', "X-Spam-Level: ++\r\n");
        $left = [...self::OLD, 'Scored two', 'Re: *****SPAM***** talk', 'Plussed two'];

        foreach ([true, false] as $moving) {
            $t = $this->open($p, $prefs, true);
            $t->makeStale('inbox');     // a login only does that for mail that stays on the server
            $inbox = self::bySubject($t);
            $this->assertSubjects($left, array_keys($inbox));
            $this->assertSame(count($left), (int) $t->tdb->folders['inbox']['count']);
            $this->assertSame($moving, $t->havespam);
            if ($p == IMAP) {
                // with "keep on server" off, reading one below takes it off there
                $this->assertSubjects($keep || $moving ? $spam : [], $this->onServer('spam'));
            }
            $moved = $t->mailListMsgs('spam');
            $this->assertSubjects($spam, array_column($moved, 'subject'));
            foreach ($moved as $msg) {
                $this->assertStringContainsString('text of '.$msg['subject'], $this->text($t, $msg));
            }
            self::close($t);
            $this->assertSubjects($left, $this->onServer());
        }
    }

    #[DataProvider('protocols')]
    public function testSpamThereAtTheFirstLoginStays(int $p): void
    {
        $this->deliver('*****SPAM***** old', "X-Spam-Level: *****\r\n");
        foreach ([1, 2] as $login) {
            $t = $this->open($p, self::SPAM, true);
            $this->assertArrayHasKey('*****SPAM***** old', self::bySubject($t), "login $login");
            $this->assertSame([], self::bySubject($t, 'spam'));
            self::close($t);
        }
        $this->assertContains('*****SPAM***** old', $this->onServer());
    }

    #[DataProvider('protocols')]
    public function testFiltersGoBeforeTheSpamCheck(int $p): void
    {
        $t = $this->open($p, self::SPAM, true);
        self::bySubject($t);
        $t->mailCreateBox('Lists');
        $filter = fn ($type, $match, $moveto = '') => ['type' => $type, 'field' => FL_FIELD_SUBJECT,
            'match' => $match, 'moveto' => $moveto];
        $t->saveFilters([
            $filter(FL_TYPE_MOVE, 'list', 'Lists'),
            $filter(FL_TYPE_DELETE, 'drop'),
            $filter(FL_TYPE_MOVE, 'nowhere', 'No such folder'),
            $filter(FL_TYPE_MARK_READ, 'SPAM'),
        ]);
        self::close($t);
        foreach (['list', 'drop', 'nowhere', 'other'] as $word) {
            $this->deliver("*****SPAM***** $word");
        }

        $t = $this->open($p, self::SPAM, true);
        $this->assertSubjects(self::OLD, array_keys(self::bySubject($t)));
        $this->assertSame(['*****SPAM***** list'], array_keys(self::bySubject($t, 'Lists')));
        $this->assertSame(['*****SPAM***** drop'], array_keys(self::bySubject($t, 'trash')));
        $spam = self::bySubject($t, 'spam');
        $this->assertSubjects(['*****SPAM***** nowhere', '*****SPAM***** other'], array_keys($spam));
        $this->assertSame(0, (int) $spam['*****SPAM***** other']['unread'], 'marked read first');
    }

    #[DataProvider('protocols')]
    public function testSpamThatComesBackIsNotMovedAgain(int $p): void
    {
        $this->firstLogin($p, self::SPAM);
        $this->deliver('*****SPAM***** wanted');
        $t = $this->open($p, self::SPAM, true);
        $this->assertArrayNotHasKey('*****SPAM***** wanted', self::bySubject($t));
        $msg = self::bySubject($t, 'spam')['*****SPAM***** wanted'];
        if ($p == IMAP) {
            $this->assertTrue($t->mailMoveMsg($msg, 'inbox'));
            $t->mailExpunge();
            self::close($t);
        } else {
            // POP3 cannot move to the inbox: the server delivers it a second time
            self::close($t);
            $this->deliver('*****SPAM***** wanted');
        }

        foreach ([1, 2] as $login) {
            $t = $this->open($p, self::SPAM, true);
            $this->assertArrayHasKey('*****SPAM***** wanted', self::bySubject($t), "login $login");
            $this->assertCount($p == IMAP ? 0 : 1, $t->mailListMsgs('spam'));
            self::close($t);
        }
        $this->assertContains('*****SPAM***** wanted', $this->onServer());
    }

    /** A server can file spam itself, so that Telaen never sees it in the inbox */
    public function testSpamRescuedFromTheSpamFolderStays(): void
    {
        $this->server->createFolder('spam');
        $file = fn ($word, $id = true) => $this->server->append('spam', "Subject: *****SPAM***** $word\r\n"
            .($id ? "Message-ID: <$word@x>\r\n" : '')."Date: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
        $file('old');
        $this->firstLogin(IMAP, self::SPAM);
        $file('direct');
        $file('anonymous', false);
        $file('detour');

        $t = $this->open(IMAP, self::SPAM, true);
        $t->mailCreateBox('Lists');
        $t->saveFilters([['type' => FL_TYPE_DELETE, 'field' => FL_FIELD_SUBJECT, 'match' => 'direct', 'moveto' => '']]);
        $mail = self::bySubject($t, 'spam');
        foreach (['old' => 'inbox', 'direct' => 'inbox', 'anonymous' => 'inbox', 'detour' => 'Lists'] as $word => $to) {
            $msg = $mail["*****SPAM***** $word"];
            $this->assertTrue($t->mailMoveMsg($msg, $to), $word);
        }
        $t->mailExpunge();
        self::close($t);
        $t = $this->open(IMAP, self::SPAM, true);
        $msg = self::bySubject($t, 'Lists')['*****SPAM***** detour'];
        $this->assertTrue($t->mailMoveMsg($msg, 'inbox'));
        $t->mailExpunge();
        self::close($t);

        $rescued = [...self::OLD, '*****SPAM***** old', '*****SPAM***** direct', '*****SPAM***** anonymous',
            '*****SPAM***** detour'];
        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertSubjects($rescued, array_keys(self::bySubject($t)));
        $this->assertSame([], self::bySubject($t, 'spam'));
        $this->assertSame([], self::bySubject($t, 'trash'));
        $this->assertFalse($t->havespam);
        self::close($t);

        // other mail is checked as before
        $this->deliver('*****SPAM***** later');
        $this->server->append('INBOX', "Subject: *****SPAM***** also anonymous\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertSubjects($rescued, array_keys(self::bySubject($t)));
        $this->assertSubjects(['*****SPAM***** later', '*****SPAM***** also anonymous'], array_keys(self::bySubject($t, 'spam')));
    }

    #[DataProvider('protocols')]
    public function testAMoveThatFailsStillCountsAsSeen(int $p): void
    {
        $mail = "Subject: *****SPAM***** gone\r\nMessage-ID: <".md5('*****SPAM***** gone')."@x>\r\n"
            ."Date: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n";
        $this->firstLogin($p, self::SPAM);
        if ($p == IMAP) {
            $this->server->createFolder('spam');
            $this->server->append('spam', $mail);
        }
        $t = $this->open($p, self::SPAM, true);
        if ($p == POP3) {
            $this->assertTrue($t->mailSaveMessage('spam', $mail));
        }
        $msg = self::bySubject($t, 'spam')['*****SPAM***** gone'];
        if ($p == IMAP) {
            $this->server->setFlag('spam', 1, 'deleted', true);
            $this->server->expunge('spam', [1]);
        }
        $this->assertFalse(@$t->mailMoveMsg($msg, 'inbox'));     // POP3 never can
        self::close($t);

        $this->deliver('*****SPAM***** gone');
        $t = $this->open($p, self::SPAM, true);
        // recorded before the move was tried, so that half a move cannot send it back
        $this->assertArrayHasKey('*****SPAM***** gone', self::bySubject($t));
        $this->assertFalse($t->havespam);
    }

    public function testMailMovedIntoTheInboxFromAnyFolderIsNotNew(): void
    {
        foreach (['Archive', 'trash', 'Lists'] as $folder) {
            $this->server->createFolder($folder);
            $this->server->append($folder, "Subject: *****SPAM***** in $folder\r\nMessage-ID: <$folder@x>\r\n"
                ."Date: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
        }
        $this->firstLogin(IMAP, self::SPAM);

        $t = $this->open(IMAP, self::SPAM, true);
        foreach (['Archive', 'trash', 'Lists'] as $folder) {
            $msg = self::bySubject($t, $folder)["*****SPAM***** in $folder"];
            $this->assertTrue($t->mailMoveMsg($msg, 'inbox'), $folder);
        }
        $t->mailExpunge();
        self::close($t);

        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertSubjects([...self::OLD, '*****SPAM***** in Archive', '*****SPAM***** in trash', '*****SPAM***** in Lists'],
            array_keys(self::bySubject($t)));
        $this->assertSame([], self::bySubject($t, 'spam'));
    }

    public function testMailThatTelaenTrashedIsNotNewWhenAnotherProgramRestoresIt(): void
    {
        $mail = "Subject: *****SPAM***** binned\r\nMessage-ID: <binned@x>\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n";
        $this->server->createFolder('spam');
        $this->server->createFolder('trash');
        $this->server->append('spam', $mail);
        $this->firstLogin(IMAP, self::SPAM);

        $t = $this->open(IMAP, self::SPAM, true);
        $msg = self::bySubject($t, 'spam')['*****SPAM***** binned'];
        $this->assertTrue($t->mailDeleteMsg($msg, true));
        $t->mailExpunge();
        self::close($t);
        $this->assertSame(['*****SPAM***** binned'], $this->onServer('trash'));
        $this->server->append('INBOX', $mail);

        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertArrayHasKey('*****SPAM***** binned', self::bySubject($t));
    }

    #[DataProvider('protocols')]
    public function testAStatusTheServerAddsDoesNotMakeMailNew(int $p): void
    {
        $head = "Subject: *****SPAM***** marked\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000";
        $this->firstLogin($p, []);
        $this->server->append('INBOX', "$head\r\n\r\ntext\r\n");
        $t = $this->open($p, [], true);
        $this->assertArrayHasKey('*****SPAM***** marked', self::bySubject($t));
        self::close($t);

        // what some servers do to a message once it has been looked at
        $uid = array_key_last($this->server->messages('INBOX'));
        $this->server->setFlag('INBOX', $uid, 'deleted', true);
        $this->server->expunge('INBOX', [$uid]);
        $this->server->append('INBOX', "$head\r\nStatus: RO\r\n\r\ntext\r\n");

        $t = $this->open($p, self::SPAM, true);
        $this->assertArrayHasKey('*****SPAM***** marked', self::bySubject($t));
        $this->assertFalse($t->havespam);
    }

    public function testOnlyWhatTheServerAddsIsLeftOutOfTheKey(): void
    {
        $method = new \ReflectionMethod(Telaen::class, '_seenKey');
        $t = new Telaen();
        $key = fn ($header, $id = '') => $method->invoke($t, ['message-id' => $id, 'header' => $header]);
        $head = "From: a@b\r\nSubject: Status: x\r\nX-Spam-Status: No";
        $this->assertSame(md5($head), $key($head), 'keys from before must stay');
        foreach (["Status: RO\r\n$head", "$head\r\nStatus: RO", "$head\r\nX-Status: A\r\nstatus: O",
            str_replace("\r\nSubject", "\r\nStatus: \r\nSubject", $head)] as $marked) {
            $this->assertSame(md5($head), $key($marked), $marked);
        }
        $this->assertSame(md5('id@x'), $key($head, 'id@x'));
    }

    public function testMailNotReadAtTheFirstListingStaysOld(): void
    {
        $this->deliver('Sixth');
        $t = $this->open(POP3, [], true);
        $t->saveFilters([['type' => FL_TYPE_DELETE, 'field' => FL_FIELD_SUBJECT, 'match' => 'Mail', 'moveto' => '']]);
        $t->mailListMsgs('inbox', 5, 20);     // the page after the first five, so their headers are not read
        $this->assertSubjects([...self::OLD, 'Sixth'], array_keys(self::bySubject($t)));
        $this->assertSame([], self::bySubject($t, 'trash'));
    }

    #[DataProvider('protocols')]
    public function testLogoutEmptiesMovedSpamAsTheShippedSettingsSay(int $p): void
    {
        $prefs = self::SPAM + ['st_only_read' => true, 'send_to_trash' => true, 'empty_trash' => true, 'empty_spam' => true];
        $this->firstLogin($p, $prefs);
        $this->deliver('*****SPAM***** unread');
        $this->deliver('*****SPAM***** read');
        $t = $this->open($p, $prefs, true);
        self::bySubject($t);
        $msg = self::bySubject($t, 'spam')['*****SPAM***** read'];
        $this->text($t, $msg);
        $this->assertTrue($t->mailSetFlag($msg, 'seen', '+'));
        $t->cleanupDirs($t->userfolder, true);
        self::close($t);

        $t = $this->open($p, $prefs, true);
        $this->assertSubjects(self::OLD, array_keys(self::bySubject($t)));
        $this->assertSame([], self::bySubject($t, 'spam'));
        $this->assertSame(['*****SPAM***** read'], array_keys(self::bySubject($t, 'trash')));
        self::close($t);
        $this->assertSubjects(self::OLD, $this->onServer());
    }

    #[DataProvider('protocols')]
    public function testSpamThatCannotBeMovedIsKept(int $p): void
    {
        $this->firstLogin($p, self::SPAM);
        $this->deliver('*****SPAM***** stuck');
        $t = $this->open($p, self::SPAM, true);
        if ($p == IMAP) {
            unset($t->tdb->folders['spam']);    // nowhere to go
        } else {
            chmod($this->home.'spam', 0500);
        }
        $inbox = @self::bySubject($t);
        if ($p == POP3) {
            chmod($this->home.'spam', 0700);
        }
        $this->assertArrayHasKey('*****SPAM***** stuck', $inbox);
        $this->assertStringContainsString('text of', $this->text($t, $inbox['*****SPAM***** stuck']));
        $this->assertFalse($t->havespam);
        self::close($t);
        $this->assertContains('*****SPAM***** stuck', $this->onServer());
    }

    /** What another mail program does to move a message */
    private function movedElsewhere(string $from, string $subject, string $to): void
    {
        foreach ($this->server->headers($from, array_keys($this->server->messages($from))) as $uid => $header) {
            if (str_contains($header, "Subject: $subject\r\n")) {
                $this->assertTrue($this->server->copy($from, $uid, $to));
                $this->server->setFlag($from, $uid, 'deleted', true);
                $this->server->expunge($from, [$uid]);
                return;
            }
        }
        $this->fail("no $subject in $from");
    }

    #[DataProvider('protocols')]
    public function testMailTelaenMovedToSpamStaysWhenItComesBack(int $p): void
    {
        $subject = '*****SPAM***** misfiled';
        $mail = "Subject: $subject\r\nMessage-ID: <misfiled@x>\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n";
        $this->firstLogin($p, self::SPAM);
        $t = $this->open($p, self::SPAM, true);
        $this->assertTrue($t->mailCreateBox('Lists'));
        $this->assertTrue($p == IMAP ? $this->server->append('Lists', $mail) : $t->mailSaveMessage('Lists', $mail));
        $msg = self::bySubject($t, 'Lists')[$subject];
        $this->assertTrue($t->mailMoveMsg($msg, 'spam'));
        $t->mailExpunge();
        self::close($t);
        if ($p == IMAP) {
            $this->movedElsewhere('spam', $subject, 'INBOX');
        } else {
            $this->server->append('INBOX', $mail);      // the server delivers it again
        }

        $t = $this->open($p, self::SPAM, true);
        $this->assertArrayHasKey($subject, self::bySubject($t));
        $this->assertFalse($t->havespam);
    }

    public function testUnreadMailBroughtBackFromAListedFolderStays(): void
    {
        foreach (['Archive', 'spam'] as $folder) {
            $this->server->createFolder($folder);
        }
        $this->firstLogin(IMAP, self::SPAM);
        $back = ['*****SPAM***** in Archive', '*****SPAM***** in spam'];
        foreach (['Archive', 'spam'] as $i => $folder) {
            // put there by the server itself, so never seen in the inbox
            $this->server->append($folder, "Subject: $back[$i]\r\nMessage-ID: <$folder@x>\r\n"
                ."Date: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, self::SPAM, true);
        self::bySubject($t, 'Archive');
        self::bySubject($t, 'spam');
        $t->saveFilters([['type' => FL_TYPE_MARK_READ, 'field' => FL_FIELD_SUBJECT, 'match' => 'in spam', 'moveto' => '']]);
        self::close($t);
        foreach (['Archive', 'spam'] as $i => $folder) {
            $this->movedElsewhere($folder, $back[$i], 'INBOX');
        }
        $this->deliver('*****SPAM***** new');

        $t = $this->open(IMAP, self::SPAM, true);
        $inbox = self::bySubject($t);
        $this->assertSubjects([...self::OLD, ...$back], array_keys($inbox));
        $this->assertSame(0, (int) $inbox[$back[1]]['unread'], 'the filters still apply');
        $this->assertSame(['*****SPAM***** new'], array_keys(self::bySubject($t, 'spam')));
    }

    public static function filtered(): array
    {
        return ['move' => ['Lists'], 'delete' => ['trash']];
    }

    /** A server may file a copy of arriving mail elsewhere, and that folder be opened first */
    #[DataProvider('filtered')]
    public function testMailWithACopyListedElsewhereIsStillFiltered(string $to): void
    {
        $this->server->createFolder('AllMail');
        $t = $this->open(IMAP, self::SPAM, true);
        self::bySubject($t);
        $this->assertTrue($t->mailCreateBox('Lists'));
        $t->saveFilters([['type' => $to == 'trash' ? FL_TYPE_DELETE : FL_TYPE_MOVE, 'field' => FL_FIELD_SUBJECT,
            'match' => 'blocked', 'moveto' => $to]]);
        self::close($t);
        $mail = "Subject: blocked offer\r\nMessage-ID: <offer@x>\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n";
        $this->server->append('INBOX', $mail);
        $this->server->append('AllMail', $mail);

        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertSame(['blocked offer'], array_keys(self::bySubject($t, 'AllMail')));
        $this->assertSame(self::OLD, array_keys(self::bySubject($t)));
        $this->assertSame(['blocked offer'], array_keys(self::bySubject($t, $to)));
    }

    public static function sentFolders(): array
    {
        return ['IMAP' => [IMAP, 'sent'], "IMAP, the server's name" => [IMAP, 'Sent Items'], 'POP3' => [POP3, 'sent']];
    }

    /** A mailing list sends one's own post back, and mail to oneself arrives */
    #[DataProvider('sentFolders')]
    public function testMailWithACopyInSentIsStillFiltered(int $p, string $sent): void
    {
        $this->server->createFolder($sent);
        $mail = "Subject: club post\r\nMessage-ID: <post@x>\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n";
        $spam = str_replace(['club post', '<post@x>'], ['*****SPAM***** echo', '<echo@x>'], $mail);
        $t = $this->open($p, self::SPAM, true);
        self::bySubject($t);
        $this->assertTrue($t->mailCreateBox('Lists'));
        $t->saveFilters([['type' => FL_TYPE_MOVE, 'field' => FL_FIELD_SUBJECT, 'match' => 'club', 'moveto' => 'Lists']]);
        $this->assertTrue($t->mailSaveMessage('sent', $mail) && $t->mailSaveMessage('sent', $spam));
        $this->assertSubjects(['club post', '*****SPAM***** echo'], array_keys(self::bySubject($t, 'sent')));
        self::close($t);
        if ($p == IMAP) {
            $this->assertSubjects(['club post', '*****SPAM***** echo'], $this->onServer($sent));
        }
        $this->server->append('INBOX', $mail);
        $this->server->append('INBOX', $spam);

        $t = $this->open($p, self::SPAM, true);
        $this->assertSame(self::OLD, array_keys(self::bySubject($t)));
        $this->assertSame(['club post'], array_keys(self::bySubject($t, 'Lists')));
        $this->assertSame(['*****SPAM***** echo'], array_keys(self::bySubject($t, 'spam')), 'Sent exempts nothing');
    }

    public function testMailAlreadyReadIsFilteredButNotCheckedForSpam(): void
    {
        $this->server->createFolder('spam');
        $this->server->createFolder('Lists');
        $t = $this->open(IMAP, self::SPAM, true);
        self::bySubject($t);
        $t->saveFilters([['type' => FL_TYPE_MOVE, 'field' => FL_FIELD_SUBJECT, 'match' => 'club', 'moveto' => 'Lists']]);
        self::close($t);
        $read = function (string $folder) {
            $this->server->setFlag($folder, array_key_last($this->server->messages($folder)), 'seen', true);
        };
        // filed by the server, then read and moved back elsewhere: Telaen never saw it in Spam
        $this->server->append('spam', "Subject: *****SPAM***** read\r\nDate: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
        $read('spam');
        $this->movedElsewhere('spam', '*****SPAM***** read', 'INBOX');
        $this->deliver('*****SPAM***** club news');
        $read('INBOX');
        $this->deliver('*****SPAM***** new');

        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertSubjects([...self::OLD, '*****SPAM***** read'], array_keys(self::bySubject($t)));
        $this->assertSame(['*****SPAM***** club news'], array_keys(self::bySubject($t, 'Lists')));
        $this->assertSame(['*****SPAM***** new'], array_keys(self::bySubject($t, 'spam')));
    }

    public static function headerlessMoves(): array
    {
        return ['out of Spam' => ['spam', 'inbox'], 'into Spam' => ['Lists', 'spam']];
    }

    #[DataProvider('headerlessMoves')]
    public function testMailListedWithoutItsHeaderIsStillRememberedWhenMoved(string $from, string $to): void
    {
        $this->server->createFolder('spam');
        $this->server->createFolder('Lists');
        $this->firstLogin(IMAP, self::SPAM);
        $bare = ['*****SPAM***** bare 0', '*****SPAM***** bare 1'];
        foreach (["Message-ID: <named@x>\r\n", ''] as $i => $id) {
            $this->server->append($from, "Subject: $bare[$i]\r\n{$id}Date: Tue, 03 Mar 2020 10:00:00 +0000\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, self::SPAM, true);
        // rows without headers, as when the connection is lost after the listing
        (new \ReflectionMethod(Telaen::class, '_mailListMsgsImap'))->invoke($t, $from);
        $rows = $t->tdb->getMessages($from, true);
        $this->assertSame(['', ''], array_column($rows, 'header'));
        foreach ($rows as $msg) {
            $this->assertTrue($t->mailMoveMsg($msg, $to));
        }
        $t->mailExpunge();
        self::close($t);
        if ($to == 'spam') {
            foreach ($bare as $subject) {
                $this->movedElsewhere('spam', $subject, 'INBOX');
            }
        }

        $t = $this->open(IMAP, self::SPAM, true);
        $this->assertSubjects([...self::OLD, ...$bare], array_keys(self::bySubject($t)));
        $this->assertSame([], self::bySubject($t, 'spam'));
    }

    #[DataProvider('protocols')]
    public function testMailArrivingInAMailboxThatWasEmptyIsChecked(int $p): void
    {
        $uids = array_keys($this->server->messages('INBOX'));
        foreach ($uids as $uid) {
            $this->server->setFlag('INBOX', $uid, 'deleted', true);
        }
        $this->server->expunge('INBOX', $uids);
        $t = $this->open($p, self::SPAM, true);
        $this->assertSame([], self::bySubject($t));
        self::close($t);

        $this->deliver('*****SPAM***** first');
        $t = $this->open($p, self::SPAM, true);
        $this->assertSame([], self::bySubject($t));
        $this->assertSame(['*****SPAM***** first'], array_keys(self::bySubject($t, 'spam')));
    }

    public static function failedListings(): array
    {
        return ['IMAP' => [IMAP, false], 'POP3' => [POP3, false], 'POP3, sizes but no ids' => [POP3, true]];
    }

    #[DataProvider('failedListings')]
    public function testAFailedListingIsNotTheFirstLook(int $p, bool $noIds): void
    {
        $this->deliver('*****SPAM***** old');
        $t = $this->open($p, self::SPAM, true);
        if ($noIds) {
            (new \ReflectionProperty(Telaen::class, '_pop_uidls'))->setValue($t, []);
        } else {
            $t->mailDisconnect();
            $t->mail_port = 1;      // nothing listens there
        }
        $this->assertSame([], @$t->mailListMsgs('inbox'));
        self::close($t);

        $t = $this->open($p, self::SPAM, true);
        $this->assertArrayHasKey('*****SPAM***** old', self::bySubject($t));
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
