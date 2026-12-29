<?php
namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\Mparser;

class MparserTest extends TestCase
{
    use TempDir;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = self::makeTempDir('mp');
    }

    protected function tearDown(): void
    {
        self::removeTree($this->dir);
    }

    /** Decode and analyze a fixture the way Telaen_core::parseBody() does */
    private function analyze(string $fixture): array
    {
        $parser = new Mparser();
        $parser->decode_bodies = 1;
        $parser->ignore_syntax_errors = 1;
        $parser->track_lines = 0;
        $parser->use_part_file_names = 1;
        $parser->message_buffer_length = 4096;
        $decoded = [];
        $ok = $parser->Decode([
            'File' => __DIR__.'/fixtures/mail/'.$fixture,
            'SkipBody' => 0,
            'SaveBody' => $this->dir,
        ], $decoded);
        $this->assertTrue((bool) $ok, (string) $parser->error);
        $results = [];
        $this->assertTrue((bool) $parser->Analyze($decoded[0], $results), (string) $parser->error);

        return [$decoded[0], $results];
    }

    public function testPlainTextMessage(): void
    {
        [$decoded, $a] = $this->analyze('01-plain.eml');
        $this->assertSame('Lunch on Friday?', $decoded['Headers']['subject:']);
        $this->assertSame('<plain-1@example.org>', $decoded['Headers']['message-id:']);
        $this->assertSame('Alice Example <alice@example.org>', $decoded['Headers']['from:']);
        $this->assertSame('text', $a['Type']);
        $this->assertSame('plain', $a['SubType']);
        $this->assertSame('us-ascii', $a['Encoding']);
        $this->assertSame(103, $a['DataLength']);
        $this->assertStringContainsString('Are you free for lunch on Friday?', file_get_contents($a['DataFile']));
        $this->assertArrayNotHasKey('Attachments', $a);
        $this->assertArrayNotHasKey('Alternative', $a);
    }

    public function testMultipartWithAlternativesAndAttachments(): void
    {
        [$decoded, $a] = $this->analyze('02-multipart.eml');
        // headers are left MIME-encoded here; Telaen_core decodes them
        $this->assertSame('=?ISO-8859-1?Q?R=E9sum=E9_and_photo?=', $decoded['Headers']['subject:']);
        // the type of the part shown as the body, not of the container
        $this->assertSame('text', $a['Type']);
        $this->assertSame('html', $a['SubType']);
        $this->assertSame('HTML message', $a['Description']);
        $this->assertSame('utf-8', $a['Encoding']);
        $html = file_get_contents($a['DataFile']);
        $this->assertStringContainsString('Voilà mon <b>résumé</b>.', $html);
        $this->assertStringContainsString('<script>alert(1)</script>', $html);
        $this->assertCount(1, $a['Alternative']);
        $this->assertSame('text', $a['Alternative'][0]['Type']);
        $this->assertSame('iso-8859-1', $a['Alternative'][0]['Encoding']);
        // quoted-printable is decoded; the charset is left as it was
        $this->assertSame("Voil\xE0 mon r\xE9sum\xE9.", trim(file_get_contents($a['Alternative'][0]['DataFile'])));

        $this->assertCount(2, $a['Attachments']);
        [$png, $txt] = $a['Attachments'];
        $this->assertSame('image', $png['Type']);
        $this->assertSame('png', $png['SubType']);
        $this->assertSame('pixel.png', $png['FileName']);
        $this->assertSame('attachment', $png['FileDisposition']);
        $this->assertSame("\x89PNG", substr(file_get_contents($png['DataFile']), 0, 4));
        $this->assertSame(70, filesize($png['DataFile']));
        $this->assertSame('notes.txt', $txt['FileName']);
        $this->assertSame('attached notes', trim(file_get_contents($txt['DataFile'])));
    }

    public function testHtmlOnlyMessage(): void
    {
        [$decoded, $a] = $this->analyze('03-spam.eml');
        $this->assertSame('********', $decoded['Headers']['x-spam-level:']);
        $this->assertSame('text', $a['Type']);
        $this->assertSame('html', $a['SubType']);
        $this->assertSame('utf-8', $a['Encoding']);
        $this->assertStringContainsString('http://spam.example/claim', file_get_contents($a['DataFile']));
    }

    private const BASE64 = "Content-Type: application/octet-stream\r\nContent-Transfer-Encoding: base64\r\n\r\n";

    private static function bytes(int $length): string
    {
        return substr(str_repeat(implode('', range('!', '~')), 40), 0, $length);
    }

    /** @return array the messages in $raw, read $piece bytes at a time */
    private function decoded(Mparser $parser, string $raw, int $piece): array
    {
        $parser->decode_bodies = 1;
        $parser->ignore_syntax_errors = 1;
        $parser->track_lines = 0;
        $parser->message_buffer_length = $piece;
        $decoded = [];
        $this->assertTrue((bool) @$parser->Decode(['Data' => $raw], $decoded), (string) $parser->error);

        return $decoded;
    }

    public static function whereABodyEnds(): array
    {
        $open = fn ($b) => "Content-Type: multipart/mixed; boundary=$b\r\n\r\n--$b\r\n";
        $part = fn ($b64) => self::BASE64.chunk_split($b64, 70);

        return [
            'top level, one line' => [fn ($b64) => self::BASE64.$b64],
            'top level' => [fn ($b64) => $part($b64)],
            'closed part' => [fn ($b64) => $open('o').$part($b64)."--o--\r\n"],
            'no closing boundary' => [fn ($b64) => $open('o').$part($b64)],
            'inner part ended by the outer boundary' => [fn ($b64) => $open('o').$open('i').$part($b64)."--o--\r\n"],
            'inner part followed by another' => [fn ($b64) => $open('o').$open('i').$part($b64)
                ."--o\r\nContent-Type: text/plain\r\n\r\nz\r\n--o--\r\n"],
            'no closing boundary at all' => [fn ($b64) => $open('o').$open('i').$part($b64)],
        ];
    }

    #[DataProvider('whereABodyEnds')]
    public function testBase64IsTheSameWhereverItIsSplit(\Closure $message): void
    {
        $wrong = [];
        foreach ([90, 91, 92] as $length) {
            $file = self::bytes($length);
            foreach (['CRLF' => "\r\n", 'LF' => "\n", 'CR' => "\r"] as $ending => $eol) {
                $raw = str_replace("\r\n", $eol, $message(base64_encode($file)));
                for ($piece = 1; $piece <= strlen($raw); $piece++) {
                    $leaf = $this->decoded(new Mparser(), $raw, $piece)[0];
                    while (!empty($leaf['Parts'])) {
                        $leaf = $leaf['Parts'][0];
                    }
                    if (($leaf['Body'] ?? null) !== $file || ($leaf['BodyLength'] ?? null) !== $length) {
                        $wrong[] = "$length bytes, $ending, pieces of $piece";
                    }
                }
            }
        }
        $this->assertSame([], array_slice($wrong, 0, 5), count($wrong).' reads are wrong');
    }

    /** Padding or junk in the middle: the same as decoding the whole body at once */
    public function testDamagedBase64IsTheSameWhereverItIsSplit(): void
    {
        $body = "QUJD\r\nREVG!!==\r\nR0hJ-SktM\r\nTU5P=UFFS\r\nU\r\n";
        $raw = self::BASE64.$body;
        foreach (range(1, strlen($raw)) as $piece) {
            $this->assertSame(base64_decode($body), $this->decoded(new Mparser(), $raw, $piece)[0]['Body'], "pieces of $piece");
        }
    }

    public function testEachMessageOfAnMboxStartsFresh(): void
    {
        $file = self::bytes(200);
        $one = "From a@b.c Mon Jan  1 00:00:00 2024\r\n".self::BASE64.chunk_split(base64_encode($file), 70)."\r\n";
        $parser = new Mparser();
        $parser->mbox = 1;
        $messages = $this->decoded($parser, str_repeat($one, 3), 4096);
        $this->assertSame([$file, $file, $file], array_column($messages, 'Body'));
    }

    public function testAParserCanBeUsedAgainAfterACutMessage(): void
    {
        $file = self::bytes(200);
        $parser = new Mparser();
        $this->decoded($parser, self::BASE64.substr(base64_encode($file), 0, 7), 4096);
        $this->assertSame($file, $this->decoded($parser, self::BASE64.base64_encode($file), 4096)[0]['Body']);
    }

    public function testEmptyAndGarbageInput(): void
    {
        foreach (['empty.eml' => '', 'garbage.eml' => "no headers here\x00\xFF\r\njust bytes"] as $name => $bytes) {
            $path = $this->dir.'/'.$name;
            file_put_contents($path, $bytes);
            $parser = new Mparser();
            $parser->decode_bodies = 1;
            $parser->ignore_syntax_errors = 1;
            $decoded = [];
            // must not throw, whatever it returns
            $parser->Decode(['File' => $path, 'SkipBody' => 0, 'SaveBody' => $this->dir], $decoded);
            $this->assertIsArray($decoded);
        }
    }
}
