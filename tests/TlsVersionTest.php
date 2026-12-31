<?php

namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** TLS 1.2 or later, also where the system's OpenSSL would still allow older versions */
class TlsVersionTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('tlsv');
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'localhost'], $key), null, $key, 2);
        openssl_x509_export($cert, $pem);
        openssl_pkey_export($key, $private);
        file_put_contents("$this->dir/pem", $pem.$private);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    public static function connections(): array
    {
        $all = [];
        foreach (['imap', 'pop3', 'smtp'] as $protocol) {
            foreach (['ssl', 'starttls'] as $security) {
                $all["$protocol $security"] = [$protocol, $security];
            }
        }

        return $all;
    }

    #[DataProvider('connections')]
    public function testOnlyTls12OrLaterIsAccepted(string $protocol, string $security): void
    {
        $this->assertSame('used', $this->handshake($protocol, $security, '1.2'));
        $this->assertSame('used', $this->handshake($protocol, $security, '1.3'));
        $this->assertSame('refused', $this->handshake($protocol, $security, '1.1'));
    }

    private function handshake(string $protocol, string $security, string $version): string
    {
        $server = proc_open([PHP_BINARY, __DIR__.'/smoke/tlssim.php', $protocol, $security, $version,
            "$this->dir/pem"], [1 => ['pipe', 'w']], $pipes);
        $port = (int) fgets($pipes[1]);
        $client = proc_open([PHP_BINARY, __DIR__.'/smoke/tlsclient.php', $protocol, $security, (string) $port],
            [1 => ['pipe', 'w']], $out, null, ['OPENSSL_CONF' => __DIR__.'/fixtures/old-tls.cnf'] + getenv());
        $said = stream_get_contents($out[1]);
        proc_close($client);
        $result = trim((string) stream_get_contents($pipes[1]));
        proc_close($server);
        $this->assertSame('', $said);

        return $result;
    }
}
