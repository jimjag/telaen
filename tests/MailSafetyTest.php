<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use Telaen\ImapClient;
use Telaen\Telaen;

/** Nothing may be lost when a step fails half way */
class MailSafetyTest extends MailTestCase
{
    private const OFF = ['keep_on_server' => false];

    private function append(string $body, string $subject = 'Extra'): void
    {
        $this->server->append('INBOX', "From: x@example.org\r\nSubject: $subject\r\nDate: Mon, 02 Mar 2020 12:00:00 +0000\r\n"
            ."Message-ID: <".md5($body)."@x>\r\nContent-Type: text/plain\r\n\r\n$body");
    }

    /** Run $do with Telaen connected through a proxy that hangs up at $marker, or is late with it */
    private function cutAt(string $marker, Telaen $t, callable $do, float $delay = 0): mixed
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $proc = proc_open([PHP_BINARY, __DIR__.'/smoke/cutproxy.php', (string) $port, (string) $t->mail_port, $marker,
            (string) $delay], [], $pipes);
        try {
            for ($i = 0; $i < 50 && !($c = @stream_socket_client("tcp://127.0.0.1:$port")); $i++) {
                usleep(50000);
            }
            fclose($c);
            $t->mailDisconnect();
            [$real, $t->mail_port] = [$t->mail_port, $port];
            $result = @$do();
            @$t->mailDisconnect();
            $t->mail_port = $real;
            return $result;
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }

    #[DataProvider('protocols')]
    public function testConnectionLostInTheMiddleOfAMessage(int $p): void
    {
        foreach (['One' => self::OFF, 'Two' => []] as $subject => $prefs) {
            $this->append(str_repeat("$subject text\r\n", 3000)."CUT HERE\r\nthe rest\r\n", $subject);
            $t = $this->open($p, $prefs, true);
            $t->makeStale('inbox');
            $msg = self::bySubject($t)[$subject];
            $this->assertFalse($this->cutAt('CUT HERE', $t, fn () => $t->mailRetrMsg($msg, false)));
            $this->assertFileDoesNotExist($t->getPath($msg)[0]);
            self::close($t);
            $this->assertContains($subject, $this->onServer());
            // and it can be read once the server is back
            $t = $this->open($p, $prefs);
            $this->assertStringContainsString('the rest', $this->text($t, self::bySubject($t)[$subject]));
            $this->assertSame([], $this->files('/\.tmp$/'));
            self::close($t);
            $this->assertSame((bool) $prefs, !in_array($subject, $this->onServer()));
        }
    }

    /** A header that does not come at the first login must not make old mail count as new later */
    #[DataProvider('protocols')]
    public function testOldMailWhoseHeaderWasLostStaysOld(int $p): void
    {
        $this->append("old\r\n", '*****SPAM***** old');
        $t = $this->open($p, ['spamlevel' => 3], true);
        $this->cutAt('*****SPAM***** old', $t, fn () => $t->mailListMsgs('inbox'));
        $headers = array_column($t->tdb->getMessages('inbox', true), 'header');
        $this->assertNotEmpty(array_filter($headers, fn ($h) => !$h), 'the header arrived after all');
        self::close($t);

        $this->append("new\r\n", '*****SPAM***** new');
        $t = $this->open($p, ['spamlevel' => 3], true);
        $mail = self::bySubject($t);
        $this->assertArrayHasKey('*****SPAM***** old', $mail);
        $this->assertArrayNotHasKey('*****SPAM***** new', $mail);
        self::close($t);
    }

    public function testAMoveWhoseRemovalFailsDoesNotSendTheCopyBack(): void
    {
        $t = $this->open(IMAP, ['spamlevel' => 3], true);
        self::bySubject($t);
        self::close($t);
        $this->server->createFolder('spam');
        $this->server->append('spam', "Subject: *****SPAM***** half\r\nMessage-ID: <half@x>\r\n\r\ntext\r\n");

        $t = $this->open(IMAP, ['spamlevel' => 3], true);
        $msg = self::bySubject($t, 'spam')['*****SPAM***** half'];
        // the copy is made, and the answer to flagging the original is lost
        $this->assertFalse($this->cutAt('OK Store', $t, fn () => $t->mailMoveMsg($msg, 'inbox')));
        self::close($t);
        $this->assertContains('*****SPAM***** half', $this->onServer());

        $t = $this->open(IMAP, ['spamlevel' => 3], true);
        $this->assertArrayHasKey('*****SPAM***** half', self::bySubject($t));
        $this->assertFalse($t->havespam);
        self::close($t);
    }

    public static function toTrashOrForGood(): array
    {
        return ['to the trash' => [true], 'for good' => [false]];
    }

    #[DataProvider('toTrashOrForGood')]
    public function testNumbersFromADroppedPop3ConnectionAreNotUsed(bool $trash): void
    {
        $this->append("CUT HERE\r\n", 'Cut');
        $t = $this->open(POP3, [], true);
        $mail = self::bySubject($t);
        $this->cutAt('CUT HERE', $t, function () use ($t, $mail, $trash) {
            [$five, $cut] = [$mail['Mail 5'], $mail['Cut']];
            $this->assertNotFalse($t->mailRetrMsg($five, false));     // the numbers are listed on this connection
            $this->assertFalse($t->mailRetrMsg($cut, false));
            // another program removes a message, so the later ones move up a number
            $this->server->setFlag('INBOX', 1, 'deleted', true);
            $this->server->expunge('INBOX', [1]);
            $three = $mail['Mail 3'];
            $this->assertTrue($t->mailDeleteMsg($three, $trash));
        });
        $this->assertSame(['Cut', 'Mail 2', 'Mail 4', 'Mail 5'], $this->onServer());
        if ($trash) {
            $this->assertStringContainsString('Text of mail 3', $this->text($t, self::bySubject($t, 'trash')['Mail 3']));
        }
        self::close($t);
    }

    public function testAHungUpPop3ConnectionIsLoggedInAgain(): void
    {
        $t = $this->open(POP3, [], true);
        $mail = self::bySubject($t);
        [$two, $three] = [$mail['Mail 2'], $mail['Mail 3']];
        $this->assertNotFalse($t->mailRetrMsg($two, false));
        $hungUp = (new \ReflectionProperty($t, '_mail_connection'))->getValue($t);
        stream_socket_shutdown($hungUp, STREAM_SHUT_RDWR);
        $this->assertFalse(fgets($hungUp));     // as when a command gets no answer
        $this->assertTrue($t->mailDeleteMsg($three, false));
        self::close($t);
        $this->assertSame(['Mail 1', 'Mail 2', 'Mail 4', 'Mail 5'], $this->onServer());
    }

