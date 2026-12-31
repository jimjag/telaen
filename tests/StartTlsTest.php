<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\ImapClient;
use Telaen\Telaen;

/** Clear text that follows the STARTTLS reply must not pass for the server's answers over TLS */
class StartTlsTest extends TestCase
{
    use TempDir;

    private string $dir;
    private $server = null;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('tls');
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        self::removeTree($this->dir);
    }

    private function startServer(int $protocol, string $mode): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($s, false), ':'), 1);
        fclose($s);
        $this->server = proc_open([PHP_BINARY, __DIR__.'/smoke/starttlssim.php', (string) $port,
            $protocol == IMAP ? 'imap' : 'pop3', "$this->dir/pem", $mode], [], $pipes);
        for ($i = 0; $i < 100 && !($s = @stream_socket_client("tcp://127.0.0.1:$port")); $i++) {
            usleep(50000);
        }
        fclose($s);

        return $port;
    }

    private function stopServer(): void
    {
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
    }

    /** @return bool[] whether the login was accepted, and whether a connection is left open */
    private function login(int $protocol, string $mode, string $password): array
    {
        $port = $this->startServer($protocol, $mode);
        if ($protocol == IMAP) {
            $c = new ImapClient(['host' => '127.0.0.1', 'port' => $port, 'security' => 'starttls', 'verify' => false]);
            $result = [$c->connect('bob', $password), $c->connected()];
            $c->close();
        } else {
            $t = new Telaen();
            $t->config = ['log_debug' => false, 'log_errors' => false, 'mail_verify_certificate' => false] + $t->config;
            [$t->mail_protocol, $t->mail_server, $t->mail_port, $t->mail_security, $t->mail_user, $t->mail_pass]
                = [POP3, '127.0.0.1', $port, 'starttls', 'bob', $password];
            $t->capabilities = ['STLS' => 1];
            $this->assertTrue($t->mailConnect());
            $result = [$t->mailAuth(), $t->mailConnected()];
            $t->mailDisconnect();
        }
        $this->stopServer();

        return $result;
    }

    #[DataProvider('protocols')]
    public function testClearTextAfterTheReplyRefusesTheConnection(int $protocol): void
    {
        $this->assertSame([true, true], $this->login($protocol, '', 'secret'), 'the server itself does not work');
        $this->assertSame([false, false], $this->login($protocol, 'inject', 'wrong'));
    }

    #[DataProvider('protocols')]
    public function testFailedHandshakeSendsNoPassword(int $protocol): void
    {
        $this->assertSame([false, false], $this->login($protocol, 'badtls', 'secret'));
        $sent = file_get_contents("$this->dir/pem.sent");
        $this->assertStringContainsString($protocol == IMAP ? 'STARTTLS' : 'STLS', $sent);
        $this->assertStringNotContainsString('secret', $sent);
    }

    public static function protocols(): array
    {
        return ['IMAP' => [IMAP], 'POP3' => [POP3]];
    }
}
