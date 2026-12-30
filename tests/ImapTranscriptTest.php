<?php
namespace Telaen\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Telaen\ImapClient;

/**
 * What ImapClient sends and returns, against what it did before the library
 * under it was changed. New transcripts: php tests/smoke/imaprecord.php
 */
class ImapTranscriptTest extends TestCase
{
    public static function scenarios(): array
    {
        return array_map(fn ($s) => [$s], ImapScenarios::all());
    }

    #[DataProvider('scenarios')]
    public function testSameAsRecorded(array $scenario): void
    {
        $name = $this->dataName();
        $this->assertFileExists(ImapTranscript::file($name));
        $start = microtime(true);
        $transcript = ImapTranscript::play($scenario);
        // a silent server is given up after 1 second per read; imapscript.php hangs up after 20
        $this->assertLessThan(10, microtime(true) - $start);
        $this->assertStringEqualsFile(ImapTranscript::file($name), $transcript);
        if (str_starts_with($name, 'injection-')) {
            $this->assertStringContainsString('A99', $transcript);
            $this->assertDoesNotMatchRegularExpression('/^C: A99/m', $transcript);
        }
    }

    public function testUnknownSecuritySettingIsRefused(): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('Unknown security setting: tls'));
        new ImapClient(['security' => 'tls']);
    }

    public function testEveryTranscriptIsPlayed(): void
    {
        $files = array_map(fn ($f) => basename($f, '.txt'), glob(ImapTranscript::DIR.'/*.txt'));
        $this->assertEqualsCanonicalizing(array_keys(ImapScenarios::all()), $files);
    }
}