    public function testAReplyThatComesTooLateIsNotReadAsTheNextOne(): void
    {
        $this->append("SLOW\r\n", 'Slow');
        $t = $this->open(POP3, self::OFF, true);
        $mail = self::bySubject($t);
        $was = ini_set('default_socket_timeout', '1');
        try {
            // "+OK ... octets" is the first line of the answer to RETR
            $this->cutAt('octets', $t, function () use ($t, $mail) {
                [$slow, $two] = [$mail['Slow'], $mail['Mail 2']];
                $this->assertFalse($t->mailRetrMsg($slow, false));
                $this->assertNotFalse($t->mailRetrMsg($two, false));
                $this->assertStringContainsString('Text of mail 2', file_get_contents($t->getPath($two)[0]));
            }, 2.5);
        } finally {
            ini_set('default_socket_timeout', $was);
        }
        self::close($t);
        $this->assertSame(['Mail 1', 'Mail 3', 'Mail 4', 'Mail 5', 'Slow'], $this->onServer());
    }

    public function testALostLoginIsNotCarriedOnOverANewConnection(): void
    {
        $t = $this->open(POP3);
        // the server refuses CRAM-MD5, and the line drops while it says so
        $this->assertFalse($this->cutAt('Unsupported', $t, function () use ($t) {
            $t->capabilities['CRAM-MD5'] = 1;
            return $t->mailConnect() && $t->mailAuth();
        }));
    }

    public function testAServerThatIsGoneMakesDeletingFail(): void
    {
        $t = $this->open(POP3, [], true);
        $mail = self::bySubject($t);
        [$two, $three] = [$mail['Mail 2'], $mail['Mail 3']];
        $this->assertNotFalse($t->mailRetrMsg($two, false));
        $hungUp = (new \ReflectionProperty($t, '_mail_connection'))->getValue($t);
        stream_socket_shutdown($hungUp, STREAM_SHUT_RDWR);
        $this->assertFalse(fgets($hungUp));
        [$port, $t->mail_port] = [$t->mail_port, 1];
        $this->assertFalse(@$t->mailDeleteMsg($three, false));
        $t->mail_port = $port;
        self::close($t);
        $this->assertCount(5, $this->onServer());
    }

    public function testLoggingOutWithoutAnAnswer(): void
    {
        $t = $this->open(POP3);
        stream_socket_shutdown((new \ReflectionProperty($t, '_mail_connection'))->getValue($t), STREAM_SHUT_RDWR);
        $this->assertTrue(@$t->mailDisconnect());
        $this->assertFalse($t->mailConnected());
    }

    public function testACutRightAfterAStuffedDotIsNotTheEndOfTheMessage(): void
    {
        $this->append("first\r\n.hidden line\r\nthe rest\r\n", 'Dots');
        $t = $this->open(POP3, self::OFF, true);
        $msg = self::bySubject($t)['Dots'];
        // on the wire the line starts "..": hang up between the two dots
        $this->assertFalse($this->cutAt('.hidden', $t, fn () => $t->mailRetrMsg($msg, false)));
        $this->assertFileDoesNotExist($t->getPath($msg)[0]);
        self::close($t);
        $this->assertContains('Dots', $this->onServer());
        $t = $this->open(POP3, self::OFF);
        $msg = self::bySubject($t)['Dots'];
        $this->assertNotFalse($t->mailRetrMsg($msg, false));
        $this->assertStringContainsString("\r\n.hidden line\r\nthe rest\r\n", file_get_contents($t->getPath($msg)[0]));
        self::close($t);
    }

    public function testHeaderMissingFromTheListingIsFetchedWithTheBody(): void
    {
        $t = $this->open(IMAP, self::OFF, true);
        $msg = self::bySubject($t)['Mail 2'];
        $msg['header'] = '';
        $this->assertNotFalse($t->mailRetrMsg($msg, false));
        $this->assertStringContainsString("\r\nSubject: Mail 2\r\n", file_get_contents($this->home.$this->files('/\.eml$/')[0]));
    }

    #[DataProvider('protocols')]
    public function testNoRoomForTheMovedMessage(int $p): void
    {
        foreach (['Mail 3' => [], 'Mail 4' => self::OFF] as $subject => $prefs) {
            $t = $this->open($p, $prefs, true);
            isset($t->tdb->folders['Full']) || $t->mailCreateBox('Full');
            $msg = self::bySubject($t)[$subject];
            if ($prefs) {
                $this->text($t, $msg);  // now it is only here
            }
            foreach (['Full', 'trash'] as $folder) {
                chmod($this->home.$folder, 0500);
            }
            $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
            $moved = @$t->mailMoveMsg($msg, 'Full');
            $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
            $deleted = $msg ? @$t->mailDeleteMsg($msg) : null;
            foreach (['Full', 'trash'] as $folder) {
                chmod($this->home.$folder, 0700);
            }
            $t->mailExpunge();
            self::close($t);
            $t = $this->open($p, $prefs, true);
            $copies = 0;
            foreach (['inbox', 'Full', 'trash'] as $folder) {
                $t->makeStale($folder);
                foreach ($t->mailListMsgs($folder) as $m) {
                    if ($m['subject'] == $subject) {
                        $this->assertStringContainsString('Text of m'.substr($subject, 1), $this->text($t, $m));
                        $copies++;
                    }
                }
            }
            $this->assertSame(1, $copies, json_encode([$moved, $deleted, $prefs]));
            self::close($t);
        }
    }

    #[DataProvider('protocols')]
    public function testDatabaseThatCannotBeWritten(int $p): void
    {
        $t = $this->open($p, self::OFF, true);
        $msg = self::bySubject($t)['Mail 2'];
        $t->tdb->syncMessages();
        $t->tdb->busyTimeout(50);
        $other = new \SQLite3($this->home.'_infos/mboxes.db');
        $other->exec('BEGIN EXCLUSIVE');
        @$t->mailRetrMsg($msg, false);
        $t->mailExpunge();
        $other->exec('COMMIT');
        $other->close();
        @self::close($t);
        $this->assertContains('Mail 2', $this->onServer());
        $t = $this->open($p, [], true);
        $this->assertStringContainsString('Text of mail 2', $this->text($t, self::bySubject($t)['Mail 2']));
    }

