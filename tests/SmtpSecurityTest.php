<?php

namespace Telaen\Tests;

use PHPMailer\PHPMailer\PHPMailer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;

/** No password leaves this machine for an SMTP server without TLS */
class SmtpSecurityTest extends TestCase
{
    private function mailer(string $host, array $config = [], bool $auth = true): PHPMailer
    {
        $t = new Telaen();
        $t->config = $config;
        $mail = new PHPMailer();
        $mail->isSMTP();
        $mail->Host = $host;
        $mail->SMTPAuth = $auth;
        $mail->Username = 'bob';
        $mail->Password = 'secret';
        $mail->Timeout = 3;
        $t->secureSmtp($mail);

        return $mail;
    }

    public static function connections(): array
    {
        // 0.0.0.0 reaches this machine without counting as it
        return [
            'another server' => ['0.0.0.0', [], true, false],
            'this machine' => ['127.0.0.1', [], true, true],
            'TLS not required' => ['0.0.0.0', ['smtp_require_tls' => false], true, true],
            'no password to send' => ['0.0.0.0', [], false, false],
        ];
    }

    #[DataProvider('connections')]
    public function testThePasswordIsSentInTheClearOnlyWhereAllowed(string $host, array $config, bool $auth, bool $sent): void
    {
        $server = proc_open([PHP_BINARY, __DIR__.'/smoke/plainsmtp.php'], [1 => ['pipe', 'w']], $pipes);
        $mail = $this->mailer($host, $config, $auth);
        $mail->Port = (int) fgets($pipes[1]);
        $connected = @$mail->smtpConnect();
        $mail->smtpClose();
        $heard = stream_get_contents($pipes[1]);
        proc_close($server);

        $this->assertSame($sent || !$auth, $connected, $heard);
        $this->assertSame($sent, str_contains($heard, 'secret'), $heard);
    }

    public static function servers(): array
    {
        return [
            ['localhost', ''], ['LocalHost:25', ''], ['127.0.0.1;localhost:587', ''], ['[::1]:25', ''], ['ssl://localhost:465', ''],
            ['smtp.example.com', 'tls'], ['localhost;backup.example.com:587', 'tls'], ['tls://smtp.example.com', 'tls'],
            ['ssl://smtp.example.com:465', 'tls'],     // PHPMailer keeps ssl://
        ];
    }

    #[DataProvider('servers')]
    public function testWhichServersNeedTls(string $host, string $security): void
    {
        $this->assertSame($security, $this->mailer($host)->SMTPSecure);
    }
}
