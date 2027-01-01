<?php

namespace Telaen\Tests;

use PHPUnit\Framework\TestCase;
use Telaen\ImapClient;
use Telaen\Telaen;

/** Five messages in a mailbox of its own on a real server, and Telaen pointed at it */
abstract class MailTestCase extends TestCase
{
    use TempDir;
    use DovecotServer;

    protected string $home;
    protected string $user;
    protected ImapClient $server;    // a second client, to see and change the server's side
    private array $opened = [];

    public static function setUpBeforeClass(): void
    {
        self::startDovecot(__DIR__.'/fixtures/mail');
    }

    public static function tearDownAfterClass(): void
    {
        self::stopDovecot();
    }

    protected function setUp(): void
    {
        $this->user = 'u'.bin2hex(random_bytes(4));
        $this->home = self::makeTempDir('home').'/';
        $this->server = new ImapClient(['host' => '127.0.0.1', 'port' => self::$dvPort]);
        $this->assertTrue($this->server->connect($this->user, 'secret'), $this->server->error());
        for ($i = 1; $i <= 5; $i++) {
            $this->server->append('INBOX', "From: a$i@example.org\r\nTo: bob@example.com\r\nSubject: Mail $i\r\n"
                ."Date: Mon, 02 Mar 2020 10:0$i:00 +0000\r\nMessage-ID: <m$i@example.org>\r\n"
                .($i == 4 ? "X-TLN-UIDL: ".md5('forged')."\r\n" : '')
                ."Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\nContent-Type: text/plain\r\n\r\nText of mail $i\r\n"
                ."--b\r\nContent-Type: text/plain; name=\"file$i.txt\"\r\nContent-Disposition: attachment; filename=\"file$i.txt\"\r\n\r\nattached $i\r\n--b--\r\n");
        }
    }

    protected function tearDown(): void
    {
        $this->server->close();
        // or their queued rows are written at shutdown, to a database that is gone
        foreach ($this->opened as $t) {
            $t->tdb->syncMessages();
        }
        $this->opened = [];
        self::removeTree(rtrim($this->home, '/'));
    }

    public static function protocols(): array
    {
        return ['IMAP' => [IMAP], 'POP3' => [POP3]];
    }

    /** What init.php does for a request */
    protected function open(int $protocol, array $prefs = [], bool $login = false, string $security = ''): Telaen
    {
        $t = new Telaen();
        $t->config = ['capa_override' => [], 'mail_use_top' => false, 'log_debug' => false, 'log_errors' => false, 'mail_verify_certificate' => false,
            'display_all_errors' => false, 'allow_html' => true, 'server_timezone_offset' => '-0000',
            'default_preferences' => ['send_to_trash_default' => true, 'st_only_read_default' => false, 'timezone_default' => '-0000',
                'refresh_time_default' => 10, 'keep_on_server_default' => true, 'empty_trash_default' => true,
                'empty_spam_default' => true, 'spamlevel_default' => 0]];
        $t->mail_protocol = $protocol;
        $t->mail_server = '127.0.0.1';
        $t->mail_security = $security;
        $t->mail_port = self::$dvPort + ($protocol == POP3 ? 2 : 0) + ($security == 'ssl' ? 1 : 0);
        $t->mail_user = $this->user;
        $t->mail_pass = 'secret';
        $t->mail_prefix = '';
        $this->assertTrue($t->mailConnect());
        $t->mailCapa();
        $this->assertTrue($t->mailAuth());
        $t->userfolder = $this->home;
        $t->initTdb();
        $this->opened[] = $t;
        $t->userdatafolder = $t->userfolder.$t->tdb->udatafolder;
        $t->loadPrefs('bob@example.com');
        $t->prefs = $prefs + $t->prefs;
        if ($login) {
            $t->prepLocalDirs();
            $t->cleanupDirs($t->userfolder);
        }

        return $t;
    }

    protected static function close(Telaen $t): void
    {
        $t->mailDisconnect();
        $t->tdb->syncMessages();
        $t->tdb->close();
    }

    /** @return array subject => message */
    protected static function bySubject(Telaen $t, string $folder = 'inbox'): array
    {
        return array_column($t->mailListMsgs($folder), null, 'subject');
    }

    /**
     * Run $do with Telaen connected to a server that says what $on tells it to
     * @return string[] The commands that it got
     */
    protected function scripted(Telaen $t, array $on, callable $do): array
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

    protected function onServer(string $folder = 'INBOX'): array
    {
        $heads = $this->server->headers($folder, array_keys($this->server->messages($folder) ?: [])) ?: [];
        $subjects = array_map(fn ($h) => preg_match('/^Subject: (.*?)\r?$/m', $h, $m) ? $m[1] : '', $heads);
        sort($subjects);

        return $subjects;
    }

    protected function text(Telaen $t, array $msg): string
    {
        $this->assertNotFalse($t->mailRetrMsg($msg, false), $msg['subject']);
        $this->assertTrue($t->parseBody($msg));

        return $t->bodyText($msg);
    }

    /** @return array The stored messages, their parsed bodies and their attachments */
    protected function files(string $pattern = '/\.(eml|msg)$|_[0-9a-f]{12}_\d+$/'): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if (preg_match($pattern, $f->getFilename())) {
                $out[] = substr($f->getPathname(), strlen($this->home));
            }
        }

        return $out;
    }
}