    public function testFolderNamesThatCouldReachOtherFiles(): void
    {
        $t = $this->open(POP3, [], true);
        $this->assertNotSame([], $this->files('/mboxes.db/'));
        foreach (['.', '..', '_infos', '_INFOS', 'inbox', 'Trash', '', ' '] as $name) {
            $this->assertFalse($t->mailCreateBox($name), $name);
            $this->assertFalse(@$t->mailDeleteBox($name), $name);
        }
        $this->assertFalse(@$t->mailDeleteBox('never created'));
        $names = ['foo', 'Foo', 'Été', 'Ete', '...', 'a/b', '../x', '-rf'];
        foreach ($names as $name) {
            $this->assertTrue($t->mailCreateBox($name), $name);
        }
        $dirs = array_map(fn ($n) => strtolower($t->getBoxDir($n)), $names);
        $this->assertSame($dirs, array_values(array_unique($dirs)));
        foreach ($dirs as $d) {
            $this->assertDirectoryExists($this->home.$d);
            $this->assertStringNotContainsString('/', $d);
        }
        $msg = self::bySubject($t)['Mail 1'];
        $this->assertTrue($t->mailMoveMsg($msg, 'foo'));
        $this->assertTrue($t->mailDeleteBox('Foo'));
        $this->assertStringContainsString('Text of mail 1', $this->text($t, self::bySubject($t, 'foo')['Mail 1']));
        foreach ($t->tdb->folders as $f) {
            $this->assertDirectoryExists($this->home.$f['dirname']);
        }
    }

    #[DataProvider('protocols')]
    public function testMoveToAFolderThatIsGone(int $p): void
    {
        foreach ([[], self::OFF] as $prefs) {
            $t = $this->open($p, $prefs, true);
            $msg = self::bySubject($t)['Mail 5'];
            if ($prefs) {
                $this->text($t, $msg);
                $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
            }
            $this->assertFalse($t->mailMoveMsg($msg, 'Gone'));
            $t->mailExpunge();
            $this->assertArrayHasKey('Mail 5', self::bySubject($t));
            $this->assertStringContainsString('Text of mail 5', $this->text($t, $t->tdb->getMessage($msg['uidl'], 'inbox')));
            self::close($t);
            $this->assertNotContains('Gone', $this->server->folders());
        }
    }

    public function testFolderRenumberedByTheServer(): void
    {
        $mail = fn ($s) => "Subject: $s\r\nDate: Mon, 02 Mar 2020 12:00:00 +0000\r\n\r\ntext of $s\r\n";
        $this->server->createFolder('Foo');
        $this->server->append('Foo', $mail('Old 1'));
        $t = $this->open(IMAP, ['send_to_trash' => false], true);
        $old = self::bySubject($t, 'Foo')['Old 1'];
        self::close($t);
        sleep(1);   // Dovecot derives the new number from the time
        $this->server->deleteFolder('Foo');
        $this->server->createFolder('Foo');
        $this->server->append('Foo', $mail('New 1'));

        $t = $this->open(IMAP, ['send_to_trash' => false]);
        $msg = $t->tdb->getMessage($old['uidl'], 'Foo');
        $this->assertFalse($t->mailRetrMsg($msg, false));
        $this->assertFalse($t->mailDeleteMsg($msg));
        $this->assertFalse($t->mailMoveMsg($msg, 'inbox'));
        $this->assertFalse($t->mailSetFlag($msg, 'seen', '+'));
        $t->mailExpunge();
        $this->assertSame(['New 1'], $this->onServer('Foo'));
        $t->makeStale('Foo');
        $this->assertSame(['New 1'], array_keys(self::bySubject($t, 'Foo')));
    }

    public function testSameNumbersInTwoFoldersAreTwoMessages(): void
    {
        $t = $this->open(IMAP, self::OFF, true);
        $ids = [];
        foreach (['A', 'B'] as $f) {
            $this->server->createFolder($f);
            $this->server->append($f, "Subject: in $f\r\n\r\ntext\r\n");
        }
        $t->mailListBoxes('*');
        foreach (['A', 'B'] as $f) {
            $ids[$f] = array_column($t->mailListMsgs($f), 'uidl')[0];
            $v = $this->server->uidValidity($f);
            $this->assertNotSame(md5("$v:1"), $ids[$f], 'the folder is not part of the id');
        }
        $this->assertNotSame($ids['A'], $ids['B']);
        // and should ids ever clash, a move must not overwrite
        $a = self::bySubject($t, 'A')['in A'];
        $this->text($t, $a);
        $a = $t->tdb->getMessage($a['uidl'], 'A');
        $target = $t->getPath($a, 'B')[0];
        @mkdir(dirname($target), 0700, true);
        file_put_contents($target, 'someone else');
        $this->assertFalse(@$t->mailMoveMsg($a, 'B'));
        $this->assertSame('someone else', file_get_contents($target));
        $this->assertStringContainsString('text', $this->text($t, $t->tdb->getMessage($a['uidl'], 'A')));
    }

    #[DataProvider('protocols')]
    public function testUnknownSecuritySettingNeverMeansNone(int $p): void
    {
        foreach (['tls', 'TLS', 'none', 'yes'] as $value) {
            $t = new Telaen();
            $t->config = ['capa_override' => [], 'log_debug' => false, 'log_errors' => false] + $t->config;
            [$t->mail_protocol, $t->mail_server, $t->mail_security, $t->mail_user, $t->mail_pass]
                = [$p, '127.0.0.1', $value, $this->user, 'secret'];
            $t->mail_port = self::$dvPort + ($p == POP3 ? 2 : 0);
            $this->assertFalse(@$t->mailConnect(), $value);
        }
    }

    #[DataProvider('protocols')]
    public function testMailFoundOnDiskIsKept(int $p): void
    {
        $eml = "Subject: From 1.x\r\nDate: Mon, 02 Mar 2020 12:00:00 +0000\r\nMessage-ID: <old@x>\r\nX-UM-UIDL: ".md5('old')."\r\n\r\nold text\r\n";
        foreach (['inbox', 'sent'] as $folder) {
            mkdir($this->home.$folder);
            file_put_contents($this->home.$folder.'/old.eml', $eml);
        }
        for ($i = 0; $i < 2; $i++) {
            $t = $this->open($p, [], true);
            foreach (['inbox', 'sent'] as $folder) {
                $this->assertStringContainsString('old text', $this->text($t, self::bySubject($t, $folder)['From 1.x']));
                $this->assertCount($folder == 'inbox' ? 6 : 1, $t->mailListMsgs($folder));
            }
            $t->cleanupDirs($t->userfolder, true);
            self::close($t);
        }
        $this->assertCount(5, $this->onServer());
    }

