<?php

namespace Telaen\Tests;

use Telaen\Telaen;

/** A POP3 server that gives the id of one message to another */
class ReusedIdTest extends MailTestCase
{
    private const OFF = ['keep_on_server' => false, 'send_to_trash' => false];

    private string $box;
    private $pop;
    private int $dovecotPort;
    private bool $useTop = false;

    protected function setUp(): void
    {
        parent::setUp();
        mkdir($this->box = rtrim($this->home, '/').'-box');
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $this->pop = proc_open([PHP_BINARY, __DIR__.'/smoke/dirpop.php', (string) $port, $this->box], [], $pipes);
        for ($i = 0; $i < 50 && !($c = @stream_socket_client("tcp://127.0.0.1:$port")); $i++) {
            usleep(50000);
        }
        fclose($c);
        // open() finds POP3 two ports above Dovecot's
        [$this->dovecotPort, self::$dvPort] = [self::$dvPort, $port - 2];
    }

    protected function tearDown(): void
    {
        self::$dvPort = $this->dovecotPort;
        proc_terminate($this->pop);
        proc_close($this->pop);
        array_map('unlink', glob("$this->box/{,.}[!.]*", GLOB_BRACE));
        rmdir($this->box);
        parent::tearDown();
    }

    private function put(string $subject, string $body, string $header = ''): void
    {
        file_put_contents("$this->box/1.id1",
            "From: a@example.org\r\nTo: bob@example.com\r\nSubject: $subject\r\n$header\r\n$body\r\n");
    }

    /** One page view; after the first, with a refresh of the listing */
    private function page(array $prefs, bool $login, callable $do): void
    {
        $t = $this->open(POP3, $prefs, $login);
        $t->config['mail_use_top'] = $this->useTop;
        if (!$login) {
            $t->makeStale('inbox');
        }
        $do($t, $t->mailListMsgs('inbox'));
        self::close($t);
    }

    private function texts(Telaen $t, array $msgs): string
    {
        $all = '';
        foreach ($msgs as $msg) {
            $this->assertNotFalse($t->mailRetrMsg($msg, false));
            $all .= file_get_contents($t->getPath($msg)[0]);
        }

        return $all;
    }

    private function onBox(): int
    {
        clearstatcache();

        return count(glob("$this->box/*"));
    }

