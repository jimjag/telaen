<?php
namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Telaen;
use Telaen\Telaen_core;

/** Every file a message carries can be found, under its own name and with its own content */
class AttachmentTest extends TestCase
{
    use TempDir;

    private string $dir;
    private Telaen $tln;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('att').'/';
        $this->tln = new Telaen();
        $this->tln->userfolder = $this->dir;
        $this->tln->config['allow_html'] = true;
        $this->tln->config['log_debug'] = false;
        $this->tln->sanitize = true;
        $this->tln->initTdb();
        mkdir($this->dir.'inbox');
        mkdir($this->dir.'_tmp');
    }

    protected function tearDown(): void
    {
        $this->tln->tdb->syncMessages();
        self::removeTree(rtrim($this->dir, '/'));
    }

    private function parsed(string $content): array
    {
        $uidl = md5($content);
        file_put_contents($this->dir."inbox/$uidl.eml", "From: a@b.c\r\nSubject: s\r\nMIME-Version: 1.0\r\n$content");
        $msg = ['uidl' => $uidl, 'folder' => 'inbox', 'localname' => "$uidl.eml", 'flat' => true,
                'bparsed' => false, 'type' => 'text', 'subtype' => 'plain', 'size' => 1, 'headers' => []];
        $this->tln->tdb->newMessage($msg);
        $msg = $this->tln->tdb->getMessage($uidl, 'inbox');
        $this->assertTrue($this->tln->parseBody($msg));

        return $msg;
    }

    private static function part(string $type, string $body, string $headers = ''): string
    {
        return "Content-Type: $type\r\n$headers\r\n$body";
    }

    private static function multi(string $kind, string ...$parts): string
    {
        $b = 'b'.md5(implode('', $parts));

        return "Content-Type: multipart/$kind; boundary=$b\r\n\r\n--$b\r\n".implode("\r\n--$b\r\n", $parts)."\r\n--$b--\r\n";
    }

    private static function file(string $name, string $body, string $type = 'text/plain', string $headers = ''): string
    {
        return self::part($type, $body, "Content-Disposition: attachment; filename=\"$name\"\r\n$headers");
    }

    private static function text(string $body = 'the body'): string
    {
        return self::part('text/plain', $body);
    }

    private static function image(string $name, string $cid): string
    {
        return self::part("image/png; name=\"$name\"", 'png', "Content-ID: <$cid>\r\n");
    }

    /** @return array name => content, of the files the read page would list */
    private function listed(array $msg): array
    {
        $this->tln->renderBody($msg, $shown);
        $out = [];
        foreach ($this->tln->tdb->getAttachments($msg) as $a) {
            if (!in_array($a['localname'], $shown, true)) {
                $out[$a['name']] = $this->content($a);
            }
        }

        return $out;
    }

    /** The parser leaves the line ending before a boundary on the part */
    private function content(array $attachment): string
    {
        return rtrim(file_get_contents($this->tln->getPath($attachment, '_attachments')[0]), "\r\n");
    }

    public function testAFileBesideTheHtmlIsListed(): void
    {
        $msg = $this->parsed(self::multi('related', self::part('text/html', '<p>x</p>'),
            self::file('report.pdf', 'PDF', 'application/pdf')));
        $this->assertSame(['report.pdf' => 'PDF'], $this->listed($msg));
    }

    public function testAFileInsideANestedMessageIsFound(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text('banner'),
            self::multi('mixed', self::text(), self::file('inner.pdf', 'INNER', 'application/pdf'))));
        $this->assertSame('INNER', $this->listed($msg)['inner.pdf'] ?? null);
    }

    public static function signed(): array
    {
        $exe = self::file('x.exe', 'MZ', 'application/octet-stream');

        return [
            'in the signature place' => [self::multi('signed', self::text(), $exe)],
            'three parts' => [self::multi('signed', self::text(), self::text('two'), $exe)],
            'three parts, nested' => [self::multi('mixed', self::text(), self::multi('signed', self::text(), self::text('two'), $exe))],
        ];
    }

    #[DataProvider('signed')]
    public function testNothingHidesInASignedMessage(string $content): void
    {
        $msg = $this->parsed($content);
        $this->assertStringContainsString('the body', $this->tln->bodyText($msg));
        $this->assertSame('MZ', $this->listed($msg)['x.exe'] ?? null);
    }

    public function testASecondContentIdDoesNotStopTheMessageFromOpening(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(),
            self::file('a.txt', 'A', 'text/plain', "Content-ID: <one>\r\nContent-ID: <two>\r\n")));
        $this->assertSame(['a.txt' => 'A'], $this->listed($msg));
    }

    public static function mentions(): array
    {
        return ['shown' => ['<img src="cid:pic">', false], 'as a background, which is removed' => ['<table><tr><td background="cid:pic">x</td></tr></table>', true],
            'in a comment' => ['<!-- <img src="cid:pic"> -->', true], 'in a link' => ['<a href="cid:pic">x</a>', true],
            'in a style' => ['<p style="background:url(cid:pic)">x</p>', true], 'as words' => ['<p>cid:pic </p>', true]];
    }

    #[DataProvider('mentions')]
    public function testOnlyAPictureThatIsShownIsLeftOffTheList(string $html, bool $listed): void
    {
        $msg = $this->parsed(self::multi('related', self::part('text/html', $html), self::image('pic.png', 'pic')));
        $this->assertSame($listed ? ['pic.png'] : [], array_keys($this->listed($msg)));
    }

    public function testWithoutHtmlEveryPictureIsListed(): void
    {
        $this->tln->config['allow_html'] = false;
        $msg = $this->parsed(self::multi('related', self::part('text/html', '<img src="cid:pic">'), self::image('pic.png', 'pic')));
        $this->assertSame(['pic.png'], array_keys($this->listed($msg)));
    }

    public function testTheOtherFormOfTheTextIsNotAFile(): void
    {
        $msg = $this->parsed(self::multi('alternative', self::text('plain'), self::part('text/html', '<p>html</p>')));
        $this->assertSame([], $this->listed($msg));
    }

    public function testAPictureTheBrowserCannotDrawIsStillListed(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::part('text/html', '<img src="cid:t">'),
            self::part('image/tiff; name="fax.tif"', 'II', "Content-Disposition: attachment\r\nContent-ID: <t>\r\n")));
        $this->assertSame(['fax.tif' => 'II'], $this->listed($msg));
    }

    public static function disguised(): array
    {
        $exe = self::file('evil.exe', 'MZ', 'application/octet-stream');
        $signed = self::multi('signed', self::text(), $exe);

        return [
            'as a resource fork' => [self::multi('mixed', self::text(), self::file('evil.exe', 'MZ', 'applefile/x'))],
            'in a signed part inside a signed one' => [self::multi('signed', $signed, self::part('application/pgp-signature', 'SIG'))],
            'in the header place of two AppleDouble parts' => [self::multi('appledouble',
                self::part('application/applefile', 'fork'),
                self::multi('appledouble', $exe, self::text('data')))],
        ];
    }

    #[DataProvider('disguised')]
    public function testAFileCannotBeDisguisedAway(string $content): void
    {
        $this->assertSame('MZ', $this->listed($this->parsed($content))['evil.exe'] ?? null);
    }

    public static function resourceForks(): array
    {
        return ['a real one is left off' => ['application/applefile', []],
            'a text that claims to be one' => ['text/applefile', ['evil.exe']]];
    }

    #[DataProvider('resourceForks')]
    public function testOnlyARealResourceForkIsLeftOff(string $type, array $listed): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(),
            self::multi('appledouble', self::file('evil.exe', 'MZ', $type), self::text('data'))));
        $this->assertSame($listed, array_values(array_intersect(['evil.exe'], array_keys($this->listed($msg)))));
    }

    public function testAFailedDeleteChangesNothing(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(), self::file('a.txt', 'A')));
        $rows = $this->tln->tdb->getAttachments($msg);
        $files = glob($this->dir.'_attachments/*');
        (new \SQLite3($this->dir.'_infos/mboxes.db'))
            ->exec("CREATE TRIGGER no_delete BEFORE DELETE ON attachs BEGIN SELECT RAISE(ABORT, 'no'); END;");
        $msg['bparsed'] = false;
        $this->assertFalse(@$this->tln->parseBody($msg));
        $this->assertSame($rows, $this->tln->tdb->getAttachments($msg));
        $this->assertSame($files, glob($this->dir.'_attachments/*'));
    }

    public function testAFileThatCannotBeStoredIsTriedAgain(): void
    {
        mkdir($this->dir.'_attachments', 0500);
        $msg = @$this->parsed(self::multi('mixed', self::text(), self::file('a.txt', 'A')));
        $this->assertSame(['a.txt'], array_column($this->tln->tdb->getAttachments($msg), 'name'));
        $this->assertFalse((bool) $msg['bparsed']);
        chmod($this->dir.'_attachments', 0700);
        $this->assertTrue($this->tln->parseBody($msg));
        $this->assertTrue((bool) $msg['bparsed']);
        $this->assertSame(['a.txt' => 'A'], $this->listed($msg));
        $this->assertCount(1, $this->tln->tdb->getAttachments($msg));
    }

    public function testASignedMessageThatIsOneFileIsStoredOnce(): void
    {
        $msg = $this->parsed(self::multi('signed', self::file('x.bin', 'B', 'application/octet-stream'),
            self::part('application/pgp-signature', 'SIG')));
        $this->assertTrue((bool) $msg['bparsed']);
        $names = array_column($this->tln->tdb->getAttachments($msg), 'name');
        sort($names);
        $this->assertCount(2, $names);
    }

    public static function unfinished(): array
    {
        $named = "Content-Type: text/plain\r\nContent-Disposition: attachment; filename=e.txt";

        return [
            'no blank line after the headers' => [self::multi('mixed', self::text(), $named)],
            'an empty file' => [self::multi('mixed', self::text(), "$named\r\n")],
        ];
    }

    #[DataProvider('unfinished')]
    public function testAnEmptyFileIsListed(string $content): void
    {
        $msg = $this->parsed($content);
        $this->assertStringContainsString('the body', $this->tln->bodyText($msg));
        $this->assertSame(['e.txt' => ''], $this->listed($msg));
    }

    public static function cutAfterABoundary(): array
    {
        // the last boundary opens one more part, and there is none
        $cut = fn (string $multi) => preg_replace('/--\r\n$/', "\r\n", $multi);
        $mixed = self::multi('mixed', self::text(), self::file('report.pdf', 'PDF', 'application/pdf'));

        return ['flat' => [$cut($mixed)], 'inside another' => [self::multi('mixed', self::text(), $cut($mixed))]];
    }

    #[DataProvider('cutAfterABoundary')]
    public function testAMessageThatEndsAfterABoundaryHasEachFileOnce(string $content): void
    {
        $msg = @$this->parsed($content);
        $names = array_column($this->tln->tdb->getAttachments($msg), 'name');
        $this->assertSame(1, array_count_values($names)['report.pdf'] ?? 0);
        $this->assertTrue((bool) $msg['bparsed']);
    }

    public function testAnEmptyFileThatComesFirstIsListed(): void
    {
        // nothing at all between the blank line and the boundary
        $empty = "Content-Type: application/pdf\r\nContent-Disposition: attachment; filename=empty.pdf\r\n";
        $msg = $this->parsed(self::multi('mixed', $empty,
            self::file('full.zip', 'ZIP', 'application/zip')));
        $listed = $this->listed($msg);
        ksort($listed);
        $this->assertSame(['empty.pdf' => '', 'full.zip' => 'ZIP'], $listed);
    }

    public function testAMessageThatIsOnlyHeadersOpens(): void
    {
        $msg = $this->parsed('Content-Type: text/plain');
        $this->assertSame('', trim($this->tln->bodyText($msg)));
    }

    public static function lineEndings(): array
    {
        $part = fn ($name, $encoding, $body) => "Content-Type: application/octet-stream\r\n"
            ."Content-Transfer-Encoding: $encoding\r\nContent-Disposition: attachment; filename=$name\r\n\r\n$body";
        $crlf = "MIME-Version: 1.0\r\n".self::multi('mixed', self::text("line one\r\nline two"),
            $part('a.bin', 'base64', chunk_split(base64_encode(str_repeat('0123456789', 20)), 70)),
            $part('b.txt', 'quoted-printable', "caf=C3=A9 and a soft=\r\n break"));

        return ['CRLF' => [$crlf], 'LF' => [str_replace("\r\n", "\n", $crlf)], 'CR' => [str_replace("\r\n", "\r", $crlf)],
            'cut after a CR' => [rtrim($crlf, "\n")]];
    }

    /** The parser reads in pieces, and a sender can choose where they end */
    #[DataProvider('lineEndings')]
    public function testAMessageReadsTheSameWhereverItIsSplit(string $raw): void
    {
        $read = function (int $piece) use ($raw) {
            $parser = new \Telaen\Mparser();
            $parser->decode_bodies = 1;
            $parser->ignore_syntax_errors = 1;
            $parser->track_lines = 0;
            $parser->message_buffer_length = $piece;
            $decoded = [];
            if (!@$parser->Decode(['Data' => $raw], $decoded)) {
                return $parser->error;
            }

            return array_map(fn ($p) => [$p['FileName'] ?? '', $p['Body'] ?? ''], $decoded[0]['Parts']);
        };
        $whole = $read(strlen($raw));
        $this->assertSame(['', 'a.bin', 'b.txt'], array_column($whole, 0));
        $this->assertSame(str_repeat('0123456789', 20), $whole[1][1]);
        $differ = array_values(array_filter(range(1, strlen($raw)), fn ($piece) => $read($piece) !== $whole));
        $this->assertSame([], $differ, 'piece sizes that read differently');
    }

    public static function unclosed(): array
    {
        $lines = "first\r\n".str_repeat("a line that ends in a bare CR\r", 50);
        $inner = fn (string $body, string $headers) => "Content-Type: multipart/mixed; boundary=i\r\n\r\n--i\r\n"
            ."Content-Type: application/octet-stream\r\n{$headers}Content-Disposition: attachment; filename=x.log\r\n\r\n$body";

        return [
            'lines that end in CR' => [$inner($lines, ''), $lines],
            'base64 whose last line ends in CR' => [$inner(rtrim(chunk_split(base64_encode(str_repeat('B', 300)), 40, "\r\n"), "\n"),
                "Content-Transfer-Encoding: base64\r\n"), str_repeat('B', 300)],
        ];
    }

    /** A part whose closing boundary is missing ends at the boundary of the one around it */
    #[DataProvider('unclosed')]
    public function testNothingIsDroppedFromAnUnclosedPart(string $inner, string $content): void
    {
        // the body's last "\r" is all that is between it and the outer boundary
        $msg = $this->parsed("Content-Type: multipart/mixed; boundary=o\r\n\r\n--o\r\n".self::text()
            ."\r\n--o\r\n".$inner."--o--\r\n");
        $files = $this->tln->tdb->getAttachments($msg);
        $this->assertSame(['x.log'], array_column($files, 'name'));
        $this->assertSame(rtrim($content), rtrim(file_get_contents($this->tln->getPath($files[0], '_attachments')[0])));
    }

    public static function largeBase64(): array
    {
        $file = str_repeat(implode('', range('!', '~')), 32);
        $part = "Content-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n"
            ."Content-Disposition: attachment; filename=big.bin\r\n\r\n".chunk_split(base64_encode($file), 70);
        $inner = "Content-Type: multipart/mixed; boundary=i\r\n\r\n--i\r\n$part";

        return [
            'closed part' => [self::multi('mixed', self::text(), $part), $file],
            'no closing boundary' => ["Content-Type: multipart/mixed; boundary=o\r\n\r\n--o\r\n$inner--o--\r\n", $file],
        ];
    }

    #[DataProvider('largeBase64')]
    public function testAFileLargerThanOneReadIsStoredWhole(string $content, string $file): void
    {
        $this->tln->ts_buffersz = 512;
        $msg = $this->parsed($content);
        $files = $this->tln->tdb->getAttachments($msg);
        $this->assertSame(['big.bin'], array_column($files, 'name'));
        $this->assertSame($file, file_get_contents($this->tln->getPath($files[0], '_attachments')[0]));
        $this->assertSame(strlen($file), (int) $files[0]['size']);
    }

    public function testAnAttachmentKeepsItsNameWhenTheReadEndsInsideALineEnding(): void
    {
        $content = self::multi('mixed', self::text(), self::file('late.pdf', 'PDF', 'application/pdf'));
        $raw = "From: a@b.c\r\nSubject: s\r\nMIME-Version: 1.0\r\n$content";
        // pieces are half of ts_buffersz: end the first one between a boundary's CR and LF
        $edge = strpos($raw, "\r\nContent-Type: application/pdf") + 1;
        $this->tln->ts_buffersz = 2 * $edge;
        $this->assertSame(['late.pdf' => 'PDF'], $this->listed($this->parsed($content)));
    }

    public function testAnUnnamedTextSentAsAFileIsListed(): void
    {
        $msg = $this->parsed(self::multi('alternative',
            self::part('text/plain', 'the file', "Content-Disposition: attachment\r\n"), self::part('text/html', '<p>x</p>')));
        $this->assertSame(['the file'], array_values($this->listed($msg)));
    }

    public function testAnEmptyDeliveryReportDoesNotStopTheMessageFromOpening(): void
    {
        $msg = $this->parsed(self::multi('report', self::text('Not delivered'),
            self::part('message/delivery-status', '', "Content-Transfer-Encoding: base64\r\n")));
        $this->assertStringContainsString('Not delivered', $this->tln->bodyText($msg));
    }

    public function testALockedDatabaseChangesNothing(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(), self::file('a.txt', 'A')));
        $rows = $this->tln->tdb->getAttachments($msg);
        $files = glob($this->dir.'_attachments/*');
        $this->assertCount(1, $files);
        $other = new \SQLite3(glob($this->dir.'_infos/mboxes.db')[0]);
        $other->exec('BEGIN IMMEDIATE;');       // another request in the middle of writing
        $msg['bparsed'] = false;
        $parsed = @$this->tln->parseBody($msg);
        $other->exec('ROLLBACK;');
        $this->assertFalse($parsed);
        $this->assertSame($rows, $this->tln->tdb->getAttachments($msg));
        $this->assertSame($files, glob($this->dir.'_attachments/*'));
    }

    public function testTwoFilesOfOneNameStayTwo(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(), self::file('dup.txt', 'FIRST'), self::file('dup.txt', 'SECOND')));
        $files = $this->tln->tdb->getAttachments($msg);
        $this->assertSame(['dup.txt', 'dup.txt'], array_column($files, 'name'));
        $this->assertSame(['FIRST', 'SECOND'], array_map(fn ($a) => $this->content($a), $files));
    }

    public static function names(): array
    {
        $b = fn ($s, $charset = 'UTF-8') => "=?$charset?B?".base64_encode($s).'?=';
        $long = str_repeat('あ', 60).'.txt';
        $plain = fn ($name) => "filename=\"$name\"";

        return [
            'one word' => [$plain($b('報告書.txt')), '報告書.txt'],
            'split words' => [$plain($b('あいう')." \r\n ".$b('えお.pdf')), 'あいうえお.pdf'],
            'split inside a character' => [$plain('=?UTF-8?B?'.base64_encode("\xe3\x81").'?= =?UTF-8?B?'.base64_encode("\x82.txt").'?='), 'あ.txt'],
            'koi8-r' => [$plain($b("\xd4\xc5\xd3\xd4.txt", 'koi8-r')), 'тест.txt'],
            'q and latin-1' => [$plain('=?ISO-8859-1?Q?caf=E9_one.txt?='), 'café one.txt'],
            'latin-1 by rfc 2231' => ["filename*=iso-8859-1''caf%E9.pdf", 'café.pdf'],
            'raw latin-1' => [$plain("caf\xe9.txt"), 'café.txt'],
            'slash inside base64' => [$plain('=?UTF-8?B?Pz8/LnBkZg==?='), '???.pdf'],
            'a path in an encoded name' => [$plain('=?UTF-8?Q?..=2F..=2Fetc=2Fpasswd?='), 'passwd'],
            'characters that disguise' => [$plain($b("photo\u{202E}gpj.exe\n")), 'photogpj.exe'],
            'not a word' => [$plain('a=?b.pdf'), 'a=?b.pdf'],
            'no charset before the language' => [$plain('=?*?b?x?='), '=?*?b?x?='],
            'only a language' => [$plain('=?*en?q?x?='), '=?*en?q?x?='],
            'no charset, between words' => [$plain($b('one ')." =?*?b?x?= ".$b(' two.txt')), 'one  =?*?b?x?=  two.txt'],
            'a language after the charset' => [$plain('=?utf-8*en?Q?caf=C3=A9.txt?='), 'café.txt'],
            'long word' => [$plain($b($long)), $long],
            'long, rfc 2231' => ["filename*=UTF-8''".rawurlencode($long), $long],
            'longer than any name' => [$plain(str_repeat('n', 300).'.txt'), str_repeat('n', 251).'.txt'],
        ];
    }

    #[DataProvider('names')]
    public function testNamesAreDecodedAndTheFileIsKept(string $parameter, string $name): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(),
            self::part('text/plain', 'content', "Content-Disposition: attachment; $parameter\r\n")));
        $this->assertStringContainsString('the body', $this->tln->bodyText($msg));
        $this->assertSame([$name => 'content'], $this->listed($msg));
    }

    public function testParsingAgainReplacesWhatWasStored(): void
    {
        $msg = $this->parsed(self::multi('mixed', self::text(), self::file('a.txt', 'A')));
        $old = $this->tln->tdb->getAttachments($msg);
        $msg['bparsed'] = false;    // as when the request ended before that was saved
        $this->assertTrue($this->tln->parseBody($msg));
        $new = $this->tln->tdb->getAttachments($msg);
        $this->assertCount(1, $new);
        $this->assertFileExists($this->tln->getPath($new[0], '_attachments')[0]);
        $this->assertFileDoesNotExist($this->tln->getPath($old[0], '_attachments')[0]);
    }

    public function testNothingIsLeftInTheTemporaryFolder(): void
    {
        mkdir($this->dir.'_tmp/stale');
        touch($this->dir.'_tmp/stale', time() - 200000);
        $this->parsed(self::multi('mixed', self::text(), self::multi('alternative', self::text(), self::text('2')),
            self::file('a.txt', 'A')));
        $this->assertSame(['.', '..'], scandir($this->dir.'_tmp'));
    }

    public function testAFolderNameIsOnlyAName(): void
    {
        $row = ['uidl' => 'u', 'name' => 'a.txt', 'flat' => true, 'size' => 1];
        $this->tln->tdb->addAttachment(['folder' => "Bob's mail", 'localname' => 'one'] + $row);
        $this->tln->tdb->addAttachment(['folder' => 'inbox', 'localname' => 'two'] + $row);
        $in = fn ($folder) => array_column($this->tln->tdb->getAttachments(['uidl' => 'u', 'folder' => $folder]), 'localname');
        $this->assertSame(['one'], $in("Bob's mail"));
        $this->assertSame([], $in("x' OR '1'='1"));
    }

    public function testAnUploadCanBeRemovedByItsStoredName(): void
    {
        $row = ['uidl' => '_upload', 'folder' => '_upload', 'name' => 'a.txt', 'flat' => true, 'size' => 1];
        $this->tln->tdb->addAttachment(['localname' => 'u__one'] + $row);
        $this->tln->tdb->addAttachment(['localname' => 'u__two'] + $row);
        $this->tln->tdb->delAttachment('u__one', ['uidl' => '_upload', 'folder' => '_upload']);
        $this->assertSame(['u__two'], array_column($this->tln->tdb->getAttachments($row), 'localname'));
    }

    public function testAFileNameIsAlwaysTextThatCanBeShown(): void
    {
        foreach (["\xff\xfe", '=?x-made-up?B?/w==?=', '', '/', '..'] as $odd) {
            $name = Telaen_core::fileName($odd);
            $this->assertTrue(mb_check_encoding($name, 'UTF-8'), bin2hex($odd));
            $this->assertStringNotContainsString('/', $name);
        }
    }
}
