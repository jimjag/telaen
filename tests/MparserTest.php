<?php
namespace Telaen\Tests;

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