    #[DataProvider('protocols')]
    public function testBodyArrivesExactly(int $p): void
    {
        $body = str_repeat('x', 8191).".\r\n.\r\n..two\r\n.one\r\n".str_repeat('y', 8190)."\r\n.\r\nafter\r\n";
        $this->append($body);
        $t = $this->open($p, self::OFF, true);
        $msg = self::bySubject($t)['Extra'];
        $this->assertSame($body, stream_get_contents($t->mailRetrMsg($msg, false)));
        self::close($t);
        $this->assertNotContains('Extra', $this->onServer());
        $this->assertStringEndsWith($body, file_get_contents($this->home.$this->files('/\.eml$/')[0]));
    }

    public function testBothTrashFoldersCanBeOpened(): void
    {
        // the server says that Bin is its trash, and has a folder called trash as well
        foreach (['Bin' => 'big', 'trash' => 'small'] as $folder => $what) {
            $this->server->createFolder($folder);
            $this->server->append($folder, "Subject: in $what\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, [], true);
        $found = [];
        foreach (array_keys($t->tdb->folders) as $f) {
            $found = array_merge($found, array_keys(self::bySubject($t, $f)));
        }
        $this->assertContains('in big', $found);
        $this->assertContains('in small', $found);
        $this->assertSame(['in big'], array_keys(self::bySubject($t, 'trash')));
        $msg = self::bySubject($t)['Mail 1'];
        $this->assertTrue($t->mailMoveMsg($msg, 'trash'.Telaen::SERVER_SUFFIX));
        $this->assertSame(['Mail 1', 'in small'], $this->onServer('trash'));
    }

    public function testPop3WithoutUidl(): void
    {
        $open = function (bool $login = false) {
            $t = $this->open(POP3, [], $login);
            $t->config['capa_override'] = ['UIDL' => 0];
            $t->mailDisconnect();
            $t->capabilities = [];
            $t->mailCapa();
            $t->mailDisconnect();
            return $t;
        };
        self::close($open(true));
        foreach ([1, 3, 4] as $n) {
            $t = $open();
            $msg = self::bySubject($t)["Mail $n"];
            $this->assertTrue($t->mailDeleteMsg($msg), "Mail $n");
            self::close($t);
        }
        $this->assertSame(['Mail 2', 'Mail 5'], $this->onServer());
        $t = $open();
        $trash = self::bySubject($t, 'trash');
        foreach ([1, 3, 4] as $n) {
            $this->assertStringContainsString("Text of mail $n", $this->text($t, $trash["Mail $n"]));
        }
        $this->assertStringContainsString('Text of mail 5', $this->text($t, self::bySubject($t)['Mail 5']));
    }

    public function testExistingPreferencesDoNotEmptyTheServersTrash(): void
    {
        $this->server->createFolder('Trash');
        $this->server->append('Trash', "Subject: keep me\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, [], true);
        foreach ([['empty_trash' => true, 'empty_spam' => true, 'rpp' => 20], null] as $saved) {
            $saved ? $t->savePrefs($saved) : file_put_contents($this->home.'_infos/prefs.upf', '');
            $t->loadPrefs('bob@example.com');
            $t->cleanupDirs($t->userfolder, true);
            $this->assertSame(['keep me'], $this->onServer('Trash'));
        }
        // chosen on the preferences page, which records that it was
        $t->savePrefs(['empty_trash' => true, 'empty_chosen' => true]);
        $t->loadPrefs('bob@example.com');
        $t->cleanupDirs($t->userfolder, true);
        $this->assertSame([], $this->onServer('Trash'));
    }

    public static function twoRequests(): array
    {
        return ['IMAP, lists' => [IMAP, 'list'], 'POP3, lists' => [POP3, 'list'],
            'IMAP, moves' => [IMAP, 'move'], 'IMAP, logs out' => [IMAP, 'logout'], 'POP3, logs out' => [POP3, 'logout']];
    }

    /** One request takes a message off the server while another still remembers it as being there */
    #[DataProvider('twoRequests')]
    public function testTwoRequestsAtOnce(int $p, string $what): void
    {
        $a = $this->open($p, self::OFF, true);
        $msg = self::bySubject($a)['Mail 2'];
        $a->tdb->syncMessages();
        $b = $this->open($p, self::OFF);
        $stale = $b->tdb->getMessage($msg['uidl'], 'inbox');
        $this->assertFalse((bool) $stale['islocal']);

        $this->text($a, $msg);
        $a->mailExpunge();
        $a->tdb->syncMessages();
        $a->mailDisconnect();
        $this->assertNotContains('Mail 2', $this->onServer());

        if ($what == 'list') {
            $b->mailDisconnect();
            $b->makeStale('inbox');
            $b->mailListMsgs('inbox');
        } elseif ($what == 'move') {
            $this->server->createFolder('Keep');
            $b->mailListBoxes('*');
            $this->assertFalse(@$b->mailMoveMsg($stale, 'Keep'));
        } else {
            $b->prefs['keep_on_server'] = true;
            $b->cleanupDirs($b->userfolder, true);
        }
        $b->mailExpunge();
        self::close($b);
        self::close($a);
        $t = $this->open($p, self::OFF);
        $t->makeStale('inbox');
        $this->assertStringContainsString('Text of mail 2', $this->text($t, self::bySubject($t)['Mail 2']));
    }

    public function testListingWhileMessagesAreOpened(): void
    {
        $t = $this->open(IMAP, self::OFF, true);
        for ($i = 0; $i < 15; $i++) {
            $this->append("text $i\r\n", "Many $i");
        }
        $t->makeStale('inbox');
        self::bySubject($t);
        self::close($t);
        // another process lists without pause while this one opens every message
        $child = proc_open([PHP_BINARY, __DIR__.'/smoke/keep-listing.php', (string) self::$dvPort, $this->user, $this->home, '4'],
            [2 => ['pipe', 'w']], $pipes);
        usleep(200000);
        $t = $this->open(IMAP, self::OFF);
        $opened = 0;
        foreach ($t->tdb->getMessages('inbox') as $m) {
            $msg = $t->tdb->getMessage($m['uidl'], 'inbox');
            $opened += $msg && $t->mailRetrMsg($msg, false) !== false ? 1 : 0;
            $t->mailExpunge();
        }
        self::close($t);
        $err = stream_get_contents($pipes[2]);
        $this->assertSame(0, proc_close($child), $err);
        $this->assertGreaterThan(10, $opened);
        $t = $this->open(IMAP, self::OFF);
        $t->makeStale('inbox');
        $this->assertCount(20, self::bySubject($t));
        foreach ($t->tdb->getMessages('inbox') as $m) {
            $this->assertNotFalse($t->mailRetrMsg($m, false), $m['subject']);
        }
    }

    public function testFolderNamedLikeOurRenamedOnes(): void
    {
        foreach (['Old mail', 'Old mail (server)'] as $f) {
            $this->server->createFolder($f);
            $this->server->append($f, "Subject: in $f\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, [], true);
        $this->assertSame(['in Old mail (server)'], array_keys(self::bySubject($t, 'Old mail (server)')));
        $this->assertTrue($t->mailDeleteBox('Old mail (server)'));
        $this->assertSame(['in Old mail'], $this->onServer('Old mail'));
        $this->assertNotContains('Old mail (server)', $this->server->folders());
        $t->mailCreateBox('Work');
        $t->mailCreateBox('Work (server)');
        $this->assertTrue($t->mailDeleteBox('Work (server)'));
        $this->assertContains('Work', $this->server->folders());
    }

    /** The server has a trash of its own and a folder "trash", which we show as "trash (server)" */
    private function twoTrashes(): void
    {
        foreach (['Bin', 'trash'] as $f) {
            $this->server->createFolder($f);
            $this->server->append($f, "Subject: in $f\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, [], true);
        $this->assertSame(['in trash'], array_keys(self::bySubject($t, 'trash (server)')));
        self::close($t);
    }

    public function testAFolderThatTakesTheNameWeGaveAnother(): void
    {
        $this->twoTrashes();
        $this->server->createFolder('trash (server)');
        $this->server->append('trash (server)', "Subject: in the new one\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, [], true);
        $this->assertSame(['in trash'], array_keys(self::bySubject($t, 'trash (server)')), 'a name changed folders');
        $this->assertSame(['in the new one'], array_keys(self::bySubject($t, 'trash (server) (server)')));
        $this->assertTrue($t->mailDeleteBox('trash (server) (server)'));
        $this->assertNotContains('trash (server)', $this->server->folders());
        $this->assertSame(['in trash'], $this->onServer('trash'));
        self::close($t);
    }

    public function testAFolderThatReplacesOneWeRenamed(): void
    {
        $this->twoTrashes();
        $this->server->deleteFolder('trash');
        $this->server->createFolder('trash (server)');
        $this->server->append('trash (server)', "Subject: in the new one\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, [], true);
        $this->assertSame(['in the new one'], array_keys(self::bySubject($t, 'trash (server)')));
        $this->assertTrue($t->mailDeleteBox('trash (server)'));
        $this->assertNotContains('trash (server)', $this->server->folders());
        self::close($t);
    }

    public function testAFolderKeptForItsMailNoLongerStandsForAServerFolder(): void
    {
        $this->twoTrashes();
        $t = $this->open(IMAP, self::OFF, true);
        $this->text($t, self::bySubject($t, 'trash (server)')['in trash']);     // ours is now the only copy
        self::close($t);
        // without "Bin", "trash" is the server's trash
        $this->server->deleteFolder('Bin');
        $this->server->append('trash', "Subject: thrown away\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, [], true);
        $this->assertSame(['in trash'], array_keys(self::bySubject($t, 'trash (server)')));
        @$t->mailDeleteBox('trash (server)');
        $this->assertContains('thrown away', $this->onServer('trash'));
        self::close($t);
    }

    /** Telaen has the only copy of "taken" in $folder when the server's $goes is removed */
    private function keptForItsMail(string $folder, string $goes): Telaen
    {
        $this->server->createFolder($folder);
        $this->server->append($folder, "Subject: taken\r\nMessage-ID: <taken@x>\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, self::OFF, true);
        $this->text($t, self::bySubject($t, $folder)['taken']);
        self::close($t);
        $this->server->deleteFolder($goes);

        return $this->open(IMAP, self::OFF, true);
    }

    public function testAFolderKeptForItsMailDoesNotStandForTheNewSentFolder(): void
    {
        foreach (['Sent', 'Sent Items'] as $f) {
            $this->server->createFolder($f);
            $this->server->append($f, "Subject: in $f\r\n\r\ntext\r\n");
        }
        // without "Sent", "Sent Items" is the server's sent folder
        $t = $this->keptForItsMail('Sent Items', 'Sent');
        $this->assertSame(['taken'], array_keys(self::bySubject($t, 'Sent Items')));
        $mail = self::bySubject($t)['Mail 1'];
        $this->assertFalse($t->mailMoveMsg($mail, 'Sent Items'));
        $this->assertTrue($t->mailDeleteBox('Sent Items'));
        $this->assertSame(['in Sent Items'], $this->onServer('Sent Items'));
        $this->assertContains('Mail 1', $this->onServer());
        self::close($t);
    }

    public function testAFolderWhoseServerFolderIsGoneCanBeDeleted(): void
    {
        $t = $this->keptForItsMail('Bar', 'Bar');
        $this->assertSame(['taken'], array_keys(self::bySubject($t, 'Bar')));
        $dir = $this->home.$t->getBoxDir('Bar');
        $this->assertTrue($t->mailDeleteBox('Bar'));
        $this->assertArrayNotHasKey('Bar', $t->tdb->folders);
        $this->assertDirectoryDoesNotExist($dir);
        self::close($t);
    }

    public function testLocalMailMovesInAndOutOfAFolderKeptForIt(): void
    {
        $t = $this->keptForItsMail('Bar', 'Bar');
        $msg = self::bySubject($t, 'Bar')['taken'];
        $this->assertTrue($t->mailMoveMsg($msg, 'trash'));
        $msg = self::bySubject($t, 'trash')['taken'];
        $this->assertTrue($t->mailMoveMsg($msg, 'Bar'));
        $this->assertStringContainsString('text', $this->text($t, self::bySubject($t, 'Bar')['taken']));
        self::close($t);
    }

    public function testAFolderThatComesBackIsListedAgain(): void
    {
        self::close($this->keptForItsMail('Bar', 'Bar'));
        $this->server->createFolder('Bar');
        $this->server->append('Bar', "Subject: new\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, self::OFF, true);
        $t->makeStale('Bar');
        $subjects = array_keys(self::bySubject($t, 'Bar'));
        sort($subjects);
        $this->assertSame(['new', 'taken'], $subjects);
        $this->assertTrue($t->mailDeleteBox('Bar'));
        $this->assertNotContains('Bar', $this->server->folders());
        self::close($t);
    }

    public function testAFolderThatHasBecomeTheSentFolderIsNotDeleted(): void
    {
        foreach (['Sent', 'Sent Items'] as $f) {
            $this->server->createFolder($f);
            $this->server->append($f, "Subject: in $f\r\n\r\ntext\r\n");
        }
        self::close($this->open(IMAP, [], true));
        $this->server->deleteFolder('Sent');
        // no login since: the folder list still shows "Sent Items" as a folder of its own
        $t = $this->open(IMAP);
        $this->assertFalse(@$t->mailDeleteBox('Sent Items'));
        $this->assertSame(['in Sent Items'], $this->onServer('Sent Items'));
        self::close($t);
    }

    /** A folder directory from an older version, with no database row for its mail yet */
    private function oldDirectory(string $dir): string
    {
        mkdir($this->home.$dir, 0700, true);
        file_put_contents($file = $this->home."$dir/old.eml",
            "Subject: old\r\nMessage-ID: <old@x>\r\nDate: Mon, 02 Mar 2020 12:00:00 +0000\r\n\r\nold text\r\n");

        return $file;
    }

    public function testOldMailThatIsNotOnTheServerIsKept(): void
    {
        $files = [$this->oldDirectory('Foo'), $this->oldDirectory('Nested/deeper')];
        $t = $this->open(IMAP, [], true);
        foreach ($files as $file) {
            $this->assertFileExists($file);
        }
        foreach (['Foo', 'Nested'] as $f) {
            $this->assertSame(['old'], array_keys(self::bySubject($t, $f)), $f);
        }
        self::close($t);
    }

    public function testAnEmptyOldDirectoryIsRemoved(): void
    {
        mkdir($this->home.'Bar');
        $t = $this->open(IMAP, [], true);
        $this->assertDirectoryDoesNotExist($this->home.'Bar');
        $this->assertArrayNotHasKey('Bar', $t->tdb->folders);
        self::close($t);
    }

    public function testOldMailThatCannotBeRecordedIsKept(): void
    {
        $file = $this->oldDirectory('Foo');
        $t = $this->open(IMAP);
        $t->tdb->busyTimeout(50);
        $other = new \SQLite3($this->home.'_infos/mboxes.db');
        $other->exec('BEGIN EXCLUSIVE');
        @$t->prepLocalDirs();
        $other->exec('COMMIT');
        $other->close();
        $this->assertFileExists($file);
        @self::close($t);
        // and it is read in at the next login
        $t = $this->open(IMAP, [], true);
        $this->assertSame(['old'], array_keys(self::bySubject($t, 'Foo')));
        self::close($t);
    }

    public function testAFolderKeptForItsMailSurvivesALockedDatabase(): void
    {
        self::close($this->keptForItsMail('Bar', 'Bar'));
        $files = array_values(array_filter($this->files('/\.eml$/'), fn ($f) => str_starts_with($f, 'Bar/')));
        $this->assertCount(1, $files);
        $t = $this->open(IMAP, self::OFF);
        $t->tdb->busyTimeout(50);
        $other = new \SQLite3($this->home.'_infos/mboxes.db');
        $other->exec('BEGIN EXCLUSIVE');
        @$t->prepLocalDirs();
        $other->exec('COMMIT');
        $other->close();
        $this->assertFileExists($this->home.$files[0]);
        @self::close($t);
        $t = $this->open(IMAP, self::OFF, true);
        $this->assertSame(['taken'], array_keys(self::bySubject($t, 'Bar')));
        self::close($t);
    }

    public function testAFolderRemovedOnTheServerGoesWithItsCachedCopies(): void
    {
        $this->server->createFolder('Bar');
        $this->server->append('Bar', "Subject: cached\r\nMessage-ID: <c@x>\r\n\r\ntext\r\n");
        $t = $this->open(IMAP, [], true);
        $this->text($t, self::bySubject($t, 'Bar')['cached']);
        $dir = $this->home.$t->getBoxDir('Bar');
        self::close($t);
        $this->assertNotEmpty(preg_grep('#^Bar/.*\.eml$#', $this->files()), 'no cached copy');
        $this->server->deleteFolder('Bar');
        $t = $this->open(IMAP);
        $t->prepLocalDirs();
        $this->assertArrayNotHasKey('Bar', $t->tdb->folders);
        $this->assertDirectoryDoesNotExist($dir);
        self::close($t);
    }

    public function testMailTheDatabaseDoesNotKnowOfIsNotRemoved(): void
    {
        // two files with the same headers get one row
        $files = [$this->oldDirectory('Foo'), $this->home.'Foo/again.eml'];
        copy($files[0], $files[1]);
        $t = $this->open(IMAP, ['send_to_trash' => false], true);
        $msg = self::bySubject($t, 'Foo')['old'];
        $this->assertTrue($t->mailDeleteMsg($msg));
        self::close($t);
        $left = array_values(array_filter($files, 'is_file'));
        $this->assertCount(1, $left);
        $t = $this->open(IMAP, [], true);
        $this->assertFileExists($left[0]);
        self::close($t);
    }

    public function testMovingWhatIsNoLongerOnTheServer(): void
    {
        $t = $this->open(IMAP, [], true);
        $t->mailCreateBox('Keep');
        $msg = self::bySubject($t)['Mail 1'];
        $this->text($t, $msg);
        $this->server->setFlag('INBOX', 1, 'deleted', true);
        $this->server->expunge('INBOX', [1]);
        $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
        $this->assertFalse($t->mailMoveMsg($msg, 'Keep'));
        $this->assertFalse($t->mailDeleteMsg($msg));
        $this->assertStringContainsString('Text of mail 1', $this->text($t, $t->tdb->getMessage($msg['uidl'], 'inbox')));
    }

    #[DataProvider('protocols')]
    public function testMessageWeTookButTheServerStillHas(int $p): void
    {
        // what a lost answer to the delete command leaves behind
        $t = $this->open($p, self::OFF, true);
        $msg = self::bySubject($t)['Mail 3'];
        $this->text($t, $msg);
        $raw = file_get_contents($t->getPath($msg)[0]);
        $t->mailDisconnect();
        $t->tdb->delMessage($t->tdb->getMessage($msg['uidl'], 'inbox'));
        self::close($t);
        $this->server->append('INBOX', preg_replace('/^X-TLN-UIDL.*\r\n/m', '', $raw));
        $t = $this->open($p, self::OFF);
        $t->makeStale('inbox');
        $msg = self::bySubject($t)['Mail 3'];
        $t->tdb->makeLocal($msg);
        $this->server->setFlag('INBOX', 6, 'deleted', true);
        for ($i = 0; $i < 2; $i++) {
            $t->makeStale('inbox');
            $this->assertArrayHasKey('Mail 3', self::bySubject($t));
            $t->mailExpunge();
        }
    }

    public function testPop3ServerThatUsesAnIdAgain(): void
    {
        $t = $this->open(POP3, self::OFF, true);
        $mail = self::bySubject($t);
        $this->text($t, $mail['Mail 1']);
        $this->text($t, $mail['Mail 2']);
        self::close($t);
        // make our "Mail 1" have the id that the server gives to "Mail 3"
        $db = new \SQLite3($this->home.'_infos/mboxes.db');
        $table = $db->querySingle("SELECT table_name FROM folders WHERE name='inbox'");
        $db->exec("DELETE FROM $table WHERE uidl='{$mail['Mail 3']['uidl']}'");
        $db->exec("UPDATE $table SET uidl='{$mail['Mail 3']['uidl']}' WHERE uidl='{$mail['Mail 1']['uidl']}'");
        $db->close();
        $t = $this->open(POP3, self::OFF);
        $t->makeStale('inbox');
        $now = self::bySubject($t);
        $this->assertEqualsCanonicalizing(['Mail 1', 'Mail 2', 'Mail 3', 'Mail 4', 'Mail 5'], array_keys($now));
        $this->assertStringContainsString('Text of mail 1', $this->text($t, $now['Mail 1']));
        $one = $t->tdb->getMessage($now['Mail 1']['uidl'], 'inbox');
        $this->assertTrue($t->mailDeleteMsg($one, false));
        $this->assertContains('Mail 3', $this->onServer());
        $this->assertStringContainsString('Text of mail 3', $this->text($t, $t->tdb->getMessage($now['Mail 3']['uidl'], 'inbox')));
    }

    public function testMessageThatCameBackAfterItWasDeleted(): void
    {
        $t = $this->open(POP3, [], true);
        $msg = self::bySubject($t)['Mail 1'];
        $raw = $this->server->message('INBOX', 1);
        $t->mailRetrMsg($msg);
        $file = file_get_contents($t->getPath($msg)[0]);
        $copy = $t->tdb->getMessage($msg['uidl'], 'inbox');
        $this->assertTrue($t->mailDeleteMsg($copy));
        // the connection is lost before QUIT, so the server still has it
        $lost = (new \ReflectionProperty($t, '_mail_connection'))->getValue($t);
        stream_socket_shutdown($lost, STREAM_SHUT_RDWR);
        $this->assertFalse(fgets($lost));
        $t->tdb->doMessage(['islocal' => 0, 'iscached' => 1, 'folder' => 'inbox'] + $msg);
        $t->saveFile($t->getPath($msg)[0], $file);
        $back = $t->tdb->getMessage($msg['uidl'], 'inbox');
        @$t->mailDeleteMsg($back);
        $this->assertNull($t->tdb->getMessage($msg['uidl'], 'inbox'));
        $this->assertCount(1, $t->mailListMsgs('trash'));
        $this->assertNotFalse($raw);
    }

    public function testPrefixWithASlash(): void
    {
        $t = new Telaen();
        $t->mail_protocol = IMAP;
        foreach (['mail/', 'INBOX.', 'a|b#'] as $prefix) {
            $t->mail_prefix = $prefix;
            $this->assertSame($prefix.'Work', $t->fixPrefix('Work', true));
            $this->assertSame($prefix.'Work', $t->fixPrefix($prefix.'Work', true));
            $this->assertSame('Work', $t->fixPrefix($prefix.'Work'));
            $this->assertSame('inbox', $t->fixPrefix('inbox', true));
        }
    }

    public function testReadMessageStaysReadWhenMoved(): void
    {
        $t = $this->open(POP3, [], true);
        $t->mailCreateBox('Read');
        $msg = self::bySubject($t)['Mail 1'];
        $t->mailSetFlag($msg, 'seen', '+');
        $msg = $t->tdb->getMessage($msg['uidl'], 'inbox');
        $this->assertTrue($t->mailMoveMsg($msg, 'Read'));
        self::close($t);
        $t = $this->open(POP3);
        $this->assertSame(0, (int) self::bySubject($t, 'Read')['Mail 1']['unread']);
        $this->assertSame([1, 0, 4], [$t->tdb->folders['Read']['count'], $t->tdb->folders['Read']['unread'], $t->tdb->folders['inbox']['unread']]);
    }
    /**
     * Run $do with Telaen connected to a server that says what $on tells it to
     * @return string[] The commands that it got
     */
    private function scripted(Telaen $t, array $on, callable $do): array
    {
        $ok = "%t OK done\r\n";
        $proc = proc_open([PHP_BINARY, __DIR__.'/smoke/imapscript.php'], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        fwrite($pipes[0], base64_encode(serialize(['greeting' => "* OK ready\r\n", 'on' => $on + [
            'CAPABILITY' => ["* CAPABILITY IMAP4rev1 UIDPLUS\r\n$ok"],
            'LOGIN' => ["%t OK [CAPABILITY IMAP4rev1 UIDPLUS] in\r\n"],
            'SELECT' => ["* 1 EXISTS\r\n* OK [UIDVALIDITY 7] ok\r\n%t OK [READ-WRITE] done\r\n"],
            'UID FETCH' => ["* 1 FETCH (UID 2 RFC822.SIZE 40 FLAGS () BODY[HEADER] {17}\r\nSubject: Found\r\n\r\n)\r\n$ok"],
        ]]))."\n");
        $port = (int) fgets($pipes[1]);
        $t->mailDisconnect();
        [$real, $t->mail_port] = [$t->mail_port, $port];
        try {
            @$do();
            @$t->mailDisconnect();
        } finally {
            $t->mail_port = $real;
            fclose($pipes[0]);
            $log = unserialize(stream_get_contents($pipes[1]), ['allowed_classes' => false]);
            fclose($pipes[1]);
            proc_close($proc);
        }

        return array_values(array_map(fn ($e) => rtrim(explode(' ', $e[3], 2)[1] ?? ''), array_filter($log, fn ($e) => $e[2] === 'C')));
    }

    /** "Junk" is the server's spam folder, so its ordinary folder "spam" is "spam (server)" here */
    private function twoSpams(array $prefs = []): Telaen
    {
        foreach (['Junk', 'spam', 'Work'] as $f) {
            $this->server->createFolder($f);
            $this->server->append($f, "Subject: in $f\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, $prefs, true);
        foreach (['spam' => 'in Junk', 'spam (server)' => 'in spam', 'Work' => 'in Work'] as $f => $subject) {
            $this->text($t, self::bySubject($t, $f)[$subject]);
        }
        self::close($t);

        return $this->open(IMAP, $prefs);
    }

    private const LIST = "* LIST () \"/\" INBOX\r\n* LIST () \"/\" Junk\r\n* LIST () \"/\" spam\r\n* LIST () \"/\" Work\r\n%t OK done\r\n";
    private const CUT = ["* LIST () \"/\" INBOX\r\n* LIST () \"/\" Ju", 'DROP'];
    private const EMPTY = ['empty_trash' => true, 'empty_spam' => true, 'send_to_trash' => false];

    public static function lostListings(): array
    {
        return ['the first' => [[self::CUT, self::LIST]], 'the second' => [[self::LIST, self::CUT, self::LIST]]];
    }

    #[DataProvider('lostListings')]
    public function testLogoutEmptiesOnlyTheServersSpamFolderWhenAListingIsLost(array $list): void
    {
        $t = $this->twoSpams(self::EMPTY);
        $sent = $this->scripted($t, ['LIST' => $list], fn () => $t->cleanupDirs($t->userfolder, true));
        self::close($t);
        $this->assertSame(['SELECT Junk'], array_values(array_unique(preg_grep('/^SELECT/', $sent))));
        $this->assertContains('UID STORE 2 +FLAGS.SILENT (\\Deleted)', $sent);
        $this->assertContains('UID EXPUNGE 2', $sent);
    }

    public function testLogoutEmptiesNothingWhenEveryListingIsLost(): void
    {
        $t = $this->twoSpams(self::EMPTY);
        $this->cutAt('OK List', $t, fn () => $t->cleanupDirs($t->userfolder, true));
        self::close($t);
        $this->assertSame([['in Junk'], ['in spam']], [$this->onServer('Junk'), $this->onServer('spam')]);
    }

    public function testFoldersAreMadeOnAServerThatHasOnlyAnInbox(): void
    {
        $t = $this->open(IMAP, [], true);
        $sent = $this->scripted($t, ['LIST' => ["* LIST () \"/\" INBOX\r\n%t OK done\r\n"], 'APPEND' => ["%t NO [TRYCREATE] none\r\n", "%t OK done\r\n"]],
            fn () => $this->assertTrue($t->mailSaveMessage('sent', "Subject: x\r\n\r\nx\r\n")));
        self::close($t);
        $this->assertContains('CREATE sent', $sent);
    }

    public static function failedLookups(): array
    {
        return [
            'first lost' => [[self::LIST, self::CUT, self::LIST], 2],
            'second lost' => [[self::LIST, self::LIST, self::CUT, self::LIST], 3],
            'second refused' => [[self::LIST, self::LIST, "%t NO not now\r\n"], 3],
        ];
    }

    #[DataProvider('failedLookups')]
    public function testFolderListStaysAsItIsWhenTheLookupFails(array $list, int $asked): void
    {
        $t = $this->twoSpams();
        $folders = $t->tdb->folders;
        $files = $this->files('/./');
        $this->assertSame('spam', $folders['spam (server)']['prefix']);
        $sent = $this->scripted($t, ['LIST' => $list], function () use ($t, $folders) {
            $this->assertSame($folders, $t->mailListBoxes('*'));
        });
        $this->assertCount($asked, preg_grep('/^LIST/', $sent));
        $this->assertSame($files, $this->files('/./'));
        self::close($t);
        $this->assertSame(array_keys($folders), array_keys($this->open(IMAP)->tdb->folders));
    }

    public function testNothingIsTouchedInAFolderThatCannotBeLookedUp(): void
    {
        $t = $this->twoSpams();
        $msg = $t->tdb->getMessages('Work', true);
        $cached = fn () => array_values(preg_grep('#^(Work|spam)/#', $this->files()));
        $files = $cached();
        $this->assertCount(4, $files);
        $sent = $this->scripted($t, ['LIST' => ["%t NO not now\r\n"]], function () use ($t, $msg) {
            foreach (['inbox', 'spam (server)', 'Work', 'spam'] as $f) {
                $t->makeStale($f);
            }
            $this->assertSame(['Found'], array_column($t->mailListMsgs('spam (server)'), 'subject'));
            $inbox = $t->mailListMsgs('inbox');
            $this->assertSame(['Found'], array_column($inbox, 'subject'));
            $this->assertSame(array_column($msg, 'uidl'), array_column($t->mailListMsgs('Work'), 'uidl'));
            $this->assertSame(['in Junk'], array_column($t->mailListMsgs('spam'), 'subject'));
            $work = reset($msg);
            $this->assertFalse($t->mailDeleteMsg($inbox[0], true));
            $this->assertFalse($t->mailDeleteMsg($work, false));
            $this->assertFalse($t->mailMoveMsg($work, 'spam (server)'));
            $this->assertFalse($t->mailSetFlag($work, 'seen', '+'));
            $this->assertFalse($t->emptyFolder('spam'));
            $this->assertFalse($t->mailDeleteBox('Work'));
            $this->assertFalse($t->mailDeleteBox('spam (server)'));     // we know its name there, not what it is
        });
        $this->assertSame(['SELECT spam', 'SELECT INBOX'], array_values(array_unique(preg_grep('/^SELECT/', $sent))));
        $this->assertSame([], preg_grep('/^(UID COPY|UID STORE|UID EXPUNGE|EXPUNGE|APPEND|CREATE|DELETE|SUBSCRIBE|UNSUBSCRIBE)/', $sent));
        $this->assertArrayHasKey('Work', $t->tdb->folders);
        $this->assertSame($files, $cached());
        self::close($t);
    }

    public function testSentMailIsSavedWhenTheFoldersCannotBeListed(): void
    {
        self::close($this->open(IMAP, [], true));
        foreach (['' => 'sent', 'INBOX.' => 'INBOX.sent'] as $prefix => $box) {
            $t = $this->open(IMAP);
            $t->mail_prefix = $prefix;
            $sent = $this->scripted($t, ['LIST' => ["%t NO not now\r\n"]],
                fn () => $this->assertTrue($t->mailSaveMessage('sent', "Subject: x\r\n\r\nx\r\n")));
            self::close($t);
            $this->assertNotEmpty(preg_grep('/^LIST/', $sent));
            $this->assertCount(1, preg_grep("/^APPEND $box /", $sent));
        }
    }

    public function testEachMessageOfAFolderIsLookedUpOnlyOnceWhenEveryListingIsLost(): void
    {
        $this->twoSpams();
        foreach ([1, 2] as $n) {
            $this->server->append('Work', "Subject: more $n\r\n\r\ntext\r\n");
        }
        $t = $this->open(IMAP, ['send_to_trash' => false], true);
        $this->assertCount(3, $t->mailListMsgs('Work'));
        self::close($t);
        $t = $this->open(IMAP, ['send_to_trash' => false]);
        $sent = $this->scripted($t, ['LIST' => [self::CUT]], fn () => $this->assertFalse($t->emptyFolder('Work')));
        $this->assertCount(3, $t->tdb->getMessages('Work', true));
        self::close($t);
        $this->assertCount(1 + 3, preg_grep('/^LOGIN/', $sent), 'one for the listing and one for each message');
        $this->assertCount(1 + 3, preg_grep('/^LIST/', $sent));
    }
}