    public static function checks(): array
    {
        return ['spam check' => ['*****SPAM***** later', 'spam'], 'filter' => ['Unwanted later', 'trash']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('checks')]
    public function testNewMailIsCheckedThoughItsIdWasThereAtTheFirstLogin(string $subject, string $folder): void
    {
        $prefs = ['spamlevel' => 3];
        $this->put('At the first login', 'old');
        $this->page($prefs, true, fn ($t) => $t->saveFilters(
            [['type' => FL_TYPE_DELETE, 'field' => FL_FIELD_SUBJECT, 'match' => 'unwanted', 'moveto' => '']]));

        $this->put($subject, 'new');
        $this->page($prefs, true, function ($t, $msgs) use ($subject, $folder) {
            $this->assertSame([], $msgs);
            $this->assertSame([$subject], array_column($t->mailListMsgs($folder), 'subject'));
        });
    }

    public function testANewMessageIsNotRemovedBecauseItsIdWasUsedBefore(): void
    {
        $this->put('Daily report', 'the first one');
        $this->page(self::OFF, true, fn ($t, $msgs) => $this->texts($t, $msgs));
        $this->assertSame(0, $this->onBox());

        $this->put('Daily report', 'the second one, never seen');
        $this->page(self::OFF, false, function ($t, $msgs) {
            $this->assertCount(2, $msgs);
            $this->assertSame(1, $this->onBox(), 'removed unseen');
            $all = $this->texts($t, $msgs);
            $this->assertStringContainsString('the first one', $all);
            $this->assertStringContainsString('the second one', $all);
        });
    }

    public function testComparingDownloadsTheWayReadingDoes(): void
    {
        touch("$this->box/.retr-deletes");      // so mail_use_top is set
        $this->useTop = true;
        $this->put('Daily report', 'the first one');
        $this->page(self::OFF, true, fn ($t, $msgs) => $this->texts($t, $msgs));
        $this->assertSame(0, $this->onBox());

        $this->put('Daily report', 'the second one, never seen');
        $this->page(self::OFF, false, fn ($t, $msgs) => $this->assertCount(2, $msgs));
        $this->assertSame(1, $this->onBox(), 'removed by comparing');
        $this->page(self::OFF, false, fn ($t, $msgs) => $this->assertStringContainsString(
            'the second one', $this->texts($t, $msgs)));
    }

    public function testAMessageTheServerKeptAfterAllIsRemovedLater(): void
    {
        $this->put('Daily report', 'the first one');
        $this->page(self::OFF, true, fn ($t, $msgs) => $this->texts($t, $msgs));
        // the delete did not take, and the server has marked it as read
        $this->put('Daily report', 'the first one', "Status: RO\r\n");
        $this->page(self::OFF, false, fn ($t, $msgs) => $this->assertCount(1, $msgs));
        $this->assertSame(0, $this->onBox());
    }

    public static function openedOrNot(): array
    {
        return ['never opened, for good' => [false, false], 'opened, to the trash' => [true, null]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('openedOrNot')]
    public function testDeletingAListedMessageSparesAnotherOfTheSameSize(bool $open, ?bool $trash): void
    {
        $this->put('Old subject', 'the first one');
        $this->page([], true, fn ($t, $msgs) => $open && $this->texts($t, $msgs));

        $this->put('New subject', 'the other one');
        // the listing is from before the change, as when it happens between two clicks
        $t = $this->open(POP3);
        $msg = $t->tdb->getMessages('inbox')[0];
        $this->assertSame('Old subject', $msg['subject']);
        $this->assertFalse($t->mailDeleteMsg($msg, $trash));
        self::close($t);
        $this->assertSame(1, $this->onBox(), 'removed unseen');
        $this->page([], false, function ($t, $msgs) use ($trash) {
            $this->assertSame(['New subject'], array_column($msgs, 'subject'));
            $this->assertTrue($t->mailDeleteMsg($msgs[0], $trash), 'the other one cannot be deleted');
        });
        $this->assertSame(0, $this->onBox());
    }

    public function testADeleteRefusedOverANewHeaderWorksTheNextTime(): void
    {
        $this->put('Daily report', 'the first one');
        $this->page([], true, fn ($t, $msgs) => $this->texts($t, $msgs));
        $this->put('Daily report', 'the first one', "X-Keywords: work\r\n");
        $t = $this->open(POP3);
        $msg = $t->tdb->getMessages('inbox')[0];
        $this->assertFalse($t->mailDeleteMsg($msg));
        self::close($t);
        $this->page([], false, fn ($t, $msgs) => $this->assertTrue($t->mailDeleteMsg($msgs[0])));
        $this->assertSame(0, $this->onBox());
    }

    public static function howItIsDeleted(): array
    {
        return ['keep, for good' => [true, false], 'keep, to the trash' => [true, true],
            'take, for good' => [false, false], 'take, to the trash' => [false, true]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('howItIsDeleted')]
    public function testANulInTheHeaderDoesNotStopADelete(bool $keep, bool $trash): void
    {
        $prefs = ['keep_on_server' => $keep];
        $this->put('Daily report', 'the first one', "X-Odd: a\0b\r\n");
        $this->page($prefs, true, fn ($t, $msgs) => $this->assertCount(1, $msgs));
        $t = $this->open(POP3, $prefs);
        $msg = $t->tdb->getMessages('inbox')[0];
        $this->assertTrue($t->mailDeleteMsg($msg, $trash));
        self::close($t);
        $this->assertSame(0, $this->onBox());
    }

    public function testAStatusHeaderDoesNotStopADelete(): void
    {
        $this->put('Daily report', 'the first one');
        $this->page([], true, fn ($t, $msgs) => $this->assertCount(1, $msgs));
        $this->put('Daily report', 'the first one', "Status: RO\r\n");
        $t = $this->open(POP3);
        $msg = $t->tdb->getMessages('inbox')[0];
        $this->assertTrue($t->mailDeleteMsg($msg, false));
        self::close($t);
        $this->assertSame(0, $this->onBox());
    }

    public function testAMessageThatOnlyChangedSizeKeepsItsMarks(): void
    {
        $this->put('Daily report', 'the first one');
        $this->page([], true, function ($t, $msgs) {
            $this->texts($t, $msgs);
            $this->assertTrue($t->mailSetFlag($msgs[0], 'seen', '+'));
        });
        $this->put('Daily report', 'the first one', "Status: RO\r\n");
        $this->page([], false, function ($t, $msgs) {
            $this->assertCount(1, $msgs);
            $this->assertStringContainsString('\\SEEN', strtoupper($msgs[0]['flags']));
            $this->assertFileExists($t->getPath($msgs[0])[0]);
        });
    }

    public function testAListedMessageThatGaveWayToAnotherIsShownAsNew(): void
    {
        $this->put('Old subject', 'the first one');
        $this->page([], true, fn ($t, $msgs) => $this->texts($t, $msgs));

        $this->put('New subject', 'the second one, which is longer');
        $this->page([], false, function ($t, $msgs) {
            $this->assertSame(['New subject'], array_column($msgs, 'subject'));
            $this->assertStringContainsString('the second one', $this->texts($t, $msgs));
        });
    }
}
