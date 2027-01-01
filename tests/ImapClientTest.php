<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\ImapClient;

class ImapClientTest extends TestCase
{
    use TempDir;
    use DovecotServer;

    public static function setUpBeforeClass(): void
    {
        self::startDovecot(__DIR__.'/fixtures/mail');
    }

    public static function tearDownAfterClass(): void
    {
        self::stopDovecot();
    }

    private function client(array $opt = [], string $pass = 'secret'): ImapClient
    {
        $c = new ImapClient($opt + ['host' => '127.0.0.1', 'port' => self::$dvPort]);
        $this->assertSame($pass === 'secret', $c->connect('bob', $pass), $c->error());

        return $c;
    }

    /** A folder of its own with $n small messages, so tests do not affect each other */
    private function folderWith(ImapClient $c, string $name, int $n): string
    {
        $this->assertTrue($c->createFolder($name), $c->error());
        for ($i = 1; $i <= $n; $i++) {
            $this->assertTrue($c->append($name, "Subject: m$i\r\nMessage-ID: <m$i@x>\r\n\r\nbody $i\r\n"), $c->error());
        }

        return $name;
    }

    public function testLoginAndWrongPassword(): void
    {
        $c = $this->client();
        $this->assertTrue($c->connected());
        $this->assertContains('UIDPLUS', $c->capabilities());
        $c->close();
        $this->assertFalse($c->connected());

        $bad = $this->client([], 'wro"ng p\\w');
        $this->assertFalse($bad->connected());
        $this->assertTrue($bad->loginRefused());
    }

    public function testNoServerIsNotALoginFailure(): void
    {
        $c = new ImapClient(['host' => '127.0.0.1', 'port' => 1]);
        $this->assertFalse($c->connect('bob', 'secret'));
        $this->assertFalse($c->loginRefused());
        $this->assertNotSame('', $c->error());
    }

    public function testTlsVerifiesTheCertificateUnlessToldNotTo(): void
    {
        foreach (['ssl' => self::$dvPort + 1, 'starttls' => self::$dvPort] as $mode => $port) {
            $c = new ImapClient(['host' => '127.0.0.1', 'port' => $port, 'security' => $mode]);
            $this->assertFalse(@$c->connect('bob', 'secret'), "$mode accepted a self-signed certificate");
            $this->client(['port' => $port, 'security' => $mode, 'verify' => false])->close();
        }
    }

    public function testListsMessagesByUid(): void
    {
        $list = $this->client()->messages('inbox');
        $this->assertSame([1, 2, 3], array_keys($list));
        $this->assertSame(filesize(__DIR__.'/fixtures/mail/01-plain.eml'), $list[1]['size']);
        $this->assertSame('', $list[1]['flags']);
        $this->assertGreaterThan(0, $this->client()->uidValidity('inbox'));
    }

    public function testFetchesHeadersAndBodyExactly(): void
    {
        $c = $this->client();
        $raw = file_get_contents(__DIR__.'/fixtures/mail/02-multipart.eml');
        [$head, $body] = explode("\r\n\r\n", $raw, 2);
        $headers = $c->headers('inbox', [2, 3]);
        $this->assertSame([2, 3], array_keys($headers));
        $this->assertSame($head, rtrim($headers[2]));
        $this->assertSame($raw, $c->message('inbox', 2));
        $this->assertSame([], $c->headers('inbox', []));
        $this->assertFalse($c->message('inbox', 999));
        // reading must not mark the message as read
        $this->assertSame('', $c->messages('inbox')[2]['flags']);
    }

    public function testBodyThatLooksLikeServerReplies(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Tricky', 0);
        $body = "first\r\n";
        for ($i = 0; $i < 30; $i++) {
            $body .= sprintf("a%03d OK done\r\nA%04d OK done\r\n)\r\n* %d EXPUNGE\r\n", $i, $i, $i);
        }
        $body .= "LAST {5}\r\n";
        $this->assertTrue($c->append($f, "Subject: t\r\n\r\n".$body));
        $this->assertSame("Subject: t\r\n\r\n".$body, $c->message($f, 1));
    }

    public function testFlags(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Flags', 2);
        $this->assertTrue($c->setFlag($f, 2, 'seen', true));
        $this->assertTrue($c->setFlag($f, 2, 'answered', true));
        $this->assertTrue($c->setFlag($f, 2, 'forwarded', true));
        $l = $c->messages($f);
        $this->assertSame('', $l[1]['flags']);
        $flags = explode(' ', $l[2]['flags']);
        sort($flags);
        $this->assertSame(['\\ANSWERED', '\\FORWARDED', '\\SEEN'], $flags);
        $this->assertTrue($c->setFlag($f, 2, 'seen', false));
        $this->assertStringNotContainsString('SEEN', $c->messages($f)[2]['flags']);
    }

    public function testDeletingInARowRemovesTheRightMessages(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Row', 4);
        foreach ([1, 2] as $uid) {
            $this->assertTrue($c->setFlag($f, $uid, 'deleted', true));
            $this->assertTrue($c->expunge($f, [$uid]));
        }
        $this->assertSame([3, 4], array_keys($c->messages($f)));
        $this->assertStringContainsString('Subject: m3', $c->headers($f, [3])[3]);
    }

    public function testCopyToAFolderWithAnAccentAndASpace(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Src', 2);
        $to = $this->folderWith($c, "Pièces d'été & \"co\"", 0);
        $this->assertContains($to, $c->folders());
        $this->assertContains('INBOX', $c->folders());
        $this->assertTrue($c->copy($f, 2, $to));
        $this->assertStringContainsString('Subject: m2', $c->headers($to, [1])[1]);
        $this->assertFalse($c->copy($f, 2, 'No such folder'));
        $this->assertTrue($c->deleteFolder($to));
        $this->assertNotContains($to, $c->folders());
    }

    public function testEmptyFolderAndUnknownFolder(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Empty', 0);
        $this->assertSame([], $c->messages($f));
        $this->assertFalse($c->messages('Nowhere'));
        $this->assertFalse($c->uidValidity('Nowhere'));
    }

    public function testUnseenCountsUnreadMessages(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Counted', 3);
        $this->assertSame(3, $c->unseen($f));
        $this->assertTrue($c->setFlag($f, 2, 'SEEN', true));
        $this->assertSame(2, $c->unseen($f));
        $this->assertFalse($c->unseen('Nowhere'));
        $odd = $this->folderWith($c, "Été (x) \"b\" \\ & {5}", 1);
        $this->assertSame(1, $c->unseen($odd));
        $this->assertSame(0, $c->unseen($this->folderWith($c, 'Nothing', 0)));
        $this->assertSame(count($c->messages('inbox')), $c->unseen('inbox'));
    }

    public function testNewMailIsSeenWithoutReconnecting(): void
    {
        $c = $this->client();
        $f = $this->folderWith($c, 'Fresh', 1);
        $this->assertCount(1, $c->messages($f));
        $other = $this->client();
        $this->assertTrue($other->append($f, "Subject: new\r\n\r\nx\r\n"));
        $this->assertCount(2, $c->messages($f));
    }
}
